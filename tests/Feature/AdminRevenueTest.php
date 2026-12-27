<?php

declare(strict_types=1);

use App\Models\Server;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $this->admin = User::factory()->create(['account_type' => 'admin']);
    $this->admin->assignRole('admin');
    config([
        'lifna.exchange_rates_url' => 'https://rates.test/v1',
        'lifna.plans.tax_mode' => 'vat_rate',
        'lifna.server_billing' => [
            'management_percent' => 15,
            'management_minimum_pence' => 2500,
            'cover_offered' => true,
            'cover_margin_percent' => 40,
            'cover_partner_cost_pence' => 10000,
            'vat_percent' => 20,
        ],
    ]);
    Http::fake(['rates.test/*' => Http::response(['base' => 'EUR', 'date' => '2026-11-30', 'rates' => ['GBP' => 1.0]])]);
});

test('revenue shows each customer\'s Lifna fees and cover for a month, split out and totalled', function (): void {
    $this->travelTo('2026-10-01');
    $acme = User::factory()->create(['name' => 'Acme']);
    $globex = User::factory()->create(['name' => 'Globex', 'management_fee_percent' => 10]);
    Server::factory()->dedicatedFor($acme, 5000)->create(['cover_enabled' => true]);
    Server::factory()->dedicatedFor($globex, 50000)->create();
    $this->travelTo('2026-12-02');
    $this->artisan('lifna:invoice-servers', ['--month' => '2026-11', '--draft' => true])->assertSuccessful();

    $this->actingAs($this->admin)->get(route('admin.revenue', ['month' => '2026-11']))
        ->assertOk()
        ->assertSeeInOrder(['Acme', '£25.00', '1 at the minimum', '£140.00', '£50.00', '£215.00'])
        ->assertSeeInOrder(['Globex', '£50.00', '—', '£500.00', '£550.00', 'Negotiated'])
        ->assertSeeInOrder(['Total', '£75.00', '£140.00', '£550.00', '£765.00'])
        ->assertSeeInOrder(['Lifna fees, November 2026', '£75.00', '24/7 cover, November 2026', '£140.00', 'Lifna revenue, November 2026', '£215.00']);
});

test('the current month is projected from the servers running now', function (): void {
    $this->travelTo('2026-12-01');
    $acme = User::factory()->create(['name' => 'Acme']);
    Server::factory()->dedicatedFor($acme, 38900)->create();
    $this->travelTo('2026-12-10');

    $this->actingAs($this->admin)->get(route('admin.revenue'))
        ->assertOk()
        ->assertSee('Projected')
        ->assertSee('£58.35');
});

test('an admin can set and clear a customer\'s negotiated terms', function (): void {
    $customer = User::factory()->create();

    $this->actingAs($this->admin)->put(route('admin.revenue.terms', $customer), [
        'management_fee_percent' => '12.5', 'management_fee_minimum' => '20', 'cover_margin_percent' => '',
    ])->assertRedirect();

    $customer->refresh();
    expect((float) $customer->management_fee_percent)->toBe(12.5)
        ->and($customer->management_fee_minimum_pence)->toBe(2000)
        ->and($customer->cover_margin_percent)->toBeNull();

    $this->actingAs($this->admin)->put(route('admin.revenue.terms', $customer), [])->assertRedirect();
    expect($customer->refresh()->management_fee_percent)->toBeNull();
});

test('only admins see revenue', function (): void {
    $this->actingAs(User::factory()->create())->get(route('admin.revenue'))->assertForbidden();
});

test('a customer turns 24/7 cover on and off on their server, priced with their margin', function (): void {
    $user = User::factory()->create(['cover_margin_percent' => 50]);
    $server = Server::factory()->dedicatedFor($user)->create();
    Http::fake(['*' => Http::response([], 503)]);

    $this->actingAs($user)->get(route('servers.size', $server))
        ->assertSee('24/7 cover')
        ->assertSee('£150.00')
        ->assertSee('Turn on 24/7 cover');

    $this->actingAs($user)->put(route('servers.cover', $server), ['cover_enabled' => '1'])->assertRedirect(route('servers.size', $server));
    expect($server->fresh()->cover_enabled)->toBeTrue()
        ->and($server->billingPeriods()->count())->toBe(2)
        ->and($server->billingPeriods()->whereNull('ends_at')->sole()->cover_enabled)->toBeTrue();

    $this->actingAs(User::factory()->create())->put(route('servers.cover', $server), ['cover_enabled' => '0'])->assertNotFound();
});

test('while 24/7 cover is not offered, nobody can see it or turn it on', function (): void {
    config(['lifna.server_billing.cover_offered' => false]);
    $user = User::factory()->create();
    $server = Server::factory()->dedicatedFor($user)->create();
    Http::fake(['*' => Http::response([], 503)]);

    $this->actingAs($user)->get(route('servers.size', $server))->assertOk()->assertDontSee('24/7 cover');
    $this->actingAs($user)->get(route('servers.show', $server))->assertOk()->assertDontSee('24/7 cover');

    $this->actingAs($user)->put(route('servers.cover', $server), ['cover_enabled' => '1'])
        ->assertRedirect(route('servers.size', $server))
        ->assertSessionHas('error');
    expect($server->fresh()->cover_enabled)->toBeFalse()
        ->and($server->billingPeriods()->count())->toBe(1);
});

test('a customer who still has 24/7 cover is told it has ended and can turn it off', function (): void {
    config(['lifna.server_billing.cover_offered' => false]);
    $user = User::factory()->create();
    $server = Server::factory()->dedicatedFor($user)->create(['cover_enabled' => true]);
    Http::fake(['*' => Http::response([], 503)]);

    $this->actingAs($user)->get(route('servers.show', $server))->assertOk()->assertSee('24/7 cover: on');
    $this->actingAs($user)->get(route('servers.size', $server))->assertOk()
        ->assertSee('Lifna no longer offers 24/7 cover.')
        ->assertSee('Turn off 24/7 cover')
        ->assertDontSee('99.9%')
        ->assertDontSee('£140.00');

    $this->actingAs($user)->put(route('servers.cover', $server), ['cover_enabled' => '0'])->assertSessionHas('success');
    expect($server->fresh()->cover_enabled)->toBeFalse();
});

test('admins see which servers still have 24/7 cover once it is no longer offered', function (): void {
    config(['lifna.server_billing.cover_offered' => false]);
    $customer = User::factory()->create(['name' => 'Acme', 'cover_margin_percent' => 25]);
    $server = Server::factory()->dedicatedFor($customer)->create(['name' => 'Acme server', 'cover_enabled' => true]);

    $this->actingAs($this->admin)->get(route('admin.revenue'))->assertOk()
        ->assertSeeInOrder(['24/7 cover is still on for these servers', 'Acme server', $customer->email])
        ->assertDontSee('24/7 cover margin %');

    $this->actingAs($this->admin)->put(route('admin.revenue.terms', $customer), ['management_fee_percent' => '12.5', 'management_fee_minimum' => ''])->assertRedirect();
    expect((float) $customer->refresh()->cover_margin_percent)->toBe(25.0);

    $server->update(['cover_enabled' => false]);
    $this->actingAs($this->admin)->get(route('admin.revenue'))->assertOk()->assertDontSee('24/7 cover');
});
