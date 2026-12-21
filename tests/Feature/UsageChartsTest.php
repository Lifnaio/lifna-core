<?php

use App\Models\Action;
use App\Models\Site;
use App\Models\UsageSnapshot;
use App\Models\User;

function usageChartSnapshot(Site $site, int $daysAgo, int $dbMb, int $filesMb, int $visits): UsageSnapshot
{
    return UsageSnapshot::create([
        'site_id' => $site->id,
        'recorded_at' => now()->subDays($daysAgo)->startOfDay(),
        'db_size_bytes' => $dbMb * 1024 * 1024,
        'files_size_bytes' => $filesMb * 1024 * 1024,
        'visits' => $visits,
        'unique_visitors' => null,
        'bandwidth_bytes' => 0,
    ]);
}

test('usage page groups charts into traffic, storage and deploy panels', function (): void {
    $this->travelTo(now()->startOfMonth()->addDays(15)->setTime(12, 0));
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create();
    usageChartSnapshot($site, 2, 100, 40, 10);
    usageChartSnapshot($site, 1, 120, 50, 30);
    usageChartSnapshot($site, 0, 150, 60, 90);

    $this->actingAs($user)
        ->get(route('sites.usage', $site->slug))
        ->assertOk()
        ->assertSee('data-usage-group="usage-traffic"', false)
        ->assertSee('data-usage-group="usage-storage"', false)
        ->assertSee('data-usage-group="usage-deploys"', false)
        ->assertSee('Daily visits from usage snapshots.')
        ->assertSee('lifna-visitors-chart', false)
        ->assertSee('lifna-storage-db-chart', false)
        ->assertSee('lifna-storage-files-chart', false)
        ->assertDontSee('id="lifna-cache-hit-chart"', false);
});

test('usage chart panels show a summary stat beside each title', function (): void {
    $this->travelTo(now()->startOfMonth()->addDays(15)->setTime(12, 0));
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create();
    usageChartSnapshot($site, 1, 120, 50, 30);
    usageChartSnapshot($site, 0, 150, 60, 90);

    $response = $this->actingAs($user)->get(route('sites.usage', $site->slug))->assertOk();

    $response->assertSeeInOrder(['Visits', 'In range', '90', 'Peak day', '60 on '])
        ->assertSeeInOrder(['Database', 'Current', '150.0 MB'])
        ->assertSeeInOrder(['Files', 'Current', '60.0 MB'])
        ->assertSee('210.0 MB of');
});

test('usage deploy panel shows a legend and footer totals', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create();
    foreach (['success', 'success', 'success', 'failed'] as $status) {
        Action::create([
            'site_id' => $site->id,
            'user_id' => $user->id,
            'type' => 'deploy',
            'status' => $status,
            'duration_seconds' => 90,
            'started_at' => now(),
        ]);
    }

    $this->actingAs($user)
        ->get(route('sites.usage', $site->slug))
        ->assertOk()
        ->assertSee('Deploys per day')
        ->assertSee('lifna-deploys-chart', false)
        ->assertSeeInOrder(['Successful', 'Failed'])
        ->assertSee('3 successful')
        ->assertSee('1 failed')
        ->assertSee('75% success')
        ->assertSee('1m 30s average');
});

test('usage chart panels explain when there is not enough data for a trend', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create();
    usageChartSnapshot($site, 0, 150, 60, 90);

    $this->actingAs($user)
        ->get(route('sites.usage', $site->slug))
        ->assertOk()
        ->assertSee('One snapshot recorded')
        ->assertSee('No deploys yet')
        ->assertDontSee('id="lifna-visitors-chart"', false)
        ->assertDontSee('id="lifna-deploys-chart"', false);
});
