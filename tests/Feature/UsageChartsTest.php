<?php

use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Site;
use App\Models\SiteVisitorDay;
use App\Models\UsageSnapshot;
use App\Models\User;
use App\Services\SiteUsageReport;

function usageChartSnapshot(Site $site, int $daysAgo, int $dbMb, int $filesMb, int $visits = 0): UsageSnapshot
{
    return UsageSnapshot::create([
        'site_id' => $site->id,
        'recorded_at' => now()->subDays($daysAgo)->startOfDay()->addHours(3),
        'db_size_bytes' => $dbMb * 1024 * 1024,
        'files_size_bytes' => $filesMb * 1024 * 1024,
        'visits' => $visits,
        'unique_visitors' => null,
        'bandwidth_bytes' => 0,
    ]);
}

function usageChartDay(Site $site, int $daysAgo, int $visitors, int $pageViews, int $bandwidthMb = 0): SiteVisitorDay
{
    return SiteVisitorDay::create([
        'site_id' => $site->id,
        'date' => now()->subDays($daysAgo)->toDateString(),
        'unique_visitors' => $visitors,
        'page_views' => $pageViews,
        'bandwidth_bytes' => $bandwidthMb * 1024 * 1024,
    ]);
}

function usageChartDeployment(Site $site, string $status, int $daysAgo, int $seconds = 60): Deployment
{
    $env = Environment::where('site_id', $site->id)->first() ?? Environment::factory()->for($site)->create(['type' => 'production']);

    $deployment = Deployment::create([
        'site_id' => $site->id, 'environment_id' => $env->id, 'branch' => 'main', 'status' => $status,
        'trigger' => 'manual', 'duration_seconds' => $seconds,
    ]);
    $deployment->forceFill(['created_at' => now()->subDays($daysAgo)])->save();

    return $deployment;
}

beforeEach(function (): void {
    $this->travelTo(now()->setDate(2026, 12, 20)->setTime(12, 0));
});

test('usage page follows the mockup: one stats panel, then traffic, bandwidth, storage, deployments and capacity', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create();
    usageChartDay($site, 1, 40, 100, 50);
    usageChartDay($site, 0, 60, 150, 70);
    usageChartSnapshot($site, 1, 100, 300);
    usageChartSnapshot($site, 0, 110, 310);
    usageChartDeployment($site, 'success', 2);

    $html = $this->actingAs($user)->get(route('sites.usage', $site->slug))->assertOk()->getContent();

    $positions = array_map(fn (string $needle): int|false => strpos((string) $html, $needle), [
        'data-usage-stats', 'data-usage-chart="visitors"', 'data-usage-chart="bandwidth"', 'data-usage-chart="storage"', 'data-usage-chart="deployments"', 'data-usage-capacity',
    ]);
    expect($positions)->not->toContain(false);
    $sorted = $positions;
    sort($sorted);
    expect($positions)->toBe($sorted)
        ->and(substr_count((string) $html, ' data-stats>'))->toBe(1);
});

test('range totals and this month add up from the same daily counts', function (): void {
    $site = Site::factory()->create();
    // 20 Dec: days 0..19 are this month, 20+ are November.
    foreach (range(0, 39) as $ago) {
        usageChartDay($site, $ago, 10, 25, 2);
    }

    $seven = app(SiteUsageReport::class)->build($site, 7)['traffic'];
    $thirty = app(SiteUsageReport::class)->build($site, 30)['traffic'];
    $ninety = app(SiteUsageReport::class)->build($site, 90)['traffic'];

    expect($seven['visitors'])->toBe(70)
        ->and($seven['page_views'])->toBe(175)
        ->and($seven['bandwidth_bytes'])->toBe(14 * 1024 * 1024)
        ->and($thirty['visitors'])->toBe(300)
        ->and($thirty['month_visitors'])->toBe(200)
        ->and($seven['month_visitors'])->toBe(200)
        ->and($ninety['visitors'])->toBe(400)
        ->and($ninety['measured_days'])->toBe(40);
});

test('a day that was not counted stays empty instead of zero', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create();
    usageChartDay($site, 2, 10, 20);
    usageChartDay($site, 0, 30, 60);

    $traffic = app(SiteUsageReport::class)->build($site, 7)['traffic'];
    $byDate = collect($traffic['series'])->keyBy('date');

    expect($byDate[now()->subDay()->toDateString()]['visitors'])->toBeNull()
        ->and($traffic['measured_days'])->toBe(2)
        ->and($traffic['visitors'])->toBe(40);

    $this->actingAs($user)->get(route('sites.usage', [$site->slug, 'days' => 7]))
        ->assertOk()
        ->assertSee('counted on 2 of 7 days')
        ->assertSee('<td>Not counted</td>', false);
});

test('a site with no traffic counts says so rather than showing zero visitors', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create();
    usageChartSnapshot($site, 0, 80, 300);

    $this->actingAs($user)->get(route('sites.usage', $site->slug))
        ->assertOk()
        ->assertSee('Not counted')
        ->assertSee('data-usage-traffic-empty', false)
        ->assertDontSee('data-usage-chart="visitors"', false);
});

test('failed deployments are counted and kept out of the success rate only as failures', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create();
    usageChartDeployment($site, 'failed', 1, 35);

    $deploys = app(SiteUsageReport::class)->build($site, 30)['deployments'];
    expect($deploys['total'])->toBe(1)
        ->and($deploys['failed'])->toBe(1)
        ->and($deploys['success_rate'])->toBe(0);

    usageChartDeployment($site, 'success', 0, 90);
    usageChartDeployment($site, 'queued', 0);
    usageChartDeployment($site, 'success', 40, 90);

    $deploys = app(SiteUsageReport::class)->build($site, 30)['deployments'];
    expect($deploys['total'])->toBe(3)
        ->and($deploys['success'])->toBe(1)
        ->and($deploys['other'])->toBe(1)
        ->and($deploys['success_rate'])->toBe(50)
        ->and($deploys['average_seconds'])->toBe(90)
        ->and(array_sum(array_column($deploys['series'], 'failed')))->toBe(1);

    $this->actingAs($user)->get(route('sites.usage', $site->slug))
        ->assertOk()
        ->assertSee('1 failed · 50% succeeded');
});

test('every range is accepted and anything else falls back to 30 days', function (int|string $asked, int $days): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create();

    $this->actingAs($user)->get(route('sites.usage', [$site->slug, 'days' => $asked]))
        ->assertOk()
        ->assertSee('from ' . now()->startOfDay()->subDays($days - 1)->format('j M') . ' to ' . now()->format('j M Y'));
})->with([[7, 7], [30, 30], [60, 60], [90, 90], [14, 30], ['abc', 30]]);

test('storage uses one unit rule for the stats panel and the chart', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create();
    usageChartSnapshot($site, 1, 400, 1500);
    usageChartSnapshot($site, 0, 412, 1536);

    $this->actingAs($user)->get(route('sites.usage', $site->slug))
        ->assertOk()
        ->assertSee('1.9 GB')
        ->assertSee('database 412 MB · files 1.5 GB');
});

test('server capacity links to the server only when the team owns it', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create();

    $this->actingAs($user)->get(route('sites.usage', $site->slug))
        ->assertOk()
        ->assertSee('runs on one of Lifna’s own servers')
        ->assertDontSee('View server capacity');
});
