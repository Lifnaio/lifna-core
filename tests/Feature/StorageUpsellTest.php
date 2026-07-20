<?php

use App\Models\Site;
use App\Models\UsageRecord;
use App\Models\User;
use App\Services\UsageService;

test('storageQuotaMb returns base plus addon blocks', function (): void {
    config()->set('lifna.storage.included_mb', 1024);
    config()->set('lifna.storage.block_mb', 10240);

    $site = Site::factory()->create(['storage_addon_blocks' => 2]);
    expect(app(UsageService::class)->storageQuotaMb($site))->toBe(1024 + 2 * 10240);
});

test('deploysBlocked flips when storage hits the hard threshold', function (): void {
    config()->set('lifna.storage.included_mb', 100);
    config()->set('lifna.storage.hard_block_at', 1.0);

    $site = Site::factory()->create([
        'billing_status' => 'active',
        'storage_addon_blocks' => 0,
    ]);
    UsageRecord::create([
        'site_id' => $site->id,
        'period' => now()->format('Y-m'),
        'visits' => 0,
        'db_size_bytes' => 80 * 1024 * 1024,    // 80 MB db
        'files_size_bytes' => 80 * 1024 * 1024, // 80 MB files → 160 MB total > 100 MB quota
        'bandwidth_bytes' => 0,
        'recorded_at' => now(),
    ]);

    expect($site->fresh()->deploysBlocked())->toBeTrue();
});

test('deploysBlocked stays false when usage is within quota', function (): void {
    config()->set('lifna.storage.included_mb', 1000);

    $site = Site::factory()->create(['billing_status' => 'active']);
    UsageRecord::create([
        'site_id' => $site->id,
        'period' => now()->format('Y-m'),
        'visits' => 0,
        'db_size_bytes' => 10 * 1024 * 1024,
        'files_size_bytes' => 10 * 1024 * 1024,
        'bandwidth_bytes' => 0,
        'recorded_at' => now(),
    ]);

    expect($site->fresh()->deploysBlocked())->toBeFalse();
});

test('storage controller increments addon_blocks without Stripe price configured', function (): void {
    config()->set('lifna.storage.stripe_price_id');

    $owner = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $owner->id, 'storage_addon_blocks' => 0]);

    $this->actingAs($owner)
        ->post(route('sites.storage.buy', $site->slug), ['blocks' => 2])
        ->assertRedirect();

    expect($site->fresh()->storage_addon_blocks)->toBe(2);
});

test('storage card shows updated addon allowance after purchase', function (): void {
    config()->set('lifna.storage.stripe_price_id');
    config()->set('lifna.storage.included_mb', 11264);
    config()->set('lifna.storage.block_mb', 10240);

    $owner = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $owner->id, 'storage_addon_blocks' => 0]);

    $this->actingAs($owner)
        ->post(route('sites.storage.buy', $site->slug), ['blocks' => 1])
        ->assertRedirect();

    $this->actingAs($owner)
        ->get(route('sites.show', $site->slug))
        ->assertOk()
        ->assertSee('Total allowance')
        ->assertSee('21.0 GB')
        ->assertSee('1 × 10 GB');
});

test('non-owner cannot buy storage', function (): void {
    $site = Site::factory()->create();   // someone else's site

    $this->actingAs(User::factory()->create())
        ->post(route('sites.storage.buy', $site->slug), ['blocks' => 1])
        ->assertForbidden();
});
