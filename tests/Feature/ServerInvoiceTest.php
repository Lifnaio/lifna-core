<?php

declare(strict_types=1);

use App\Models\ExchangeRate;
use App\Models\Server;
use App\Models\ServerInvoice;
use App\Models\User;
use App\Services\Billing\ServerInvoiceService;
use App\Services\Billing\ServerMonthlyPrice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Stripe\StripeClient;

beforeEach(function (): void {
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
    Http::fake(['rates.test/v1/2026-12-01*' => Http::response(['base' => 'EUR', 'date' => '2026-12-01', 'rates' => ['GBP' => 0.86]])]);
    $this->month = CarbonImmutable::parse('2026-11-01');
});

function invoiceFor(User $user): ?ServerInvoice
{
    return app(ServerInvoiceService::class)->build($user, CarbonImmutable::parse('2026-11-01'));
}

test('a full month converts the euro cost and charges cost, fee and VAT', function (): void {
    $user = User::factory()->create();
    $this->travelTo('2026-10-20 09:00');
    Server::factory()->dedicatedFor($user, 45240)->create(['name' => 'Web 1']);
    $this->travelTo('2026-12-01 07:00');

    $invoice = invoiceFor($user);
    $line = $invoice->lines->sole();

    // €452.40 × 0.86 = £389.06, and 15% of that is £58.36.
    expect($line->server_cost_pence)->toBe(38906)
        ->and((float) $line->exchange_rate)->toBe(0.86)
        ->and($line->exchange_rate_date->toDateString())->toBe('2026-12-01')
        ->and($line->management_fee_pence)->toBe(5836)
        ->and($line->minimum_applied)->toBeFalse()
        ->and($line->days_billed)->toBe(30)
        ->and($invoice->subtotal_pence)->toBe(38906 + 5836)
        ->and($invoice->vat_pence)->toBe(7781 + 1167)
        ->and($invoice->total_pence)->toBe(38906 + 5836 + 7781 + 1167)
        ->and(ExchangeRate::where('currency', 'EUR')->value('rate_to_gbp'))->toEqual('0.860000');
});

test('a small server pays the minimum and the line says so', function (): void {
    $user = User::factory()->create();
    $this->travelTo('2026-10-01');
    Server::factory()->dedicatedFor($user, 5000)->create();
    $this->travelTo('2026-12-01');

    $line = invoiceFor($user)->lines->sole();

    expect($line->server_cost_pence)->toBe(4300)
        ->and($line->management_fee_pence)->toBe(2500)
        ->and($line->minimum_applied)->toBeTrue();
});

test('a server added mid-month is charged for the days it ran', function (): void {
    $user = User::factory()->create();
    $this->travelTo('2026-11-16 14:00');
    Server::factory()->dedicatedFor($user, 5000)->create();
    $this->travelTo('2026-12-01');

    $line = invoiceFor($user)->lines->sole();

    expect($line->days_billed)->toBe(15)
        ->and($line->starts_on->toDateString())->toBe('2026-11-16')
        ->and($line->server_cost_pence)->toBe(2150)
        ->and($line->management_fee_pence)->toBe(1250)
        ->and($line->minimum_applied)->toBeTrue();
});

test('a server removed mid-month is charged up to the day before it went', function (): void {
    $user = User::factory()->create();
    $this->travelTo('2026-10-01');
    $server = Server::factory()->dedicatedFor($user, 5000)->create(['name' => 'Old box']);
    $this->travelTo('2026-11-11 10:00');
    $server->delete();
    $this->travelTo('2026-12-01');

    $line = invoiceFor($user)->lines->sole();

    expect($line->days_billed)->toBe(10)
        ->and($line->server_name)->toBe('Old box')
        ->and($line->ends_on->toDateString())->toBe('2026-11-10')
        ->and($line->management_fee_pence)->toBe(833);
});

test('a resize splits the month into two lines at each price', function (): void {
    $user = User::factory()->create();
    $this->travelTo('2026-10-01');
    $server = Server::factory()->dedicatedFor($user, 5000)->create();
    $this->travelTo('2026-11-21 03:00');
    $server->update(['provider_server_type' => 'cx52', 'monthly_cost_minor' => 45240]);
    $this->travelTo('2026-12-01');

    $lines = invoiceFor($user)->lines->sortBy('starts_on')->values();

    expect($lines)->toHaveCount(2)
        ->and($lines[0]->days_billed)->toBe(20)
        ->and($lines[0]->server_type)->toBe('cx42')
        ->and($lines[0]->management_fee_pence)->toBe(1667)
        ->and($lines[1]->days_billed)->toBe(10)
        ->and($lines[1]->server_type)->toBe('cx52')
        ->and($lines[1]->management_fee_pence)->toBe(1945);
});

test('24/7 cover is added at partner cost plus margin from the day it is turned on', function (): void {
    $user = User::factory()->create();
    $this->travelTo('2026-10-01');
    $server = Server::factory()->dedicatedFor($user, 5000)->create();
    $this->travelTo('2026-11-16');
    $server->update(['cover_enabled' => true]);
    $this->travelTo('2026-12-01');

    $invoice = invoiceFor($user);
    $withCover = $invoice->lines->firstWhere('cover_pence', '>', 0);

    expect($invoice->lines)->toHaveCount(2)
        ->and($withCover->cover_pence)->toBe(7000)
        ->and((float) $withCover->cover_margin_percent)->toBe(40.0)
        ->and($invoice->cover_pence)->toBe(7000);
});

test('24/7 cover is not charged while it is not offered, even on a server that still has it', function (): void {
    config(['lifna.server_billing.cover_offered' => false]);
    $user = User::factory()->create();
    $this->travelTo('2026-10-01');
    $server = Server::factory()->dedicatedFor($user, 5000)->create(['cover_enabled' => true]);
    $this->travelTo('2026-12-01');

    $invoice = invoiceFor($user);
    $withCover = app(ServerMonthlyPrice::class)->pence($server->refresh());
    $server->update(['cover_enabled' => false]);

    expect($invoice->cover_pence)->toBe(0)
        ->and($invoice->lines->sole()->cover_partner_cost_pence)->toBeNull()
        ->and($withCover)->toBe(app(ServerMonthlyPrice::class)->pence($server->refresh()));
});

test('negotiated terms on the customer replace the defaults', function (): void {
    $user = User::factory()->create(['management_fee_percent' => 10, 'management_fee_minimum_pence' => 2000, 'cover_margin_percent' => 20]);
    $this->travelTo('2026-10-01');
    Server::factory()->dedicatedFor($user, 45240)->create(['cover_enabled' => true]);
    $this->travelTo('2026-12-01');

    $line = invoiceFor($user)->lines->sole();

    expect($line->management_fee_pence)->toBe(3891)
        ->and($line->cover_pence)->toBe(12000)
        ->and((float) $line->management_percent)->toBe(10.0);
});

test('a customer\'s own server is listed but only the fee is charged', function (): void {
    $user = User::factory()->create();
    $this->travelTo('2026-10-01');
    Server::factory()->dedicatedFor($user, 20000)->create(['provider' => 'manual', 'cost_currency' => 'GBP']);
    $this->travelTo('2026-12-01');

    $invoice = invoiceFor($user);
    $line = $invoice->lines->sole();

    expect($line->server_cost_pence)->toBe(20000)
        ->and($line->cost_passed_through)->toBeFalse()
        ->and((float) $line->exchange_rate)->toBe(1.0)
        ->and($invoice->subtotal_pence)->toBe(3000)
        ->and($invoice->total_pence)->toBe(3600);
});

test('servers not yet built, or with no cost, are not billed', function (): void {
    $user = User::factory()->create();
    $this->travelTo('2026-10-01');
    Server::factory()->dedicatedFor($user)->create(['provider_server_id' => null]);
    Server::factory()->create(['user_id' => $user->id]);
    $this->travelTo('2026-12-01');

    expect(invoiceFor($user))->toBeNull();
});

test('the monthly command sends each invoice to Stripe with VAT as a tax rate', function (): void {
    $user = User::factory()->create(['stripe_id' => 'cus_123']);
    $this->travelTo('2026-10-01');
    Server::factory()->dedicatedFor($user, 5000)->create(['name' => 'Web 1', 'cover_enabled' => true]);
    $this->travelTo('2026-12-01 07:00');

    $calls = new ArrayObject;
    $stripe = Mockery::mock(StripeClient::class);
    $stripe->invoices = new class($calls)
    {
        public function __construct(private ArrayObject $calls) {}

        public function create(array $params): stdClass
        {
            $this->calls[] = ['invoices.create', $params];

            return (object) ['id' => 'in_1'];
        }

        public function finalizeInvoice(string $id, array $params): stdClass
        {
            $this->calls[] = ['invoices.finalize', $id];

            return (object) ['id' => $id];
        }
    };
    $stripe->invoiceItems = new class($calls)
    {
        public function __construct(private ArrayObject $calls) {}

        public function create(array $params): stdClass
        {
            $this->calls[] = ['items.create', $params];

            return (object) ['id' => 'ii_' . count($this->calls)];
        }
    };
    $stripe->taxRates = new class($calls)
    {
        public function __construct(private ArrayObject $calls) {}

        public function all(array $params): stdClass
        {
            return (object) ['data' => []];
        }

        public function create(array $params): stdClass
        {
            $this->calls[] = ['taxRates.create', $params];

            return (object) ['id' => 'txr_vat'];
        }
    };
    app()->instance(StripeClient::class, $stripe);

    $this->artisan('lifna:invoice-servers')->assertSuccessful();

    $items = array_values(array_filter($calls->getArrayCopy(), fn (array $call): bool => $call[0] === 'items.create'));
    $invoice = ServerInvoice::sole();

    expect($invoice->status)->toBe('sent')
        ->and($invoice->stripe_invoice_id)->toBe('in_1')
        ->and(array_map(fn (array $call): int => $call[1]['amount'], $items))->toBe([4300, 2500, 14000])
        ->and($items[1][1]['description'])->toBe('Web 1: Lifna fee (£25.00 minimum)')
        ->and($items[2][1]['description'])->toContain('24/7 cover')
        ->and($calls[0])->toBe(['taxRates.create', ['display_name' => 'VAT', 'percentage' => 20.0, 'inclusive' => false, 'country' => 'GB', 'jurisdiction' => 'GB']])
        ->and($calls[1][1]['default_tax_rates'])->toBe(['txr_vat'])
        ->and($invoice->vat_pence)->toBe(860 + 500 + 2800);

    // A rerun leaves the sent invoice alone.
    $this->artisan('lifna:invoice-servers')->assertSuccessful();
    expect(array_filter($calls->getArrayCopy(), fn (array $call): bool => $call[0] === 'invoices.create'))->toHaveCount(1);
});

test('no VAT is charged unless Lifna is set to charge it', function (?string $mode): void {
    config(['lifna.plans.tax_mode' => $mode]);
    $user = User::factory()->create();
    $this->travelTo('2026-10-01');
    Server::factory()->dedicatedFor($user, 5000)->create();
    $this->travelTo('2026-12-01');

    $invoice = invoiceFor($user);

    expect((float) $invoice->vat_percent)->toBe(0.0)
        ->and($invoice->vat_pence)->toBe(0)
        ->and($invoice->total_pence)->toBe($invoice->subtotal_pence);
})->with(['not registered' => 'none', 'not decided' => null]);
