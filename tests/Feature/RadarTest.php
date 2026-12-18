<?php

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
        ->assertSee('Radar')
        ->assertSee('data-radar-env="main"', false)
        ->assertSee('data-radar-env="staging"', false)
        ->assertSee('1 open')
        ->assertSee('1 new issue in the last 24 hours')
        ->assertSee('Deadlock found')
        ->assertDontSee('Old and fixed')
        ->assertSee(route('environments.issues', [$site->slug, 'main']), false)
        ->assertSee(route('environments.performance', [$site->slug, 'main']), false)
        ->assertSee(route('environments.drupal-logs', [$site->slug, 'main']), false)
        ->getContent();

    expect($html)->toContain('aria-current="true"');
});

test('radar switches to the environment picked in the query string', function (): void {
    [$user, $site, $main, $staging] = radarSite();
    radarIssue($main, ['message' => 'Only on production']);
    radarIssue($staging, ['message' => 'Only on staging']);

    $this->actingAs($user)
        ->get(route('sites.radar', [$site->slug, 'env' => 'staging']))
        ->assertOk()
        ->assertSee('Open issues on staging')
        ->assertSee('Only on staging')
        ->assertDontSee('Only on production');
});

test('radar leaves out security update environments', function (): void {
    [$user, $site] = radarSite();
    Environment::factory()->for($site)->create(['name' => 'security-update', 'slug' => 'security-update', 'type' => 'update']);

    $this->actingAs($user)
        ->get(route('sites.radar', $site->slug))
        ->assertOk()
        ->assertDontSee('data-radar-env="security-update"', false);
});

test('radar is only visible to people who can view the site', function (): void {
    [, $site] = radarSite();

    $this->actingAs(User::factory()->create(['account_type' => 'customer']))
        ->get(route('sites.radar', $site->slug))
        ->assertForbidden();
});

test('radar is off when neither error tracking nor performance is enabled', function (): void {
    config()->set('lifna.error_tracking.enabled', false);
    config()->set('lifna.performance.enabled', false);
    [$user, $site] = radarSite();

    $this->actingAs($user)->get(route('sites.radar', $site->slug))->assertNotFound();
    $this->actingAs($user)->get(route('sites.show', $site->slug))->assertDontSee(route('sites.radar', $site->slug), false);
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
        ->assertSee('<span class="truncate">Radar</span>', false)
        ->assertSee('2 open issues seen in the last day');
});

test('radar stays highlighted in the sidebar on an environment issues page', function (): void {
    [$user, $site] = radarSite();

    $html = (string) $this->actingAs($user)
        ->get(route('environments.issues', [$site->slug, 'main']))
        ->assertOk()
        ->getContent();

    expect($html)->toMatch('/href="' . preg_quote(route('sites.radar', $site->slug), '/') . '"\s+aria-current="page"/');
});
