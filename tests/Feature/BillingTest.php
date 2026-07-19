<?php

use App\Models\Site;
use App\Models\User;
use App\Services\BillingService;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
});

test('adding custom domain requires billing', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    $site = Site::factory()->create([
        'user_id' => $user->id,
        'billing_status' => 'free',
        'custom_domain' => null,
    ]);

    // Without a payment method, adding a domain should fail
    $response = $this->actingAs($user)->post(route('sites.domain', $site->slug), [
        'custom_domain' => 'www.example.com',
    ]);

    $response->assertSessionHasErrors('billing');
});

test('billing exempt users can add custom domains without payment method', function (): void {
    $user = User::factory()->create([
        'account_type' => 'customer',
        'billing_exempt' => true,
    ]);
    $user->assignRole('customer');

    $site = Site::factory()->create([
        'user_id' => $user->id,
        'billing_status' => 'free',
        'custom_domain' => null,
    ]);

    $this->actingAs($user)->post(route('sites.domain', $site->slug), [
        'custom_domain' => 'www.example.com',
    ])->assertSessionHasNoErrors();

    $site->refresh();
    $user->refresh();

    expect($site->custom_domain)->toBe('www.example.com');
    expect($site->billing_status)->toBe('exempt');
    expect($user->hasStripeId())->toBeFalse();
});

test('billing service returns correct base price', function (): void {
    $site = Site::factory()->create(['agency_markup' => null]);
    $service = app(BillingService::class);

    expect($service->getSitePrice($site))->toBe(2500);
});

test('billing service returns agency markup price', function (): void {
    $site = Site::factory()->create([
        'agency_markup' => [
            'price_pence' => 4500,
            'markup_pence' => 2000,
            'base_pence' => 2500,
        ],
    ]);

    $service = app(BillingService::class);
    expect($service->getSitePrice($site))->toBe(4500);
    expect($service->getMarkup($site))->toBe(2000);
});

test('billing service returns zero price for exempt users', function (): void {
    $user = User::factory()->create(['billing_exempt' => true]);
    $site = Site::factory()->create(['user_id' => $user->id]);

    $service = app(BillingService::class);

    expect($service->getSitePrice($site->fresh(['user'])))->toBe(0);
});

test('billing service estimates cdn overage beyond included bandwidth', function (): void {
    config()->set('lifna.bunny.included_bandwidth_gb', 100);
    config()->set('lifna.bunny.overage_price_pence_per_gb', 5);

    $site = Site::factory()->create([
        'billing_status' => 'active',
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
    ]);
    $site->usageRecords()->create([
        'period' => now()->format('Y-m'),
        'visits' => 0,
        'db_size_bytes' => 0,
        'files_size_bytes' => 0,
        'bandwidth_bytes' => (int) (125.2 * 1024 * 1024 * 1024),
        'recorded_at' => now(),
    ]);

    $estimate = app(BillingService::class)->getCdnBillingEstimate($site->fresh(['currentUsage']));

    expect($estimate['enabled'])->toBeTrue()
        ->and($estimate['included_gb'])->toBe(100)
        ->and($estimate['billable_gb'])->toBe(26)
        ->and($estimate['overage_pence'])->toBe(130);
});

test('cdn overage sync is a no-op until a Stripe price is configured', function (): void {
    config()->set('lifna.bunny.overage_stripe_price_id');

    $site = Site::factory()->create([
        'billing_status' => 'active',
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
    ]);

    expect(app(BillingService::class)->syncCdnOverageUsage($site))->toBeTrue();
});

test('billing required check for custom domain without active billing', function (): void {
    $site = Site::factory()->create([
        'custom_domain' => 'example.com',
        'billing_status' => 'free',
    ]);

    $service = app(BillingService::class);
    expect($service->checkBillingRequired($site))->toBeTrue();
});

test('billing required check ignores exempt users', function (): void {
    $user = User::factory()->create(['billing_exempt' => true]);
    $site = Site::factory()->create([
        'user_id' => $user->id,
        'custom_domain' => 'example.com',
        'billing_status' => 'free',
    ]);

    $service = app(BillingService::class);

    expect($service->checkBillingRequired($site->fresh(['user'])))->toBeFalse();
});
