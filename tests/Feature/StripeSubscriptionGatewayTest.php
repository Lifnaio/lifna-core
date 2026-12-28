<?php

declare(strict_types=1);

use App\Enums\BillingInterval;
use App\Models\BillingDeal;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceSubscription;
use App\Services\Billing\PlanCatalogue;
use App\Services\Billing\Workspaces\StripeSubscriptionGateway;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Stripe\StripeClient;

/** Records what would be sent to Stripe and answers from a list. No request leaves the machine. */
class RecordingStripeHttp implements ClientInterface
{
    /** @var list<array{string, string, array<string, mixed>}> */
    public array $requests = [];

    /** @param array<string, array<string, mixed>> $answers */
    public function __construct(private readonly array $answers) {}

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1')
    {
        $path = (string) parse_url($absUrl, PHP_URL_PATH);
        $this->requests[] = [$method, $path, $params];

        return [json_encode($this->answers["{$method} {$path}"] ?? throw new RuntimeException("Unexpected {$method} {$path}")), 200, []];
    }
}

function stripeAnswers(array $answers): RecordingStripeHttp
{
    app()->instance(StripeClient::class, new StripeClient('sk_test_x'));
    ApiRequestor::setHttpClient($http = new RecordingStripeHttp($answers));

    return $http;
}

const STRIPE_SUBSCRIPTION = [
    'id' => 'sub_1', 'object' => 'subscription', 'customer' => 'cus_1', 'status' => 'active', 'trial_end' => null, 'current_period_end' => 1800000000,
    'cancel_at' => null, 'cancel_at_period_end' => false, 'ended_at' => null,
    'default_payment_method' => ['id' => 'pm_1', 'object' => 'payment_method', 'card' => ['brand' => 'visa', 'last4' => '4242']],
    'items' => ['object' => 'list', 'data' => [['id' => 'si_1', 'object' => 'subscription_item', 'price' => ['id' => 'price_agency', 'object' => 'price', 'unit_amount' => 5000, 'currency' => 'gbp']]]],
];

beforeEach(function (): void {
    config()->set('lifna.plans.prices_confirmed', true);
    config()->set('lifna.plans.tax_mode', 'vat_rate');
    config()->set('lifna.plans.tiers.agency.stripe_price_id', 'price_agency');
});

afterEach(fn () => ApiRequestor::setHttpClient(null));

test('checkout uses the catalogue\'s Stripe price, a customer of the workspace\'s own, and VAT', function (): void {
    $user = User::factory()->create(['stripe_id' => 'cus_person']);
    $workspace = Workspace::forUser($user);
    $http = stripeAnswers([
        'post /v1/customers' => ['id' => 'cus_ws', 'object' => 'customer'],
        'get /v1/tax_rates' => ['object' => 'list', 'data' => [['id' => 'txr_1', 'object' => 'tax_rate', 'display_name' => 'VAT', 'inclusive' => false, 'percentage' => 20]]],
        'post /v1/checkout/sessions' => ['id' => 'cs_1', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/1'],
    ]);
    config()->set('lifna.server_billing.vat_percent', 20);

    $url = app(StripeSubscriptionGateway::class)->checkoutUrl($workspace, app(PlanCatalogue::class)->find('agency'), $user, 14, 'https://a', 'https://b');
    $session = collect($http->requests)->firstWhere(1, '/v1/checkout/sessions')[2];

    expect($url)->toBe('https://checkout.stripe.com/c/1')
        ->and($workspace->refresh()->stripe_id)->toBe('cus_ws')
        ->and($session['customer'])->toBe('cus_ws')
        ->and($session['line_items'])->toBe([['price' => 'price_agency', 'quantity' => 1]])
        ->and($session['subscription_data'])->toMatchArray(['trial_period_days' => 14, 'default_tax_rates' => ['txr_1']]);
});

test('checkout replaces a customer these Stripe keys do not know', function (): void {
    config()->set('lifna.plans.tax_mode', 'none');
    $workspace = Workspace::forUser($user = User::factory()->create());
    $workspace->update(['stripe_id' => 'cus_other_mode', 'pm_type' => 'visa', 'pm_last_four' => '4242']);
    app()->instance(StripeClient::class, new StripeClient('sk_test_x'));
    ApiRequestor::setHttpClient($http = new class implements ClientInterface
    {
        /** @var list<string> */
        public array $customers = [];

        public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1')
        {
            if (str_ends_with($absUrl, '/v1/customers')) {
                return [json_encode(['id' => 'cus_new', 'object' => 'customer']), 200, []];
            }
            $this->customers[] = $params['customer'];

            return $params['customer'] === 'cus_new'
                ? [json_encode(['id' => 'cs_1', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/1']), 200, []]
                : [json_encode(['error' => ['type' => 'invalid_request_error', 'code' => 'resource_missing', 'param' => 'customer', 'message' => "No such customer: 'cus_other_mode'"]]), 400, []];
        }
    });

    $url = app(StripeSubscriptionGateway::class)->checkoutUrl($workspace, app(PlanCatalogue::class)->find('agency'), $user, 14, 'https://a', 'https://b');

    expect($url)->toBe('https://checkout.stripe.com/c/1')
        ->and($http->customers)->toBe(['cus_other_mode', 'cus_new'])
        ->and($workspace->refresh()->only('stripe_id', 'pm_type', 'pm_last_four'))->toBe(['stripe_id' => 'cus_new', 'pm_type' => null, 'pm_last_four' => null]);
});

test('checkout keeps the customer when Stripe refuses something else', function (): void {
    config()->set('lifna.plans.tax_mode', 'none');
    $workspace = Workspace::forUser($user = User::factory()->create());
    $workspace->update(['stripe_id' => 'cus_ws']);
    app()->instance(StripeClient::class, new StripeClient('sk_test_x'));
    ApiRequestor::setHttpClient(new class implements ClientInterface
    {
        public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1')
        {
            return [json_encode(['error' => ['type' => 'invalid_request_error', 'code' => 'resource_missing', 'param' => 'line_items[0][price]', 'message' => 'No such price']]), 400, []];
        }
    });

    expect(fn () => app(StripeSubscriptionGateway::class)->checkoutUrl($workspace, app(PlanCatalogue::class)->find('agency'), $user, 14, 'https://a', 'https://b'))
        ->toThrow(Stripe\Exception\InvalidRequestException::class, 'No such price')
        ->and($workspace->refresh()->stripe_id)->toBe('cus_ws');
});

test('a move up asks Stripe to charge what was previewed and to change nothing if the card is declined', function (): void {
    $workspace = Workspace::forUser(User::factory()->create());
    $subscription = new WorkspaceSubscription(['workspace_id' => $workspace->id, 'stripe_subscription_id' => 'sub_1']);
    $http = stripeAnswers([
        'get /v1/subscriptions/sub_1' => STRIPE_SUBSCRIPTION,
        'post /v1/subscriptions/sub_1' => STRIPE_SUBSCRIPTION,
        'post /v1/invoices/create_preview' => ['object' => 'invoice', 'amount_due' => 2710, 'tax' => 452, 'currency' => 'gbp'],
    ]);
    $gateway = app(StripeSubscriptionGateway::class);
    $agency = app(PlanCatalogue::class)->find('agency');

    $preview = $gateway->preview($subscription, $agency);
    $state = $gateway->changeNow($subscription, $agency, $preview->prorationDate);
    $update = collect($http->requests)->last(fn (array $request): bool => $request[0] === 'post')[2];

    expect([$preview->dueNowPence, $preview->taxPence])->toBe([2710, 452])
        ->and($update)->toMatchArray(['proration_date' => $preview->prorationDate, 'payment_behavior' => 'error_if_incomplete', 'proration_behavior' => 'always_invoice'])
        ->and([$state->pricePence, $state->currency, $state->cardLastFour])->toBe([5000, 'GBP', '4242']);
});

test('checkout carries the customer\'s discount', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::forUser($user);
    $workspace->update(['stripe_id' => 'cus_ws']);
    $deal = new BillingDeal(['kind' => 'percent', 'percent_off' => 20, 'reason' => 'Early customer']);
    $deal->dealable()->associate($user)->save();
    $http = stripeAnswers([
        'get /v1/tax_rates' => ['object' => 'list', 'data' => [['id' => 'txr_1', 'object' => 'tax_rate', 'display_name' => 'VAT', 'inclusive' => false, 'percentage' => 20]]],
        'get /v1/coupons/lifna_percent_20' => ['id' => 'lifna_percent_20', 'object' => 'coupon'],
        'post /v1/checkout/sessions' => ['id' => 'cs_1', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/1'],
    ]);

    app(StripeSubscriptionGateway::class)->checkoutUrl($workspace, app(PlanCatalogue::class)->find('agency'), $user, 0, 'https://a', 'https://b');

    expect(collect($http->requests)->firstWhere(1, '/v1/checkout/sessions')[2]['discounts'])->toBe([['coupon' => 'lifna_percent_20']]);
});

test('a discount goes onto the running subscription and comes off again', function (): void {
    $subscription = new WorkspaceSubscription(['stripe_subscription_id' => 'sub_1']);
    $http = stripeAnswers([
        'get /v1/coupons/lifna_percent_100' => ['id' => 'lifna_percent_100', 'object' => 'coupon'],
        'post /v1/subscriptions/sub_1' => STRIPE_SUBSCRIPTION,
    ]);
    $gateway = app(StripeSubscriptionGateway::class);

    expect($gateway->applyDiscount($subscription, new BillingDeal(['kind' => 'free'])))->toBe('lifna_percent_100')
        ->and(collect($http->requests)->last()[2])->toBe(['discounts' => [['coupon' => 'lifna_percent_100']]])
        ->and($gateway->applyDiscount($subscription, null))->toBeNull()
        ->and(collect($http->requests)->last()[2])->toBe(['discounts' => '']);
});

test('the launch price is a coupon for one plan and a number of months', function (): void {
    $workspace = Workspace::forUser($user = User::factory()->create());
    $workspace->update(['stripe_id' => 'cus_ws']);
    config()->set('lifna.plans.tax_mode', 'none');
    $http = stripeAnswers([
        'get /v1/prices/price_agency' => ['id' => 'price_agency', 'object' => 'price', 'product' => 'prod_agency'],
        'get /v1/coupons/lifna_launch_2500_gbp_3m_prod_agency' => ['id' => 'lifna_launch_2500_gbp_3m_prod_agency', 'object' => 'coupon'],
        'post /v1/checkout/sessions' => ['id' => 'cs_1', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/1'],
    ]);

    app(StripeSubscriptionGateway::class)->checkoutUrl($workspace, app(PlanCatalogue::class)->find('agency'), $user, 14, 'https://a', 'https://b', 3);
    $session = collect($http->requests)->firstWhere(1, '/v1/checkout/sessions')[2];

    expect($session['discounts'])->toBe([['coupon' => 'lifna_launch_2500_gbp_3m_prod_agency']])
        ->and($session['subscription_data']['metadata']['lifna_launch_months'])->toBe('3');
});

test('the other plans\' launch prices are added without restarting the first', function (): void {
    config()->set('lifna.plans.tiers.starter.stripe_price_id', 'price_starter');
    config()->set('lifna.plans.tiers.starter.stripe_product_id', 'prod_starter');
    $http = stripeAnswers([
        'get /v1/subscriptions/sub_1' => [...STRIPE_SUBSCRIPTION, 'discounts' => [['id' => 'di_1', 'object' => 'discount', 'coupon' => ['id' => 'lifna_launch_2500_gbp_3m_prod_agency', 'object' => 'coupon']]]],
        'get /v1/coupons/lifna_launch_500_gbp_3m_prod_starter' => ['id' => 'lifna_launch_500_gbp_3m_prod_starter', 'object' => 'coupon'],
        'post /v1/subscriptions/sub_1' => STRIPE_SUBSCRIPTION,
    ]);

    app(StripeSubscriptionGateway::class)->applyLaunchPrices(new WorkspaceSubscription(['stripe_subscription_id' => 'sub_1', 'stripe_price_id' => 'price_agency']), 3);

    expect(collect($http->requests)->last()[2])->toBe(['discounts' => [['discount' => 'di_1'], ['coupon' => 'lifna_launch_500_gbp_3m_prod_starter']]]);
});

/** The agency plan's subscription as it is once paid yearly, with whatever else Stripe would say about it. */
function yearlySubscription(array $with = []): array
{
    $subscription = STRIPE_SUBSCRIPTION;
    $subscription['items']['data'][0]['price'] = ['id' => 'price_agency_yearly', 'object' => 'price', 'unit_amount' => 75000, 'currency' => 'gbp', 'recurring' => ['interval' => 'year']];

    return [...$subscription, 'discounts' => [], ...$with];
}

test('yearly checkout uses the yearly price and leaves the launch price out', function (): void {
    config()->set('lifna.plans.tax_mode', 'none');
    config()->set('lifna.plans.tiers.agency.stripe_yearly_price_id', 'price_agency_yearly');
    $workspace = Workspace::forUser($user = User::factory()->create());
    $workspace->update(['stripe_id' => 'cus_ws']);
    $http = stripeAnswers(['post /v1/checkout/sessions' => ['id' => 'cs_1', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/1']]);

    app(StripeSubscriptionGateway::class)->checkoutUrl($workspace, app(PlanCatalogue::class)->find('agency'), $user, 14, 'https://a', 'https://b', 3, BillingInterval::Year);
    $session = $http->requests[0][2];

    expect($session['line_items'])->toBe([['price' => 'price_agency_yearly', 'quantity' => 1]])
        ->and($session)->not->toHaveKey('discounts')
        ->and($session['subscription_data']['metadata'])->not->toHaveKey('lifna_launch_months');
});

test('going back to monthly waits in a schedule, because Stripe would charge for it at once', function (): void {
    config()->set('lifna.plans.tax_mode', 'none');
    config()->set('lifna.plans.tiers.agency.stripe_yearly_price_id', 'price_agency_yearly');
    $workspace = Workspace::forUser($user = User::factory()->create());
    (new BillingDeal(['kind' => 'percent', 'percent_off' => 20, 'reason' => 'Early customer']))->dealable()->associate($user)->save();
    $subscription = new WorkspaceSubscription(['workspace_id' => $workspace->id, 'stripe_subscription_id' => 'sub_1', 'billing_interval' => 'year']);
    $http = stripeAnswers([
        'get /v1/subscriptions/sub_1' => yearlySubscription(['discounts' => [['id' => 'di_1', 'object' => 'discount', 'coupon' => ['id' => 'lifna_percent_20', 'object' => 'coupon']]]]),
        'get /v1/coupons/lifna_percent_20' => ['id' => 'lifna_percent_20', 'object' => 'coupon'],
        'post /v1/subscription_schedules' => ['id' => 'sub_sched_1', 'object' => 'subscription_schedule', 'phases' => [['start_date' => 1768464000, 'end_date' => 1800000000]]],
        'post /v1/subscription_schedules/sub_sched_1' => ['id' => 'sub_sched_1', 'object' => 'subscription_schedule'],
    ]);

    $state = app(StripeSubscriptionGateway::class)->changeAtRenewal($subscription, 'price_agency');
    [$running, $next] = collect($http->requests)->firstWhere(1, '/v1/subscription_schedules/sub_sched_1')[2]['phases'];

    expect($state->interval)->toBe(BillingInterval::Year)
        ->and($running)->toMatchArray(['items' => [['price' => 'price_agency_yearly', 'quantity' => 1]], 'start_date' => 1768464000, 'end_date' => 1800000000, 'discounts' => [['discount' => 'di_1']]])
        ->and($next)->toMatchArray(['items' => [['price' => 'price_agency', 'quantity' => 1]], 'proration_behavior' => 'none', 'discounts' => [['coupon' => 'lifna_percent_20']]])
        ->and(collect($http->requests)->where(1, '/v1/subscriptions/sub_1')->where(0, 'post'))->toBeEmpty();
});

test('a schedule is let go before the subscription is cancelled or put back', function (): void {
    config()->set('lifna.plans.tiers.agency.stripe_yearly_price_id', 'price_agency_yearly');
    $subscription = new WorkspaceSubscription(['stripe_subscription_id' => 'sub_1', 'billing_interval' => 'year']);
    $answers = [
        'get /v1/subscriptions/sub_1' => yearlySubscription(['schedule' => 'sub_sched_1']),
        'post /v1/subscription_schedules/sub_sched_1/release' => ['id' => 'sub_sched_1', 'object' => 'subscription_schedule'],
        'post /v1/subscriptions/sub_1' => yearlySubscription(),
    ];
    $order = fn (RecordingStripeHttp $http): array => array_map(fn (array $request): string => "{$request[0]} {$request[1]}", $http->requests);

    $http = stripeAnswers($answers);
    app(StripeSubscriptionGateway::class)->cancelAtPeriodEnd($subscription);
    expect($order($http))->toBe(array_keys($answers));

    $http = stripeAnswers($answers);
    app(StripeSubscriptionGateway::class)->changeAtRenewal($subscription, 'price_agency_yearly');
    expect($order($http))->toBe(array_keys($answers));
});

test('a fixed monthly discount comes off a yearly payment twelve times', function (): void {
    $http = stripeAnswers([
        'get /v1/coupons/lifna_discount_6000_gbp' => ['id' => 'lifna_discount_6000_gbp', 'object' => 'coupon'],
        'post /v1/subscriptions/sub_1' => yearlySubscription(),
    ]);
    $deal = new BillingDeal(['kind' => 'fixed', 'amount_off_pence' => 500]);

    app(StripeSubscriptionGateway::class)->applyDiscount(new WorkspaceSubscription(['stripe_subscription_id' => 'sub_1', 'billing_interval' => 'year']), $deal);

    expect($http->requests[1][2])->toBe(['discounts' => [['coupon' => 'lifna_discount_6000_gbp']]])
        ->and($deal->discountPence(15000, BillingInterval::Year))->toBe(6000);
});
