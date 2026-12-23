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
