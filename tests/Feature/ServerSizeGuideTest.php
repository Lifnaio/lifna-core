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

test('it suggests how many servers and what size for what someone runs', function (int $sites, string $kind, int $visits, array $services, bool $staging, int $servers, float $memory): void {
    $suggestion = $this->guide->suggest($this->guide->steps([], ''), $sites, $this->guide->need($kind, $visits, services: $services, staging: $staging));

    expect($suggestion['servers'])->toBe($servers)->and($suggestion['step']['memory_gb'])->toBe($memory);
})->with([
    [1, 'small', 10000, [], false, 1, 4.0],
    [5, 'small', 10000, [], false, 1, 8.0],
    [5, 'small', 10000, [], true, 1, 8.0],
    [12, 'small', 10000, [], false, 1, 16.0],
    [20, 'small', 10000, [], false, 2, 16.0],
    [5, 'small', 10000, ['valkey', 'meilisearch'], false, 1, 16.0],
    [1, 'small', 1000000, [], false, 1, 4.0],
    [1, 'shop', 50000, [], false, 1, 8.0],
    [1, 'shop', 500000, [], false, 1, 32.0],
    [4, 'busy', 100000, ['valkey'], false, 1, 8.0],
    [3, 'shop', 250000, [], false, 1, 32.0],
    [20, 'small', 10000, ['valkey', 'meilisearch', 'rabbitmq', 'worker'], true, 3, 32.0],
]);

test('big files need more disk, and a server that runs out of it takes fewer sites', function (): void {
    $sizes = [[...sizeOnSale('cx33', 4, 8.0, ['fsn1' => 800]), 'disk_gb' => 80, 'cost_pence' => ['fsn1' => 800]]];
    $steps = $this->guide->steps($sizes, 'fsn1');

    expect($this->guide->suggest($steps, 5, $this->guide->need('small'))['servers'])->toBe(1)
        ->and($this->guide->suggest($steps, 5, $this->guide->need('small', filesGb: 25))['servers'])->toBe(3);
});

test('a site too busy for any size has none suggested', function (): void {
    expect($this->guide->suggest($this->guide->steps([], ''), 1, $this->guide->need('shop', 1_000_000)))->toMatchArray(['servers' => 1, 'step' => null]);
});

test('the calculator’s own tests use the figures the page is given', function (): void {
    $fixture = json_decode((string) file_get_contents(base_path('tests/js/fixtures/size-guide.json')), true);

    expect($fixture)->toEqual($this->guide->forBrowser($this->guide->steps([], '')));
});

test('its steps are the sizes on sale at their own cost, without what nothing on sale is big enough for', function (): void {
    $sizes = array_map(fn (array $size): array => [...$size, 'disk_gb' => 40, 'cost_pence' => $size['price_pence']], $this->sizes);

    expect(array_column($this->guide->steps($sizes, 'fsn1'), 'cost_pence'))->toBe([500, 800, 1500])
        ->and($this->guide->steps($sizes, 'nowhere'))->toBe([]);
});
