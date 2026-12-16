<?php

use App\Jobs\ResizeServerJob;
use App\Models\Server;
use App\Models\ServerUsageSample;
use App\Models\User;
use App\Notifications\ServerResizedNotification;
use App\Services\Infrastructure\ServerCatalogue;
use App\Services\Infrastructure\ServerResizeService;
use App\Services\PodEnrolmentService;
use App\Services\ServerUsageService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

beforeEach(function (): void {
    config([
        'lifna.pod.enabled' => true,
        'lifna.hetzner.api_token' => 'hcloud-test-token',
        'lifna.hetzner.api_url' => 'https://api.hetzner.test/v1',
        'lifna.digitalocean.api_token' => 'do-test-token',
        'lifna.digitalocean.api_url' => 'https://api.digitalocean.test/v2',
        'lifna.autoscale.memory_percent' => 85,
        'lifna.autoscale.cpu_percent' => 80,
    ]);
    Sleep::fake();
    $this->user = User::factory()->create();

    $size = fn (string $name, int $cores, float $memory, int $disk, int $price, string $family = 'Cost-optimised'): array => [
        'name' => $name, 'label' => strtoupper($name), 'family' => $family, 'cores' => $cores, 'memory_gb' => $memory, 'disk_gb' => $disk,
        'cost_pence' => ['fsn1' => $price / 2], 'price_pence' => ['fsn1' => $price], 'cost_breakdown' => [], 'price_breakdown' => [],
    ];
    $this->partialMock(ServerCatalogue::class, fn ($mock) => $mock->shouldReceive('options')->andReturn([
        'regions' => [['name' => 'fsn1', 'city' => 'Falkenstein', 'country' => 'DE']],
        'sizes' => [
            $size('cx23', 2, 4, 40, 1500),
            $size('cx33', 4, 8, 80, 2200),
            $size('cpx31', 4, 8, 160, 3000, 'Regular performance'),
            $size('cx43', 8, 16, 160, 3800),
            $size('cx53', 16, 32, 320, 7000),
        ],
    ]));
});

function rentedServer(array $attributes = []): Server
{
    return Server::factory()->create([
        'name' => 'Server 1',
        'provider' => 'hetzner',
        'provider_server_id' => '4242',
        'provider_location' => 'fsn1',
        'provider_server_type' => 'cx33',
        'monthly_price_pence' => 2200,
        'status' => 'active',
        'capabilities' => ['environment.ensure@1'],
        'capacity' => ['cpu_cores' => 4, 'load_1m' => 0.5, 'memory_bytes' => 8 * 1024 ** 3, 'memory_used_bytes' => 4 * 1024 ** 3, 'disk_bytes' => 76 * 1024 ** 3, 'disk_used_bytes' => 10 * 1024 ** 3, 'containers' => 3],
        'user_id' => test()->user->id,
        ...$attributes,
    ]);
}

function busyDay(Server $server, int $memoryPercent, int $cpuPercent = 20): void
{
    foreach (range(1, 30) as $i) {
        ServerUsageSample::create([
            'server_id' => $server->id, 'recorded_at' => now()->subMinutes($i * 20), 'cpu_cores' => 4,
            'load_1m' => $cpuPercent / 25, 'cpu_percent' => $cpuPercent, 'memory_percent' => $memoryPercent, 'disk_percent' => 15,
        ]);
    }
}

function fakeHetznerResize(int $changeTypeStatus = 201): void
{
    Http::fake([
        'api.hetzner.test/v1/servers/4242/actions/shutdown' => Http::response(['action' => ['id' => 1, 'status' => 'running']], 201),
        'api.hetzner.test/v1/servers/4242/actions/change_type' => $changeTypeStatus === 201
            ? Http::response(['action' => ['id' => 2, 'status' => 'running']], 201)
            : Http::response(['error' => ['code' => 'invalid_input', 'message' => 'server type not available']], $changeTypeStatus),
        'api.hetzner.test/v1/servers/4242/actions/poweron' => Http::response(['action' => ['id' => 3, 'status' => 'running']], 201),
        'api.hetzner.test/v1/servers/actions/*' => Http::response(['action' => ['status' => 'success']]),
        'api.hetzner.test/v1/servers/4242' => Http::response(['server' => ['id' => 4242, 'status' => 'off']]),
    ]);
}

test('heartbeats leave a usage sample at most every five minutes', function (): void {
    $server = rentedServer();
    $report = ['pod_version' => '0.3.0', 'capabilities' => ['environment.ensure@1'], 'capacity' => [
        'cpu_cores' => 4, 'load_1m' => 3.0, 'memory_bytes' => 1000, 'memory_used_bytes' => 900, 'disk_bytes' => 1000, 'disk_used_bytes' => 250, 'containers' => 2,
    ]];

    app(PodEnrolmentService::class)->recordHeartbeat($server, $report);
    app(PodEnrolmentService::class)->recordHeartbeat($server, $report);
    $this->travel(6)->minutes();
    app(PodEnrolmentService::class)->recordHeartbeat($server, $report);

    $samples = $server->usageSamples()->get();
    expect($samples)->toHaveCount(2)
        ->and($samples->first()->cpu_percent)->toBe(75)
        ->and($samples->first()->memory_percent)->toBe(90)
        ->and($samples->first()->disk_percent)->toBe(25);
});

test('usage history needs a couple of hours before it judges a server', function (): void {
    $server = rentedServer();
    $usage = app(ServerUsageService::class);
    expect($usage->summary($server))->toBeNull()->and($usage->pressure($server))->toBeNull();

    busyDay($server, memoryPercent: 90);

    expect($usage->summary($server))->toMatchArray(['samples' => 30, 'memory_p95' => 90, 'cpu_p95' => 20])
        ->and($usage->pressure($server))->toContain('memory use reached 90%');
});

test('sizes leave out disks smaller than the one the server has', function (): void {
    $names = collect(app(ServerResizeService::class)->sizes(rentedServer()))->pluck('name')->all();

    expect($names)->toBe(['cx33', 'cpx31', 'cx43', 'cx53']);
});

test('the next size up stays in the family and under the customer\'s limit', function (): void {
    $server = rentedServer();
    $resizes = app(ServerResizeService::class);

    expect($resizes->nextSizeUp($server)['name'])->toBe('cx43');

    $server->update(['autoscale_max_server_type' => 'cx33']);
    expect($resizes->nextSizeUp($server))->toBeNull();
});

test('resizing a hetzner server shuts it down, changes its type without growing the disk and powers it on', function (): void {
    fakeHetznerResize();
    $server = rentedServer();

    app(ServerResizeService::class)->request($server, 'cx43');

    $server->refresh();
    expect($server->provider_server_type)->toBe('cx43')
        ->and($server->monthly_price_pence)->toBe(3800)
        ->and($server->isResizing())->toBeFalse()
        ->and($server->last_resized_at)->not->toBeNull()
        ->and($server->resize_error)->toBeNull();

    $sent = collect(Http::recorded())->map(fn (array $pair): string => $pair[0]->method() . ' ' . parse_url((string) $pair[0]->url(), PHP_URL_PATH))->all();
    expect(array_values(array_filter($sent, fn (string $line): bool => str_starts_with($line, 'POST'))))->toBe([
        'POST /v1/servers/4242/actions/shutdown',
        'POST /v1/servers/4242/actions/change_type',
        'POST /v1/servers/4242/actions/poweron',
    ]);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/change_type')
        && $request->data() === ['server_type' => 'cx43', 'upgrade_disk' => false]);
});

test('a failed resize powers the server back on and keeps its size and price', function (): void {
    fakeHetznerResize(changeTypeStatus: 422);
    $server = rentedServer();

    app(ServerResizeService::class)->request($server, 'cx43');

    $server->refresh();
    expect($server->provider_server_type)->toBe('cx33')
        ->and($server->monthly_price_pence)->toBe(2200)
        ->and($server->isResizing())->toBeFalse()
        ->and($server->resize_error)->toContain('server type not available');
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/actions/poweron'));
});

test('resizing a droplet keeps its disk', function (): void {
    Http::fake([
        'api.digitalocean.test/v2/droplets/77/actions' => Http::response(['action' => ['id' => 9, 'status' => 'in-progress']], 201),
        'api.digitalocean.test/v2/actions/*' => Http::response(['action' => ['status' => 'completed']]),
    ]);
    $server = rentedServer(['provider' => 'digitalocean', 'provider_server_id' => '77']);

    app(ServerResizeService::class)->request($server, 'cx43');

    expect($server->fresh()->provider_server_type)->toBe('cx43');
    $types = collect(Http::recorded())->map(fn (array $pair): mixed => $pair[0]->data()['type'] ?? null)->filter()->values()->all();
    expect($types)->toBe(['shutdown', 'resize', 'power_on']);
    Http::assertSent(fn (Request $request): bool => ($request->data()['type'] ?? null) === 'resize' && $request->data()['disk'] === false);
});

test('a server being resized takes no new sites and can\'t be resized again', function (): void {
    Queue::fake();
    $server = rentedServer();

    app(ServerResizeService::class)->request($server, 'cx43');

    Queue::assertPushed(ResizeServerJob::class);
    expect($server->fresh()->canHostNewSites())->toBeFalse()
        ->and($server->fresh()->canResize())->toBeFalse()
        ->and($server->fresh()->statusLabel())->toBe('Resizing');
});

test('customers resize only their own servers', function (): void {
    Queue::fake();
    $server = rentedServer();

    $this->actingAs(User::factory()->create())->get(route('servers.size', $server))->assertNotFound();
    $this->actingAs(User::factory()->create())->post(route('servers.resize', $server), ['server_type' => 'cx43'])->assertNotFound();

    $this->actingAs($this->user)->get(route('servers.size', $server))
        ->assertOk()->assertSee('CX43')->assertSee('£38')->assertDontSee('CX23');
    $this->actingAs($this->user)->post(route('servers.resize', $server), ['server_type' => 'cx23'])->assertSessionHasErrors('server_type');
    $this->actingAs($this->user)->post(route('servers.resize', $server), ['server_type' => 'cx43'])->assertRedirect(route('servers.size', $server));

    expect($server->fresh()->resizing_to)->toBe('cx43');
    Queue::assertPushed(ResizeServerJob::class, 1);
});

test('customers turn auto resize on with a limit and a window', function (): void {
    $server = rentedServer();

    $this->actingAs($this->user)->put(route('servers.autoscale', $server), ['autoscale_enabled' => '1', 'autoscale_max_server_type' => 'nope', 'autoscale_window_hour' => 4])
        ->assertSessionHasErrors('autoscale_max_server_type');
    $this->actingAs($this->user)->put(route('servers.autoscale', $server), ['autoscale_enabled' => '1', 'autoscale_max_server_type' => 'cx43', 'autoscale_window_hour' => 4])
        ->assertRedirect(route('servers.size', $server));

    $server->refresh();
    expect($server->autoscale_enabled)->toBeTrue()
        ->and($server->autoscale_max_server_type)->toBe('cx43')
        ->and($server->autoscale_window_hour)->toBe(4);
});

test('auto resize steps a busy server up one size in its window and emails the owner', function (): void {
    Notification::fake();
    fakeHetznerResize();
    $this->travelTo(now()->utc()->setTime(3, 5));
    $server = rentedServer(['autoscale_enabled' => true, 'autoscale_window_hour' => 3]);
    busyDay($server, memoryPercent: 92);

    $this->artisan('lifna:autoscale-servers')->assertSuccessful();

    expect($server->fresh()->provider_server_type)->toBe('cx43');
    Notification::assertSentTo($this->user, ServerResizedNotification::class, fn (ServerResizedNotification $n): bool => $n->to === 'cx43' && $n->error === null);
});

test('auto resize leaves quiet servers, servers outside their window and servers resized in the last day alone', function (): void {
    Queue::fake();
    $this->travelTo(now()->utc()->setTime(3, 5));
    $quiet = rentedServer(['autoscale_enabled' => true, 'autoscale_window_hour' => 3]);
    busyDay($quiet, memoryPercent: 50);
    $otherHour = rentedServer(['autoscale_enabled' => true, 'autoscale_window_hour' => 9]);
    busyDay($otherHour, memoryPercent: 95);
    $justResized = rentedServer(['autoscale_enabled' => true, 'autoscale_window_hour' => 3, 'last_resized_at' => now()->subHours(3)]);
    busyDay($justResized, memoryPercent: 95);
    $off = rentedServer(['autoscale_enabled' => false, 'autoscale_window_hour' => 3]);
    busyDay($off, memoryPercent: 95);

    expect(app(ServerResizeService::class)->autoscale())->toBe([]);
    Queue::assertNothingPushed();
});
