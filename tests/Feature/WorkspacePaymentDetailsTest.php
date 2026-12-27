<?php

declare(strict_types=1);

use App\Enums\TeamRole;
use App\Exceptions\WorkspaceBillingException;
use App\Models\Team;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Billing\Workspaces\BillingCountries;
use App\Services\Billing\Workspaces\BillingDetails;
use App\Services\Billing\Workspaces\StripeSubscriptionGateway;
use App\Services\Billing\Workspaces\SubscriptionGateway;
use App\Services\Billing\Workspaces\WorkspaceSubscriptions;
use Stripe\ApiRequestor;
use Stripe\Exception\ApiConnectionException;
use Stripe\HttpClient\ClientInterface;
use Stripe\StripeClient;
use Tests\Support\FakeSubscriptionGateway;

const BILLING_FORM = [
    'billing_name' => 'Example Studio Ltd', 'billing_email' => 'accounts@example.com', 'line1' => '1 Example Street', 'line2' => '', 'city' => 'London',
    'state' => '', 'postal_code' => 'N1 1AA', 'country' => 'GB', 'tax_number' => '123 4567 89',
];

/** @param array<string, array{int, array<string, mixed>}> $answers */
function stripeReplies(array $answers): object
{
    app()->instance(StripeClient::class, new StripeClient('sk_test_x'));
    $http = new class($answers) implements ClientInterface
    {
        /** @var list<array{string, array<string, mixed>}> */
        public array $requests = [];

        public function __construct(private readonly array $answers) {}

        public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1')
        {
            $call = $method . ' ' . parse_url($absUrl, PHP_URL_PATH);
            $this->requests[] = [$call, $params];
            [$status, $body] = $this->answers[$call] ?? throw new RuntimeException("Unexpected {$call}");

            return [json_encode($body), $status, []];
        }

        /** @return list<string> */
        public function writes(): array
        {
            return array_values(array_filter(array_column($this->requests, 0), fn (string $call): bool => ! str_starts_with($call, 'get ')));
        }

        /** @return array<string, mixed> */
        public function sent(string $call): array
        {
            return collect($this->requests)->firstWhere(0, $call)[1];
        }
    };
    ApiRequestor::setHttpClient($http);

    return $http;
}

beforeEach(function (): void {
    config()->set('lifna.plans.billing_enabled', true);
    config()->set('lifna.plans.prices_confirmed', true);
    config()->set('lifna.plans.tax_mode', 'none');
    config()->set('lifna.plans.tiers.professional.stripe_price_id', 'price_professional');
    $this->gateway = new FakeSubscriptionGateway;
    $this->gateway->details = new BillingDetails(name: 'Example Studio', email: 'old@example.com', country: 'GB', paymentType: 'visa', cardLastFour: '4242', cardExpires: '04/2030');
    app()->instance(SubscriptionGateway::class, $this->gateway);
    $this->owner = User::factory()->create();
    $this->team = Team::create(['name' => 'Studio', 'slug' => 'studio']);
    $this->team->members()->attach($this->owner, ['role' => TeamRole::Owner->value]);
    $this->workspace = Workspace::forTeam($this->team);
    $this->workspace->update(['stripe_id' => 'cus_ws']);
    app(WorkspaceSubscriptions::class)->sync($this->gateway->put('sub_1', []));
    $this->actingAs($this->owner)->withSession(['current_team_id' => $this->team->id]);
});

afterEach(fn () => ApiRequestor::setHttpClient(null));

test('the billing page shows the card and details held by Stripe, with forms to change them', function (): void {
    $response = $this->get(route('workspace.billing'))->assertOk()
        ->assertSee('Visa ending 4242')->assertSee('Expires 04/2030')->assertDontSee('No card yet')
        ->assertSee('data-key="pk_test_fake"', false)->assertSee('value="old@example.com"', false)
        ->assertDontSee(route('workspace.subscription.portal'), false);

    expect($response->headers->get('Content-Security-Policy'))->toContain('https://js.stripe.com')
        ->and($this->get(route('workspace.overview'))->assertSee('Visa ending 4242')->headers->get('Content-Security-Policy'))->not->toContain('js.stripe.com');
});

test('someone who pays with Link is not told they have no card', function (): void {
    $this->gateway->details = new BillingDetails(name: 'Example Studio', email: 'old@example.com', paymentType: 'link');

    $this->get(route('workspace.billing'))->assertOk()->assertSee('Link')->assertDontSee('No card yet');
    expect($this->workspace->fresh()->paymentMethodLabel())->toBe('Link');
});

test('a plan started with Link is recorded as paying with it', function (): void {
    app(WorkspaceSubscriptions::class)->sync($this->gateway->put('sub_1', ['cardBrand' => 'link']));

    expect($this->workspace->fresh()->paymentMethodLabel())->toBe('Link');
});

test('the card changes on Stripe\'s page when its form can\'t be shown here', function (): void {
    $this->gateway->cardFormKey = null;

    $response = $this->get(route('workspace.billing'))->assertOk()->assertSee(route('workspace.subscription.portal'), false)->assertDontSee('data-card-form', false);
    expect($response->headers->get('Content-Security-Policy'))->not->toContain('js.stripe.com');
});

test('the page still opens when Stripe can\'t be reached', function (): void {
    $this->gateway->failure = new ApiConnectionException('down');

    $this->get(route('workspace.billing'))->assertOk()->assertSee('We could not load your billing details')->assertDontSee('name="billing_name"', false);
});

test('billing details are saved and noted in the history', function (): void {
    $this->put(route('workspace.billing.details'), BILLING_FORM)->assertRedirect(route('workspace.billing'))->assertSessionHas('success');

    expect($this->gateway->details->name)->toBe('Example Studio Ltd')
        ->and($this->gateway->details->taxNumber)->toBe('GB123456789')
        ->and($this->workspace->billingEvents()->where('type', 'billing_details_changed')->value('user_id'))->toBe($this->owner->id);
});

test('incomplete billing details are refused before Stripe is asked', function (array $change, string $field): void {
    $this->put(route('workspace.billing.details'), [...BILLING_FORM, ...$change])->assertSessionHasErrors($field);

    expect($this->gateway->calls)->not->toContain('details');
})->with([
    'no name' => [['billing_name' => ''], 'billing_name'],
    'bad email' => [['billing_email' => 'nope'], 'billing_email'],
    'unknown country' => [['country' => 'XX'], 'country'],
    'UK without a postcode' => [['postal_code' => ''], 'postal_code'],
]);

test('a refused tax number is shown beside its field', function (): void {
    $this->gateway->failure = new WorkspaceBillingException('Check it.', 'tax_number');

    $this->put(route('workspace.billing.details'), BILLING_FORM)->assertRedirect(route('workspace.billing'))->assertSessionHasErrors(['tax_number' => 'Check it.']);
});

test('a saved card is used and noted once', function (): void {
    $this->postJson(route('workspace.billing.card'))->assertOk()->assertExactJson(['secret' => 'seti_1_secret_x']);
    $this->get(route('workspace.billing.card.saved', ['setup_intent' => 'seti_1']))->assertRedirect(route('workspace.billing'))->assertSessionHas('success');
    $this->get(route('workspace.billing.card.saved', ['setup_intent' => 'seti_1']));
    $this->get(route('workspace.billing.card.saved', ['setup_intent' => 'seti_other']))->assertSessionHas('error');
    $this->get(route('workspace.billing.card.saved', ['setup_intent' => '../customers']))->assertNotFound();

    expect($this->workspace->billingEvents()->where('type', 'card_changed')->count())->toBe(1);
});

test('only owners and admins can change the card or the details', function (TeamRole $role, int $status): void {
    $member = User::factory()->create();
    $this->team->members()->attach($member, ['role' => $role->value]);
    $this->actingAs($member)->withSession(['current_team_id' => $this->team->id]);

    $this->postJson(route('workspace.billing.card'))->assertStatus($status);
    $this->put(route('workspace.billing.details'), BILLING_FORM)->assertStatus($status === 200 ? 302 : 403);
    $this->get(route('workspace.billing.card.saved', ['setup_intent' => 'seti_1']))->assertStatus($status === 200 ? 302 : 403);
})->with(fn (): array => collect(TeamRole::cases())->mapWithKeys(fn (TeamRole $role): array => [$role->value => [$role, $role->canManageMembers() ? 200 : 403]])->all());

test('Stripe is read for the plan\'s own card before the customer\'s', function (): void {
    stripeReplies([
        'get /v1/customers/cus_ws' => [200, ['id' => 'cus_ws', 'object' => 'customer', 'name' => 'Example Studio', 'email' => 'a@example.com', 'address' => ['country' => 'GB', 'line1' => '1 Example Street'],
            'tax_ids' => ['object' => 'list', 'data' => [['id' => 'txi_1', 'object' => 'tax_id', 'value' => 'GB123456789']]],
            'invoice_settings' => ['default_payment_method' => ['id' => 'pm_old', 'object' => 'payment_method', 'type' => 'card', 'card' => ['brand' => 'mastercard', 'last4' => '4444', 'exp_month' => 1, 'exp_year' => 2029]]]]],
        'get /v1/subscriptions/sub_1' => [200, ['id' => 'sub_1', 'object' => 'subscription', 'default_payment_method' => ['id' => 'pm_link', 'object' => 'payment_method', 'type' => 'link', 'link' => ['email' => 'a@example.com']]]],
    ]);

    $details = app(StripeSubscriptionGateway::class)->billingDetails($this->workspace);

    expect([$details->name, $details->country, $details->taxNumber, $details->paymentType, $details->cardLastFour])->toBe(['Example Studio', 'GB', 'GB123456789', 'link', null]);
});

test('a new card is charged for both the plan and the servers', function (): void {
    $setup = ['id' => 'seti_1', 'object' => 'setup_intent', 'customer' => 'cus_ws', 'status' => 'succeeded',
        'payment_method' => ['id' => 'pm_new', 'object' => 'payment_method', 'type' => 'card', 'card' => ['brand' => 'visa', 'last4' => '1881']]];
    $answers = ['post /v1/customers/cus_ws' => [200, ['id' => 'cus_ws', 'object' => 'customer']], 'post /v1/subscriptions/sub_1' => [200, ['id' => 'sub_1', 'object' => 'subscription']]];
    $gateway = app(StripeSubscriptionGateway::class);

    $http = stripeReplies([...$answers, 'get /v1/setup_intents/seti_1' => [200, $setup]]);
    expect($gateway->finishCardChange($this->workspace, 'seti_1'))->toBeTrue()
        ->and($http->sent('post /v1/customers/cus_ws'))->toBe(['invoice_settings' => ['default_payment_method' => 'pm_new']])
        ->and($http->sent('post /v1/subscriptions/sub_1'))->toBe(['default_payment_method' => 'pm_new'])
        ->and($this->workspace->fresh()->paymentMethodLabel())->toBe('Visa ending 1881');

    foreach ([['customer' => 'cus_someone_else'], ['status' => 'requires_payment_method']] as $wrong) {
        $http = stripeReplies([...$answers, 'get /v1/setup_intents/seti_1' => [200, [...$setup, ...$wrong]]]);
        expect($gateway->finishCardChange($this->workspace, 'seti_1'))->toBeFalse()->and($http->writes())->toBe([]);
    }
});

test('a changed tax number replaces the old one, and an unchanged one is left alone', function (): void {
    $customer = '/v1/customers/cus_ws';
    $answers = [
        "get {$customer}/tax_ids" => [200, ['object' => 'list', 'data' => [['id' => 'txi_1', 'object' => 'tax_id', 'value' => 'GB111111111']]]],
        "post {$customer}/tax_ids" => [200, ['id' => 'txi_2', 'object' => 'tax_id']],
        "post {$customer}" => [200, ['id' => 'cus_ws', 'object' => 'customer']],
        "delete {$customer}/tax_ids/txi_1" => [200, ['id' => 'txi_1', 'object' => 'tax_id', 'deleted' => true]],
    ];
    $gateway = app(StripeSubscriptionGateway::class);
    $details = fn (string $number, string $country = 'GB'): BillingDetails => new BillingDetails(name: 'Example', email: 'a@example.com', line1: '1 Example Street', country: $country, taxNumber: $number);

    $http = stripeReplies($answers);
    $gateway->updateBillingDetails($this->workspace, $details('GB222222222'));
    expect($http->writes())->toBe(["post {$customer}/tax_ids", "post {$customer}", "delete {$customer}/tax_ids/txi_1"])
        ->and($http->sent("post {$customer}/tax_ids"))->toBe(['type' => 'gb_vat', 'value' => 'GB222222222']);

    $http = stripeReplies($answers);
    $gateway->updateBillingDetails($this->workspace, $details('GB111111111'));
    expect($http->writes())->toBe(["post {$customer}"]);

    $http = stripeReplies($answers);
    $gateway->updateBillingDetails($this->workspace, $details(''));
    expect($http->writes())->toBe(["post {$customer}", "delete {$customer}/tax_ids/txi_1"]);

    $http = stripeReplies([...$answers, "post {$customer}/tax_ids" => [400, ['error' => ['type' => 'invalid_request_error', 'code' => 'tax_id_invalid', 'message' => 'Invalid']]]]);
    expect(fn () => $gateway->updateBillingDetails($this->workspace, $details('GB1')))->toThrow(WorkspaceBillingException::class, 'doesn’t look like a tax number')
        ->and($http->writes())->toBe(["post {$customer}/tax_ids"])
        ->and(fn () => $gateway->updateBillingDetails($this->workspace, $details('123', 'GL')))->toThrow(WorkspaceBillingException::class, 'for this country yet');
});

test('the card form needs a publishable key from the same Stripe mode as the secret one', function (?string $key, string $secret, bool $usable): void {
    config()->set('cashier.key', $key);
    config()->set('cashier.secret', $secret);

    expect(app(StripeSubscriptionGateway::class)->cardFormKey())->toBe($usable ? $key : null);
})->with([
    'both live' => ['pk_live_a', 'sk_live_a', true],
    'restricted secret' => ['pk_live_a', 'rk_live_a', true],
    'mixed' => ['pk_test_a', 'sk_live_a', false],
    'missing' => [null, 'sk_live_a', false],
    'a secret in the wrong variable' => ['sk_live_a', 'sk_live_a', false],
]);

test('tax numbers are tidied into the form Stripe accepts', function (): void {
    expect(BillingCountries::taxNumber('GB', 'gb 123 4567 89'))->toBe('GB123456789')
        ->and(BillingCountries::taxNumber('GB', 'XI123456789'))->toBe('XI123456789')
        ->and(BillingCountries::taxType('GB', 'XI123456789'))->toBe('eu_vat')
        ->and(BillingCountries::taxNumber('IE', 'ie 1234567ab'))->toBe('IE1234567AB')
        ->and(BillingCountries::taxNumber('GB', ''))->toBe('');
});
