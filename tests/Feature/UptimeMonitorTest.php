<?php

use App\Jobs\PingHeartbeatJob;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Notifications\SiteDownNotification;
use App\Services\UptimeMonitorService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    config()->set('lifna.uptime.betterstack_token', 'bs-token');
    config()->set('lifna.uptime.betterstack_monitor_group_id', '42');
    Notification::fake();
});

function uptimeSite(array $site = [], array $env = []): array
{
    $owner = User::factory()->create(['account_type' => 'customer', 'name' => 'Rhea']);
    $model = Site::factory()->for($owner)->create($site + ['name' => 'Canoe', 'slug' => 'canoe']);
    $production = Environment::factory()->for($model)->create($env + ['name' => 'main', 'slug' => 'main', 'type' => 'production']);

    return [$owner, $model, $production];
}

function betterStackMonitors(array $statuses): array
{
    return [
        'data' => array_map(fn (string $id, string $status): array => ['id' => $id, 'type' => 'monitor', 'attributes' => ['status' => $status]], array_keys($statuses), $statuses),
        'pagination' => ['next' => null],
    ];
}

test('a live production site gets a monitor and staging does not', function (): void {
    [, $site, $production] = uptimeSite();
    Environment::factory()->for($site)->create(['name' => 'staging', 'slug' => 'staging', 'type' => 'development']);
    Http::fake(['incidents.betterstack.com/api/v6/monitors' => Http::response(['data' => ['id' => '9001']], 201)]);

    expect(app(UptimeMonitorService::class)->sync())->toBe(['created' => 1, 'updated' => 0, 'removed' => 0]);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->hasHeader('Authorization', 'Bearer bs-token')
        && $request['url'] === rtrim($site->main_url, '/') . '/'
        && $request['pronounceable_name'] === 'Canoe / main'
        && $request['monitor_group_id'] === '42'
        && $request['ssl_expiration'] === UptimeMonitorService::SSL_WARNING_DAYS);
    expect($production->fresh()->uptime_monitor_id)->toBe('9001');

    Http::fake();
    expect(app(UptimeMonitorService::class)->sync())->toBe(['created' => 0, 'updated' => 0, 'removed' => 0]);
    Http::assertNothingSent();
});

test('a monitor follows the site to its new address and is removed when the site stops', function (): void {
    [, $site, $production] = uptimeSite(env: ['uptime_monitor_id' => '9001', 'uptime_monitor_url' => 'https://old.example.com/']);
    Http::fake(['incidents.betterstack.com/*' => Http::response(['data' => []])]);

    expect(app(UptimeMonitorService::class)->sync()['updated'])->toBe(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH' && str_ends_with($request->url(), '/monitors/9001'));

    $site->update(['status' => 'suspended']);
    expect(app(UptimeMonitorService::class)->sync()['removed'])->toBe(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/monitors/9001'));
    expect($production->fresh()->uptime_monitor_id)->toBeNull();
});

test('the owner is emailed once when the site goes down and once when it is back', function (): void {
    [$owner, , $production] = uptimeSite(env: ['uptime_monitor_id' => '9001', 'uptime_status' => 'up']);
    $uptime = app(UptimeMonitorService::class);
    $state = 'down';
    Http::fake(['incidents.betterstack.com/*' => function () use (&$state) {
        return Http::response(betterStackMonitors(['9001' => $state]));
    }]);

    expect($uptime->refresh())->toBe(1);
    Notification::assertSentTo($owner, SiteDownNotification::class, fn (SiteDownNotification $n): bool => ! $n->recovered);
    expect($production->fresh()->uptime_status)->toBe('down');

    expect($uptime->refresh())->toBe(0);

    $this->travel(12)->minutes();
    $state = 'validating';
    expect($uptime->refresh())->toBe(0);

    $state = 'up';
    expect($uptime->refresh())->toBe(1);
    Notification::assertSentTo($owner, SiteDownNotification::class, function (SiteDownNotification $n) use ($owner): bool {
        return $n->recovered && str_contains(implode(' ', $n->toMail($owner)->introLines), 'down for 12 minutes');
    });
    Notification::assertSentToTimes($owner, SiteDownNotification::class, 2);
});

test('a new monitor coming up is not news, and one deleted in Better Stack is recreated', function (): void {
    [$owner, , $production] = uptimeSite(env: ['uptime_monitor_id' => '9001']);
    $monitors = ['9001' => 'up'];
    Http::fake(['incidents.betterstack.com/*' => function () use (&$monitors) {
        return Http::response(betterStackMonitors($monitors));
    }]);

    expect(app(UptimeMonitorService::class)->refresh())->toBe(0);
    expect($production->fresh()->uptime_status)->toBe('up');
    Notification::assertNothingSentTo($owner);

    $monitors = [];
    app(UptimeMonitorService::class)->refresh();
    expect($production->fresh()->uptime_monitor_id)->toBeNull();
});

test('nothing talks to Better Stack without a token', function (): void {
    config()->set('lifna.uptime.betterstack_token', null);
    uptimeSite();
    Http::fake();

    $this->artisan('lifna:check-uptime')->assertSuccessful();

    Http::assertNothingSent();
});

test('heartbeats ping the scheduler directly and the queue through a job', function (): void {
    config()->set('lifna.uptime.scheduler_heartbeat_url', 'https://uptime.example.com/scheduler');
    config()->set('lifna.uptime.queue_heartbeat_url', 'https://uptime.example.com/queue');
    Http::fake();
    Queue::fake();

    $this->artisan('lifna:send-heartbeats')->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://uptime.example.com/scheduler');
    Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://uptime.example.com/queue');
    Queue::assertPushed(PingHeartbeatJob::class, fn (PingHeartbeatJob $job): bool => $job->url === 'https://uptime.example.com/queue');
});

test('radar shows uptime and availability for production', function (): void {
    [$owner, $site] = uptimeSite(env: ['uptime_monitor_id' => '9001', 'uptime_status' => 'down', 'uptime_status_changed_at' => now()->subMinutes(5)]);
    config()->set('lifna.uptime.status_page_url', 'https://status.lifna.io');
    Http::fake(['incidents.betterstack.com/api/v6/monitors/9001/sla*' => Http::response(['data' => ['attributes' => [
        'availability' => 99.5, 'total_downtime' => 420, 'number_of_incidents' => 2,
    ]]])]);

    $this->actingAs($owner)
        ->get(route('sites.radar', $site->slug))
        ->assertOk()
        ->assertSee('data-radar-uptime', false)
        ->assertSee('Down since')
        ->assertSee('99.5%')
        ->assertSee('7m')
        ->assertSee('https://status.lifna.io', false);
});

test('the health endpoint fails when the database is unreachable', function (): void {
    config()->set('app.debug', false);
    $this->get('/up')->assertOk();

    $default = config('database.default');
    config()->set('database.connections.broken', ['driver' => 'sqlite', 'database' => '/nonexistent/dir/db.sqlite']);
    config()->set('database.default', 'broken');

    $response = $this->get('/up');
    config()->set('database.default', $default);

    $response->assertStatus(500);
});
