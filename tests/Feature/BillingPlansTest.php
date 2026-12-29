<?php

use App\Models\Agency;
use App\Models\Site;
use App\Models\User;
use App\Services\BillingExemptionService;
use App\Services\BillingService;
use App\Services\LivePlanSubscriptionService;
use Laravel\Cashier\Subscription;
use Laravel\Cashier\SubscriptionBuilder;
use Spatie\Permission\Models\Role;
use Stripe\StripeClient;

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
    config()->set('lifna.live_plan_stripe_price_id', 'price_live');
});

function livePlanOwner(int $paidSites, string $otherStatus = 'free'): User
{
    $user = User::factory()->create(['stripe_id' => 'cus_test']);
    Site::factory()->count($paidSites)->for($user)->create(['billing_status' => 'active']);
    Site::factory()->for($user)->create(['billing_status' => $otherStatus]);

    return $user;
}

test('the live plan is not linked until a stripe price is configured', function (): void {
    config()->set('lifna.live_plan_stripe_price_id', '');
    $service = app(LivePlanSubscriptionService::class);

    expect($service->isLinked())->toBeFalse();
    expect($service->sync(livePlanOwner(1)))->toBeFalse();
});

test('billable site count covers paid and overdue sites but not free or trial ones', function (): void {
    $user = livePlanOwner(2, 'exempt');
    Site::factory()->for($user)->create(['billing_status' => 'past_due']);
    Site::factory()->for($user)->create(['billing_status' => 'free']);

    expect(app(LivePlanSubscriptionService::class)->billableSiteCount($user))->toBe(3);
});

test('first paid site starts a stripe subscription with one unit per paid site', function (): void {
    $user = Mockery::mock(livePlanOwner(2))->makePartial();
    $builder = Mockery::mock(SubscriptionBuilder::class);

    $user->shouldReceive('subscription')->with('default')->andReturnNull();
    $user->shouldReceive('subscribed')->with('default')->andReturnFalse();
    $user->shouldReceive('hasDefaultPaymentMethod')->andReturnTrue();
    $user->shouldReceive('newSubscription')->once()->with('default', 'price_live')->andReturn($builder);
    $builder->shouldReceive('quantity')->once()->with(2)->andReturnSelf();
    $builder->shouldReceive('create')->once();

    expect(app(LivePlanSubscriptionService::class)->sync($user))->toBeTrue();
});

test('no subscription is started without a card on file', function (): void {
    $user = Mockery::mock(livePlanOwner(1))->makePartial();
    $user->shouldReceive('subscription')->with('default')->andReturnNull();
    $user->shouldReceive('subscribed')->with('default')->andReturnFalse();
    $user->shouldReceive('hasDefaultPaymentMethod')->andReturnFalse();
    $user->shouldNotReceive('newSubscription');

    expect(app(LivePlanSubscriptionService::class)->sync($user))->toBeFalse();
});

test('an existing subscription has its live plan quantity updated', function (): void {
    $user = Mockery::mock(livePlanOwner(3))->makePartial();
    $subscription = Mockery::mock(Subscription::class);

    $user->shouldReceive('subscription')->with('default')->andReturn($subscription);
    $user->shouldReceive('subscribed')->with('default')->andReturnTrue();
    $subscription->shouldReceive('hasPrice')->with('price_live')->andReturnTrue();
    $subscription->shouldReceive('updateQuantity')->once()->with(3, 'price_live');

    app(LivePlanSubscriptionService::class)->sync($user);
});

test('an existing add-on subscription gains the live plan', function (): void {
    $user = Mockery::mock(livePlanOwner(1))->makePartial();
    $subscription = Mockery::mock(Subscription::class);

    $user->shouldReceive('subscription')->with('default')->andReturn($subscription);
    $user->shouldReceive('subscribed')->with('default')->andReturnTrue();
    $subscription->shouldReceive('hasPrice')->with('price_live')->andReturnFalse();
    $subscription->shouldReceive('addPrice')->once()->with('price_live', 1);

    app(LivePlanSubscriptionService::class)->sync($user);
});

test('the subscription is cancelled when the last paid site goes', function (): void {
    $user = Mockery::mock(livePlanOwner(0))->makePartial();
    $subscription = Mockery::mock(Subscription::class);
    $items = Mockery::mock();

    $user->shouldReceive('subscription')->with('default')->andReturn($subscription);
    $user->shouldReceive('subscribed')->with('default')->andReturnTrue();
    $subscription->shouldReceive('hasPrice')->with('price_live')->andReturnTrue();
    $subscription->shouldReceive('items')->andReturn($items);
    $items->shouldReceive('count')->andReturn(1);
    $subscription->shouldReceive('cancel')->once();

    app(LivePlanSubscriptionService::class)->sync($user);
});

test('activating a plan syncs the site owner\'s live plan subscription', function (): void {
    $owner = User::factory()->create(['stripe_id' => 'cus_owner']);
    $site = Site::factory()->for($owner)->create(['billing_status' => 'free']);

    $this->mock(LivePlanSubscriptionService::class)
        ->shouldReceive('sync')->once()->with(Mockery::on(fn (User $user): bool => $user->is($owner)))->andReturnTrue();

    app(BillingService::class)->activateBilling($site, $owner);

    expect($site->fresh()->billing_status)->toBe('active');
});

test('a stripe failure on activation leaves the site on the free plan and tells the user', function (): void {
    $user = User::factory()->create(['account_type' => 'customer', 'stripe_id' => 'cus_fail']);
    $user->assignRole('customer');
    $site = Site::factory()->for($user)->create([
        'billing_status' => 'free',
        'agency_id' => Agency::factory()->create()->id,
    ]);

    $this->mock(LivePlanSubscriptionService::class)
        ->shouldReceive('sync')->once()->andThrow(new RuntimeException('card declined'));

    $this->actingAs($user)
        ->post(route('sites.billing.activate', $site->slug))
        ->assertSessionHasErrors('billing');

    expect($site->fresh()->billing_status)->toBe('free');
    expect($site->fresh()->billing_started_at)->toBeNull();
});

test('making a site free resyncs the owner\'s live plan quantity', function (): void {
    $owner = User::factory()->create();
    $site = Site::factory()->for($owner)->create(['billing_status' => 'active']);

    $this->mock(LivePlanSubscriptionService::class)
        ->shouldReceive('syncQuietly')->once()->with(Mockery::on(fn (User $user): bool => $user->is($owner)));

    app(BillingExemptionService::class)->set($site, true);

    expect($site->fresh()->billing_status)->toBe('exempt');
});

test('billing plans command shows which plans are linked to stripe', function (): void {
    config()->set('lifna.storage.stripe_price_id');

    $this->artisan('lifna:billing-plans')
        ->expectsOutputToContain('price_live')
        ->expectsOutputToContain('not linked')
        ->assertSuccessful();
});

test('billing plans command creates missing monthly prices and reuses ones stripe already has', function (): void {
    config()->set('lifna.live_plan_stripe_price_id');
    config()->set('lifna.storage.stripe_price_id');
    config()->set('lifna.visitors.stripe_price_id', 'price_visitors');
    config()->set('lifna.meilisearch.stripe_price_id', 'price_search');
    config()->set('lifna.rabbitmq.stripe_price_id', 'price_queues');
    config()->set('lifna.agency_seat_stripe_price_id', 'price_seat');
    config()->set('lifna.bunny.overage_stripe_price_id');
    config()->set('lifna.base_price_pence', 2500);
    config()->set('lifna.storage.block_price_pence', 500);

    $created = [];
    $prices = new class($created)
    {
        public function __construct(public array &$created) {}

        public function all(array $params): stdClass
        {
            $id = $params['lookup_keys'][0] === 'lifna_storage_block_monthly_500' ? 'price_existing_storage' : null;

            return (object) ['data' => $id ? [(object) ['id' => $id]] : []];
        }

        public function create(array $params): stdClass
        {
            $this->created[] = $params;

            return (object) ['id' => 'price_new_' . $params['unit_amount']];
        }
    };
    $products = new class
    {
        public function create(array $params): stdClass
        {
            return (object) ['id' => 'prod_new'];
        }
    };

    $stripe = Mockery::mock(StripeClient::class);
    $stripe->prices = $prices;
    $stripe->products = $products;
    app()->instance(StripeClient::class, $stripe);

    $this->artisan('lifna:billing-plans', ['--create' => true])
        ->expectsOutputToContain('LIFNA_LIVE_PLAN_STRIPE_PRICE_ID=price_new_2500')
        ->expectsOutputToContain('LIFNA_STORAGE_STRIPE_PRICE_ID=price_existing_storage')
        ->expectsOutputToContain('usage-based')
        ->assertSuccessful();

    expect($created)->toHaveCount(1);
    expect($created[0])->toMatchArray([
        'currency' => 'gbp',
        'unit_amount' => 2500,
        'recurring' => ['interval' => 'month'],
        'lookup_key' => 'lifna_live_plan_monthly_2500',
    ]);
});

test('the check says where Stripe would charge something other than Lifna shows', function (): void {
    config()->set('lifna.plans.prices_confirmed', true);
    foreach (['starter' => 1500, 'professional' => 3500, 'agency' => 7500] as $key => $pence) {
        config()->set("lifna.plans.tiers.{$key}.stripe_price_id", "price_{$key}_{$pence}_month");
        config()->set("lifna.plans.tiers.{$key}.stripe_yearly_price_id", "price_{$key}_" . $pence * 10 . '_year');
    }
    $stripe = Mockery::mock(StripeClient::class);
    // Only reading is allowed: anything else on this object is an error.
    $stripe->prices = new class
    {
        public function retrieve(string $id): stdClass
        {
            [, , $pence, $interval] = explode('_', $id);

            return (object) ['active' => true, 'currency' => 'gbp', 'unit_amount' => (int) $pence, 'recurring' => (object) ['interval' => $interval]];
        }
    };
    app()->instance(StripeClient::class, $stripe);

    $this->artisan('lifna:billing-plans', ['--check' => true, '--plans' => true])->expectsOutputToContain('Stripe charges what Lifna shows')->assertSuccessful();

    config()->set('lifna.plans.tiers.starter.stripe_price_id', 'price_starter_1000_month');
    config()->set('lifna.plans.tiers.agency.stripe_price_id');
    $this->artisan('lifna:billing-plans', ['--check' => true, '--plans' => true])
        ->expectsOutputToContain('Stripe charges GBP 10.00 a month, Lifna shows GBP 15.00 a month.')
        ->expectsOutputToContain('LIFNA_PLAN_AGENCY_STRIPE_PRICE_ID is empty')
        ->assertFailed();
});
