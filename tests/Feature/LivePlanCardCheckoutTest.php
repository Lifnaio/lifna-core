<?php

use App\Models\Site;
use App\Models\User;
use App\Services\LivePlanSubscriptionService;
use Spatie\Permission\Models\Role;
use Stripe\StripeClient;

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
    config(['cashier.secret' => 'sk_test_123', 'lifna.live_plan_stripe_price_id' => 'price_live']);
});

function fakeCardCheckoutStripe(array $session = []): ArrayObject
{
    $calls = new ArrayObject;
    $stripe = Mockery::mock(StripeClient::class);
    $stripe->customers = new class($calls)
    {
        public function __construct(private ArrayObject $calls) {}

        public function create(array $params): stdClass
        {
            $this->calls[] = ['customers.create', $params];

            return (object) ['id' => 'cus_new'];
        }

        public function update(string $id, array $params): stdClass
        {
            $this->calls[] = ['customers.update', $id, $params];

            return (object) ['id' => $id];
        }
    };
    $stripe->checkout = (object) ['sessions' => new class($calls, $session)
    {
        public function __construct(private ArrayObject $calls, private readonly array $session) {}

        public function create(array $params): stdClass
        {
            $this->calls[] = ['checkout.create', $params];

            return (object) ['url' => 'https://checkout.stripe.com/c/pay/cs_test_123'];
        }

        public function retrieve(string $id, array $params): stdClass
        {
            $this->calls[] = ['checkout.retrieve', $id, $params];

            return json_decode(json_encode($this->session + [
                'id' => $id,
                'customer' => 'cus_card',
                'status' => 'complete',
                'setup_intent' => ['payment_method' => ['id' => 'pm_123', 'type' => 'card', 'card' => ['brand' => 'visa', 'last4' => '4242']]],
            ]));
        }
    }];
    app()->instance(StripeClient::class, $stripe);

    return $calls;
}

function cardlessSiteOwner(array $attributes = []): User
{
    $user = User::factory()->create(['account_type' => 'customer'] + $attributes);
    $user->assignRole('customer');

    return $user;
}

test('activating a plan without a card sends the person to Stripe Checkout to add one', function (): void {
    $user = cardlessSiteOwner();
    $site = Site::factory()->for($user)->create(['billing_status' => 'free']);
    $calls = fakeCardCheckoutStripe();

    $this->actingAs($user)->post(route('sites.billing.activate', $site->slug))
        ->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_123');

    expect($user->fresh()->stripe_id)->toBe('cus_new')
        ->and($calls[1])->toBe(['checkout.create', [
            'mode' => 'setup',
            'customer' => 'cus_new',
            'payment_method_types' => ['card'],
            'success_url' => route('sites.billing.card-added', $site->slug) . '?session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => route('sites.show', $site->slug),
            'managed_payments' => ['enabled' => false],
        ]])
        ->and($site->fresh()->billing_status)->toBe('free');
});

test('activating a plan with a card on file starts it straight away', function (): void {
    $user = cardlessSiteOwner(['stripe_id' => 'cus_card', 'pm_type' => 'visa', 'pm_last_four' => '4242']);
    $site = Site::factory()->for($user)->create(['billing_status' => 'free']);
    $this->mock(LivePlanSubscriptionService::class)->shouldReceive('sync')->once()->andReturnTrue();

    $this->actingAs($user)->post(route('sites.billing.activate', $site->slug))
        ->assertRedirect(route('sites.show', $site->slug))
        ->assertSessionHas('success');

    expect($site->fresh()->billing_status)->toBe('active');
});

test('without Stripe keys activating a plan still asks for a payment method', function (): void {
    config(['cashier.secret' => null]);
    $user = cardlessSiteOwner();
    $site = Site::factory()->for($user)->create(['billing_status' => 'free']);

    $this->actingAs($user)->from(route('sites.show', $site->slug))->post(route('sites.billing.activate', $site->slug))
        ->assertRedirect(route('sites.show', $site->slug))
        ->assertSessionHasErrors(['billing' => 'Please add a payment method before activating a plan.']);
});

test('returning from Checkout saves the card as the default and activates the plan', function (): void {
    $user = cardlessSiteOwner(['stripe_id' => 'cus_card']);
    $site = Site::factory()->for($user)->create(['billing_status' => 'free']);
    $calls = fakeCardCheckoutStripe();
    $this->mock(LivePlanSubscriptionService::class)
        ->shouldReceive('sync')->once()->with(Mockery::on(fn (User $owner): bool => $owner->is($user) && $owner->hasDefaultPaymentMethod()))->andReturnTrue();

    $this->actingAs($user)->get(route('sites.billing.card-added', ['slug' => $site->slug, 'session_id' => 'cs_test_123']))
        ->assertRedirect(route('sites.show', $site->slug))
        ->assertSessionHas('success', 'Live plan active. You can now add a custom domain.');

    expect($calls[0])->toBe(['checkout.retrieve', 'cs_test_123', ['expand' => ['setup_intent.payment_method']]])
        ->and($calls[1])->toBe(['customers.update', 'cus_card', ['invoice_settings' => ['default_payment_method' => 'pm_123']]])
        ->and($user->fresh()->pm_type)->toBe('visa')
        ->and($user->fresh()->pm_last_four)->toBe('4242')
        ->and($site->fresh()->billing_status)->toBe('active');
});

test('a Checkout session for another customer does not save a card or activate the plan', function (): void {
    $user = cardlessSiteOwner(['stripe_id' => 'cus_card']);
    $site = Site::factory()->for($user)->create(['billing_status' => 'free']);
    $calls = fakeCardCheckoutStripe(['customer' => 'cus_someone_else']);

    $this->actingAs($user)->get(route('sites.billing.card-added', ['slug' => $site->slug, 'session_id' => 'cs_test_123']))
        ->assertRedirect(route('sites.show', $site->slug))
        ->assertSessionHasErrors('billing');

    expect(array_column($calls->getArrayCopy(), 0))->toBe(['checkout.retrieve'])
        ->and($user->fresh()->pm_type)->toBeNull()
        ->and($site->fresh()->billing_status)->toBe('free');
});

test('an unfinished Checkout session does not activate the plan', function (): void {
    $user = cardlessSiteOwner(['stripe_id' => 'cus_card']);
    $site = Site::factory()->for($user)->create(['billing_status' => 'free']);
    fakeCardCheckoutStripe(['status' => 'open']);

    $this->actingAs($user)->get(route('sites.billing.card-added', ['slug' => $site->slug, 'session_id' => 'cs_test_123']))
        ->assertSessionHasErrors('billing');

    expect($site->fresh()->billing_status)->toBe('free');
});

test('the card return page is only for people who can change the site', function (): void {
    $site = Site::factory()->for(cardlessSiteOwner())->create(['billing_status' => 'free']);
    $stranger = cardlessSiteOwner(['stripe_id' => 'cus_card']);
    fakeCardCheckoutStripe();

    $response = $this->actingAs($stranger)->get(route('sites.billing.card-added', ['slug' => $site->slug, 'session_id' => 'cs_test_123']));

    expect($response->status())->toBeIn([403, 404]);
    expect($site->fresh()->billing_status)->toBe('free');
});

test('the settings page lets the plan form redirect to Stripe Checkout and says a card comes next', function (): void {
    $user = cardlessSiteOwner();
    $site = Site::factory()->for($user)->create(['billing_status' => 'free']);

    $response = $this->actingAs($user)->get(route('sites.settings', $site->slug))->assertOk();

    expect($response->headers->get('Content-Security-Policy'))->toContain("form-action 'self' https://checkout.stripe.com");
    $response->assertSee('Add card and activate')->assertSee('secure page next', false);
});

test('a paid site page keeps form-action to Lifna only', function (): void {
    $user = cardlessSiteOwner();
    $site = Site::factory()->for($user)->create(['billing_status' => 'active']);

    $csp = $this->actingAs($user)->get(route('sites.show', $site->slug))->headers->get('Content-Security-Policy');

    expect($csp)->not->toContain('checkout.stripe.com');
});
