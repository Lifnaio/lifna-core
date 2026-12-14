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
    Cache::forget('lifna.hetzner.catalogue');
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
                'prices' => [['location' => 'fsn1', 'price_monthly' => ['gross' => '11.9900']]]],
            ['name' => 'cx33', 'cores' => 4, 'memory' => 8.0, 'disk' => 80, 'architecture' => 'x86', 'deprecation' => null,
                'prices' => [['location' => 'fsn1', 'price_monthly' => ['gross' => '6.4900']]]],
            ['name' => 'cx11', 'cores' => 1, 'memory' => 2.0, 'disk' => 20, 'architecture' => 'x86', 'deprecation' => ['announced' => '2024-01-01']],
        ]]),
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
        ->assertSee('CX33 · 4 vCPU · 8 GB · 80 GB disk')
        ->assertDontSee('CX11')
        ->assertSeeInOrder(['CX33', 'CX43']);
});

test('adding a hetzner pod creates the server with the chosen size, location and role', function (): void {
    $this->actingAs($this->admin)->post(route('admin.servers.store'), [
        'name' => 'Production 1', 'provider' => 'hetzner', 'pool' => 'production', 'server_type' => 'cx43', 'location' => 'hel1',
    ])->assertRedirect(route('admin.servers'))->assertSessionHas('success');

    $server = Server::where('name', 'Production 1')->sole();
    expect($server->pool)->toBe('production')
        ->and($server->provider)->toBe('hetzner')
        ->and($server->status)->toBe('pending')
        ->and($server->provider_server_id)->toBe('777')
        ->and($server->provider_location)->toBe('hel1');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/servers')
        && $request['server_type'] === 'cx43' && $request['location'] === 'hel1');
});

test('sizes and locations hetzner does not offer are rejected', function (): void {
    $this->actingAs($this->admin)->post(route('admin.servers.store'), [
        'name' => 'Pod', 'provider' => 'hetzner', 'pool' => 'production', 'server_type' => 'cx11', 'location' => 'mars1',
    ])->assertSessionHasErrors(['server_type', 'location']);

    expect(Server::where('name', 'Pod')->exists())->toBeFalse();
});

test('connecting your own server shows a one-time install command', function (): void {
    $this->actingAs($this->admin)->post(route('admin.servers.store'), [
        'name' => 'Office box', 'provider' => 'manual', 'pool' => 'preview',
    ])->assertRedirect(route('admin.servers'))->assertSessionHas('install_command', fn (string $command): bool => str_contains($command, 'lifnaio/lifna-pod/v0.1.0/deploy/install.sh')
        && str_contains($command, "'--token' 'lpe_")
        && str_contains($command, "'--core-url' 'https://app.lifna.test'"));

    expect(Server::where('name', 'Office box')->sole()->provider)->toBe('manual');
});

test('pods cannot be added while the pod protocol is off', function (): void {
    config(['lifna.pod.enabled' => false]);

    $this->actingAs($this->admin)->post(route('admin.servers.store'), ['name' => 'Pod', 'provider' => 'manual', 'pool' => 'shared'])
        ->assertSessionHasErrors('provider');
    expect(Server::count())->toBe(0);
});

test('removing a pod that still hosts sites is refused, an empty one is deleted at hetzner', function (): void {
    $busy = Server::factory()->create(['provider' => 'hetzner', 'provider_server_id' => '1']);
    Environment::factory()->for(Site::factory())->create(['server_id' => $busy->id]);
    $this->actingAs($this->admin)->delete(route('admin.servers.destroy', $busy))->assertSessionHasErrors('server');
    expect($busy->fresh()->isRevoked())->toBeFalse();

    $empty = Server::factory()->create(['provider' => 'hetzner', 'provider_server_id' => '2']);
    $this->actingAs($this->admin)->delete(route('admin.servers.destroy', $empty))->assertSessionHas('success');
    expect($empty->fresh()->isRevoked())->toBeTrue();
    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/servers/2'));
});
