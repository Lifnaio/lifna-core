<?php

use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $this->admin = User::factory()->create(['account_type' => 'admin']);
    $this->admin->assignRole('admin');
    Cache::forget('lifna.hetzner.catalogue.net');
    config()->set('lifna.dedicated.provider_vat_percent', 0);
    config()->set('lifna.dedicated.ipv4_monthly', []);
    config([
        'lifna.pod.enabled' => true,
        'lifna.pod.core_url' => 'https://app.lifna.test',
        'lifna.pod.agent_version' => 'v0.1.0',
        'lifna.hetzner.api_token' => 'hcloud-test-token',
        'lifna.hetzner.api_url' => 'https://api.hetzner.test/v1',
    ]);
    Http::fake([
        'api.hetzner.test/v1/locations*' => Http::response(['locations' => [
            ['name' => 'fsn1', 'city' => 'Falkenstein', 'country' => 'DE'],
            ['name' => 'hel1', 'city' => 'Helsinki', 'country' => 'FI'],
        ]]),
        'api.hetzner.test/v1/server_types*' => Http::response(['server_types' => [
            ['name' => 'cx43', 'cores' => 8, 'memory' => 16.0, 'disk' => 160, 'architecture' => 'x86', 'deprecation' => null,
                'prices' => [['location' => 'fsn1', 'price_monthly' => ['net' => '11.9900']]]],
            ['name' => 'cx33', 'cores' => 4, 'memory' => 8.0, 'disk' => 80, 'architecture' => 'x86', 'deprecation' => null,
                'prices' => [['location' => 'fsn1', 'price_monthly' => ['net' => '6.4900']]]],
            ['name' => 'cx11', 'cores' => 1, 'memory' => 2.0, 'disk' => 20, 'architecture' => 'x86', 'deprecation' => ['announced' => '2024-01-01']],
        ]]),
        'api.hetzner.test/v1/firewalls*' => Http::sequence()->push(['firewalls' => []])->push(['firewall' => ['id' => 41]], 201)->whenEmpty(Http::response(['firewalls' => [['id' => 41]]])),
        'api.hetzner.test/v1/ssh_keys*' => Http::sequence()->push(['ssh_keys' => []])->push(['ssh_key' => ['id' => 55]], 201)->whenEmpty(Http::response(['ssh_keys' => [['id' => 55]]])),
        'api.hetzner.test/v1/servers' => Http::response(['server' => [
            'id' => 777,
            'public_net' => ['ipv4' => ['ip' => '203.0.113.20'], 'ipv6' => ['ip' => '2001:db8::/64']],
        ]], 201),
        'api.hetzner.test/v1/servers/*' => Http::response([], 200),
    ]);
});

test('only admins can open the servers page', function (): void {
    $this->actingAs(User::factory()->create())->get(route('admin.servers'))->assertForbidden();
});

test('the servers page lists pods with role, status, load and sites, and offers hetzner sizes', function (): void {
    $pod = Server::factory()->create([
        'name' => 'Production 1', 'pool' => 'production', 'provider' => 'hetzner', 'status' => 'active',
        'provider_server_type' => 'cx43', 'provider_location' => 'fsn1', 'last_heartbeat_at' => now(),
        'capacity' => ['cpu_cores' => 8, 'load_1m' => 0.4, 'memory_bytes' => 100, 'memory_used_bytes' => 25, 'disk_bytes' => 200, 'disk_used_bytes' => 50, 'containers' => 3],
    ]);
    Environment::factory()->for(Site::factory())->create(['server_id' => $pod->id]);
    Server::factory()->revoked()->create(['name' => 'Old pod']);

    $this->actingAs($this->admin)->get(route('admin.servers'))
        ->assertOk()
        ->assertSee('Production 1')
        ->assertSee('Production only')
        ->assertSee('Memory 25% · Disk 25%')
        ->assertDontSee('Old pod')
        ->assertSee('Shared pool')
        ->assertSee(route('admin.servers.create'));
});

test('the add a pod page offers provider sizes cheapest first with what the provider charges', function (): void {
    config(['lifna.dedicated.eur_to_gbp' => 1.0]);

    $this->actingAs($this->admin)->get(route('admin.servers.create'))
        ->assertOk()
        ->assertSee('Hetzner Cloud')
        ->assertSee('Falkenstein')
        ->assertDontSee('CX11')
        ->assertSeeInOrder(['CX33', 'CX43'])
        ->assertSee('"fsn1":779', false)
        ->assertSee('DigitalOcean')
        ->assertDontSee('data-provider-option="manual"', false);
});

test('customer orders show for approval apart from the shared pool', function (): void {
    Server::factory()->create(['name' => 'Shared 1', 'pool' => 'shared', 'status' => 'active']);
    $customer = User::factory()->create(['name' => 'Dana Customer']);
    Server::factory()->create(['name' => 'Big box', 'provider' => 'hetzner', 'status' => 'pending', 'user_id' => $customer->id,
        'ordered_at' => now(), 'provider_server_type' => 'cx43', 'provider_location' => 'fsn1', 'monthly_price_pence' => 4700]);

    $this->actingAs($this->admin)->get(route('admin.servers'))
        ->assertOk()
        ->assertSeeInOrder(['Dedicated server orders', 'Big box', 'Dana Customer', '£47', 'Approve and create', 'Shared pool', 'Shared 1']);
});

test('approving an order creates it at hetzner with the size and region the customer picked', function (): void {
    $order = Server::factory()->create(['name' => 'Big box', 'provider' => 'hetzner', 'status' => 'pending', 'user_id' => User::factory()->create()->id,
        'ordered_at' => now(), 'provider_server_type' => 'cx43', 'provider_location' => 'hel1', 'provider_server_id' => null]);

    $this->actingAs($this->admin)->post(route('admin.servers.approve', $order))->assertRedirect(route('admin.servers'))->assertSessionHas('success');

    expect($order->fresh()->provider_server_id)->toBe('777')
        ->and($order->fresh()->isAwaitingApproval())->toBeFalse();
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/servers')
        && $request['server_type'] === 'cx43' && $request['location'] === 'hel1');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/servers/777/actions/enable_backup'));
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/ssh_keys') && $request['name'] === 'lifna-cloud');
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/servers') && $request['ssh_keys'] === [55]);

    $this->actingAs($this->admin)->post(route('admin.servers.approve', $order))->assertSessionHasErrors('server');
});

test('declining an order revokes it without calling the provider', function (): void {
    $order = Server::factory()->create(['provider' => 'hetzner', 'status' => 'pending', 'user_id' => User::factory()->create()->id,
        'ordered_at' => now(), 'provider_server_id' => null]);

    $this->actingAs($this->admin)->delete(route('admin.servers.destroy', $order))
        ->assertSessionHas('success', fn (string $message): bool => str_contains($message, 'Declined'));

    expect($order->fresh()->isRevoked())->toBeTrue();
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'DELETE');
});

test('adding a hetzner pod creates the server with the chosen size, location and role', function (): void {
    $this->actingAs($this->admin)->post(route('admin.servers.store'), [
        'provider' => 'hetzner', 'pool' => 'production', 'server_type' => 'cx43', 'location' => 'hel1',
    ])->assertRedirect(route('admin.servers'))->assertSessionHas('success');

    $server = Server::where('name', 'production-1')->sole();
    expect($server->pool)->toBe('production')
        ->and($server->provider)->toBe('hetzner')
        ->and($server->status)->toBe('pending')
        ->and($server->provider_server_id)->toBe('777')
        ->and($server->provider_location)->toBe('hel1');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/servers')
        && $request['server_type'] === 'cx43' && $request['location'] === 'hel1' && $request['firewalls'] === [['firewall' => 41]]);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/firewalls')
        && $request['name'] === 'lifna-pods'
        && collect($request['rules'])->pluck('port')->filter()->values()->all() === ['22', '80', '443']
        && collect($request['rules'])->every(fn (array $rule): bool => $rule['direction'] === 'in'));
});

test('pod ssh can be limited to given addresses through the firewall', function (): void {
    config(['lifna.pod.ssh_sources' => '198.51.100.7/32']);

    expect(App\Services\Infrastructure\PodFirewall::inbound()[0])->toMatchArray(['port' => '22', 'sources' => ['198.51.100.7/32']])
        ->and(App\Services\Infrastructure\PodFirewall::inbound()[1]['sources'])->toBe(['0.0.0.0/0', '::/0']);
});

test('sizes and locations hetzner does not offer are rejected', function (): void {
    $this->actingAs($this->admin)->post(route('admin.servers.store'), [
        'provider' => 'hetzner', 'pool' => 'production', 'server_type' => 'cx11', 'location' => 'mars1',
    ])->assertSessionHasErrors(['server_type', 'location']);

    expect(Server::where('name', 'production-1')->exists())->toBeFalse();
});

test('connecting your own server shows a one-time install command', function (): void {
    $this->actingAs($this->admin)->post(route('admin.servers.store'), [
        'provider' => 'manual', 'pool' => 'preview',
    ])->assertRedirect(route('admin.servers'))->assertSessionHas('install_command', fn (string $command): bool => str_contains($command, 'lifnaio/lifna-pod/v0.1.0/deploy/install.sh')
        && str_contains($command, "'--token' 'lpe_")
        && str_contains($command, "'--core-url' 'https://app.lifna.test'"));

    expect(Server::where('name', 'previews-1')->sole()->provider)->toBe('manual');
});

test('pods cannot be added while the pod protocol is off', function (): void {
    config(['lifna.pod.enabled' => false]);

    $this->actingAs($this->admin)->post(route('admin.servers.store'), ['provider' => 'manual', 'pool' => 'shared'])
        ->assertSessionHasErrors('provider');
    expect(Server::count())->toBe(0);
});

test('removing a pod that still hosts sites is refused, an empty one is deleted at hetzner', function (): void {
    $busy = Server::factory()->create(['provider' => 'hetzner', 'provider_server_id' => '1']);
    Environment::factory()->for(Site::factory())->create(['server_id' => $busy->id]);
    $this->actingAs($this->admin)->delete(route('admin.servers.destroy', $busy), ['confirm_name' => $busy->name])->assertSessionHasErrors('server');
    expect($busy->fresh()->isRevoked())->toBeFalse();

    $empty = Server::factory()->create(['provider' => 'hetzner', 'provider_server_id' => '2']);
    $this->actingAs($this->admin)->delete(route('admin.servers.destroy', $empty))->assertSessionHasErrors('confirm_name');
    expect($empty->fresh()->isRevoked())->toBeFalse();
    $this->actingAs($this->admin)->delete(route('admin.servers.destroy', $empty), ['confirm_name' => $empty->name])->assertSessionHas('success');
    expect($empty->fresh()->isRevoked())->toBeTrue();
    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/servers/2'));
});

test('lifna generates its own ssh key once, shows its fingerprint and lets admins download it', function (): void {
    $page = $this->actingAs($this->admin)->get(route('admin.servers'))->assertOk();
    $key = App\Models\PlatformSshKey::sole();
    $page->assertSee($key->fingerprint_sha256);

    $this->actingAs($this->admin)->get(route('admin.servers'))->assertOk();
    expect(App\Models\PlatformSshKey::count())->toBe(1)
        ->and($key->public_key)->toStartWith('ssh-ed25519 AAAAC3NzaC1lZDI1NTE5')
        ->and($key->getAttributes()['private_key'])->not->toContain('OPENSSH');

    $download = $this->actingAs($this->admin)->get(route('admin.servers.ssh-key'))->assertOk();
    expect($download->getContent())->toStartWith("-----BEGIN OPENSSH PRIVATE KEY-----\n")
        ->and($download->headers->get('Content-Disposition'))->toContain('lifna-cloud_ed25519');

    $this->actingAs(User::factory()->create())->get(route('admin.servers.ssh-key'))->assertForbidden();
});

test('lifna names a new pod after its role, lowercase with no spaces, and ignores a typed name', function (): void {
    Server::factory()->create(['name' => 'Shared 1', 'pool' => 'shared', 'status' => 'active']);
    Server::factory()->create(['name' => 'shared-4', 'pool' => 'shared', 'status' => 'revoked']);
    Server::factory()->create(['name' => 'shared-9', 'pool' => 'shared', 'status' => 'active', 'user_id' => User::factory()->create()->id]);

    expect(Server::suggestName('shared'))->toBe('shared-10');
    $this->actingAs($this->admin)->get(route('admin.servers.create'))
        ->assertSee('value="shared-2"', false)
        ->assertSee('readonly', false)
        ->assertDontSee('name="name"', false)
        ->assertSee('production-1')
        ->assertSee('previews-1');

    $this->actingAs($this->admin)->post(route('admin.servers.store'), [
        'name' => 'My Pod', 'provider' => 'hetzner', 'pool' => 'production', 'server_type' => 'cx43', 'location' => 'fsn1',
    ])->assertRedirect(route('admin.servers'));
    expect(Server::where('pool', 'production')->pluck('name')->all())->toBe(['production-1']);
});

function fakeOperatorPublicKey(string $comment = 'chris@laptop'): string
{
    $blob = pack('N', 11) . 'ssh-ed25519' . pack('N', 32) . random_bytes(32);

    return 'ssh-ed25519 ' . base64_encode($blob) . ' ' . $comment;
}

test('admins add their own public ssh key, see it listed and can remove it', function (): void {
    $publicKey = fakeOperatorPublicKey();

    $this->actingAs($this->admin)->post(route('admin.servers.ssh-keys.store'), ['key_name' => 'chris-macbook', 'public_key' => "  {$publicKey}\n"])
        ->assertRedirect(route('admin.servers'))->assertSessionHas('success');

    $key = App\Models\OperatorSshKey::sole();
    $blob = base64_decode(explode(' ', $publicKey)[1]);
    expect($key->name)->toBe('chris-macbook')
        ->and($key->public_key)->toBe($publicKey)
        ->and($key->fingerprint_md5)->toBe(implode(':', str_split(md5($blob), 2)))
        ->and($key->added_by)->toBe($this->admin->id);
    $this->actingAs($this->admin)->get(route('admin.servers'))->assertSee('chris-macbook')->assertSee('Download private key');

    $this->actingAs($this->admin)->post(route('admin.servers.ssh-keys.store'), ['key_name' => 'again', 'public_key' => $publicKey])
        ->assertSessionHasErrors('public_key');

    $this->actingAs($this->admin)->delete(route('admin.servers.ssh-keys.destroy', $key))->assertRedirect(route('admin.servers'));
    expect(App\Models\OperatorSshKey::count())->toBe(0);
});

test('only real public keys are accepted, and only from admins', function (string $text): void {
    $this->actingAs($this->admin)->post(route('admin.servers.ssh-keys.store'), ['key_name' => 'bad', 'public_key' => $text])
        ->assertSessionHasErrors('public_key');
    expect(App\Models\OperatorSshKey::count())->toBe(0);
})->with([
    'a private key' => "-----BEGIN OPENSSH PRIVATE KEY-----\nb3BlbnNzaC1rZXktdjEAAAAA\n-----END OPENSSH PRIVATE KEY-----",
    'a mismatched type' => 'ssh-rsa ' . base64_encode(pack('N', 11) . 'ssh-ed25519' . pack('N', 32) . str_repeat('a', 32)),
    'not base64' => 'ssh-ed25519 not-a-key!',
]);

test('people who are not admins cannot add ssh keys', function (): void {
    $this->actingAs(User::factory()->create())->post(route('admin.servers.ssh-keys.store'), ['key_name' => 'sneaky', 'public_key' => fakeOperatorPublicKey()])
        ->assertForbidden();
    expect(App\Models\OperatorSshKey::count())->toBe(0);
});

test('a pod that never checked in gets a fresh join command that voids the old token', function (): void {
    $server = Server::factory()->create(['name' => 'production-1', 'provider' => 'hetzner', 'status' => 'pending',
        'provider_server_id' => '777', 'last_heartbeat_at' => null]);
    $old = app(App\Services\PodEnrolmentService::class)->issueToken($server);

    $this->actingAs($this->admin)->get(route('admin.servers'))->assertSee('Get join command');

    $this->actingAs($this->admin)->post(route('admin.servers.join-command', $server))
        ->assertRedirect(route('admin.servers'))
        ->assertSessionHas('success');
    $command = session('install_command');

    expect($command)->toContain("'--core-url' 'https://app.lifna.test'")
        ->and($command)->toContain("'--version' 'v0.1.0'")
        ->and($command)->toContain("'--token' 'lpe_")
        ->and($command)->not->toContain($old)
        ->and(App\Models\PodEnrolmentToken::where('server_id', $server->id)->whereNull('used_at')->count())->toBe(1);
    $this->actingAs($this->admin)->get(route('admin.servers'))->assertSee($command);
});

test('a pod that already joined can be enrolled again and restarts its agent', function (): void {
    $server = Server::factory()->create(['provider' => 'hetzner', 'status' => 'active', 'last_heartbeat_at' => now()]);

    $this->actingAs($this->admin)->get(route('admin.servers'))->assertSee('Re-enrol');
    $this->actingAs($this->admin)->post(route('admin.servers.join-command', $server))->assertSessionHas('install_command');

    expect(session('install_command'))->toEndWith(' && sudo systemctl restart lifna-pod')
        ->and(App\Models\PodEnrolmentToken::where('server_id', $server->id)->whereNull('used_at')->count())->toBe(1);
});

test('a revoked pod gets no join command', function (): void {
    $server = Server::factory()->create(['provider' => 'hetzner', 'status' => 'revoked', 'revoked_at' => now()]);

    $this->actingAs($this->admin)->post(route('admin.servers.join-command', $server))->assertSessionHasErrors('server');
    expect(App\Models\PodEnrolmentToken::where('server_id', $server->id)->count())->toBe(0);
});

test('no pod is added or enrolled again without a job signing key', function (): void {
    config(['lifna.pod.job_signing_key' => null]);
    $server = Server::factory()->create(['provider' => 'hetzner', 'status' => 'pending']);

    $this->actingAs($this->admin)->post(route('admin.servers.join-command', $server))
        ->assertSessionHasErrors(['server' => 'Set LIFNA_POD_JOB_SIGNING_KEY before adding a Pod (generate it with `php artisan lifna:pod-job-key`). Without it the Pod can never run sites.']);
    $this->actingAs($this->admin)->post(route('admin.servers.store'), ['provider' => 'hetzner', 'pool' => 'production', 'server_type' => 'cx33', 'location' => 'fsn1'])
        ->assertSessionHasErrors('provider');
    $this->actingAs($this->admin)->post(route('admin.servers.store'), ['provider' => 'manual', 'pool' => 'production'])
        ->assertSessionHasErrors('provider');

    expect(Server::where('pool', 'production')->count())->toBe(0);
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/servers'));
});

test('only admins can get a join command', function (): void {
    $server = Server::factory()->create(['provider' => 'hetzner', 'status' => 'pending']);

    $this->actingAs(User::factory()->create())->post(route('admin.servers.join-command', $server))->assertForbidden();
});

test('admins can open a pod\'s cpu, memory and disk graphs over 24 hours, 7 days or 30 days', function (): void {
    $this->travelTo(Illuminate\Support\Carbon::parse('2026-12-17 14:03:00', 'UTC'));
    $pod = Server::factory()->create([
        'name' => 'Production 1', 'provider' => 'hetzner', 'status' => 'active', 'last_heartbeat_at' => now(),
        'capacity' => ['cpu_cores' => 4, 'load_1m' => 1, 'memory_bytes' => 100, 'memory_used_bytes' => 25, 'disk_bytes' => 200, 'disk_used_bytes' => 50, 'containers' => 3],
    ]);
    foreach ([[50, 20, 30, 40], [30, 60, 40, 41], [10, 70, 50, 42]] as [$minutesAgo, $cpu, $memory, $disk]) {
        $pod->usageSamples()->create(['recorded_at' => now()->subMinutes($minutesAgo), 'cpu_cores' => 4, 'load_1m' => $cpu / 25, 'cpu_percent' => $cpu, 'memory_percent' => $memory, 'disk_percent' => $disk]);
    }

    $this->actingAs($this->admin)->get(route('admin.servers'))->assertSee('Show graphs')->assertSee(route('admin.servers.usage', $pod), false);

    $page = $this->actingAs($this->admin)->get(route('admin.servers.usage', $pod))->assertOk()->assertViewHas('range', '24h');
    $points = $page->viewData('points');
    $text = preg_replace('/\s+/', ' ', strip_tags((string) $page->getContent()));
    expect($points)->toHaveCount(144)
        ->and(array_slice(array_column($points, 'cpu'), -6))->toBe([20, null, 60, null, 70, null])
        ->and($text)->toContain('Resources, last 24 hours')->toContain('CPU Now 70% Average 50% Peak 70%')->toContain('Disk Now 42% Average 41% Peak 42%')
        ->and((string) $page->getContent())->toContain('Load across 4 cores.')->toContain('No reading');

    expect($this->actingAs($this->admin)->get(route('admin.servers.usage', [$pod, 'range' => '7d']))->viewData('points'))->toHaveCount(168);
    $month = $this->actingAs($this->admin)->get(route('admin.servers.usage', [$pod, 'range' => '30d']))->viewData('points');
    expect($month)->toHaveCount(120)
        ->and(end($month))->toMatchArray(['cpu' => 50, 'memory' => 40, 'disk' => 42, 'cpu_max' => 70, 'memory_max' => 50]);
    expect(preg_replace('/\s+/', ' ', strip_tags((string) $this->actingAs($this->admin)->get(route('admin.servers.usage', [$pod, 'range' => '30d']))->getContent())))
        ->toContain('CPU Now 50% Average 50% Peak 70%');
    $this->actingAs($this->admin)->get(route('admin.servers.usage', [$pod, 'range' => 'forever']))->assertViewHas('range', '24h');
});

test('a pod with no readings in the range says so instead of drawing an empty graph', function (): void {
    $pod = Server::factory()->create(['provider' => 'hetzner', 'status' => 'active', 'last_heartbeat_at' => now()]);
    $pod->usageSamples()->create(['recorded_at' => now()->subDays(3), 'cpu_cores' => 2, 'load_1m' => 0, 'cpu_percent' => 5, 'memory_percent' => 5, 'disk_percent' => 5]);

    $this->actingAs($this->admin)->get(route('admin.servers.usage', $pod))->assertOk()->assertSee('No readings in this range')->assertDontSee('data-chart=', false);
    $this->actingAs($this->admin)->get(route('admin.servers.usage', [$pod, 'range' => '7d']))->assertDontSee('No readings in this range')->assertSee('data-chart=', false);
});

test('only admins can read pod graphs and agent progress', function (): void {
    $pod = Server::factory()->create(['provider' => 'hetzner', 'status' => 'active']);
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('admin.servers.usage', $pod))->assertForbidden();
    $this->actingAs($user)->getJson(route('admin.servers.progress'))->assertForbidden();
});
