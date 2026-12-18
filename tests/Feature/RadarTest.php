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
        ->assertSee('Radar')
        ->assertSee('data-radar-env="main"', false)
        ->assertSee('data-radar-env="staging"', false)
        ->assertSee('1 open')
        ->assertSee('1 new issue today')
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

test('radar summarises health, issues, traffic and security for the whole site', function (): void {
    [$user, $site, $main, $staging] = radarSite();
    $main->forceFill(['health_ok' => true, 'last_health_check_at' => now()->subMinutes(3)])->save();
    $staging->forceFill(['health_ok' => false, 'health_message' => 'Drupal answered 503', 'last_health_check_at' => now()->subMinutes(3)])->save();
    radarIssue($main, ['first_seen_at' => now()->subHours(2)]);
    radarIssue($staging);

    $summary = app(RadarService::class)->siteSummary($site, app(RadarService::class)->overview($site));

    expect($summary['healthy'])->toBe(1)
        ->and($summary['checked'])->toBe(2)
        ->and($summary['open_issues'])->toBe(2)
        ->and($summary['new_issues'])->toBe(1)
        ->and($summary['security_updates'])->toBe(0);

    $this->actingAs($user)
        ->get(route('sites.radar', [$site->slug, 'env' => 'staging']))
        ->assertOk()
        ->assertSee('data-radar-summary', false)
        ->assertSee('1 down')
        ->assertSee('Health check failing')
        ->assertSee('Drupal answered 503');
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
