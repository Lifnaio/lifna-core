<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Billing\FeeTerms;
use App\Services\Billing\ServerFeeCalculator;

beforeEach(function (): void {
    $this->calculator = new ServerFeeCalculator;
    $this->terms = new FeeTerms(15, 2500, 40);
});

test('a server below the threshold pays the minimum fee', function (): void {
    expect($this->calculator->managementFee(5000, $this->terms))
        ->toBe(['fee_pence' => 2500, 'minimum_applied' => true]);
});

test('a server above the threshold pays 15% of its cost', function (): void {
    expect($this->calculator->managementFee(38900, $this->terms))
        ->toBe(['fee_pence' => 5835, 'minimum_applied' => false]);
});

test('a server at exactly £166.67 pays £25 without the minimum applying', function (): void {
    expect($this->calculator->managementFee(16667, $this->terms))
        ->toBe(['fee_pence' => 2500, 'minimum_applied' => false]);
});

test('a server a penny under the threshold pays the minimum', function (): void {
    expect($this->calculator->managementFee(16666, $this->terms))
        ->toBe(['fee_pence' => 2500, 'minimum_applied' => true]);
});

test('24/7 cover is the partner cost plus the margin', function (): void {
    expect($this->calculator->coverAddon(10000, $this->terms))->toBe(14000)
        ->and($this->calculator->coverAddon(3333, $this->terms))->toBe(4666);
});

test('fees are pro-rated by the days a server was billable', function (): void {
    expect($this->calculator->prorate(5835, 15, 30))->toBe(2918)
        ->and($this->calculator->prorate(2500, 10, 31))->toBe(806)
        ->and($this->calculator->prorate(2500, 31, 31))->toBe(2500)
        ->and($this->calculator->prorate(2500, 0, 31))->toBe(0);
});

test('a euro cost is converted to pence at the given rate', function (): void {
    expect($this->calculator->toGbpPence(45240, 'EUR', 0.8599))->toBe(38902)
        ->and($this->calculator->toGbpPence(45240, 'eur', 0.8599))->toBe(38902)
        ->and($this->calculator->toGbpPence(38900, 'GBP', 0.5))->toBe(38900);
});

test('a converted euro cost goes through the fee calculation in pounds', function (): void {
    $gbp = $this->calculator->toGbpPence(5000, 'EUR', 0.86);

    expect($gbp)->toBe(4300)
        ->and($this->calculator->managementFee($gbp, $this->terms)['minimum_applied'])->toBeTrue();
});

test('a customer with negotiated terms gets them, and the global ones otherwise', function (): void {
    config(['lifna.server_billing' => ['management_percent' => 15, 'management_minimum_pence' => 2500, 'cover_margin_percent' => 40]]);

    $negotiated = User::factory()->create(['management_fee_percent' => 12.5, 'management_fee_minimum_pence' => null, 'cover_margin_percent' => 25]);
    $standard = User::factory()->create();

    expect(FeeTerms::for($negotiated))->toEqual(new FeeTerms(12.5, 2500, 25))
        ->and(FeeTerms::for($standard))->toEqual(new FeeTerms(15, 2500, 40));
});
