<?php

use App\Jobs\FinishOvhServerJob;
use App\Models\OperatorSshKey;
use App\Models\PlatformSshKey;
use App\Models\Server;
use App\Models\User;
use App\Services\Infrastructure\OvhCloudProvider;
use App\Services\Infrastructure\PodHostService;
use App\Services\Infrastructure\ServerCatalogue;
use App\Services\Infrastructure\ServerProviderException;
use App\Services\Infrastructure\ServerResizeService;
use App\Services\Infrastructure\ServerSizeScheduleService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Cache::flush();
    Sleep::fake();
    Queue::fake();
    config([
        'lifna.pod.enabled' => true,
        'lifna.pod.core_url' => 'https://app.lifna.test',
        'lifna.pod.agent_version' => 'v0.1.0',
        'lifna.hetzner.api_token' => null,
        'lifna.ovhcloud.client_id' => 'EU.client',
        'lifna.ovhcloud.client_secret' => 'client-secret',
        'lifna.ovhcloud.project_id' => 'proj1',
        'lifna.ovhcloud.api_url' => 'https://api.ovh.test',
        'lifna.ovhcloud.token_url' => 'https://auth.ovh.test/token',
        'lifna.dedicated.provider_vat_percent' => 0,
        'lifna.dedicated.provider_backups' => true,
    ]);

    $this->instance = ['id' => 'inst-1', 'checksum' => 'sum-1', 'resourceStatus' => 'READY',
        'targetSpec' => ['name' => 'lifna-server-1', 'flavor' => ['id' => 'f-b3-8-uk'], 'image' => ['id' => 'img-uk'], 'location' => ['region' => 'UK1'],
            'networks' => [['autoAssignPublicIp' => true]], 'securityGroups' => [['id' => 'sg-uk']]],
        'currentState' => ['flavor' => ['id' => 'f-b3-8-uk'], 'networks' => [
            ['id' => 'private', 'addresses' => [['ip' => '10.0.0.5', 'version' => 4]]],
            ['addresses' => [['ip' => '2001:db8::9', 'version' => 6], ['ip' => '203.0.113.9', 'version' => 4]]],
        ]]];
    $this->groups = [];
    $this->schedules = [];
    $flavor = fn (string $name, string $region, int $cpus, int $disk, bool $available = true): array => ['id' => "v1-{$name}", 'name' => $name, 'region' => $region,
        'vcpus' => $cpus, 'ram' => 8000, 'disk' => $disk, 'available' => $available, 'osType' => 'linux', 'planCodes' => ['hourly' => $name . '.consumption' . ($region === 'EU-WEST-PAR' ? '.3AZ' : ''), 'monthly' => null]];
    $addon = fn (string $plan, int $price, ?string $disk = null): array => ['planCode' => $plan, 'addonFamilies' => $disk === null ? [] : [['name' => 'local-storage', 'addons' => [$disk]]], 'pricings' => [['capacities' => ['consumption'], 'price' => $price]]];

    Http::fake([
        'auth.ovh.test/token' => Http::response(['access_token' => 'token-1', 'expires_in' => 3599]),
        'api.ovh.test/v1/order/catalog/public/cloud*' => Http::response(['locale' => ['currencyCode' => 'GBP'], 'addons' => [
            $addon('b3-8.consumption', 4000000, 'disk.gen3'), $addon('b3-16.consumption', 8000000, 'disk.gen3'), $addon('d2-8.consumption', 3000000, 'disk.free'),
            $addon('b3-8.consumption.3AZ', 4000000, 'disk.gen3'), $addon('disk.gen3', 10000), $addon('disk.free', 0), $addon('publicip.ip.hour.consumption', 200000),
            $addon('snapshot.consumption', 1000), $addon('snapshot.consumption.3AZ', 2000), $addon('win-b3-8.consumption', 9000000),
        ]]),
        'api.ovh.test/v1/cloud/project/proj1/flavor*' => Http::response([
            $flavor('b3-8', 'UK1', 2, 50), $flavor('b3-8', 'GRA11', 2, 50), $flavor('b3-8', 'EU-WEST-PAR', 2, 50), $flavor('b3-8', 'EU-WEST-LZ-MAD-A', 2, 50), $flavor('b3-8', 'SBG5', 2, 50), $flavor('b3-16', 'UK1', 4, 100), $flavor('d2-8', 'UK1', 4, 50),
            $flavor('b3-8', 'WAW1', 2, 50, false), $flavor('win-b3-8', 'UK1', 2, 50), $flavor('b3-8-flex', 'UK1', 2, 50), $flavor('b3-32', 'UK1', 8, 200),
        ]),
        'api.ovh.test/v2/publicCloud/project/proj1/reference/region' => fn (Request $request) => $request->hasHeader('X-Pagination-Cursor', 'p2')
            ? Http::response([['name' => 'GRA11', 'status' => 'ENABLED', 'country' => 'fr', 'datacenterName' => 'Gravelines'], ['name' => 'EU-WEST-PAR', 'status' => 'ENABLED', 'country' => 'fr', 'datacenterName' => 'Paris', 'type' => 'REGION-3-AZ'],
                ['name' => 'EU-WEST-LZ-MAD-A', 'status' => 'ENABLED', 'country' => 'es', 'datacenterName' => 'Madrid', 'type' => 'LOCAL-ZONE'], ['name' => 'SBG5', 'status' => 'ENABLED', 'country' => 'fr', 'activated' => false], ['name' => 'WAW1', 'status' => 'ENABLED', 'country' => 'pl', 'datacenterName' => 'Warsaw']])
            : Http::response([['name' => 'UK1', 'status' => 'ENABLED', 'country' => 'gb', 'datacenterName' => 'London'], ['name' => 'OLD1', 'status' => 'DISABLED', 'country' => 'fr']], 200, ['X-Pagination-Cursor-Next' => 'p2']),
        'api.ovh.test/v2/publicCloud/project/proj1/reference/instance/flavor*' => Http::response([['id' => 'f-b3-8-uk', 'name' => 'b3-8'], ['id' => 'f-b3-16-uk', 'name' => 'b3-16']]),
        'api.ovh.test/v2/publicCloud/project/proj1/reference/instance/image*' => Http::response([['id' => 'img-other', 'name' => 'Debian 12'], ['id' => 'img-uk', 'name' => 'Ubuntu 24.04']]),
        'api.ovh.test/v2/publicCloud/project/proj1/securityGroup/*' => Http::response(['id' => 'sg-uk', 'resourceStatus' => 'READY']),
        'api.ovh.test/v2/publicCloud/project/proj1/securityGroup' => fn (Request $request) => $request->method() === 'GET' ? Http::response($this->groups) : Http::response(['id' => 'sg-uk', 'resourceStatus' => 'CREATING']),
        'api.ovh.test/v2/publicCloud/project/proj1/compute/instance' => Http::response(['id' => 'inst-1', 'resourceStatus' => 'CREATING']),
        'api.ovh.test/v2/publicCloud/project/proj1/compute/instance/inst-1' => function (Request $request) {
            if ($request->method() === 'PUT') {
                $this->instance['currentState']['flavor'] = $request['targetSpec']['flavor'];
            }

            return Http::response($this->instance);
        },
        'api.ovh.test/v2/publicCloud/project/proj1/compute/snapshot/*' => Http::response([]),
        'api.ovh.test/v2/publicCloud/project/proj1/compute/snapshot?*' => Http::response([
            ['id' => 'snap-ours', 'currentState' => ['name' => 'lifna-backup-inst-1 2026-12-30']],
            ['id' => 'snap-other', 'currentState' => ['name' => 'lifna-backup-inst-2 2026-12-30']],
            ['id' => 'snap-by-hand', 'currentState' => ['name' => 'before upgrade', 'instance' => ['id' => 'inst-1']]],
        ]),
        'api.ovh.test/v1/cloud/project/proj1/region/UK1/workflow/backup*' => fn (Request $request) => Http::response($request->method() === 'GET' ? $this->schedules : ['id' => 'wf-1']),
    ]);
});

function ovhServer(array $attributes = []): Server
{
    return Server::factory()->create(['provider' => 'ovhcloud', 'provider_server_id' => 'inst-1', 'provider_location' => 'UK1', 'provider_server_type' => 'b3-8',
        'public_ipv4' => null, 'public_ipv6' => null, 'status' => 'active', 'capacity' => ['disk_bytes' => 48 * 1024 ** 3], ...$attributes]);
}

test('ovhcloud offers its sizes with the disk, address and backups it charges for separately', function (): void {
    $options = app(ServerCatalogue::class)->options('ovhcloud');

    // b3-8, an hour: 4p, 50 GB of disk at 0.01p and 0.2p for the address. Backups: seven copies of 50 GB at 0.001p, or 0.002p in Paris.
    expect(array_column($options['sizes'], 'name'))->toBe(['d2-8', 'b3-8', 'b3-16'])
        ->and($options['sizes'][1]['cost_breakdown'])->toBe([
            'UK1' => ['server' => 3431, 'backups' => 256], 'GRA11' => ['server' => 3431, 'backups' => 256], 'EU-WEST-PAR' => ['server' => 3431, 'backups' => 511],
        ])
        ->and($options['sizes'][1]['provider_cost']['UK1'])->toBe(['minor' => 3687, 'currency' => 'GBP'])
        ->and($options['sizes'][0]['cost_breakdown']['UK1']['server'])->toBe(2336)
        ->and(array_column($options['regions'], 'name'))->toBe(['UK1', 'GRA11', 'EU-WEST-PAR'])
        ->and($options['regions'][0])->toBe(['name' => 'UK1', 'city' => 'London', 'country' => 'GB']);

    config(['lifna.dedicated.provider_backups' => false]);
    expect(app(ServerCatalogue::class)->options('ovhcloud')['sizes'][1]['cost_pence']['UK1'])->toBe(3431);
});

test('ovhcloud can be picked by admins but not by customers', function (): void {
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $admin = User::factory()->create(['account_type' => 'admin']);
    $admin->assignRole('admin');
    $this->actingAs(User::factory()->create())->post(route('servers.store'), ['provider' => 'ovhcloud', 'server_type' => 'b3-8', 'location' => 'UK1'])->assertSessionHasErrors('provider');

    expect(app(ServerCatalogue::class)->customerProviders())->not->toHaveKey('ovhcloud')
        ->and(app(ServerCatalogue::class)->providers()['ovhcloud']['available'])->toBeTrue();
    $this->actingAs($admin)->get(route('admin.servers.create'))->assertOk()->assertSee('OVHcloud')->assertSee('Gravelines');
});

test('ovhcloud is off until the service account and project are all set', function (string $key): void {
    config(["lifna.ovhcloud.{$key}" => null]);

    expect(app(ServerCatalogue::class)->available('ovhcloud'))->toBeFalse();
})->with(['client_id', 'client_secret', 'project_id']);

test('a server is created behind the lifna firewall with every ssh key for root', function (): void {
    OperatorSshKey::create(['name' => 'ops', 'public_key' => 'ssh-ed25519 AAAAOPS ops', 'fingerprint_md5' => 'aa:bb', 'fingerprint_sha256' => 'SHA256:x']);

    $server = app(PodHostService::class)->create('ovhcloud', 'Server 1', options: ['server_type' => 'b3-8', 'location' => 'UK1']);

    expect($server->fresh()->provider_server_id)->toBe('inst-1')->and($server->fresh()->provider_server_type)->toBe('b3-8');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/securityGroup')
        && $request['targetSpec']['name'] === 'lifna-pods' && $request['targetSpec']['location'] === ['region' => 'UK1']
        && collect($request['targetSpec']['rules'])->pluck('portRangeMin')->filter()->unique()->values()->all() === [22, 80, 443]);
    Http::assertSent(function (Request $request): bool {
        if ($request->method() !== 'POST' || ! str_ends_with($request->url(), '/compute/instance')) {
            return false;
        }
        $spec = $request['targetSpec'];
        $userData = Symfony\Component\Yaml\Yaml::parse((string) base64_decode((string) $spec['userData'], true));

        return $request->hasHeader('Authorization', 'Bearer token-1')
            && $spec['flavor'] === ['id' => 'f-b3-8-uk'] && $spec['image'] === ['id' => 'img-uk'] && $spec['securityGroups'] === [['id' => 'sg-uk']]
            && $spec['networks'] === [['autoAssignPublicIp' => true]]
            && $userData['disable_root'] === false && count($userData['runcmd']) === 3
            && $userData['ssh_authorized_keys'] === [PlatformSshKey::sole()->public_key, 'ssh-ed25519 AAAAOPS ops'];
    });
    Queue::assertPushed(FinishOvhServerJob::class);
});

test('the firewall is changed only when its rules are', function (): void {
    config(['lifna.pod.ssh_sources' => '198.51.100.7/32']);
    $this->groups = [
        ['id' => 'sg-gra', 'checksum' => 'c0', 'targetSpec' => ['name' => 'lifna-pods', 'location' => ['region' => 'GRA11']]],
        ['id' => 'sg-uk', 'checksum' => 'c1', 'targetSpec' => ['name' => 'lifna-pods', 'location' => ['region' => 'UK1'], 'rules' => []]],
    ];
    app(PodHostService::class)->create('ovhcloud', 'Server 1', options: ['server_type' => 'b3-8', 'location' => 'UK1']);

    $sent = Http::recorded(fn (Request $request): bool => $request->method() === 'PUT')->sole()[0];
    expect($sent->url())->toEndWith('/securityGroup/sg-uk')->and($sent['checksum'])->toBe('c1')
        ->and($sent['targetSpec']['rules'][0]['remoteIpPrefix'])->toBe('198.51.100.7/32');

    $this->groups[1]['targetSpec']['rules'] = array_reverse($sent['targetSpec']['rules']);
    app(PodHostService::class)->create('ovhcloud', 'Server 2', options: ['server_type' => 'b3-8', 'location' => 'UK1']);
    expect(Http::recorded(fn (Request $request): bool => $request->method() === 'PUT'))->toHaveCount(1);
});

test('a built server gets its address and one daily backup schedule', function (): void {
    $server = ovhServer();
    $this->instance['resourceStatus'] = 'CREATING';
    $job = (new FinishOvhServerJob($server, true))->withFakeQueueInteractions();
    app()->call($job->handle(...));
    $job->assertReleased(60);
    expect($server->fresh()->public_ipv4)->toBeNull();

    $this->instance['resourceStatus'] = 'READY';
    app()->call([new FinishOvhServerJob($server, true), 'handle']);
    expect($server->fresh()->public_ipv4)->toBe('203.0.113.9')->and($server->fresh()->public_ipv6)->toBe('2001:db8::9');
    $posts = fn () => Http::recorded(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/workflow/backup'));
    expect($posts()->sole()[0]->data())->toBe(['name' => 'lifna-backup-inst-1', 'instanceId' => 'inst-1', 'cron' => ($server->id % 60) . ' 2 * * *', 'rotation' => 7]);

    $this->schedules = [['id' => 'wf-1', 'instanceId' => 'inst-1']];
    app()->call([new FinishOvhServerJob($server, true), 'handle']);
    expect($posts())->toHaveCount(1);
});

test('a server ovhcloud could not build says why', function (): void {
    $this->instance['resourceStatus'] = 'ERROR';
    $this->instance['currentTasks'] = [['errors' => [['message' => 'No valid host was found']]]];

    app(OvhCloudProvider::class)->isBuilt(ovhServer());
})->throws(ServerProviderException::class, 'No valid host was found');

test('deleting a server also removes its backup schedule and lifna\'s own backups of it', function (): void {
    $this->schedules = [['id' => 'wf-1', 'instanceId' => 'inst-1'], ['id' => 'wf-2', 'instanceId' => 'inst-2']];

    app(OvhCloudProvider::class)->destroyServer(ovhServer());

    expect(Http::recorded(fn (Request $request): bool => $request->method() === 'DELETE')->map(fn (array $pair): string => basename((string) $pair[0]->url()))->values()->all())
        ->toBe(['wf-1', 'inst-1', 'snap-ours']);
});

test('a resize keeps the network and firewall and never sends user data, which would reinstall the server', function (): void {
    app(OvhCloudProvider::class)->resizeServer(ovhServer(), 'b3-16');

    $spec = Http::recorded(fn (Request $request): bool => $request->method() === 'PUT')->sole()[0]->data();
    expect($spec['checksum'])->toBe('sum-1')
        ->and($spec['targetSpec']['flavor'])->toBe(['id' => 'f-b3-16-uk'])
        ->and($spec['targetSpec']['networks'])->toBe([['autoAssignPublicIp' => true]])
        ->and($spec['targetSpec']['securityGroups'])->toBe([['id' => 'sg-uk']])
        ->and($spec['targetSpec'])->not->toHaveKeys(['userData'])->not->toHaveKeys(['location']);
});

test('a resize is refused when ovhcloud does not report the network', function (): void {
    $this->instance['targetSpec']['networks'] = [];
    $server = ovhServer();

    expect(fn () => app(OvhCloudProvider::class)->resizeServer($server, 'b3-16'))->toThrow(ServerProviderException::class);
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');
});

test('sizes that grow the disk can be moved to but not planned for a busy spell', function (): void {
    $user = User::factory()->create();
    $server = ovhServer(['user_id' => $user->id, 'provider_server_type' => 'd2-8']);
    $sizes = app(ServerResizeService::class)->sizes($server);

    expect(array_column($sizes, 'grows_disk', 'name'))->toBe(['d2-8' => false, 'b3-8' => false, 'b3-16' => true])
        ->and(app(ServerSizeScheduleService::class)->biggerSizes($sizes))->toBe([]);
    $this->actingAs($user)->get(route('servers.size', $server))->assertOk()
        ->assertSee('Going up can grow the disk')->assertDontSee('Going up never grows the disk')->assertSee('The bigger sizes here grow the disk');

    // Straight after a resize the agent still reports the old disk.
    $server->update(['provider_server_type' => 'b3-16']);
    expect(array_column(app(ServerResizeService::class)->sizes($server), 'name'))->toBe(['b3-16']);
});

test('a refused service account names the settings to check and keeps the secret out of the message', function (): void {
    Http::swap(new Illuminate\Http\Client\Factory);
    Http::fake(['auth.ovh.test/token' => Http::response(['error' => 'invalid_client'], 401)]);

    expect(fn () => app(OvhCloudProvider::class)->catalogue())->toThrow(fn (ServerProviderException $e) => expect($e->getMessage())->toContain('LIFNA_OVHCLOUD_CLIENT_ID')->not->toContain('client-secret'));
});
