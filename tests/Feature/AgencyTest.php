<?php

use App\Models\Agency;
use App\Models\AgencyPayoutLedger;
use App\Models\Site;
use App\Models\User;
use App\Services\AgencyPayoutService;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Role::firstOrCreate(['name' => 'agency', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
});

test('agency markup calculation is correct', function () {
    $agencyUser = User::factory()->create(['account_type' => 'agency']);
    $agency = Agency::factory()->create(['owner_id' => $agencyUser->id]);

    $site = Site::factory()->create([
        'agency_id' => $agency->id,
        'billing_status' => 'active',
        'agency_markup' => [
            'price_pence' => 4500,
            'markup_pence' => 2000,
            'base_pence' => 2500,
        ],
    ]);

    expect($site->agency_markup['price_pence'])->toBe(4500);
    expect($site->agency_markup['markup_pence'])->toBe(2000);
    expect($site->agency_markup['markup_pence'])->toBe(
        $site->agency_markup['price_pence'] - $site->agency_markup['base_pence'],
    );
});

test('agency payout ledger records markup accrual', function () {
    $agencyUser = User::factory()->create(['account_type' => 'agency']);
    $agency = Agency::factory()->create(['owner_id' => $agencyUser->id, 'payout_balance' => 0]);

    $site = Site::factory()->create([
        'agency_id' => $agency->id,
        'billing_status' => 'active',
        'agency_markup' => ['price_pence' => 4500, 'markup_pence' => 2000, 'base_pence' => 2500],
    ]);

    $service = app(AgencyPayoutService::class);
    $entry = $service->accrueMonthlyMarkup($site, '2024-01');

    expect($entry)->not->toBeNull();
    expect($entry->amount)->toBe('20.00');
    expect($entry->type)->toBe('markup_accrual');
    expect($entry->period)->toBe('2024-01');

    $agency->refresh();
    expect((float) $agency->payout_balance)->toBe(20.0);
});

test('agency payout ledger does not double-accrue same period', function () {
    $agency = Agency::factory()->create(['payout_balance' => 0]);
    $site = Site::factory()->create([
        'agency_id' => $agency->id,
        'billing_status' => 'active',
        'agency_markup' => ['price_pence' => 4500, 'markup_pence' => 2000, 'base_pence' => 2500],
    ]);

    $service = app(AgencyPayoutService::class);
    $service->accrueMonthlyMarkup($site, '2024-02');
    $service->accrueMonthlyMarkup($site, '2024-02'); // duplicate call

    $count = AgencyPayoutLedger::where('agency_id', $agency->id)->where('period', '2024-02')->count();
    expect($count)->toBe(1);
});

test('10 or more agency sites makes agency eligible for discount', function () {
    $agencyUser = User::factory()->create(['account_type' => 'agency']);
    $agency = Agency::factory()->create(['owner_id' => $agencyUser->id]);

    // Create 9 active paying sites — not eligible yet
    Site::factory()->count(9)->create([
        'agency_id' => $agency->id,
        'billing_status' => 'active',
        'status' => 'active',
    ]);
    expect($agency->isEligibleForDiscount())->toBeFalse();

    // Add 10th site — now eligible
    Site::factory()->create([
        'agency_id' => $agency->id,
        'billing_status' => 'active',
        'status' => 'active',
    ]);
    $agency->refresh();
    expect($agency->isEligibleForDiscount())->toBeTrue();
});
