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

test('it suggests how many servers and what size for the websites someone has', function (int $sites, string $kind, bool $staging, int $servers, float $memory): void {
    $suggestion = $this->guide->suggest($this->guide->steps([], ''), $sites, $kind, $staging);

    expect($suggestion['servers'])->toBe($servers)->and($suggestion['step']['memory_gb'])->toBe($memory);
})->with([
    [1, 'small', false, 1, 4.0], [5, 'small', false, 1, 8.0], [5, 'small', true, 1, 16.0], [12, 'small', false, 1, 16.0], [20, 'small', false, 2, 16.0],
    [20, 'small', true, 2, 32.0], [1, 'busy', true, 1, 8.0], [4, 'busy', false, 1, 32.0], [1, 'shop', true, 1, 16.0], [3, 'shop', false, 2, 32.0],
]);

test('its steps are the sizes on sale at their own cost, without what nothing on sale is big enough for', function (): void {
    $sizes = array_map(fn (array $size): array => [...$size, 'disk_gb' => 40, 'cost_pence' => $size['price_pence']], $this->sizes);

    expect(array_column($this->guide->steps($sizes, 'fsn1'), 'cost_pence'))->toBe([500, 800, 1500])
        ->and($this->guide->steps($sizes, 'nowhere'))->toBe([]);
});
