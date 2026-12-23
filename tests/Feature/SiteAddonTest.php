<?php

use App\Models\Site;
use App\Models\UsageRecord;
use App\Models\User;
use App\Services\UsageService;

function addonUsage(Site $site, int $visitors = 0, int $storageMb = 0): UsageRecord
{
    return UsageRecord::create([
        'site_id' => $site->id,
        'period' => now()->format('Y-m'),
        'visits' => $visitors,
        'unique_visitors' => $visitors,
        'db_size_bytes' => $storageMb * 1024 * 1024,
        'files_size_bytes' => 0,
        'bandwidth_bytes' => 0,
        'recorded_at' => now(),
    ]);
}

beforeEach(function (): void {
    config()->set('lifna.usage_limits.visits', 20000);
    config()->set('lifna.visitors.block_size', 10000);
    config()->set('lifna.visitors.block_price_pence', 500);
    config()->set('lifna.visitors.stripe_price_id');
    config()->set('lifna.storage.stripe_price_id');
    config()->set('lifna.storage.included_mb', 1024);
    config()->set('lifna.storage.block_mb', 1024);
});

test('visitor add-on blocks raise the visitor allowance', function (): void {
    $site = Site::factory()->create(['visitor_addon_blocks' => 2]);

    expect(app(UsageService::class)->visitorAllowance($site))->toBe(40000);
});

test('owner can add a visitor add-on with one click', function (): void {
    $owner = User::factory()->create();
    $site = Site::factory()->for($owner)->create();

    $this->actingAs($owner)
        ->post(route('sites.addon-blocks.add', [$site->slug, 'visitors']))
        ->assertRedirect()
        ->assertSessionHas('success', 'Added 10,000 visitors a month.');

    expect($site->fresh()->visitor_addon_blocks)->toBe(1);
});

test('owner can remove a visitor add-on when usage fits the lower allowance', function (): void {
    $owner = User::factory()->create();
    $site = Site::factory()->for($owner)->create(['visitor_addon_blocks' => 1]);
    addonUsage($site, visitors: 15000);

    $this->actingAs($owner)
        ->post(route('sites.addon-blocks.remove', [$site->slug, 'visitors']))
        ->assertSessionHas('success');

    expect($site->fresh()->visitor_addon_blocks)->toBe(0);
});

test('removing a visitor add-on is refused when this month already used more', function (): void {
    $owner = User::factory()->create();
    $site = Site::factory()->for($owner)->create(['visitor_addon_blocks' => 1]);
    addonUsage($site, visitors: 25000);

    $this->actingAs($owner)
        ->post(route('sites.addon-blocks.remove', [$site->slug, 'visitors']))
        ->assertSessionHas('error', 'This site has had 25,000 visitors this month, more than the 20,000 it would have left.');

    expect($site->fresh()->visitor_addon_blocks)->toBe(1);
});

test('removing a storage add-on is refused when storage would be over the allowance', function (): void {
    $owner = User::factory()->create();
    $site = Site::factory()->for($owner)->create(['storage_addon_blocks' => 1]);
    addonUsage($site, storageMb: 1500);

    $this->actingAs($owner)
        ->post(route('sites.addon-blocks.remove', [$site->slug, 'storage']))
        ->assertSessionHas('error');

    expect($site->fresh()->storage_addon_blocks)->toBe(1);
});

test('usage page disables remove and explains why when usage is too high', function (): void {
    $owner = User::factory()->create();
    $site = Site::factory()->for($owner)->create(['visitor_addon_blocks' => 1]);
    addonUsage($site, visitors: 25000);

    $this->actingAs($owner)
        ->get(route('sites.usage', $site->slug))
        ->assertOk()
        ->assertSee('1 × 10,000 visitors a month')
        ->assertSee('more than the 20,000 it would have left')
        ->assertSee('disabled', false);
});

test('visitor limit uses the allowance including add-ons', function (): void {
    $site = Site::factory()->create(['visitor_addon_blocks' => 1]);
    $record = addonUsage($site, visitors: 25000);

    expect($record->visits_percent)->toBe(25000 / 30000 * 100);
});

test('going over a usage limit no longer flags the site as billing required', function (): void {
    config()->set('lifna.provisioning_driver', 'mock');
    config()->set('lifna.storage.included_mb', 1);
    $site = Site::factory()->create(['status' => 'active']);

    $record = app(UsageService::class)->collectUsage($site);

    expect($record->over_limit)->toBeTrue()
        ->and($site->fresh()->status)->toBe('active');
});

test('non-owners cannot change add-ons', function (): void {
    $site = Site::factory()->create();

    $this->actingAs(User::factory()->create())
        ->post(route('sites.addon-blocks.add', [$site->slug, 'visitors']))
        ->assertForbidden();
});

test('unknown add-on types are rejected', function (): void {
    $owner = User::factory()->create();
    $site = Site::factory()->for($owner)->create();

    $this->actingAs($owner)
        ->post('/sites/' . $site->slug . '/add-ons/bandwidth/add')
        ->assertNotFound();
});

test('visitor warning banner links to usage and no longer sells a visitor add-on', function (): void {
    $owner = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($owner)->create();
    UsageRecord::create([
        'site_id' => $site->id,
        'period' => now()->format('Y-m'),
        'visits' => 18000,
        'unique_visitors' => 18000,
        'db_size_bytes' => 0,
        'files_size_bytes' => 0,
        'bandwidth_bytes' => 0,
        'visits_warning' => true,
        'recorded_at' => now(),
    ]);

    $this->actingAs($owner)
        ->get(route('sites.show', $site->slug))
        ->assertOk()
        ->assertSee('This site is approaching its usage limits.')
        ->assertSee(route('sites.usage', $site->slug), false)
        ->assertDontSee('Add 10,000 visitors')
        ->assertDontSee(route('sites.addon-blocks.add', [$site->slug, 'visitors']), false);
});
