<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;

test('the cache gives back arrays and plain values but never rebuilds an object', function (): void {
    Cache::put('plain', ['size' => 'cx43', 'price' => 12.5, 'when' => null]);
    Cache::put('object', User::factory()->make());

    expect(Cache::get('plain'))->toBe(['size' => 'cx43', 'price' => 12.5, 'when' => null])
        ->and(Cache::get('object'))->not->toBeInstanceOf(User::class);
});

test('cached entries keep their names across framework upgrades', function (): void {
    expect(config('cache.prefix'))->toContain('_cache_');
});

test('the payment page Lifna never uses is not served, and Stripe can still post its webhook', function (): void {
    $this->get('/stripe/payment/pi_example?redirect=https://example.com')->assertNotFound();
    expect(Route::has('cashier.payment'))->toBeFalse()
        ->and(route('cashier.webhook', absolute: false))->toBe('/stripe/webhook');

    $this->postJson('/stripe/webhook', ['type' => 'invoice.example', 'data' => ['object' => []]])->assertOk();
});
