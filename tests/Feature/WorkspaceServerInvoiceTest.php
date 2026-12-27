<?php

declare(strict_types=1);

use App\Models\Server;
use App\Models\ServerInvoice;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Billing\ServerInvoiceService;
use App\Services\Billing\Workspaces\SubscriptionGateway;
use App\Services\Billing\Workspaces\WorkspaceSubscriptions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Stripe\StripeClient;
use Tests\Support\FakeSubscriptionGateway;

beforeEach(function (): void {
    config([
        'lifna.exchange_rates_url' => 'https://rates.test/v1',
        'lifna.plans.billing_enabled' => true, 'lifna.plans.prices_confirmed' => true, 'lifna.plans.tax_mode' => 'vat_rate',
        'lifna.plans.tiers.professional.stripe_price_id' => 'price_professional',
        'lifna.server_billing' => ['management_percent' => 15, 'management_minimum_pence' => 2500, 'cover_margin_percent' => 40, 'cover_partner_cost_pence' => 10000, 'vat_percent' => 20],
    ]);
    Http::fake(['rates.test/*' => Http::response(['base' => 'EUR', 'date' => '2026-12-01', 'rates' => ['GBP' => 1.0]])]);
    $this->gateway = new FakeSubscriptionGateway;
    app()->instance(SubscriptionGateway::class, $this->gateway);
    $this->month = CarbonImmutable::parse('2026-11-01');
    $this->user = User::factory()->create();
    $this->workspace = Workspace::forUser($this->user);
});

function serverFrom(string $date, User $user): Server
{
    test()->travelTo($date);
    config(['lifna.plans.billing_enabled' => false]);
    $server = Server::factory()->dedicatedFor($user, 5000)->create();
    config(['lifna.plans.billing_enabled' => true]);

    return $server;
}

test('a workspace with a plan pays what the server costs, with no management fee', function (): void {
    serverFrom('2026-10-01', $this->user);
    $this->workspace->update(['stripe_id' => 'cus_ws']);
    app(WorkspaceSubscriptions::class)->sync($this->gateway->put('sub_1', []));
    $this->travelTo('2026-12-01');

    $service = app(ServerInvoiceService::class);
    $invoices = collect($service->payers($this->user, $this->month))
        ->map(fn (?Workspace $payer): ?ServerInvoice => $service->build($this->user, $this->month, $payer))
        ->filter(fn (?ServerInvoice $invoice): bool => $invoice instanceof ServerInvoice && $invoice->lines->isNotEmpty());
    $line = $invoices->sole()->lines->sole();

    expect($invoices->sole()->workspace_id)->toBe($this->workspace->id)
        ->and($line->server_cost_pence)->toBe(5000)
        ->and($line->management_fee_pence)->toBe(0);
});

test('a customer without a workspace plan is invoiced as before', function (): void {
    serverFrom('2026-10-01', $this->user);
    config(['lifna.plans.billing_enabled' => false]);
    $this->travelTo('2026-12-01');
    $line = app(ServerInvoiceService::class)->build($this->user, $this->month)?->lines->sole();

    expect($line?->management_fee_pence)->toBe(2500);
});

test('a server is never invoiced twice for one month when its customer starts a plan', function (): void {
    serverFrom('2026-10-01', $this->user);
    config(['lifna.plans.billing_enabled' => false]);
    $this->travelTo('2026-12-01');
    $this->artisan('lifna:invoice-servers', ['--month' => '2026-11', '--draft' => true])->assertSuccessful();
    config(['lifna.plans.billing_enabled' => true]);
    $this->workspace->update(['stripe_id' => 'cus_ws']);
    app(WorkspaceSubscriptions::class)->sync($this->gateway->put('sub_1', []));
    $this->artisan('lifna:invoice-servers', ['--month' => '2026-11', '--draft' => true]);

    expect(ServerInvoice::query()->withCount('lines')->get()->sum('lines_count'))->toBe(1);
});

test('a server is charged from the day it is created during a trial, to the card the trial took', function (?string $portalCard, ?string $charged): void {
    $this->workspace->update(['stripe_id' => 'cus_ws']);
    $this->travelTo('2026-11-16 10:00');
    app(WorkspaceSubscriptions::class)->sync($this->gateway->put('sub_1', ['status' => 'trialing', 'trialEndsAt' => now()->addDays(14)]));
    Server::factory()->dedicatedFor($this->user, 5000)->create(['workspace_id' => $this->workspace->id]);
    $this->travelTo('2026-12-01');
    app()->instance(StripeClient::class, new StripeClient('sk_test_x'));
    $http = new class($portalCard) implements ClientInterface
    {
        /** @var array<string, array<string, mixed>> */
        public array $sent = [];

        public function __construct(private readonly ?string $portalCard) {}

        public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1')
        {
            $path = (string) parse_url($absUrl, PHP_URL_PATH);
            $this->sent["{$method} {$path}"] = $params;

            return [json_encode(match ($path) {
                '/v1/customers/cus_ws' => ['id' => 'cus_ws', 'object' => 'customer', 'invoice_settings' => ['default_payment_method' => $this->portalCard]],
                '/v1/subscriptions/sub_1' => ['id' => 'sub_1', 'object' => 'subscription', 'default_payment_method' => 'pm_trial'],
                '/v1/tax_rates' => ['object' => 'list', 'data' => [['id' => 'txr_1', 'object' => 'tax_rate', 'display_name' => 'VAT', 'inclusive' => false, 'percentage' => 20]]],
                default => ['id' => 'in_1', 'object' => 'invoice'],
            }), 200, []];
        }
    };
    ApiRequestor::setHttpClient($http);

    try {
        $this->artisan('lifna:invoice-servers', ['--month' => '2026-11'])->assertSuccessful();
    } finally {
        ApiRequestor::setHttpClient(null);
    }

    $invoice = ServerInvoice::sole();
    expect($invoice->status)->toBe('sent')
        ->and($invoice->subtotal_pence)->toBe(2500)
        ->and($invoice->lines->sole()->days_billed)->toBe(15)
        ->and($http->sent['post /v1/invoices']['customer'])->toBe('cus_ws')
        ->and($http->sent['post /v1/invoices']['default_payment_method'] ?? null)->toBe($charged);
})->with([
    'the card from checkout' => [null, 'pm_trial'],
    'a newer card from the portal' => ['pm_portal', null],
]);
