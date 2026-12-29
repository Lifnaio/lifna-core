<?php

use App\Models\Deployment;
use App\Models\Environment;
use App\Models\ErrorIssue;
use App\Models\Site;
use App\Models\User;
use App\Services\PerformanceService;
use App\Services\RadarService;

beforeEach(function (): void {
    config()->set('lifna.error_tracking.enabled', true);
    config()->set('lifna.performance.enabled', true);
});

function radarSite(): array
{
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['name' => 'Canoe', 'slug' => 'canoe']);
    $main = Environment::factory()->for($site)->create(['name' => 'main', 'slug' => 'main', 'type' => 'production']);
    $staging = Environment::factory()->for($site)->create(['name' => 'staging', 'slug' => 'staging', 'type' => 'development']);

    return [$user, $site, $main, $staging];
}

function radarIssue(Environment $env, array $attributes = []): ErrorIssue
{
    static $n = 0;
    $n++;

    return ErrorIssue::create($attributes + [
        'environment_id' => $env->id,
        'fingerprint' => hash('sha256', "issue-{$n}"),
        'type' => 'TypeError',
        'message' => "Something broke {$n}",
        'status' => ErrorIssue::STATUS_OPEN,
        'occurrences' => 3,
        'first_seen_at' => now()->subDays(3),
        'last_seen_at' => now()->subHour(),
        'latest_event' => [],
    ]);
}

test('radar shows each environment with its open issues and response times', function (): void {
    [$user, $site, $main, $staging] = radarSite();
    radarIssue($main, ['type' => 'PDOException', 'message' => 'Deadlock found', 'first_seen_at' => now()->subHours(2)]);
    radarIssue($main, ['status' => ErrorIssue::STATUS_RESOLVED, 'message' => 'Old and fixed']);
    app(PerformanceService::class)->ingest($main, json_encode(['ms' => 420, 'path' => '/node/1', 'method' => 'GET', 'status' => 200, 't' => now()->getTimestamp()]));

    $html = (string) $this->actingAs($user)
        ->get(route('sites.radar', $site->slug))
        ->assertOk()
        ->assertSee('Monitoring')
        ->assertSee('<option value="main" selected', false)
        ->assertSee('<option value="staging"', false)
        ->assertSee('data-radar-stats', false)
        ->assertSee('Median response')
        ->assertSee('Deadlock found')
        ->assertDontSee('Old and fixed')
        ->assertSee(route('environments.issues', [$site->slug, 'main']), false)
        ->assertSee(route('environments.drupal-logs', [$site->slug, 'main']), false)
        ->getContent();

    expect($html)->toContain('aria-current="page"');

    $this->actingAs($user)
        ->get(route('sites.radar', [$site->slug, 'view' => 'performance']))
        ->assertOk()
        ->assertSee('data-radar-requests', false)
        ->assertSee('Peak memory')
        ->assertSee(route('environments.drupal-logs', [$site->slug, 'main']), false)
        ->assertDontSee('Deadlock found');
});

test('radar switches to the environment picked in the query string', function (): void {
    [$user, $site, $main, $staging] = radarSite();
    radarIssue($main, ['message' => 'Only on production']);
    radarIssue($staging, ['message' => 'Only on staging']);

    $this->actingAs($user)
        ->get(route('sites.radar', [$site->slug, 'env' => 'staging']))
        ->assertOk()
        ->assertSee('Open errors on')
        ->assertSee('Only on staging')
        ->assertDontSee('Only on production');
});

test('radar leaves out security update environments', function (): void {
    [$user, $site] = radarSite();
    Environment::factory()->for($site)->create(['name' => 'security-update', 'slug' => 'security-update', 'type' => 'update']);

    $this->actingAs($user)
        ->get(route('sites.radar', $site->slug))
        ->assertOk()
        ->assertDontSee('<option value="security-update"', false);
});

test('radar is only visible to people who can view the site', function (): void {
    [, $site] = radarSite();

    $this->actingAs(User::factory()->create(['account_type' => 'customer']))
        ->get(route('sites.radar', $site->slug))
        ->assertForbidden();
});

test('monitoring still opens, with health and logs, when error tracking and performance are off', function (): void {
    config()->set('lifna.error_tracking.enabled', false);
    config()->set('lifna.performance.enabled', false);
    config()->set('lifna.uptime.enabled', false);
    [$user, $site] = radarSite();

    $this->actingAs($user)->get(route('sites.radar', $site->slug))
        ->assertOk()
        ->assertSee('data-radar-off', false)
        ->assertSee('Error tracking and performance are off')
        ->assertSee('Health');
    // The site sidebar keeps Monitoring, so the environment page's "Logs and errors" link never leads to a 404.
    $this->actingAs($user)->get(route('sites.show', $site->slug))
        ->assertSee('<span data-sidebar-label class="min-w-0 flex-1 truncate">Monitoring</span>', false);
});

test('monitoring keeps the chosen environment in the sidebar link', function (): void {
    [$user, $site] = radarSite();

    $this->actingAs($user)->get(route('sites.radar', [$site->slug, 'env' => 'main']))
        ->assertSee('href="' . route('sites.radar', [$site->slug, 'env' => 'main']) . '"', false);
});

test('site sidebar links to radar with a badge for issues seen in the last day', function (): void {
    [$user, $site, $main, $staging] = radarSite();
    radarIssue($main);
    radarIssue($staging);
    radarIssue($main, ['last_seen_at' => now()->subDays(2)]);
    radarIssue($main, ['status' => ErrorIssue::STATUS_IGNORED]);

    expect(app(RadarService::class)->activeIssueCount($site))->toBe(2);

    $this->actingAs($user)
        ->get(route('sites.usage', $site->slug))
        ->assertOk()
        ->assertSee('href="' . route('sites.radar', $site->slug) . '"', false)
        ->assertSee('<span data-sidebar-label class="min-w-0 flex-1 truncate">Monitoring</span>', false)
        ->assertSee('1 open error on Production in the last day');
});

test('radar stays highlighted in the sidebar on an environment issues page', function (): void {
    [$user, $site] = radarSite();

    $html = (string) $this->actingAs($user)
        ->get(route('environments.issues', [$site->slug, 'main']))
        ->assertOk()
        ->getContent();

    expect($html)->toMatch('/href="' . preg_quote(route('sites.radar', [$site->slug, 'env' => 'main']), '/') . '"\s+data-nav-item\s+aria-current="page"/');
});

test('radar shows the picked environment health and failing check message', function (): void {
    [$user, $site, $main, $staging] = radarSite();
    $main->forceFill(['health_ok' => true, 'last_health_check_at' => now()->subMinutes(3)])->save();
    $staging->forceFill(['health_ok' => false, 'health_message' => 'Drupal answered 503', 'last_health_check_at' => now()->subMinutes(3)])->save();

    $this->actingAs($user)
        ->get(route('sites.radar', [$site->slug, 'env' => 'staging']))
        ->assertOk()
        ->assertSee('Health check failing')
        ->assertSee('Drupal answered 503');
});

test('radar splits requests by status and charts exceptions per hour', function (): void {
    // The two recent exceptions must share an hourly bucket, which they do not in the first minutes of an hour.
    $this->travelTo(now()->startOfHour()->addMinutes(30));
    [$user, $site, $main] = radarSite();
    $rows = [];
    foreach ([200, 200, 200, 404, 503] as $i => $status) {
        $rows[] = json_encode(['ms' => 100 + $i * 300, 'path' => '/shop', 'method' => 'GET', 'status' => $status, 't' => now()->getTimestamp()]);
    }
    app(PerformanceService::class)->ingest($main, implode("\n", $rows));
    $issue = radarIssue($main);
    $issue->events()->create(['created_at' => now()->subMinutes(5)]);
    $issue->events()->create(['created_at' => now()->subMinutes(2)]);
    $issue->events()->create(['created_at' => now()->subHours(30)]);

    $summary = app(PerformanceService::class)->summary($main, 24);
    $errors = app(RadarService::class)->errorEventSeries($main, 24);

    expect($summary['requests'])->toBe(5)
        ->and($summary['client_errors'])->toBe(1)
        ->and($summary['server_errors'])->toBe(1)
        ->and($summary['fast_share'])->toBe(0.4)
        ->and($errors)->toHaveCount(24)
        ->and(array_sum($errors))->toBe(2)
        ->and(end($errors))->toBe(2);

    $this->actingAs($user)
        ->get(route('sites.radar', [$site->slug, 'view' => 'performance', 'hours' => 168]))
        ->assertOk()
        ->assertSee('<option value="168" selected', false)
        ->assertSee('data-radar-pages="busiest"', false)
        ->assertSee('/shop');
});

test('radar lists recent deploys for the picked environment', function (): void {
    [$user, $site, $main, $staging] = radarSite();
    Deployment::create(['site_id' => $site->id, 'environment_id' => $main->id, 'branch' => 'main', 'commit_hash' => 'abc1234def', 'commit_message' => 'Fix the basket total', 'status' => 'success', 'trigger' => 'manual']);
    Deployment::create(['site_id' => $site->id, 'environment_id' => $staging->id, 'branch' => 'staging', 'commit_hash' => 'fff0000aaa', 'commit_message' => 'Try new theme', 'status' => 'failed', 'trigger' => 'manual']);

    $this->actingAs($user)
        ->get(route('sites.radar', $site->slug))
        ->assertOk()
        ->assertSee('Fix the basket total')
        ->assertSee('abc1234')
        ->assertDontSee('Try new theme');
});
