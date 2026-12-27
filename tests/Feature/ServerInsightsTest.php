<?php

use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->travelTo('2026-12-20 12:03:00');
    config([
        'lifna.pod.enabled' => true,
        'lifna.pod.acme_email' => 'ops@lifna.test',
        'lifna.pod.router_image' => 'traefik:v3.6',
        'lifna.hetzner.api_token' => 'hcloud-test-token',
        'lifna.hetzner.api_url' => 'https://api.hetzner.test/v1',
    ]);
    $this->user = User::factory()->create();
    $this->server = Server::factory()->create([
        'name' => 'atlas-01', 'slug' => 'atlas-01', 'user_id' => $this->user->id, 'provider' => 'hetzner', 'provider_server_id' => '4242',
        'capacity' => ['cpu_cores' => 4, 'memory_bytes' => 100, 'memory_used_bytes' => 40, 'disk_bytes' => 200, 'disk_used_bytes' => 50],
        'last_heartbeat_at' => now(),
    ]);
});

function fakeHetznerInsights(?string $window = '22-02', array $images = [], array $metrics = []): void
{
    Http::fake([
        'api.hetzner.test/v1/servers/4242/metrics*' => Http::response(['metrics' => ['time_series' => $metrics]]),
        'api.hetzner.test/v1/servers/4242' => Http::response(['server' => [
            'id' => 4242, 'backup_window' => $window, 'outgoing_traffic' => 312 * 1024 ** 3, 'included_traffic' => 20 * 1024 ** 4,
            'image' => ['os_flavor' => 'ubuntu', 'os_version' => '24.04'],
        ]]),
        'api.hetzner.test/v1/images*' => Http::response(['images' => $images]),
    ]);
}

function hetznerBackup(string $created, string $status = 'available', float $size = 9.4): array
{
    return ['type' => 'backup', 'status' => $status, 'created' => $created, 'image_size' => $size, 'bound_to' => 4242];
}

test('the server page shows when Hetzner last backed the server up, how many copies it keeps and the month\'s traffic', function (): void {
    fakeHetznerInsights(images: [hetznerBackup('2026-12-20T11:58:00+00:00', 'creating', 0), hetznerBackup('2026-12-20T01:12:00+00:00'), hetznerBackup('2026-12-19T01:10:00+00:00')]);

    $this->actingAs($this->user)->get(route('servers.show', $this->server))->assertOk()
        ->assertSeeInOrder(['Server backups', 'last 10 hours ago', 'Up to date', 'Hetzner backups', '20 Dec, 01:12 UTC', '22:00–02:00 UTC'])
        ->assertViewHas('backups', fn (array $backups): bool => $backups['kept'] === 2 && $backups['size_gb'] === 9.4)
        ->assertSeeInOrder(['Traffic out, this month', '312 GB', 'of 20 TB included']);

    Http::assertSent(fn ($request): bool => str_contains((string) $request->url(), '/images') && $request['type'] === 'backup' && $request['bound_to'] === '4242');
    $this->get(route('servers.show', $this->server))->assertOk();
    Http::assertSentCount(2);
});

test('a server without a recent backup says why', function (?string $window, array $images, string $state, string $label): void {
    fakeHetznerInsights($window, $images);

    $this->actingAs($this->user)->get(route('servers.show', $this->server))->assertOk()
        ->assertViewHas('backups', fn (array $backups): bool => $backups['state'] === $state)
        ->assertSee($label);
})->with([
    'turned off' => [null, [], 'off', 'daily backups of the whole server are turned off'],
    'turned off with old copies left' => [null, [hetznerBackup('2026-12-20T01:12:00+00:00')], 'off', 'daily backups of the whole server are turned off'],
    'a missed run' => ['22-02', [hetznerBackup('2026-12-17T01:12:00+00:00')], 'overdue', 'has not finished a backup of this server since 17 Dec 2026'],
    'none taken yet' => ['22-02', [], 'waiting', 'First one due'],
]);

test('the page still loads when Hetzner can\'t be reached, and doesn\'t ask again on the next load', function (): void {
    Http::fake(['api.hetzner.test/*' => Http::response(['error' => ['code' => 'unavailable', 'message' => 'down']], 503)]);

    foreach ([1, 2] as $load) {
        $this->actingAs($this->user)->get(route('servers.show', $this->server))->assertOk()->assertSee('couldn’t reach Hetzner')->assertDontSee('Traffic out');
    }
    Http::assertSentCount(1);
});

test('a server Lifna can\'t ask a provider about leaves backups and network out', function (): void {
    Http::preventStrayRequests();
    $this->server->update(['provider' => 'manual', 'provider_server_id' => null]);
    $this->server->usageSamples()->create(['recorded_at' => now(), 'cpu_cores' => 4, 'load_1m' => 1, 'cpu_percent' => 25, 'memory_percent' => 40, 'disk_percent' => 25]);

    $this->actingAs($this->user)->get(route('servers.show', $this->server))->assertOk()->assertDontSee('Server backups')->assertDontSee('Traffic out');
    $this->get(route('servers.usage', $this->server))->assertOk()->assertSee('data-usage-panel="cpu"', false)->assertDontSee('data-usage-panel="network"', false);
});

test('the graphs show network use on the same time axis as CPU, memory and disk', function (): void {
    $at = now()->startOfHour()->getTimestamp();
    fakeHetznerInsights(metrics: [
        'network.0.bandwidth.in' => ['values' => [[$at - 600, '1000'], [$at - 300, '3000']]],
        'network.0.bandwidth.out' => ['values' => [[$at - 600, '2500000'], [$at, '40000']]],
    ]);
    $this->server->usageSamples()->create(['recorded_at' => now(), 'cpu_cores' => 4, 'load_1m' => 1, 'cpu_percent' => 25, 'memory_percent' => 40, 'disk_percent' => 25]);

    $page = $this->actingAs($this->user)->get(route('servers.usage', $this->server))->assertOk()
        ->assertSee('data-usage-panel="network"', false)->assertSee('2.5 MB/s')->assertSee('2 kB/s');
    $network = $page->viewData('network');
    expect($network['in'])->toHaveCount(count($page->viewData('points')))
        ->and(array_slice($network['in'], -2))->toBe([2000.0, null])
        ->and(array_slice($network['out'], -2))->toBe([2500000.0, 40000.0]);
    Http::assertSent(fn ($request): bool => str_contains((string) $request->url(), '/metrics') && $request['type'] === 'network' && (int) $request['step'] === 300);

    expect($this->get(route('servers.usage', [$this->server, 'range' => '7d']))->viewData('network')['out'])->toHaveCount(168);
});

test('only people who can see the server can load its graphs', function (): void {
    fakeHetznerInsights();
    $this->actingAs(User::factory()->create())->get(route('servers.usage', $this->server))->assertNotFound();
    $this->server->update(['status' => 'revoked', 'revoked_at' => now()]);
    $this->actingAs($this->user)->get(route('servers.usage', $this->server))->assertNotFound();
});

test('the tech stack lists the machine\'s software and every version its sites run', function (): void {
    fakeHetznerInsights();
    foreach ([['acme', '8.4.12', '11.2.3', true], ['borealis', '8.3.20', '10.5.1', false]] as [$slug, $php, $drupal, $redis]) {
        $site = Site::factory()->for($this->user)->create(['name' => $slug, 'slug' => $slug, 'redis_enabled' => $redis]);
        Environment::factory()->for($site)->create(['type' => 'production', 'server_id' => $this->server->id, 'runtime_versions' => ['php' => $php, 'drupal' => $drupal, 'database' => '11.8.2-MariaDB']]);
    }
    $unchecked = Site::factory()->for($this->user)->create(['name' => 'cinder', 'slug' => 'cinder', 'php_version' => '8.4', 'drupal_version' => '11']);
    Environment::factory()->for($unchecked)->create(['type' => 'production', 'server_id' => $this->server->id, 'php_version' => '8.4']);

    $stack = collect($this->actingAs($this->user)->get(route('servers.show', $this->server))->assertOk()->assertSee('Tech stack')->assertSee('8.4.12, 8.3.20')->viewData('stack'))
        ->mapWithKeys(fn (array $item): array => [$item['name'] => $item['versions']]);

    expect($stack['Ubuntu'])->toBe(['24.04'])
        ->and($stack['Traefik'])->toBe(['3.6'])
        ->and($stack['PHP'])->toBe(['8.4.12', '8.3.20'])
        ->and($stack['Drupal'])->toBe(['11.2.3', '10.5.1'])
        ->and($stack)->toHaveKeys(['Docker', 'Apache', 'MariaDB', 'Valkey'])
        ->and($stack)->not->toHaveKeys(['Meilisearch', 'RabbitMQ']);
});
