<?php

declare(strict_types=1);

use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Services\UsageService;
use App\Services\WorkspacePlans;
use App\Services\WorkspaceSpendService;

test('workspace plans are Starter, Team and Agency with prices still to confirm', function (): void {
    $plans = config('lifna.plans');

    expect($plans['prices_confirmed'])->toBeFalse()
        ->and(array_keys($plans['tiers']))->toBe(['starter', 'team', 'agency'])
        ->and(array_column($plans['tiers'], 'production_sites'))->toBe([1, 5, 20]);
});

test('an unconfirmed price is never shown and no plan can be bought', function (): void {
    config()->set('lifna.plans.tiers.team.stripe_price_id', 'price_test_team');
    $tiers = app(WorkspacePlans::class)->tiers();

    expect(array_column($tiers, 'price_label'))->each->toBe('Price to be confirmed')
        ->and(array_column($tiers, 'purchasable'))->each->toBeFalse();
});

test('confirmed prices show, and only plans with a Stripe price can be bought', function (): void {
    config()->set('lifna.plans.prices_confirmed', true);
    config()->set('lifna.plans.tiers.team.stripe_price_id', 'price_test_team');
    $tiers = collect(app(WorkspacePlans::class)->tiers())->keyBy('key');

    expect($tiers['starter']['price_label'])->toBe('£9 a month')
        ->and($tiers['team']['purchasable'])->toBeTrue()
        ->and($tiers['starter']['purchasable'])->toBeFalse();
});

test('the recommended plan is the smallest that covers the production sites', function (int $sites, ?string $plan): void {
    expect(app(WorkspacePlans::class)->recommendedFor($sites)['key'] ?? null)->toBe($plan);
})->with([[0, 'starter'], [1, 'starter'], [2, 'team'], [5, 'team'], [6, 'agency'], [20, 'agency'], [21, null]]);

test('billing shows the new plans without prices and keeps the current subscription as it is', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('workspace.billing'))
        ->assertOk()
        ->assertSee('data-workspace-plans', false)
        ->assertSee('Starter')
        ->assertSee('Team')
        ->assertSee('Agency')
        ->assertSee('Price to be confirmed')
        ->assertSee('Servers are paid separately')
        ->assertSee('No Lifna plan charge')
        ->assertDontSee('Live, per site')
        ->assertDontSee('your current subscription')
        ->assertDontSee('£9 a month')
        ->assertDontSee('£19')
        ->assertDontSee('£49');
});

test('a customer still on the per-site plan sees it, and that it stays until they choose', function (): void {
    $user = User::factory()->create();
    Site::factory()->for($user)->create(['billing_status' => 'active']);

    $this->actingAs($user)->get(route('workspace.billing'))
        ->assertOk()
        ->assertSee('Current plan: Live, per site')
        ->assertSee('1 × £25.00')
        ->assertSee('Nothing changes on your current subscription')
        ->assertDontSee('No Lifna plan charge');
});

test('a site on its owner\'s server has no trial, no allowance and no usage limit', function (): void {
    config()->set('lifna.usage_limits.visits', 1);
    config()->set('lifna.storage.included_mb', 1);
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'pool' => 'dedicated']);
    $own = Site::factory()->for($user)->create(['billing_status' => 'server', 'hosting' => 'dedicated', 'server_id' => $server->id]);
    $legacy = Site::factory()->for($user)->create(['billing_status' => 'active']);

    $record = app(UsageService::class)->collectUsage($own);
    expect($record->over_limit)->toBeFalse()
        ->and($record->hasAnyWarning())->toBeFalse()
        ->and(app(UsageService::class)->collectUsage($legacy)->over_limit)->toBeTrue();

    $rows = app(WorkspaceSpendService::class)->summarise($user->sites()->get())['rows']->keyBy(fn (array $row): string => $row['site']->slug);
    expect($rows[$own->slug]['visitor_allowance'])->toBeNull()
        ->and($rows[$legacy->slug]['visitor_allowance'])->toBe(1);
});
