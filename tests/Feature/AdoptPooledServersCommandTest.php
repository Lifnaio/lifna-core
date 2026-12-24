<?php

use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;

test('a dry run changes nothing', function (): void {
    $owner = User::factory()->create(['email' => 'owner@example.test']);
    $server = Server::factory()->create(['user_id' => null, 'agency_id' => null, 'pool' => 'shared', 'provider' => 'manual']);

    $this->artisan('lifna:servers:adopt-pooled', ['owner' => 'owner@example.test'])->assertSuccessful();

    expect($server->refresh()->user_id)->toBeNull();
});

test('pooled servers running only the owner\'s sites become theirs, and the sites stay put', function (): void {
    $owner = User::factory()->create(['email' => 'owner@example.test']);
    $server = Server::factory()->create(['user_id' => null, 'agency_id' => null, 'pool' => 'shared', 'provider' => 'manual']);
    $site = Site::factory()->for($owner)->create(['hosting' => 'shared']);
    Environment::factory()->for($site)->create(['server_id' => $server->id]);

    $this->artisan('lifna:servers:adopt-pooled', ['owner' => 'owner@example.test', '--apply' => true])->assertSuccessful();

    expect($server->refresh()->user_id)->toBe($owner->id)
        ->and($site->refresh()->hosting)->toBe('shared')
        ->and(Environment::where('site_id', $site->id)->value('server_id'))->toBe($server->id);
});

test('a pooled server that runs another account\'s site is left alone', function (): void {
    User::factory()->create(['email' => 'owner@example.test']);
    $server = Server::factory()->create(['user_id' => null, 'agency_id' => null, 'pool' => 'shared', 'provider' => 'manual']);
    $site = Site::factory()->for(User::factory())->create();
    Environment::factory()->for($site)->create(['server_id' => $server->id]);

    $this->artisan('lifna:servers:adopt-pooled', ['owner' => 'owner@example.test', '--apply' => true])->assertFailed();

    expect($server->refresh()->user_id)->toBeNull();
});

test('the control plane host and servers that already have an owner are not touched', function (): void {
    User::factory()->create(['email' => 'owner@example.test']);
    $local = Server::factory()->create(['user_id' => null, 'agency_id' => null, 'provider' => 'local']);
    $other = User::factory()->create();
    $owned = Server::factory()->create(['user_id' => $other->id]);

    $this->artisan('lifna:servers:adopt-pooled', ['owner' => 'owner@example.test', '--apply' => true])->assertSuccessful();

    expect($local->refresh()->user_id)->toBeNull()->and($owned->refresh()->user_id)->toBe($other->id);
});

test('after adoption the servers page lists the pooled sites under the server, not as Lifna-managed', function (): void {
    config(['lifna.pod.enabled' => true]);
    $owner = User::factory()->create(['email' => 'owner@example.test', 'account_type' => 'customer']);
    $server = Server::factory()->create(['user_id' => $owner->id, 'agency_id' => null, 'pool' => 'shared', 'provider' => 'hetzner', 'status' => 'active']);
    $site = Site::factory()->for($owner)->create(['hosting' => 'shared']);
    Environment::factory()->for($site)->create(['server_id' => $server->id]);

    $this->actingAs($owner)->get(route('servers.index'))
        ->assertOk()
        ->assertSee($server->name)
        ->assertDontSee('data-shared-sites', false);
});

test('the billing estimate includes the same server price as the servers page', function (): void {
    config(['lifna.pod.enabled' => true]);
    $owner = User::factory()->create(['email' => 'owner@example.test', 'account_type' => 'customer']);
    $server = Server::factory()->create(['user_id' => $owner->id, 'agency_id' => null, 'pool' => 'shared', 'provider' => 'hetzner', 'status' => 'active', 'monthly_price_pence' => 3279]);
    $site = Site::factory()->for($owner)->create(['hosting' => 'shared', 'server_id' => null]);
    Environment::factory()->for($site)->create(['server_id' => $server->id]);

    $this->actingAs($owner)->get(route('servers.index'))->assertSee('£32.79');
    $this->get(route('workspace.usage'))->assertOk()->assertSee("{$server->name}, server billed by Lifna")->assertSee('£32.79');
});

test('a pooled server named in except stays pooled', function (): void {
    $owner = User::factory()->create(['email' => 'owner@example.test']);
    $kept = Server::factory()->create(['user_id' => null, 'agency_id' => null, 'slug' => 'going-away', 'provider' => 'manual']);
    $given = Server::factory()->create(['user_id' => null, 'agency_id' => null, 'slug' => 'staying', 'provider' => 'manual']);

    $this->artisan('lifna:servers:adopt-pooled', ['owner' => 'owner@example.test', '--except' => ['going-away'], '--apply' => true])->assertSuccessful();

    expect($kept->refresh()->user_id)->toBeNull()
        ->and($given->refresh()->user_id)->toBe($owner->id);
});

test('the dry run says whether owning each server would start invoices', function (): void {
    User::factory()->create(['email' => 'owner@example.test']);
    Server::factory()->create(['user_id' => null, 'agency_id' => null, 'provider' => 'hetzner', 'provider_server_id' => '123', 'monthly_cost_minor' => 1549, 'cost_currency' => 'EUR']);
    Server::factory()->create(['user_id' => null, 'agency_id' => null, 'provider' => 'manual', 'provider_server_id' => null, 'monthly_cost_minor' => null]);

    $this->artisan('lifna:servers:adopt-pooled', ['owner' => 'owner@example.test'])
        ->expectsOutputToContain('it is invoiced monthly: its cost of 15.49 EUR')
        ->expectsOutputToContain('it is not invoiced')
        ->assertSuccessful();
});
