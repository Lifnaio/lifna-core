<?php

use App\Models\Site;
use App\Models\UsageRecord;
use App\Models\User;
use App\Services\UsageService;
use Illuminate\Support\Facades\Gate;

function usageLimitRecord(Site $site, int $dbMb, int $filesMb = 0, array $overrides = []): UsageRecord
{
    return UsageRecord::create(array_merge([
        'site_id' => $site->id,
        'period' => now()->format('Y-m'),
        'visits' => 0,
        'db_size_bytes' => $dbMb * 1024 * 1024,
        'files_size_bytes' => $filesMb * 1024 * 1024,
        'bandwidth_bytes' => 0,
        'recorded_at' => now(),
    ], $overrides));
}

test('a large database inside the combined storage allowance does not trip a usage limit', function (): void {
    config()->set('lifna.storage.included_mb', 11264);
    config()->set('lifna.usage_limits.visits', 1_000_000_000);
    config()->set('lifna.usage_limits.bandwidth_mb', 1_000_000_000);
    config()->set('lifna.provisioning_driver', 'mock');
    $site = Site::factory()->create(['status' => 'active', 'storage_addon_blocks' => 0]);

    $record = app(UsageService::class)->collectUsage($site);

    // Mock usage tops out around 110 MB db + 1.1 GB files: well inside 11 GB.
    expect($record->over_limit)->toBeFalse()
        ->and($record->storage_warning)->toBeFalse()
        ->and($record->db_warning)->toBeFalse()
        ->and($record->activeLimitDetails())->toBe([]);
});

test('storage over the combined allowance marks the site over limit', function (): void {
    config()->set('lifna.storage.included_mb', 1);
    config()->set('lifna.usage_limits.visits', 1_000_000_000);
    config()->set('lifna.usage_limits.bandwidth_mb', 1_000_000_000);
    config()->set('lifna.provisioning_driver', 'mock');
    $site = Site::factory()->create(['status' => 'active', 'storage_addon_blocks' => 0]);

    $record = app(UsageService::class)->collectUsage($site);

    expect($record->over_limit)->toBeTrue()
        ->and($record->storage_warning)->toBeTrue()
        ->and(collect($record->activeLimitDetails())->pluck('label')->all())->toBe(['Storage']);
});

test('storage limit details count add-on blocks in the allowance', function (): void {
    config()->set('lifna.storage.included_mb', 1024);
    config()->set('lifna.storage.block_mb', 1024);
    $site = Site::factory()->create(['storage_addon_blocks' => 1]);

    $record = usageLimitRecord($site, 1800, 200, ['storage_warning' => true]);

    expect($record->activeLimitDetails()[0]['summary'])->toBe('Storage 98% (2.0 GB / 2.0 GB)');
});

test('site overview no longer reports a separate database cap', function (): void {
    config()->set('lifna.storage.included_mb', 11264);
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create();
    usageLimitRecord($site, 4017);

    $this->actingAs($user)
        ->get(route('sites.show', $site->slug))
        ->assertOk()
        ->assertDontSee('This site has exceeded its usage limits.')
        ->assertDontSee('Database 392%')
        ->assertSee(route('sites.usage', $site->slug) . '#plan', false)
        ->assertSee('Plan limits &amp; storage add-ons', false);
});

test('site overview storage banner names the shared allowance and links to add storage', function (): void {
    config()->set('lifna.storage.included_mb', 1024);
    config()->set('lifna.storage.block_mb', 10240);
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create();
    usageLimitRecord($site, 1024, 256, ['storage_warning' => true, 'over_limit' => true]);

    $this->actingAs($user)
        ->get(route('sites.show', $site->slug))
        ->assertOk()
        ->assertSee('This site has exceeded its usage limits.')
        ->assertSee('Storage 125% (1.3 GB / 1.0 GB)')
        ->assertSee('Add 10 GB')
        ->assertSee(route('sites.addon-blocks.add', [$site->slug, 'storage']), false);
});

test('usage page shows plan limits and storage add-ons together', function (): void {
    config()->set('lifna.storage.included_mb', 11264);
    config()->set('lifna.storage.block_mb', 10240);
    config()->set('lifna.storage.block_price_pence', 500);
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create(['storage_addon_blocks' => 2]);
    usageLimitRecord($site, 4017);

    $this->actingAs($user)
        ->get(route('sites.usage', $site->slug))
        ->assertOk()
        ->assertSee('Plan limits &amp; add-ons', false)
        ->assertSee('Storage (database + files)')
        ->assertSee('11.0 GB included')
        ->assertSee('2 × 10 GB')
        ->assertSee('31.0 GB')
        ->assertSee('£10.00/mo')
        ->assertSee('Add 10 GB (£5.00/mo)')
        ->assertSee('Remove 10 GB')
        ->assertSee(route('sites.addon-blocks.add', [$site->slug, 'storage']), false)
        ->assertSee(route('sites.addon-blocks.remove', [$site->slug, 'storage']), false)
        ->assertSee(route('sites.settings', $site->slug) . '#add-ons', false);
});

test('usage page hides add-on purchase controls from users who cannot update the site', function (): void {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $site = Site::factory()->for($owner)->create();
    usageLimitRecord($site, 100);

    Gate::before(fn (User $user, string $ability): ?bool => $user->is($viewer) ? $ability === 'view' : null);

    $this->actingAs($viewer)
        ->get(route('sites.usage', $site->slug))
        ->assertOk()
        ->assertSee('Storage add-ons')
        ->assertDontSee(route('sites.addon-blocks.add', [$site->slug, 'storage']), false)
        ->assertDontSee(route('sites.addon-blocks.add', [$site->slug, 'visitors']), false);
});

test('usage page shows how to raise each plan limit', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create(['name' => 'Last Editions']);
    usageLimitRecord($site, 100, 0, ['unique_visitors' => 700]);

    $this->actingAs($user)
        ->get(route('sites.usage', $site->slug))
        ->assertOk()
        ->assertSee('data-addon-stepper="storage"', false)
        ->assertSee('data-addon-stepper="visitors"', false)
        ->assertSee('data-raise="bandwidth"', false)
        ->assertSee('Add 10,000 visitors (£5.00/mo)')
        ->assertSee(route('sites.addon-blocks.add', [$site->slug, 'visitors']), false)
        ->assertDontSee('Raise visitor limit')
        ->assertSee('Turn on Redis cache');
});

test('usage page explains bandwidth overage is billed automatically on cdn sites', function (): void {
    config()->set('lifna.bunny.overage_price_pence_per_gb', 5);
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create([
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
        'bunny_cdn_hostname' => 'demo.b-cdn.net',
    ]);
    usageLimitRecord($site, 100, 0, ['unique_visitors' => 700]);

    $this->actingAs($user)
        ->get(route('sites.usage', $site->slug))
        ->assertOk()
        ->assertSee('Extra bandwidth is billed automatically at')
        ->assertDontSee('Raise bandwidth limit');
});

test('support form prefills the subject from the link', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('support.create', ['type' => 'billing_issue', 'subject' => 'Raise visitor limit for Atlas']))
        ->assertOk()
        ->assertSee('value="Raise visitor limit for Atlas"', false);
});
