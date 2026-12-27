<?php

use App\Models\Agency;
use App\Models\AgencyMembership;
use App\Models\AgencyPayoutLedger;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Services\AgencyPayoutService;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    config(['lifna.features.client_access' => true]);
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

test('agency dashboard shows an ai prompt for client task creation', function (): void {
    $owner = User::factory()->create(['account_type' => 'agency']);
    $agency = Agency::factory()->create(['owner_id' => $owner->id, 'name' => 'Bright Sites']);
    $site = Site::factory()->create([
        'user_id' => $owner->id,
        'agency_id' => $agency->id,
        'name' => 'Acme Drupal',
        'slug' => 'acme-drupal',
        'status' => 'active',
        'billing_status' => 'active',
    ]);
    Environment::factory()->create([
        'site_id' => $site->id,
        'name' => 'Production',
        'type' => 'production',
        'url' => 'https://acme.example.com',
        'status' => 'active',
    ]);

    $this->actingAs($owner)
        ->get(route('agency.dashboard'))
        ->assertOk()
        ->assertSee('AI client tasks')
        ->assertSee('You are helping Bright Sites turn client Drupal website work into clear tasks.')
        ->assertSee('Acme Drupal')
        ->assertSee('https://acme.example.com')
        ->assertSee('Return the result as a Markdown table followed by a short client email summary.');
});

test('agency owner can generate client tasks with openai', function (): void {
    config()->set('lifna.ai.openai_api_key', 'test-openai-key');
    config()->set('lifna.ai.openai_base_url', 'https://api.openai.test/v1');
    config()->set('lifna.ai.client_task_model', 'gpt-5.6-terra');
    Http::fake([
        'api.openai.test/v1/responses' => Http::response([
            'output_text' => "| Title | Owner |\n|---|---|\n| Review Drupal updates | Agency |",
        ]),
    ]);

    $owner = User::factory()->create(['account_type' => 'agency']);
    $agency = Agency::factory()->create(['owner_id' => $owner->id, 'name' => 'Bright Sites']);
    $site = Site::factory()->create([
        'user_id' => $owner->id,
        'agency_id' => $agency->id,
        'name' => 'Acme Drupal',
    ]);
    Environment::factory()->create([
        'site_id' => $site->id,
        'name' => 'Production',
        'url' => 'https://acme.example.com',
    ]);

    $this->actingAs($owner)
        ->postJson(route('agency.client-task-suggestions.store'))
        ->assertOk()
        ->assertJson([
            'tasks' => "| Title | Owner |\n|---|---|\n| Review Drupal updates | Agency |",
        ]);

    Http::assertSent(fn ($request): bool => $request->hasHeader('Authorization', 'Bearer test-openai-key')
        && $request['model'] === 'gpt-5.6-terra'
        && str_contains((string) $request['input'][1]['content'][0]['text'], 'Acme Drupal')
        && str_contains((string) $request['input'][1]['content'][0]['text'], 'https://acme.example.com'));
});

test('agency client task generation requires openai configuration', function (): void {
    config(['lifna.ai.openai_api_key' => null]);
    Http::fake();

    $owner = User::factory()->create(['account_type' => 'agency']);
    Agency::factory()->create(['owner_id' => $owner->id]);

    $this->actingAs($owner)
        ->postJson(route('agency.client-task-suggestions.store'))
        ->assertStatus(503)
        ->assertJson(['message' => 'OpenAI is not configured.']);

    Http::assertNothingSent();
});

test('agency dashboard task prompt asks for details when no client sites exist', function (): void {
    $owner = User::factory()->create(['account_type' => 'agency']);
    Agency::factory()->create(['owner_id' => $owner->id]);

    $this->actingAs($owner)
        ->get(route('agency.dashboard'))
        ->assertOk()
        ->assertSee('No client sites have been added yet')
        ->assertSee('Ask me for the client name, site URL, current goal, deadline, and known issues before creating tasks.');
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
