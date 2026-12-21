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
