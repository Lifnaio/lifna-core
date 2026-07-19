<?php

use App\Models\Agency;
use App\Models\AgencyMembership;
use App\Models\AgencyPayoutLedger;
use App\Models\Site;
use App\Models\User;
use App\Services\AgencyPayoutService;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'agency', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
});

test('agency markup calculation is correct', function (): void {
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

test('agency payout ledger records markup accrual', function (): void {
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

test('agency payout ledger does not double-accrue same period', function (): void {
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

test('10 or more agency sites makes agency eligible for discount', function (): void {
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

test('agency owner can add a billable site manager', function (): void {
    config()->set('lifna.agency_seat_price_pence', 500);

    $owner = User::factory()->create(['account_type' => 'agency']);
    $agency = Agency::factory()->create(['owner_id' => $owner->id]);

    $this->actingAs($owner)
        ->post(route('agency.team.store'), [
            'name' => 'Site Manager',
            'email' => 'manager@example.com',
        ])
        ->assertRedirect()
        ->assertSessionHas('success')
        ->assertSessionHas('temporary_password');

    $manager = User::where('email', 'manager@example.com')->first();
    $membership = AgencyMembership::where('agency_id', $agency->id)
        ->where('user_id', $manager->id)
        ->first();

    expect($manager)->not->toBeNull();
    expect($manager->account_type)->toBe('customer');
    expect($manager->isAgency())->toBeTrue();
    expect($membership)->not->toBeNull();
    expect($membership->role)->toBe('admin');
    expect($agency->fresh()->billableTeamSeatCount())->toBe(1);
});

test('agency site manager can manage sites but not team members', function (): void {
    $owner = User::factory()->create(['account_type' => 'agency']);
    $manager = User::factory()->create(['account_type' => 'customer']);
    $agency = Agency::factory()->create(['owner_id' => $owner->id]);
    AgencyMembership::create([
        'agency_id' => $agency->id,
        'user_id' => $manager->id,
        'role' => 'admin',
        'joined_at' => now(),
    ]);
    $site = Site::factory()->create([
        'user_id' => $owner->id,
        'agency_id' => $agency->id,
        'php_version' => '8.3',
    ]);

    $this->actingAs($manager)
        ->get(route('agency.dashboard'))
        ->assertOk()
        ->assertSee('Team members')
        ->assertDontSee('Add</button>', false);

    $this->actingAs($manager)
        ->get(route('sites.settings', $site->slug))
        ->assertOk();

    $this->actingAs($manager)
        ->post(route('sites.runtime', $site->slug), [
            'php_version' => '8.4',
            'confirm_runtime_change' => '1',
            'confirm_site_slug' => $site->slug,
        ])
        ->assertRedirect();

    expect($site->fresh()->php_version)->toBe('8.4');

    $this->actingAs($manager)
        ->post(route('agency.team.store'), [
            'name' => 'Another Manager',
            'email' => 'another-manager@example.com',
        ])
        ->assertForbidden();
});

test('agency owner can remove a billable site manager', function (): void {
    $owner = User::factory()->create(['account_type' => 'agency']);
    $manager = User::factory()->create(['account_type' => 'customer']);
    $agency = Agency::factory()->create(['owner_id' => $owner->id]);
    $membership = AgencyMembership::create([
        'agency_id' => $agency->id,
        'user_id' => $manager->id,
        'role' => 'admin',
        'joined_at' => now(),
    ]);

    $this->actingAs($owner)
        ->delete(route('agency.team.destroy', $membership))
        ->assertRedirect()
        ->assertSessionHas('success');

    expect(AgencyMembership::whereKey($membership->id)->exists())->toBeFalse();
    expect($agency->fresh()->billableTeamSeatCount())->toBe(0);
});
