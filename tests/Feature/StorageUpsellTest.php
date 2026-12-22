<?php

use App\Models\Site;
use App\Models\UsageRecord;
use App\Models\User;
use App\Notifications\StorageUsageThresholdNotification;
use App\Services\UsageService;
use Illuminate\Support\Facades\Notification;

test('default included storage allowance is 5gb', function (): void {
    $site = Site::factory()->create(['storage_addon_blocks' => 0]);

    expect(app(UsageService::class)->storageQuotaMb($site))->toBe(5120);
});

test('storage threshold emails are sent at 80 90 and 100 percent', function (): void {
    Notification::fake();
    config()->set('lifna.storage.included_mb', 1000);

    $owner = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $owner->id, 'storage_alert_level' => 0]);
    $service = app(UsageService::class);

    $service->notifyStorageThresholds($site, storageRecord($site, 800));
    Notification::assertSentTo(
        $owner,
        StorageUsageThresholdNotification::class,
        fn (StorageUsageThresholdNotification $notification): bool => $notification->threshold === 80,
    );
    expect($site->fresh()->storage_alert_level)->toBe(80);

    $service->notifyStorageThresholds($site->fresh(), storageRecord($site, 900));
    Notification::assertSentTo(
        $owner,
        StorageUsageThresholdNotification::class,
        fn (StorageUsageThresholdNotification $notification): bool => $notification->threshold === 90,
    );
    expect($site->fresh()->storage_alert_level)->toBe(90);

    $service->notifyStorageThresholds($site->fresh(), storageRecord($site, 1000));
    Notification::assertSentTo(
        $owner,
        StorageUsageThresholdNotification::class,
        fn (StorageUsageThresholdNotification $notification): bool => $notification->threshold === 100,
    );
    expect($site->fresh()->storage_alert_level)->toBe(100)
        ->and(Notification::sent($owner, StorageUsageThresholdNotification::class))->toHaveCount(3);
});

test('storage threshold emails are not repeated until usage drops below the sent level', function (): void {
    Notification::fake();
    config()->set('lifna.storage.included_mb', 1000);

    $owner = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $owner->id, 'storage_alert_level' => 90]);
    $service = app(UsageService::class);

    $service->notifyStorageThresholds($site, storageRecord($site, 950));
    expect(Notification::sent($owner, StorageUsageThresholdNotification::class))->toHaveCount(0)
        ->and($site->fresh()->storage_alert_level)->toBe(90);

    $service->notifyStorageThresholds($site->fresh(), storageRecord($site, 750));
    expect(Notification::sent($owner, StorageUsageThresholdNotification::class))->toHaveCount(0)
        ->and($site->fresh()->storage_alert_level)->toBe(0);

    $service->notifyStorageThresholds($site->fresh(), storageRecord($site, 800));
    Notification::assertSentTo(
        $owner,
        StorageUsageThresholdNotification::class,
        fn (StorageUsageThresholdNotification $notification): bool => $notification->threshold === 80,
    );
});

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

test('storage card refresh is manual instead of auto fired on page load', function (): void {
    $owner = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $owner->id]);

    $this->actingAs($owner)
        ->get(route('sites.show', $site->slug))
        ->assertOk()
        ->assertSee('data-storage-refresh', false)
        ->assertDontSee('refresh(true)', false);
});

test('non-owner cannot buy storage', function (): void {
    $site = Site::factory()->create();   // someone else's site

    $this->actingAs(User::factory()->create())
        ->post(route('sites.storage.buy', $site->slug), ['blocks' => 1])
        ->assertForbidden();
});

function storageRecord(Site $site, int $storageMb): UsageRecord
{
    return new UsageRecord([
        'site_id' => $site->id,
        'period' => now()->format('Y-m'),
        'db_size_bytes' => 0,
        'files_size_bytes' => $storageMb * 1024 * 1024,
        'bandwidth_bytes' => 0,
        'recorded_at' => now(),
    ]);
}

test('a site on its owner\'s own server is never blocked by the per-site storage allowance', function (): void {
    $user = User::factory()->create();
    $server = App\Models\Server::factory()->create(['user_id' => $user->id, 'status' => 'active']);
    $site = Site::factory()->for($user)->create(['hosting' => 'dedicated', 'server_id' => $server->id]);
    UsageRecord::create([
        'site_id' => $site->id, 'period' => now()->format('Y-m'), 'visits' => 0,
        'db_size_bytes' => 50 * 1024 ** 3, 'files_size_bytes' => 0, 'bandwidth_bytes' => 0, 'recorded_at' => now(),
    ]);

    expect($site->fresh()->storageHardBlocked())->toBeFalse();

    $this->actingAs($user)->get(route('sites.show', $site->slug))->assertOk()
        ->assertSee('data-storage-own-server', false)
        ->assertDontSee('GB included for database and files');
});

test('a site on its owner\'s server cannot be sold extra visitors or storage by a direct request', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create(['billing_status' => 'server', 'hosting' => 'dedicated', 'storage_addon_blocks' => 0]);

    $this->actingAs($user)->post(route('sites.storage.buy', $site->slug), ['blocks' => 2])->assertSessionHas('error');
    $this->actingAs($user)->post(route('sites.addon-blocks.add', [$site->slug, 'visitors']))->assertSessionHas('error');

    expect($site->fresh()->storage_addon_blocks)->toBe(0)->and((int) $site->fresh()->visitor_addon_blocks)->toBe(0);
});
