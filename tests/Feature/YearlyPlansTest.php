<?php

declare(strict_types=1);

use App\Enums\BillingInterval;
use App\Exceptions\WorkspaceBillingException;
use App\Models\BillingDeal;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceSubscription;
use App\Notifications\WorkspaceBillingNotification;
use App\Services\Billing\Plan;
use App\Services\Billing\PlanCatalogue;
use App\Services\Billing\Workspaces\SubscriptionGateway;
use App\Services\Billing\Workspaces\WorkspaceOverview;
use App\Services\Billing\Workspaces\WorkspaceSubscriptions;
use Illuminate\Support\Facades\Notification;
use Stripe\StripeClient;
use Tests\Support\FakeSubscriptionGateway;

beforeEach(function (): void {
    config()->set('lifna.plans.billing_enabled', true);
    config()->set('lifna.plans.prices_confirmed', true);
    config()->set('lifna.plans.tax_mode', 'none');
    config()->set('lifna.pod.enabled', true);
    foreach (['starter', 'professional', 'agency'] as $key) {
        config()->set("lifna.plans.tiers.{$key}.stripe_price_id", "price_{$key}");
        config()->set("lifna.plans.tiers.{$key}.stripe_yearly_price_id", "price_{$key}_yearly");
    }
    $this->gateway = new FakeSubscriptionGateway;
    app()->instance(SubscriptionGateway::class, $this->gateway);
    $this->user = User::factory()->create();
    $this->workspace = Workspace::forUser($this->user);
    $this->service = app(WorkspaceSubscriptions::class);
});

function planNamed(string $key): Plan
{
    return app(PlanCatalogue::class)->find($key) ?? throw new RuntimeException("No plan {$key}");
}

/** @param array<string, mixed> $state */
function payFor(Workspace $workspace, string $plan, BillingInterval $interval, array $state = []): WorkspaceSubscription
{
    $workspace->update(['stripe_id' => 'cus_ws']);
    $gateway = app(SubscriptionGateway::class);
    assert($gateway instanceof FakeSubscriptionGateway);

    return app(WorkspaceSubscriptions::class)->sync($gateway->put('sub_1', [
        'priceId' => planNamed($plan)->stripePrice($interval), 'pricePence' => planNamed($plan)->pence($interval),
        'interval' => $interval, 'periodEndsAt' => $interval->after(now())->startOfSecond(), ...$state,
    ]));
}

test('a year costs ten months, and nothing about it shows until its Stripe price is set', function (): void {
    expect(array_map(fn (Plan $plan): ?int => $plan->yearlyPence, app(PlanCatalogue::class)->all()))->toBe([15000, 35000, 75000])
        ->and(app(PlanCatalogue::class)->yearlySaving())->toBe('2 months free');
    $this->getJson('/plans.json')->assertJsonPath('plans.0.yearly_price_pence', 15000);
    $this->get(route('pricing'))->assertOk()->assertSee('Or £150 a year: 2 months free')->assertSee('Can I pay yearly?');

    foreach (['starter', 'professional', 'agency'] as $key) {
        config()->set("lifna.plans.tiers.{$key}.stripe_yearly_price_id");
    }
    $this->getJson('/plans.json')->assertJsonPath('plans.0.yearly_price_pence', null);
    $this->get(route('pricing'))->assertOk()->assertDontSee('a year:')->assertDontSee('Can I pay yearly?');
    $this->actingAs($this->user)->get(route('workspace.setup', ['billing' => 'year']))->assertOk()->assertDontSee('data-billing-switch', false)->assertSee('£15 a month');
    expect(fn () => $this->service->checkout($this->workspace, planNamed('starter'), $this->user, '/a', '/b', BillingInterval::Year))->toThrow(WorkspaceBillingException::class, 'yearly yet');
});

test('a new customer who picks yearly pays the yearly price without the launch price', function (): void {
    $this->actingAs($this->user);
    $this->get(route('workspace.setup', ['billing' => 'year', 'plan' => 'professional']))->assertOk()
        ->assertSee('£350')->assertSee('£29.17 a month, paid once a year')->assertDontSee('data-launch-price', false)
        ->assertSee('name="billing" value="year"', false);
    $this->post(route('workspace.subscription.checkout', 'professional'), ['billing' => 'year', 'terms_accepted' => '1'])->assertRedirect('https://checkout.stripe.com/test');
    $this->post(route('workspace.subscription.checkout', 'professional'), ['terms_accepted' => '1'])->assertRedirect('https://checkout.stripe.com/test');

    expect($this->gateway->calls)->toBe(['checkout:professional:14:year', 'checkout:professional:14:launch3']);
});

test('switching the prices on the setup page keeps what the calculator said', function (): void {
    $this->actingAs($this->user)->get(route('workspace.setup', ['plan' => 'agency', 'servers' => 8]));
    $this->get(route('workspace.setup', ['billing' => 'year']))->assertOk()->assertSee('Based on the calculator: 8 servers')->assertSee('£750');
});

test('monthly to yearly starts the year today and ends the launch price', function (): void {
    payFor($this->workspace, 'starter', BillingInterval::Month, ['launchMonths' => 3]);
    expect($this->workspace->subscription()?->onLaunchPrice())->toBeTrue();
    $this->actingAs($this->user);

    $this->get(route('workspace.subscription', ['billing' => 'year']))->assertOk()->assertSee('Switch to yearly');
    $this->get(route('workspace.subscription.change', ['plan' => 'starter', 'billing' => 'year']))->assertOk()
        ->assertSee('Switch to yearly billing')->assertSee('£150.00')->assertSee('The first year, less what is left of the month')->assertSee('The launch price is for monthly payments, so it stops.');
    $this->post(route('workspace.subscription.change.store', 'starter'), ['billing' => 'year', 'proration_date' => now()->timestamp])->assertRedirect(route('workspace.overview'));

    expect($this->workspace->subscription()?->only('billing_interval', 'price_pence', 'launch_ends_at', 'next_plan_key'))
        ->toBe(['billing_interval' => BillingInterval::Year, 'price_pence' => 15000, 'launch_ends_at' => null, 'next_plan_key' => null])
        ->and($this->gateway->calls)->toContain('now:price_starter_yearly');
});

test('yearly to monthly waits for the year to end', function (): void {
    payFor($this->workspace, 'professional', BillingInterval::Year);
    $this->actingAs($this->user)->get(route('workspace.subscription.change', ['plan' => 'professional', 'billing' => 'month']))->assertOk()
        ->assertSee('Switch to monthly billing')->assertSee('£35.00')->assertSee('You keep the year you have paid for');
    $this->post(route('workspace.subscription.change.store', 'professional'), ['billing' => 'month']);
    $booked = $this->workspace->subscription();

    expect($booked?->only('billing_interval', 'next_billing_interval', 'servers'))->toBe(['billing_interval' => BillingInterval::Year, 'next_billing_interval' => BillingInterval::Month, 'servers' => 5])
        ->and($this->gateway->calls)->toBe(['schedule:price_professional']);
    $this->get(route('workspace.overview'))->assertOk()->assertSee('You switch to monthly billing on')->assertSee('Stay');

    $this->travelTo($booked->next_plan_at->copy()->addHour());
    payFor($this->workspace, 'professional', BillingInterval::Month);
    expect($this->workspace->subscription()?->only('billing_interval', 'next_billing_interval', 'next_plan_key', 'price_pence'))
        ->toBe(['billing_interval' => BillingInterval::Month, 'next_billing_interval' => null, 'next_plan_key' => null, 'price_pence' => 3500]);
});

test('a yearly plan moves up now, moves down at the end of the year, and moves up only on yearly billing', function (): void {
    payFor($this->workspace, 'professional', BillingInterval::Year);

    expect($this->service->preview($this->workspace, planNamed('agency'), $this->user))->not->toBeNull()
        ->and($this->service->preview($this->workspace, planNamed('starter'), $this->user))->toBeNull()
        ->and(fn () => $this->service->preview($this->workspace, planNamed('agency'), $this->user, BillingInterval::Month))->toThrow(WorkspaceBillingException::class, 'You have paid for a year');
    $this->actingAs($this->user)->get(route('workspace.subscription', ['billing' => 'month']))->assertOk()->assertSee('data-year-paid', false)->assertSee('Switch to monthly');

    $this->service->change($this->workspace, planNamed('agency'), $this->user, now()->getTimestamp());
    expect($this->workspace->subscription()?->only('plan_key', 'price_pence', 'billing_interval'))->toBe(['plan_key' => 'agency', 'price_pence' => 75000, 'billing_interval' => BillingInterval::Year]);
});

test('a smaller plan paid yearly waits for the month to end', function (): void {
    payFor($this->workspace, 'agency', BillingInterval::Month);
    expect($this->service->preview($this->workspace, planNamed('starter'), $this->user, BillingInterval::Year))->toBeNull();
    $this->service->change($this->workspace, planNamed('starter'), $this->user, null, BillingInterval::Year);

    expect($this->workspace->subscription()?->only('plan_key', 'next_plan_key', 'next_billing_interval'))->toBe(['plan_key' => 'agency', 'next_plan_key' => 'starter', 'next_billing_interval' => BillingInterval::Year]);
});

test('during a trial either way is a free change, and the unused launch price comes back', function (): void {
    $trial = ['status' => 'trialing', 'trialEndsAt' => now()->addDays(10)->startOfSecond(), 'periodEndsAt' => now()->addDays(10)->startOfSecond(), 'launchMonths' => 3];
    payFor($this->workspace, 'starter', BillingInterval::Month, $trial);
    $this->service->change($this->workspace, planNamed('starter'), $this->user, now()->getTimestamp(), BillingInterval::Year);
    expect($this->workspace->subscription()?->launch_ends_at)->toBeNull();

    $this->service->change($this->workspace, planNamed('starter'), $this->user, now()->getTimestamp(), BillingInterval::Month);
    $subscription = $this->workspace->subscription();
    expect($subscription?->billing_interval)->toBe(BillingInterval::Month)
        ->and($subscription?->launch_ends_at?->isSameDay(now()->addDays(10)->addMonthsNoOverflow(3)))->toBeTrue();
});

test('cancelling a yearly plan keeps it to the end of the year and drops a booked switch', function (): void {
    payFor($this->workspace, 'starter', BillingInterval::Year);
    $this->service->change($this->workspace, planNamed('starter'), $this->user, null, BillingInterval::Month);
    $this->service->cancel($this->workspace, $this->user);
    $subscription = $this->workspace->subscription();

    expect($subscription?->cancels_at?->isSameDay(now()->addYear()))->toBeTrue()
        ->and($subscription?->next_plan_key)->toBeNull();
});

test('a discount with an end date or an agreed price keeps a workspace on monthly', function (): void {
    (new BillingDeal(['kind' => 'free', 'reason' => 'Launch help', 'ends_at' => now()->addMonths(2)]))->dealable()->associate($this->user)->save();
    expect(fn () => $this->service->checkout($this->workspace, planNamed('starter'), $this->user, '/a', '/b', BillingInterval::Year))->toThrow(WorkspaceBillingException::class, 'You can switch to yearly after that');
    $this->actingAs($this->user)->get(route('workspace.setup', ['billing' => 'year']))->assertOk()->assertSee('data-yearly-refusal', false)->assertDontSee('Try Starter free');

    BillingDeal::query()->update(['ended_at' => now()]);
    $this->workspace->update(['approved_stripe_price_id' => 'price_agreed', 'approved_price_pence' => 2000]);
    expect($this->service->yearlyRefusal($this->workspace->refresh()))->toContain('agreed price is monthly');
});

test('billing pages show the yearly payment apart from the monthly servers, and totals spread it', function (): void {
    payFor($this->workspace, 'professional', BillingInterval::Year);
    $this->actingAs($this->user)->get(route('workspace.overview'))->assertOk()->assertSee('£350 a year')->assertSee('Professional, yearly')->assertSee('Each month, besides the yearly plan');
    $overview = app(WorkspaceOverview::class);

    expect($overview->for($this->workspace)['subscriptionPence'])->toBe(35000)
        ->and($overview->monthlyPlans()['pence'])->toBe(2917)
        ->and($overview->subscriptionThisMonth($this->workspace)['pence'])->toBe(35000);
    $this->travel(2)->months();
    expect($overview->subscriptionThisMonth($this->workspace))->toMatchArray(['pence' => 0]);
});

test('a yearly renewal is announced once, 30 days ahead, unless the plan is ending', function (): void {
    Notification::fake();
    payFor($this->workspace, 'starter', BillingInterval::Year);
    $this->artisan('lifna:workspace-billing');
    Notification::assertNothingSent();

    $this->travelTo(now()->addYear()->subDays(29));
    $this->artisan('lifna:workspace-billing');
    $this->artisan('lifna:workspace-billing');
    Notification::assertSentToTimes($this->user, WorkspaceBillingNotification::class, 1);
    Notification::assertSentTo($this->user, fn (WorkspaceBillingNotification $mail): bool => str_contains($mail->subject, 'renews on') && str_contains($mail->subject, '£150'));
});

test('no renewal is announced for a yearly plan that is cancelled', function (): void {
    Notification::fake();
    payFor($this->workspace, 'starter', BillingInterval::Year);
    $this->service->cancel($this->workspace, $this->user);
    $this->travelTo(now()->addYear()->subDays(20));
    $this->artisan('lifna:workspace-billing');

    Notification::assertNothingSent();
});

test('yearly prices are created in Stripe on a product of their own', function (): void {
    foreach (['starter', 'professional', 'agency'] as $key) {
        config()->set("lifna.plans.tiers.{$key}.stripe_product_id", "prod_{$key}");
    }
    config()->set('lifna.plans.tiers.starter.stripe_yearly_price_id');
    $stripe = Mockery::mock(StripeClient::class);
    $stripe->prices = Mockery::mock();
    $stripe->products = Mockery::mock();
    $stripe->prices->shouldReceive('all')->once()->andReturn((object) ['data' => []]);
    $stripe->products->shouldReceive('create')->once()->andReturn((object) ['id' => 'prod_yearly']);
    $stripe->prices->shouldReceive('create')->once()->with(['product' => 'prod_yearly', 'currency' => 'gbp', 'unit_amount' => 15000, 'recurring' => ['interval' => 'year'], 'lookup_key' => 'lifna_plan_starter_yearly_15000'])->andReturn((object) ['id' => 'price_new']);
    app()->instance(StripeClient::class, $stripe);

    $this->artisan('lifna:billing-plans', ['--create' => true, '--plans' => true])->expectsOutputToContain('LIFNA_PLAN_STARTER_STRIPE_YEARLY_PRICE_ID=price_new')->assertSuccessful();
});
