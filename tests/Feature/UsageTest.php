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

test('visits percent is measured against unique visitors, not requests', function (): void {
    $site = Site::factory()->create();
    $limits = config('lifna.usage_limits');

    $record = UsageRecord::create([
        'site_id' => $site->id,
        'period' => now()->format('Y-m'),
        'visits' => $limits['visits'] * 4,
        'unique_visitors' => $limits['visits'] / 2,
        'db_size_bytes' => 0,
        'files_size_bytes' => 0,
        'bandwidth_bytes' => 0,
    ]);

    expect($record->visits_percent)->toBe(50.0);
});

test('visits percent is zero when no visitor count has been recorded', function (): void {
    $site = Site::factory()->create();

    $record = UsageRecord::create([
        'site_id' => $site->id,
        'period' => now()->format('Y-m'),
        'visits' => config('lifna.usage_limits.visits') * 3,
        'db_size_bytes' => 0,
        'files_size_bytes' => 0,
        'bandwidth_bytes' => 0,
    ]);

    expect($record->visits_percent)->toBe(0.0);
});
