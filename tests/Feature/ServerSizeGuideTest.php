<?php

declare(strict_types=1);

use App\Services\Infrastructure\ServerSizeGuide;

function sizeOnSale(string $name, int $cores, float $memory, array $prices): array
{
    return ['name' => $name, 'cores' => $cores, 'memory_gb' => $memory, 'price_pence' => $prices];
}

beforeEach(function (): void {
    $this->guide = new ServerSizeGuide;
    $this->sizes = [
        sizeOnSale('cx23', 2, 4.0, ['fsn1' => 500]),
        sizeOnSale('cpx21', 3, 4.0, ['fsn1' => 900, 'ash' => 1100]),
        sizeOnSale('cx33', 4, 8.0, ['fsn1' => 800]),
        sizeOnSale('cpx41', 8, 16.0, ['fsn1' => 3000, 'ash' => 3300]),
        sizeOnSale('cx43', 8, 16.0, ['fsn1' => 1500]),
    ];
});

test('it recommends the cheapest size that is big enough for what will run on it', function (string $profile, string $size): void {
    expect($this->guide->recommend($this->sizes, 'fsn1', $profile))->toBe($size);
})->with([['small', 'cx23'], ['several', 'cx33'], ['shop', 'cx43']]);

test('it only recommends sizes the region sells', function (): void {
    expect($this->guide->recommend($this->sizes, 'ash', 'small'))->toBe('cpx21')
        ->and($this->guide->recommend($this->sizes, 'ash', 'several'))->toBe('cpx41')
        ->and($this->guide->recommend($this->sizes, 'nowhere', 'small'))->toBeNull();
});

test('when nothing is big enough it recommends the biggest there is, at the lower price', function (): void {
    expect($this->guide->recommend($this->sizes, 'fsn1', 'large'))->toBe('cx43');
});

test('an unknown answer is treated as the smallest', function (): void {
    expect($this->guide->recommend($this->sizes, 'fsn1', 'nonsense'))->toBe('cx23');
});
