<?php

use App\Models\Environment;
use App\Models\PodEnrolmentToken;
use App\Models\Server;
use App\Models\Site;
use App\Services\Infrastructure\PodCloudInit;
use App\Services\Infrastructure\PodHostService;
use App\Services\Infrastructure\ServerProviderException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config([
        'lifna.pod.enabled' => true,
        'lifna.pod.core_url' => 'https://app.lifna.test',
        'lifna.pod.agent_version' => 'v0.1.0',
        'lifna.hetzner.api_token' => 'hcloud-test-token',
        'lifna.hetzner.api_url' => 'https://api.hetzner.test/v1',
        'lifna.hetzner.ssh_keys' => 'ops-laptop, ci',
    ]);
});

function fakeHetznerCreate(): void
{
    Http::fake([
        'api.hetzner.test/v1/servers' => Http::response([
            'server' => [
                'id' => 4242,
                'public_net' => ['ipv4' => ['ip' => '203.0.113.10'], 'ipv6' => ['ip' => '2001:db8::/64']],
            ],
        ], 201),
        'api.hetzner.test/v1/ssh_keys*' => Http::response(['ssh_keys' => [['id' => 99, 'name' => 'lifna-cloud']]]),
        'api.hetzner.test/v1/firewalls*' => Http::response(['firewalls' => [['id' => 31, 'name' => 'lifna-pods']]]),
        'api.hetzner.test/v1/servers/4242/actions/enable_backup' => Http::response(['action' => ['id' => 2]], 201),
    ]);
}

test('creating a hetzner pod sends cloud-init that enrols it with a single-use token', function (): void {
    fakeHetznerCreate();

    $server = app(PodHostService::class)->create('hetzner', 'Pod Falkenstein', 'production', null, ['server_type' => 'cx43']);

    expect($server->provider)->toBe('hetzner')
        ->and($server->status)->toBe('pending')
        ->and($server->provider_server_id)->toBe('4242')
        ->and($server->provider_server_type)->toBe('cx43')
        ->and($server->provider_location)->toBe('fsn1')
        ->and($server->public_ipv4)->toBe('203.0.113.10')
        ->and(PodEnrolmentToken::where('server_id', $server->id)->whereNull('used_at')->count())->toBe(1);

    Http::assertSent(function (Request $request) use ($server): bool {
        $data = $request->data();

        return $request->method() === 'POST' && str_ends_with($request->url(), '/servers')
            && $request->hasHeader('Authorization', 'Bearer hcloud-test-token')
            && $data['name'] === 'lifna-pod-falkenstein'
            && $data['server_type'] === 'cx43'
            && $data['image'] === 'ubuntu-24.04'
            && $data['ssh_keys'] === [99, 'ops-laptop', 'ci']
            && $data['firewalls'] === [['firewall' => 31]]
            && $data['labels']['lifna-server-id'] === (string) $server->id
            && str_starts_with((string) $data['user_data'], '#cloud-config')
            && str_contains((string) $data['user_data'], 'lifnaio/lifna-pod/v0.1.0/deploy/install.sh')
            && str_contains((string) $data['user_data'], 'https://app.lifna.test')
            && preg_match('/lpe_[A-Za-z0-9]{48}/', (string) $data['user_data']) === 1;
    });
});

test('creating a pod brings the shared firewall\'s ssh rule in line with LIFNA_POD_SSH_SOURCES', function (): void {
    config(['lifna.pod.ssh_sources' => '198.51.100.7/32, 2001:db8::7/128']);
    fakeHetznerCreate();

    app(PodHostService::class)->create('hetzner', 'Pod Falkenstein', 'production');

    Http::assertSent(function (Request $request): bool {
        if ($request->method() !== 'POST' || ! str_ends_with($request->url(), '/firewalls/31/actions/set_rules')) {
            return false;
        }
        $rules = collect($request->data()['rules'])->keyBy('description');

        return $rules['SSH']['source_ips'] === ['198.51.100.7/32', '2001:db8::7/128']
            && $rules['HTTPS']['source_ips'] === ['0.0.0.0/0', '::/0'];
    });
});

test('a failed hetzner call leaves no server behind', function (): void {
    Http::fake([
        'api.hetzner.test/v1/ssh_keys*' => Http::response(['ssh_keys' => [['id' => 99, 'name' => 'lifna-cloud']]]),
        'api.hetzner.test/v1/firewalls*' => Http::response(['firewalls' => [['id' => 31, 'name' => 'lifna-pods']]]),
        'api.hetzner.test/v1/servers' => Http::response(['error' => ['code' => 'resource_limit_exceeded', 'message' => 'server limit reached']], 403),
    ]);

    expect(fn () => app(PodHostService::class)->create('hetzner', 'Too Many'))
        ->toThrow(ServerProviderException::class, 'server limit reached');
    expect(Server::where('slug', 'too-many')->exists())->toBeFalse();
});

test('pods are not created without an api token or an https core url', function (): void {
    config(['lifna.hetzner.api_token' => '']);
    expect(fn () => app(PodHostService::class)->create('hetzner', 'No Token'))->toThrow(ServerProviderException::class, 'LIFNA_HETZNER_API_TOKEN');

    config(['lifna.hetzner.api_token' => 'x', 'lifna.pod.core_url' => 'http://app.lifna.test']);
    expect(fn () => app(PodHostService::class)->create('hetzner', 'Plain Http'))->toThrow(ServerProviderException::class, 'https');
    expect(Server::where('provider', 'hetzner')->count())->toBe(0);
});

test('unsupported providers are refused', function (): void {
    app(PodHostService::class)->create('aws', 'Nope');
})->throws(ServerProviderException::class);

test('destroying a pod revokes it and deletes the hetzner server', function (): void {
    fakeHetznerCreate();
    $server = app(PodHostService::class)->create('hetzner', 'Short Lived');
    Http::fake(['api.hetzner.test/v1/servers/4242' => Http::response(['action' => ['id' => 1]], 200)]);

    app(PodHostService::class)->destroy($server->fresh());

    expect($server->fresh()->isRevoked())->toBeTrue();
    Http::assertSent(fn (Request $r): bool => $r->method() === 'DELETE' && str_ends_with($r->url(), '/servers/4242'));
});

test('a pod that still hosts environments cannot be destroyed', function (): void {
    fakeHetznerCreate();
    $server = app(PodHostService::class)->create('hetzner', 'Busy Pod');
    Environment::factory()->for(Site::factory())->create(['server_id' => $server->id]);

    expect(fn () => app(PodHostService::class)->destroy($server->fresh()))->toThrow(ServerProviderException::class, 'still hosts environments');
    expect($server->fresh()->isRevoked())->toBeFalse();
});

test('cloud-init quotes values so a hostile core url cannot inject commands', function (): void {
    $out = (new PodCloudInit)->render("https://x.test/'; rm -rf / #", 'lpe_token', 'latest');

    expect($out)->toContain('lifnaio/lifna-pod/main/deploy/install.sh')
        ->and($out)->toContain("'\\''");
});

test('the create command reports the new server', function (): void {
    fakeHetznerCreate();

    $this->artisan('lifna:pod-create', ['name' => 'Cli Pod', '--location' => 'nbg1'])
        ->expectsOutputToContain('Created cli-pod at hetzner')
        ->assertSuccessful();

    expect(Server::where('slug', 'cli-pod')->value('provider_location'))->toBe('nbg1');
    $this->artisan('lifna:pod-list')->expectsOutputToContain('cli-pod')->assertSuccessful();
});

test('a pod is not created when its agent version has no release to download', function (): void {
    config(['lifna.pod.agent_release_url' => 'https://releases.test/lifna-pod/releases']);
    Http::fake([
        'releases.test/lifna-pod/releases/download/v0.1.0/*' => Http::response('', 404),
        'releases.test/lifna-pod/releases/download/v0.1.1/*' => Http::response('', 200),
    ]);
    fakeHetznerCreate();

    config(['lifna.pod.agent_version' => 'v0.1.0']);
    expect(fn () => app(PodHostService::class)->create('hetzner', 'Old Agent'))
        ->toThrow(ServerProviderException::class, 'v0.1.0 has no release');
    expect(Server::where('slug', 'old-agent')->exists())->toBeFalse();
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/servers'));

    config(['lifna.pod.agent_version' => 'v0.1.1']);
    expect(app(PodHostService::class)->create('hetzner', 'New Agent')->slug)->toBe('new-agent');
});

test('operator keys go on new servers alongside lifna\'s own', function (): void {
    $blob = pack('N', 11) . 'ssh-ed25519' . pack('N', 32) . random_bytes(32);
    App\Models\OperatorSshKey::create(['name' => 'chris-macbook', 'public_key' => 'ssh-ed25519 ' . base64_encode($blob), 'fingerprint_md5' => implode(':', str_split(md5($blob), 2))]);
    Http::fake([
        'api.hetzner.test/v1/ssh_keys?fingerprint=' . rawurlencode(implode(':', str_split(md5($blob), 2))) => Http::response(['ssh_keys' => []]),
        'api.hetzner.test/v1/ssh_keys' => Http::response(['ssh_key' => ['id' => 77]], 201),
    ]);
    fakeHetznerCreate();

    app(PodHostService::class)->create('hetzner', 'With Keys');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/ssh_keys') && $request['name'] === 'lifna-chris-macbook');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/servers') && $request['ssh_keys'] === [99, 77, 'ops-laptop', 'ci']);
});

test('a pod agent version that is not a plain release tag is refused before anything is created', function (string $version): void {
    fakeHetznerCreate();
    config(['lifna.pod.agent_version' => $version]);

    expect(fn () => app(PodHostService::class)->create('hetzner', 'Odd Version'))->toThrow(ServerProviderException::class, 'must be a release tag');
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/servers'));
})->with(['trailing space' => 'v0.2.0 ', 'quoted' => '"v0.2.0"', 'newline' => "v0.2.0\n", 'no v' => '0.2.0']);
