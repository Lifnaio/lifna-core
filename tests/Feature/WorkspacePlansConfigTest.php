<?php

declare(strict_types=1);

use App\Http\Controllers\Agency\AgencyMarkupController;
use App\Models\Agency;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Services\Billing\Plan;
use App\Services\Billing\PlanCatalogue;
use App\Services\BillingPlanCatalog;
use App\Services\UsageService;
use App\Services\WorkspaceSpendService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Stripe\StripeClient;

test('workspace plans are Starter, Professional and Agency with prices still to confirm', function (): void {
    $plans = config('lifna.plans');

    expect($plans['prices_confirmed'])->toBeFalse()
        ->and(array_keys($plans['tiers']))->toBe(['starter', 'professional', 'agency'])
        ->and(array_column($plans['tiers'], 'servers'))->toBe([1, 5, 15])
        ->and(array_column($plans['tiers'], 'price_pence'))->toBe([1500, 3500, 7500])
        ->and($plans['billing_enabled'])->toBeFalse();
});

test('an unconfirmed price is never shown and no plan can be bought', function (): void {
    config()->set('lifna.plans.tiers.professional.stripe_price_id', 'price_test_professional');
    $plans = collect(app(PlanCatalogue::class)->onSale());

    expect($plans->map->priceLabel()->all())->each->toBe('Price to be confirmed')
        ->and($plans->map->purchasable()->all())->each->toBeFalse();
});

test('confirmed prices show, and only plans with a Stripe price can be bought', function (): void {
    config()->set('lifna.plans.prices_confirmed', true);
    config()->set('lifna.plans.tiers.professional.stripe_price_id', 'price_test_professional');
    $plans = collect(app(PlanCatalogue::class)->onSale())->keyBy('key');

    expect($plans['starter']->priceLabel())->toBe('£15 a month')
        ->and($plans['professional']->purchasable())->toBeTrue()
        ->and($plans['starter']->purchasable())->toBeFalse();
});

test('the recommended plan is the cheapest that covers the servers', function (int $servers, ?string $plan): void {
    expect(app(PlanCatalogue::class)->recommendedFor($servers)?->key)->toBe($plan);
})->with([[0, 'starter'], [1, 'starter'], [2, 'professional'], [5, 'professional'], [6, 'agency'], [15, 'agency'], [16, null]]);

test('billing shows the new plans without prices and keeps the current subscription as it is', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('workspace.billing'))
        ->assertOk()
        ->assertSee('data-workspace-plans', false)
        ->assertSee('Starter')
        ->assertSee('Professional')
        ->assertSee('Agency')
        ->assertSee('Price to be confirmed')
        ->assertSee('Servers are paid separately')
        ->assertSee('No Lifna plan charge')
        ->assertDontSee('Live, per site')
        ->assertDontSee('your current subscription')
        ->assertDontSee('£10')
        ->assertDontSee('£50');
});

test('a customer still on the per-site plan sees it, and that it stays until they choose', function (): void {
    $user = User::factory()->create();
    Site::factory()->for($user)->create(['billing_status' => 'active']);

    $this->actingAs($user)->get(route('workspace.billing'))
        ->assertOk()
        ->assertSee('Current plan: Live, per site')
        ->assertSee('1 × £25.00')
        ->assertSee('Nothing changes on your current subscription')
        ->assertDontSee('No Lifna plan charge');
});

test('a site on its owner\'s server has no trial, no allowance and no usage limit', function (): void {
    config()->set('lifna.usage_limits.visits', 1);
    config()->set('lifna.storage.included_mb', 1);
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'pool' => 'dedicated']);
    $own = Site::factory()->for($user)->create(['billing_status' => 'server', 'hosting' => 'dedicated', 'server_id' => $server->id]);
    $legacy = Site::factory()->for($user)->create(['billing_status' => 'active']);

    $record = app(UsageService::class)->collectUsage($own);
    expect($record->over_limit)->toBeFalse()
        ->and($record->hasAnyWarning())->toBeFalse()
        ->and(app(UsageService::class)->collectUsage($legacy)->over_limit)->toBeTrue();

    $rows = app(WorkspaceSpendService::class)->summarise($user->sites()->get())['rows']->keyBy(fn (array $row): string => $row['site']->slug);
    expect($rows[$own->slug]['visitor_allowance'])->toBeNull()
        ->and($rows[$legacy->slug]['visitor_allowance'])->toBe(1);
});

test('one set of plan values drives the public page, the app and the Stripe catalogue', function (): void {
    config()->set('lifna.plans.prices_confirmed', true);
    config()->set('lifna.plans.tiers.starter.price_pence', 1250);
    config()->set('lifna.plans.tiers.professional.price_pence', 3300);
    config()->set('lifna.plans.tiers.agency.price_pence', 7700);
    config()->set('lifna.plans.tiers.agency.servers', 25);

    $this->get(route('pricing'))->assertOk()->assertSeeInOrder(['£12.50', '£33', '£77'])->assertSee('Up to 25 servers');

    $user = User::factory()->create();
    $this->actingAs($user)->get(route('workspace.billing'))->assertOk()
        ->assertSeeInOrder(['£12.50 a month', '£33 a month', '£77 a month'])
        ->assertSee('Up to 25 servers')
        ->assertDontSee('not confirmed');
    config()->set('lifna.docker.enabled', false);
    $this->get(route('sites.create'))->assertOk()->assertSee('Workspace plans start at £12.50 a month.');
    $this->get(route('support.help.show', 'billing'))->assertOk()->assertDontSee('Prices are still being confirmed');

    $catalogue = collect(app(BillingPlanCatalog::class)->items())->keyBy('key');
    expect($catalogue['plan_starter']['price_pence'])->toBe(1250)
        ->and($catalogue['plan_agency'])->toMatchArray(['price_pence' => 7700, 'env' => 'LIFNA_PLAN_AGENCY_STRIPE_PRICE_ID', 'creatable' => true]);
});

test('a confirmed plan with no amount set is never shown as free', function (): void {
    config()->set('lifna.plans.prices_confirmed', true);
    config()->set('lifna.plans.tiers.professional.price_pence', 0);
    config()->set('lifna.plans.tiers.professional.stripe_price_id', 'price_test_professional');
    $plan = app(PlanCatalogue::class)->find('professional');

    expect($plan?->priceLabel())->toBe(Plan::PRICE_PENDING)->and($plan?->purchasable())->toBeFalse();
});

test('no Stripe price is created for a plan whose amount is not confirmed', function (): void {
    foreach (['live_plan', 'agency_seat', 'storage', 'visitors', 'meilisearch', 'rabbitmq', 'bunny.overage'] as $key) {
        config()->set('lifna.' . $key . (str_contains($key, '_') || str_contains($key, '.') ? '_' : '.') . 'stripe_price_id', 'price_set');
    }
    $this->mock(StripeClient::class);

    $this->artisan('lifna:billing-plans', ['--create' => true])
        ->expectsOutputToContain('Professional plan (per workspace) has no confirmed price')
        ->expectsOutputToContain('Nothing to create.')
        ->assertSuccessful();
});

test('creating plan prices leaves every other missing price alone', function (): void {
    config()->set('lifna.plans.prices_confirmed', true);
    config()->set('lifna.plans.tiers.starter.stripe_price_id', 'price_starter');
    config()->set('lifna.plans.tiers.professional.stripe_price_id', 'price_professional');
    config()->set('lifna.plans.tiers.agency.stripe_price_id', 'price_agency');
    foreach (['starter', 'professional', 'agency'] as $key) {
        config()->set("lifna.plans.tiers.{$key}.stripe_yearly_price_id", "price_{$key}_yearly");
    }
    config()->set('lifna.live_plan_stripe_price_id');
    $this->mock(StripeClient::class);

    $this->artisan('lifna:billing-plans', ['--create' => true, '--plans' => true])->expectsOutputToContain('Nothing to create.')->assertSuccessful();
});

test('a retired plan is not sold but its subscribers are still recognised', function (): void {
    config()->set('lifna.plans.tiers.professional.available', false);
    config()->set('lifna.plans.tiers.professional.previous_stripe_price_ids', 'price_2026, price_2025');
    $catalogue = app(PlanCatalogue::class);

    expect(array_map(fn (Plan $plan): string => $plan->key, $catalogue->onSale()))->toBe(['starter', 'agency'])
        ->and($catalogue->findByStripePrice('price_2025')?->key)->toBe('professional')
        ->and($catalogue->recommendedFor(3)?->key)->toBe('agency');
});

test('the public feed carries no price or Stripe id until prices are published', function (): void {
    config()->set('lifna.plans.tiers.starter.stripe_price_id', 'price_secret');
    $feed = app(PlanCatalogue::class)->publicFeed();

    expect(array_column($feed['plans'], 'price_pence'))->each->toBeNull()
        ->and($feed['trial_days'])->toBe(0)
        ->and(json_encode($feed))->not->toContain('price_secret');
});

test('an agency cannot charge a client less than the per-site price in config', function (): void {
    config()->set('lifna.base_price_pence', 3000);
    $owner = User::factory()->create();
    $agency = Agency::factory()->create(['owner_id' => $owner->id]);
    $site = Site::factory()->for($owner)->create(['agency_id' => $agency->id]);
    $request = fn (int $pence): Request => tap(Request::create('/', 'POST', ['client_price_pence' => $pence]), fn (Request $r) => $r->setUserResolver(fn () => $owner));

    expect(fn () => app(AgencyMarkupController::class)->setMarkup($request(2999), $site->slug))->toThrow(ValidationException::class);
    app(AgencyMarkupController::class)->setMarkup($request(4500), $site->slug);
    expect($site->fresh()->agency_markup)->toMatchArray(['price_pence' => 4500, 'markup_pence' => 1500, 'base_pence' => 3000]);
});
