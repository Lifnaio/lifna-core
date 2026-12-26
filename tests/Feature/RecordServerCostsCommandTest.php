<?php

use App\Models\Server;
use App\Models\ServerBillingPeriod;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Billing\Workspaces\WorkspaceOverview;
use App\Services\Infrastructure\ServerCatalogue;
use App\Services\Infrastructure\ServerProviderException;

beforeEach(function (): void {
    $this->owner = User::factory()->create();
    $this->size = [
        'name' => 'cx33', 'label' => 'CX33', 'family' => 'Shared vCPU', 'cores' => 4, 'memory_gb' => 8.0, 'disk_gb' => 80,
        'cost_pence' => ['fsn1' => 700], 'provider_cost' => ['fsn1' => ['minor' => 815, 'currency' => 'EUR']],
        'price_pence' => ['fsn1' => 700], 'cost_breakdown' => [], 'price_breakdown' => [],
    ];
});

function offerSizes(array $sizes): void
{
    test()->partialMock(ServerCatalogue::class, fn ($mock) => $mock->shouldReceive('options')->andReturn(['regions' => [], 'sizes' => $sizes]));
}

function unpricedServer(array $attributes = []): Server
{
    return Server::factory()->create([
        'user_id' => test()->owner->id, 'provider' => 'hetzner', 'provider_server_id' => '4242', 'provider_location' => 'fsn1',
        'provider_server_type' => 'cx33', 'status' => 'active', 'monthly_cost_minor' => null, 'monthly_price_pence' => null, ...$attributes,
    ]);
}

test('without apply it shows the price and changes nothing', function (): void {
    offerSizes([$this->size]);
    $server = unpricedServer();

    $this->artisan('lifna:servers:record-costs')
        ->expectsOutputToContain('costs 8.15 EUR a month')
        ->expectsOutputToContain('Nothing changed')
        ->assertSuccessful();

    expect($server->refresh()->monthly_cost_minor)->toBeNull()
        ->and(ServerBillingPeriod::count())->toBe(0);
});

test('apply records the price, starts billing today and puts the server on the billing page', function (): void {
    $this->travelTo('2026-03-26 12:00:00');
    offerSizes([$this->size]);
    $server = unpricedServer();
    $overview = fn (): array => app(WorkspaceOverview::class)->for(Workspace::findOrFail($server->workspace_id));
    expect($overview()['lifnaServers'])->toBe(0);

    $this->artisan('lifna:servers:record-costs', ['--apply' => true])->assertSuccessful();

    expect($server->refresh())->monthly_cost_minor->toBe(815)->cost_currency->toBe('EUR')->monthly_price_pence->toBe(700)
        ->and(ServerBillingPeriod::sole())->server_id->toBe($server->id)
        ->and(ServerBillingPeriod::sole()->starts_at->toDateString())->toBe('2026-03-26')
        ->and($overview()['lifnaServers'])->toBe(1);

    $this->artisan('lifna:servers:record-costs', ['--apply' => true])->expectsOutputToContain('No servers to price')->assertSuccessful();
    expect(ServerBillingPeriod::count())->toBe(1);
});

test('it leaves alone servers that are pooled, priced, revoked or paid for elsewhere', function (): void {
    offerSizes([$this->size]);
    unpricedServer(['user_id' => null, 'agency_id' => null]);
    unpricedServer(['status' => 'revoked', 'revoked_at' => now()]);
    unpricedServer(['provider' => 'manual', 'provider_server_id' => null]);
    $priced = unpricedServer(['monthly_cost_minor' => 500, 'monthly_price_pence' => 430]);

    $this->artisan('lifna:servers:record-costs', ['--apply' => true])->expectsOutputToContain('No servers to price')->assertSuccessful();

    expect($priced->refresh()->monthly_cost_minor)->toBe(500)
        ->and(Server::whereNotNull('monthly_cost_minor')->count())->toBe(1);
});

test('only the servers named are priced, and an unknown name fails', function (): void {
    offerSizes([$this->size]);
    $named = unpricedServer(['slug' => 'named']);
    $other = unpricedServer(['slug' => 'other']);

    $this->artisan('lifna:servers:record-costs', ['server' => ['named', 'missing'], '--apply' => true])
        ->expectsOutputToContain('missing: not an owned server')
        ->assertFailed();

    expect($named->refresh()->monthly_cost_minor)->toBe(815)
        ->and($other->refresh()->monthly_cost_minor)->toBeNull();
});

test('a server is left unpriced when its size has no price or the provider cannot be reached', function (): void {
    offerSizes([$this->size]);
    $server = unpricedServer(['provider_server_type' => 'cx11']);
    $this->artisan('lifna:servers:record-costs', ['--apply' => true])->expectsOutputToContain('no current price for cx11 in fsn1')->assertFailed();

    $this->partialMock(ServerCatalogue::class, fn ($mock) => $mock->shouldReceive('options')->andThrow(new ServerProviderException('Hetzner is unreachable.')));
    $this->artisan('lifna:servers:record-costs', ['--apply' => true])->expectsOutputToContain('Hetzner is unreachable')->assertFailed();

    expect($server->refresh()->monthly_cost_minor)->toBeNull()
        ->and(ServerBillingPeriod::count())->toBe(0);
});
