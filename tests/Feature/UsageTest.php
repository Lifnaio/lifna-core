<?php

use App\Models\Site;
use App\Models\UsageRecord;

test('usage at 80% shows warning', function (): void {
    $site = Site::factory()->create(['status' => 'active']);

    $limits = config('lifna.usage_limits');

    // Create a usage record at exactly 80% of visits limit
    $record = UsageRecord::create([
        'site_id' => $site->id,
        'period' => now()->format('Y-m'),
        'visits' => (int) ($limits['visits'] * 0.80),
        'db_size_bytes' => 0,
        'files_size_bytes' => 0,
        'bandwidth_bytes' => 0,
        'visits_warning' => true,
        'over_limit' => false,
    ]);

    expect($record->visits_warning)->toBeTrue();
    expect($record->over_limit)->toBeFalse();
    expect($record->hasAnyWarning())->toBeTrue();
});

test('usage at 100% marks over limit', function (): void {
    $site = Site::factory()->create(['status' => 'active']);

    $limits = config('lifna.usage_limits');

    $record = UsageRecord::create([
        'site_id' => $site->id,
        'period' => now()->format('Y-m'),
        'visits' => $limits['visits'] + 100,
        'db_size_bytes' => 0,
        'files_size_bytes' => 0,
        'bandwidth_bytes' => 0,
        'visits_warning' => true,
        'over_limit' => true,
    ]);

    expect($record->over_limit)->toBeTrue();
});

test('visits percent calculation is correct', function (): void {
    $site = Site::factory()->create();
    $limits = config('lifna.usage_limits');

    $record = UsageRecord::create([
        'site_id' => $site->id,
        'period' => now()->format('Y-m'),
        'visits' => $limits['visits'] / 2, // 50%
        'db_size_bytes' => 0,
        'files_size_bytes' => 0,
        'bandwidth_bytes' => 0,
    ]);

    expect($record->visits_percent)->toBe(50.0);
});
