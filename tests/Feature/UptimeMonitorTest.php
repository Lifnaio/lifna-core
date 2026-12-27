<?php

use App\Jobs\PingHeartbeatJob;
use App\Models\Action;
use App\Models\Environment;
use App\Models\Site;
use App\Models\UptimeIncident;
use App\Models\UptimeMonitorGap;
use App\Models\User;
use App\Notifications\SiteDownNotification;
use App\Services\Uptime\OutboundUrlGuard;
use App\Services\Uptime\UnsafeTargetException;
use App\Services\UptimeMonitorService;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as Psr7Request;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    config()->set('lifna.uptime.enabled', true);
    config()->set('lifna.uptime.reference_urls', ['https://reference.example/ok']);
    app()->instance(OutboundUrlGuard::class, new OutboundUrlGuard(fn (string $host): array => ['93.184.216.34'], false, [80, 443, 8080]));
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
    Http::fake(function (Request $request) use (&$status) {
        return Http::response('', str_contains($request->url(), 'reference.example') ? 204 : $status);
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
    Http::fake(function (Request $request) use (&$timeout) {
        if (str_contains($request->url(), 'reference.example')) {
            return Http::response('', 204);
        }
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

test('when many sites fail together and Lifna is online, every one is a real outage', function (): void {
    $sites = collect(['canoe', 'kayak', 'raft'])->map(fn (string $slug): array => uptimeSite($slug, ['uptime_status' => 'up']));
    Http::fake([
        'reference.example/*' => Http::response('', 204),
        '*' => Http::response('', 500),
    ]);

    app(UptimeMonitorService::class)->checkAll();
    app(UptimeMonitorService::class)->checkAll();

    expect($sites->every(fn (array $row): bool => $row[2]->fresh()->uptime_status === 'down'))->toBeTrue();
    Notification::assertSentTimes(SiteDownNotification::class, 3);
});

test('when Lifna itself is offline nothing is recorded and the time is unknown', function (): void {
    $this->freezeTime();
    [$owner, , $production] = uptimeSite(env: ['uptime_status' => 'up', 'uptime_monitored_since' => now()->subDay(), 'uptime_checked_at' => now()]);
    $network = (object) ['offline' => true];
    Http::fake(function () use ($network) {
        if ($network->offline) {
            throw new ConnectException('cURL error 6: Could not resolve host', new Psr7Request('GET', '/'));
        }

        return Http::response('', 200);
    });

    $uptime = app(UptimeMonitorService::class);
    $uptime->checkAll();
    $this->travel(10)->minutes();
    $uptime->checkAll();

    Notification::assertNothingSentTo($owner);
    expect($production->fresh()->uptime_status)->toBe('up')
        ->and($production->fresh()->uptime_failures)->toBe(0)
        ->and(UptimeMonitorGap::query()->sole()->ended_at)->toBeNull()
        ->and($uptime->currentStatus($production->fresh()))->toBe('unknown');

    $network->offline = false;
    $uptime->checkAll();
    $availability = $uptime->availability($production->fresh(), 24);

    expect(UptimeMonitorGap::query()->sole()->ended_at)->not->toBeNull()
        ->and($availability['unknown_seconds'])->toBe(600)
        ->and($availability['downtime_seconds'])->toBe(0)
        ->and($availability['availability'])->toBe(100.0);
});

test('time when the checks were not running counts as unknown', function (): void {
    [, , $production] = uptimeSite();
    Http::fake(fn () => Http::response('', 200));
    $uptime = app(UptimeMonitorService::class);

    $uptime->checkAll();
    $this->travel(30)->minutes();
    $uptime->checkAll();

    expect(UptimeMonitorGap::query()->sole())
        ->reason->toBe(UptimeMonitorGap::NOT_RUNNING)
        ->and((int) UptimeMonitorGap::query()->sole()->started_at->diffInMinutes(UptimeMonitorGap::query()->sole()->ended_at))->toBe(30);
});

test('a site that has never been checked has unknown availability, not 100%', function (): void {
    [, , $production] = uptimeSite();
    $uptime = app(UptimeMonitorService::class);

    expect($uptime->availability($production, 24))
        ->toBe(['availability' => null, 'downtime_seconds' => 0, 'incidents' => 0, 'monitored_seconds' => 0, 'unknown_seconds' => 86400])
        ->and($uptime->currentStatus($production))->toBe('unknown');
});

test('availability only counts the time since monitoring began', function (): void {
    $this->freezeTime();
    [, , $production] = uptimeSite(env: ['uptime_status' => 'up', 'uptime_checked_at' => now(), 'uptime_monitored_since' => now()->subHours(6)]);
    $production->uptimeIncidents()->create(['started_at' => now()->subHours(3), 'resolved_at' => now()->subHours(3)->addMinutes(36), 'reason' => 'It answered with HTTP 500.']);

    $availability = app(UptimeMonitorService::class)->availability($production, 24);

    expect($availability['monitored_seconds'])->toBe(6 * 3600)
        ->and($availability['unknown_seconds'])->toBe(18 * 3600)
        ->and($availability['availability'])->toBe(90.0);
});

test('a stale last check makes the status unknown', function (): void {
    [, , $production] = uptimeSite(env: ['uptime_status' => 'up', 'uptime_checked_at' => now()->subMinutes(20), 'uptime_monitored_since' => now()->subDay()]);

    expect(app(UptimeMonitorService::class)->currentStatus($production))->toBe('unknown');
});

test('a site whose domain resolves to a private address is never requested', function (): void {
    [$owner, , $production] = uptimeSite();
    app()->instance(OutboundUrlGuard::class, new OutboundUrlGuard(fn (string $host): array => ['10.0.0.5'], false, [80, 443, 8080]));
    Http::fake();

    app(UptimeMonitorService::class)->checkAll();
    app(UptimeMonitorService::class)->checkAll();

    Http::assertNothingSent();
    Notification::assertNothingSentTo($owner);
    expect($production->fresh()->uptime_status)->toBeNull();
});

test('redirects are followed by hand and a hop to a private address is not requested', function (): void {
    [$owner, $site, $production] = uptimeSite();
    app()->instance(OutboundUrlGuard::class, new OutboundUrlGuard(
        fn (string $host): array => $host === 'internal.example' ? ['169.254.169.254'] : ['93.184.216.34'],
        false,
        [80, 443, 8080],
    ));
    Http::fake([
        'internal.example/*' => Http::response('metadata', 200),
        '*' => Http::response('', 302, ['Location' => 'http://internal.example/latest/meta-data/']),
    ]);

    app(UptimeMonitorService::class)->checkAll();

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'internal.example'));
    expect($production->fresh()->uptime_status)->toBeNull();
});

test('a redirect to another public page is followed and checked', function (): void {
    [, $site, $production] = uptimeSite();
    Http::fake([
        'www.example.org/*' => Http::response('', 200),
        '*' => Http::response('', 301, ['Location' => 'https://www.example.org/home']),
    ]);

    app(UptimeMonitorService::class)->checkAll();

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://www.example.org/home');
    expect($production->fresh()->uptime_status)->toBe('up');
});

test('the address guard refuses private, reserved and unusual targets', function (string $url, array $ips, bool $allowed): void {
    $guard = new OutboundUrlGuard(fn (string $host): array => $ips, false);
    $ok = true;
    try {
        $target = $guard->check($url);
    } catch (UnsafeTargetException) {
        $ok = false;
    }

    expect($ok)->toBe($allowed);
    if ($allowed) {
        expect($target->curlOptions()[CURLOPT_RESOLVE][0])->toEndWith(':' . (str_contains($ips[0] ?? $target->ip, ':') ? '[' . $target->ip . ']' : $target->ip));
    }
})->with([
    'public' => ['https://shop.example.com/', ['93.184.216.34'], true],
    'public ipv6' => ['https://shop.example.com/', ['2606:2800:220:1:248:1893:25c8:1946'], true],
    'loopback' => ['https://shop.example.com/', ['127.0.0.1'], false],
    'metadata' => ['http://shop.example.com/', ['169.254.169.254'], false],
    'private 10' => ['https://shop.example.com/', ['10.1.2.3'], false],
    'private 172' => ['https://shop.example.com/', ['172.20.0.4'], false],
    'cgnat' => ['https://shop.example.com/', ['100.64.0.1'], false],
    'one of several private' => ['https://shop.example.com/', ['93.184.216.34', '192.168.1.1'], false],
    'ipv6 loopback' => ['https://shop.example.com/', ['::1'], false],
    'ipv6 unique local' => ['https://shop.example.com/', ['fd00::1'], false],
    'ipv4-mapped private' => ['https://shop.example.com/', ['::ffff:10.0.0.1'], false],
    'literal private ip' => ['http://192.168.0.10/', [], false],
    'unresolvable' => ['https://nowhere.example/', [], false],
    'odd port' => ['https://shop.example.com:8080/', ['93.184.216.34'], false],
    'credentials' => ['https://user:pass@shop.example.com/', ['93.184.216.34'], false],
    'file scheme' => ['file:///etc/passwd', [], false],
]);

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
    [, , $production] = uptimeSite(env: ['uptime_status' => 'up', 'uptime_checked_at' => now(), 'uptime_monitored_since' => now()->subDays(5)]);
    $production->uptimeIncidents()->create(['started_at' => now()->subHours(2), 'resolved_at' => now()->subHours(2)->addMinutes(36), 'reason' => 'It answered with HTTP 500.']);
    $production->uptimeIncidents()->create(['started_at' => now()->subDays(3), 'resolved_at' => now()->subDays(3)->addHour(), 'reason' => 'Old']);

    expect(app(UptimeMonitorService::class)->availability($production, 24))
        ->toBe(['availability' => 97.5, 'downtime_seconds' => 2160, 'incidents' => 1, 'monitored_seconds' => 86400, 'unknown_seconds' => 0]);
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
        ->get(route('sites.radar', [$site->slug, 'view' => 'uptime']))
        ->assertOk()
        ->assertSee('data-radar-uptime', false)
        ->assertSee('Down')
        ->assertSee('since ' . now()->subMinutes(5)->timezone(config('app.timezone'))->format('j M, H:i'))
        ->assertSee('It answered with HTTP 502.')
        ->assertSee('Ongoing')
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

test('radar says availability is unknown rather than showing 100% when the site was not checked', function (): void {
    [$owner, $site] = uptimeSite(env: ['uptime_status' => 'up', 'uptime_checked_at' => now()->subHour(), 'uptime_monitored_since' => now()->subHours(2)]);

    $this->actingAs($owner)
        ->get(route('sites.radar', [$site->slug, 'view' => 'uptime']))
        ->assertOk()
        ->assertSee('Unknown')
        ->assertSee('last checked')
        // The availability figure only covers the time the site was checked, and the page says so.
        ->assertSee('data-radar-uptime-coverage', false)
        ->assertSee("it wasn't, so its availability then is unknown", false);
});

test('an outage on a server that has also stopped checking in is recorded as a server outage', function (): void {
    $pod = App\Models\Server::factory()->create(['name' => 'Pod Falkenstein 1', 'status' => 'offline']);
    [$owner, , $production] = uptimeSite(env: ['server_id' => $pod->id]);
    Http::fake(fn (Request $request) => Http::response('', str_contains($request->url(), 'reference.example') ? 204 : 502));
    $uptime = app(UptimeMonitorService::class);

    $uptime->checkAll();
    $this->travel(1)->minutes();
    $uptime->checkAll();

    $incident = UptimeIncident::query()->sole();
    expect($incident->cause)->toBe(UptimeIncident::CAUSE_SERVER)
        ->and($incident->reason)->toStartWith('The server Pod Falkenstein 1 has stopped checking in with Lifna as well.');
    Notification::assertSentTo($owner, SiteDownNotification::class, fn (SiteDownNotification $n): bool => str_contains((string) $n->reason, 'Pod Falkenstein 1'));
});

test('a site that answers while its server is out of touch with Lifna is up, with a note instead of downtime', function (): void {
    $pod = App\Models\Server::factory()->create(['name' => 'Pod Falkenstein 1', 'status' => 'offline']);
    [$owner, $site, $production] = uptimeSite(env: ['server_id' => $pod->id]);
    Http::fake(fn () => Http::response('', 200));

    app(UptimeMonitorService::class)->checkAll();

    expect($production->fresh()->uptime_status)->toBe('up')
        ->and(UptimeIncident::query()->count())->toBe(0);
    $this->actingAs($owner)->get(route('sites.radar', $site->slug))
        ->assertOk()
        ->assertSee('data-radar-uptime-server', false)
        ->assertSee("isn't counted as downtime", false);
});

test('every monitoring view shows uptime in the stats and offers an Uptime tab for production', function (): void {
    [$owner, $site] = uptimeSite(env: ['uptime_status' => 'up', 'uptime_status_changed_at' => now()->subDay(), 'uptime_checked_at' => now()]);

    $this->actingAs($owner)->get(route('sites.radar', $site->slug))
        ->assertOk()
        ->assertSee('Uptime')
        ->assertSee('href="' . e(route('sites.radar', [$site->slug, 'env' => 'main', 'view' => 'uptime'])) . '"', false);
});

test('a plain site outage keeps the site as its cause', function (): void {
    $pod = App\Models\Server::factory()->create(['status' => 'active']);
    [, , $production] = uptimeSite(env: ['server_id' => $pod->id]);
    Http::fake(fn (Request $request) => Http::response('', str_contains($request->url(), 'reference.example') ? 204 : 500));
    $uptime = app(UptimeMonitorService::class);

    $uptime->checkAll();
    $this->travel(1)->minutes();
    $uptime->checkAll();

    expect(UptimeIncident::query()->sole()->cause)->toBe(UptimeIncident::CAUSE_SITE);
});
