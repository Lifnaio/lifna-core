<?php

declare(strict_types=1);

use App\Models\User;
use App\Models\Workspace;
use Stripe\Exception\InvalidRequestException;
use Stripe\StripeClient;

beforeEach(function (): void {
    $lookup = new class
    {
        public function retrieve(string $id): stdClass
        {
            return str_contains($id, 'live') ? (object) ['id' => $id] : throw InvalidRequestException::factory('No such object', 404, null, null, null, 'resource_missing');
        }
    };
    $stripe = Mockery::mock(StripeClient::class);
    $stripe->customers = $stripe->prices = $stripe->products = $lookup;
    app()->instance(StripeClient::class, $stripe);
    config()->set('cashier.secret', 'sk_live_x');

    $this->old = User::factory()->create(['stripe_id' => 'cus_test', 'pm_last_four' => '4242']);
    $this->old->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_test', 'stripe_status' => 'active', 'stripe_price' => 'price_test']);
    $this->real = User::factory()->create(['stripe_id' => 'cus_live_1']);
    $this->workspace = Workspace::forUser($this->old);
    $this->workspace->update(['stripe_id' => 'cus_test_ws']);
    $this->workspace->subscriptions()->create(['plan_key' => 'starter', 'price_pence' => 1500, 'currency' => 'GBP', 'servers' => 1, 'status' => 'active', 'stripe_subscription_id' => 'sub_test_ws']);
});

test('it lists what Stripe does not know and changes nothing', function (): void {
    config()->set('lifna.live_plan_stripe_price_id', 'price_test');

    $this->artisan('lifna:stripe:forget-unknown')
        ->expectsOutputToContain('customer cus_test, 1 saved subscriptions')
        ->expectsOutputToContain('LIFNA_LIVE_PLAN_STRIPE_PRICE_ID=price_test is not a price')
        ->expectsOutputToContain('2 to clear. Nothing has changed.')
        ->assertSuccessful();

    expect($this->old->refresh()->stripe_id)->toBe('cus_test')->and($this->workspace->subscriptions()->count())->toBe(1);
});

test('applying it clears only those, so they can pay again', function (): void {
    $this->artisan('lifna:stripe:forget-unknown', ['--apply' => true])->assertSuccessful();

    expect($this->old->refresh()->stripe_id)->toBeNull()
        ->and($this->old->pm_last_four)->toBeNull()
        ->and($this->old->subscribed('default'))->toBeFalse()
        ->and($this->real->refresh()->stripe_id)->toBe('cus_live_1')
        ->and($this->workspace->refresh()->stripe_id)->toBeNull()
        ->and($this->workspace->subscriptions()->count())->toBe(0);
});

test('it refuses to clear anything with test keys', function (): void {
    config()->set('cashier.secret', 'sk_test_x');

    $this->artisan('lifna:stripe:forget-unknown', ['--apply' => true])->assertFailed();

    expect($this->old->refresh()->stripe_id)->toBe('cus_test');
});
