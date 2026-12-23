<?php

declare(strict_types=1);

use App\Models\Site;
use App\Models\UsageRecord;
use App\Models\UsageSnapshot;
use App\Services\UsageService;

test('made-up usage is listed first and deleted only with force, leaving measured figures alone', function (): void {
    $invented = Site::factory()->count(25)->create();
    $invented->each(fn (Site $site) => app(UsageService::class)->collectUsage($site));
    $measured = Site::factory()->create();
    $sizes = ['db_size_bytes' => 25 * 1024 * 1024, 'files_size_bytes' => 73400321, 'visits' => 10, 'bandwidth_bytes' => 5];
    UsageRecord::create([...$sizes, 'site_id' => $measured->id, 'period' => now()->format('Y-m'), 'recorded_at' => now()]);
    UsageSnapshot::create([...$sizes, 'site_id' => $measured->id, 'recorded_at' => now()->startOfDay()]);

    $this->artisan('lifna:clear-simulated-usage')->expectsOutputToContain('Found 25 made-up monthly total(s) and 25 made-up daily figure(s)')->assertSuccessful();
    expect(UsageRecord::count())->toBe(26)->and(UsageSnapshot::count())->toBe(26);

    $this->artisan('lifna:clear-simulated-usage', ['--force' => true])->assertSuccessful();
    expect(UsageRecord::pluck('site_id')->all())->toBe([$measured->id])
        ->and(UsageSnapshot::pluck('site_id')->all())->toBe([$measured->id]);
});
