<?php

declare(strict_types=1);

use App\Models\Environment;
use App\Models\Site;
use App\Models\SiteVisitorDay;
use App\Models\UsageRecord;
use App\Models\User;
use App\Services\Demo\DemoMode;
use App\Services\SiteUsageReport;
use App\Services\UsageService;
use App\Services\WorkspaceSpendService;

function siteWithProduction(User $user, array $production, array $site = []): Site
{
    $site = Site::factory()->for($user)->create($site);
    Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'server_path' => 'demo-volume', ...$production]);

    return $site;
}

beforeEach(fn () => $this->travelTo('2026-12-22 12:00:00'));

test('workspace usage and each site\'s usage add up the same daily counts for the month', function (): void {
    $user = User::factory()->create();
    $site = siteWithProduction($user, ['last_deploy_at' => now()->subMonths(2)], ['name' => 'Counted site']);
    foreach (['2026-11-30' => 900, '2026-12-01' => 100, '2026-12-20' => 40, '2026-12-22' => 0] as $date => $visitors) {
        SiteVisitorDay::create(['site_id' => $site->id, 'date' => $date, 'unique_visitors' => $visitors, 'page_views' => $visitors * 2, 'requests' => 0, 'bandwidth_bytes' => 0]);
    }
    // A stale monthly record must never win over the daily counts.
    UsageRecord::create(['site_id' => $site->id, 'period' => '2026-12', 'visits' => 9999, 'unique_visitors' => 1880, 'recorded_at' => now()]);

    $summary = app(WorkspaceSpendService::class)->summarise($user->sites()->get());
    $report = app(SiteUsageReport::class)->build($site, 30)['traffic'];

    expect($summary['unique_visitors'])->toBe(140)
        ->and($summary['rows'][0]['unique_visitors'])->toBe(140)
        ->and($report['month_visitors'])->toBe(140)
        ->and($report['visitors'])->toBe(1040);

    $this->actingAs($user)->get(route('workspace.usage'))->assertOk()
        ->assertSee('1 to 22 Dec')->assertSee('1 of 1 site counted')->assertDontSee('1,880');
    $this->actingAs($user)->get(route('sites.usage', $site->slug))->assertOk()
        ->assertSee('140 this month')->assertSee('counted on 4 of 30 days');
});

test('a site whose Production never went live is not counted anywhere, whatever an old record says', function (): void {
    $user = User::factory()->create();
    $site = siteWithProduction($user, ['last_deploy_at' => null, 'drupal_installed_at' => null]);
    UsageRecord::create(['site_id' => $site->id, 'period' => '2026-12', 'visits' => 4888, 'unique_visitors' => 1880, 'recorded_at' => now()]);

    expect(app(WorkspaceSpendService::class)->summarise($user->sites()->get())['unique_visitors'])->toBeNull();

    $this->actingAs($user)->get(route('workspace.usage'))->assertOk()
        ->assertSee('Not live yet')->assertSee('Not counted')->assertDontSee('1,880');
    $this->actingAs($user)->get(route('sites.usage', $site->slug))->assertOk()
        ->assertSee('Traffic is counted once Production is live')->assertDontSee('1,880');
});

test('a day counted as zero visitors is zero, not missing', function (): void {
    $user = User::factory()->create();
    $site = siteWithProduction($user, ['last_deploy_at' => now()->subMonth()]);
    SiteVisitorDay::create(['site_id' => $site->id, 'date' => '2026-12-21', 'unique_visitors' => 0, 'page_views' => 0, 'requests' => 0, 'bandwidth_bytes' => 0]);

    expect(app(WorkspaceSpendService::class)->summarise($user->sites()->get())['unique_visitors'])->toBe(0);
});

test('opening a site in a demo never replaces its example usage with simulated numbers', function (): void {
    config()->set(['lifna.demo.enabled' => true, 'lifna.provisioning_driver' => 'mock']);
    expect(DemoMode::enabled())->toBeTrue();
    $user = User::factory()->create();
    $site = siteWithProduction($user, ['last_deploy_at' => null]);
    $record = UsageRecord::create(['site_id' => $site->id, 'period' => '2026-12', 'visits' => 0, 'unique_visitors' => null, 'db_size_bytes' => 5 * 1024 ** 2, 'files_size_bytes' => 0, 'recorded_at' => now()]);
    $this->mock(UsageService::class, fn ($mock) => $mock->shouldReceive('collectUsage')->never()
        ->shouldReceive('storageStatus')->andReturn(['used_mb' => 5, 'db_mb' => 5, 'files_mb' => 0, 'quota_mb' => 5120, 'included_mb' => 5120, 'hard_block' => false, 'soft_warn' => false, 'recorded_at' => now()]));

    $this->actingAs($user)->postJson(route('sites.storage.refresh', $site->slug))->assertOk();
    expect($record->fresh()->unique_visitors)->toBeNull();
});
