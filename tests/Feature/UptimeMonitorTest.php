<?php

use App\Jobs\PingHeartbeatJob;
use App\Models\Action;
use App\Models\Environment;
use App\Models\Site;
use App\Models\UptimeIncident;
use App\Models\User;
use App\Notifications\SiteDownNotification;
use App\Services\UptimeMonitorService;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as Psr7Request;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    config()->set('lifna.uptime.enabled', true);
    Notification::fake();
});

function uptimeSite(string $slug = 'canoe', array $env = [], array $site = []): array
{
    $owner = User::factory()->create(['account_type' => 'customer', 'name' => 'Rhea']);
    $model = Site::factory()->for($owner)->create($site + ['name' => ucfirst($slug), 'slug' => $slug]);
    $production = Environment::factory()->for($model)->create($env + ['name' => 'main', 'slug' => 'main', 'type' => 'production']);

    return [$owner, $model, $production];
}

test('a site is only marked down after two failed checks, and the owner hears once each way', function (): void {
    [$owner, $site, $production] = uptimeSite();
    $uptime = app(UptimeMonitorService::class);
    $status = 200;
    Http::fake(function () use (&$status) {
        return Http::response('', $status);
    });

    expect($uptime->checkAll())->toBe(0);
    expect($production->fresh()->uptime_status)->toBe('up');
    Http::assertSent(fn (Request $request): bool => $request->url() === rtrim((string) $site->main_url, '/') . '/');

    $status = 502;
    expect($uptime->checkAll())->toBe(0);
    expect($production->fresh()->uptime_status)->toBe('up');

    $this->travel(1)->minutes();
    expect($uptime->checkAll())->toBe(1);
    Notification::assertSentTo($owner, SiteDownNotification::class, fn (SiteDownNotification $n): bool => ! $n->recovered && $n->reason === 'It answered with HTTP 502.');
    expect($production->fresh()->uptime_status)->toBe('down')
        ->and(UptimeIncident::query()->sole()->resolved_at)->toBeNull();

    $this->travel(1)->minutes();
    expect($uptime->checkAll())->toBe(0);

    $this->travel(10)->minutes();
    $status = 200;
    expect($uptime->checkAll())->toBe(1);
    Notification::assertSentTo($owner, SiteDownNotification::class, fn (SiteDownNotification $n): bool => $n->recovered
        && str_contains(implode(' ', $n->toMail($owner)->introLines), 'down for 12 minutes'));
    Notification::assertSentToTimes($owner, SiteDownNotification::class, 2);
    expect(UptimeIncident::query()->sole()->resolved_at)->not->toBeNull();
});

test('a 404 counts as up and a timeout counts as down', function (): void {
    [, , $production] = uptimeSite();
    $uptime = app(UptimeMonitorService::class);
    $timeout = false;
    Http::fake(function () use (&$timeout) {
        if ($timeout) {
            throw new ConnectException('cURL error 28: Operation timed out', new Psr7Request('GET', '/'));
        }

        return Http::response('', 404);
    });

    $uptime->checkAll();
    expect($production->fresh()->uptime_status)->toBe('up');

    $timeout = true;
    $uptime->checkAll();
    $uptime->checkAll();
    expect($production->fresh()->uptime_status)->toBe('down')
        ->and(UptimeIncident::query()->sole()->reason)->toBe('No response within 15 seconds.');
});

test('failures during a deploy are not counted', function (): void {
    [$owner, , $production] = uptimeSite(env: ['uptime_status' => 'up']);
    Action::create([
        'site_id' => $production->site_id, 'environment_id' => $production->id, 'user_id' => $owner->id,
        'type' => 'deploy', 'status' => 'running', 'started_at' => now(),
    ]);
    Http::fake(fn () => Http::response('', 503));

    app(UptimeMonitorService::class)->checkAll();
    app(UptimeMonitorService::class)->checkAll();

    expect($production->fresh()->uptime_status)->toBe('up');
    Notification::assertNothingSentTo($owner);
});

test('when most sites fail at once nobody is emailed', function (): void {
    $sites = collect(['canoe', 'kayak', 'raft'])->map(fn (string $slug): array => uptimeSite($slug, ['uptime_status' => 'up']));
    Http::fake(fn () => Http::response('', 500));

    app(UptimeMonitorService::class)->checkAll();
    app(UptimeMonitorService::class)->checkAll();

    Notification::assertNothingSent();
    expect($sites->every(fn (array $row): bool => $row[2]->fresh()->uptime_status === 'up'))->toBeTrue();
});

test('only live production sites that are paid up are checked', function (): void {
    [, $site] = uptimeSite();
    Environment::factory()->for($site)->create(['name' => 'staging', 'slug' => 'staging', 'type' => 'development']);
    uptimeSite('unpaid', site: ['billing_status' => 'suspended']);

    expect(app(UptimeMonitorService::class)->watchedEnvironments()->pluck('slug', 'site_id')->all())
        ->toBe([$site->id => 'main']);
});

test('nothing is checked when uptime checks are off', function (): void {
    config()->set('lifna.uptime.enabled', false);
    uptimeSite();
    Http::fake();

    $this->artisan('lifna:check-uptime')->assertSuccessful();

    Http::assertNothingSent();
});

test('availability is worked out from incidents in the range', function (): void {
    [, , $production] = uptimeSite(env: ['uptime_status' => 'up', 'uptime_checked_at' => now()]);
    $production->uptimeIncidents()->create(['started_at' => now()->subHours(2), 'resolved_at' => now()->subHours(2)->addMinutes(36), 'reason' => 'It answered with HTTP 500.']);
    $production->uptimeIncidents()->create(['started_at' => now()->subDays(3), 'resolved_at' => now()->subDays(3)->addHour(), 'reason' => 'Old']);

    expect(app(UptimeMonitorService::class)->availability($production, 24))
        ->toBe(['availability' => 97.5, 'downtime_seconds' => 2160, 'incidents' => 1]);
});

test('heartbeats ping the scheduler directly and the queue through a job', function (): void {
    config()->set('lifna.uptime.scheduler_heartbeat_url', 'https://heartbeat.example.com/scheduler');
    config()->set('lifna.uptime.queue_heartbeat_url', 'https://heartbeat.example.com/queue');
    Http::fake();
    Queue::fake();

    $this->artisan('lifna:send-heartbeats')->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://heartbeat.example.com/scheduler');
    Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://heartbeat.example.com/queue');
    Queue::assertPushed(PingHeartbeatJob::class, fn (PingHeartbeatJob $job): bool => $job->url === 'https://heartbeat.example.com/queue');
});

test('radar shows uptime, availability and incidents for production', function (): void {
    [$owner, $site, $production] = uptimeSite(env: ['uptime_status' => 'down', 'uptime_status_changed_at' => now()->subMinutes(5), 'uptime_checked_at' => now()]);
    $production->uptimeIncidents()->create(['started_at' => now()->subMinutes(5), 'reason' => 'It answered with HTTP 502.']);
    config()->set('lifna.uptime.status_page_url', 'https://status.lifna.io');

    $this->actingAs($owner)
        ->get(route('sites.radar', $site->slug))
        ->assertOk()
        ->assertSee('data-radar-uptime', false)
        ->assertSee('Down since')
        ->assertSee('It answered with HTTP 502.')
        ->assertSee('ongoing')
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
