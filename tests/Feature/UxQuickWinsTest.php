<?php

use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;

test('new test and preview environments deploy on push while production waits for approval', function (): void {
    $site = Site::factory()->create();

    $production = Environment::factory()->create(['site_id' => $site->id, 'type' => 'production']);
    $develop = Environment::factory()->create(['site_id' => $site->id, 'type' => 'development', 'slug' => 'develop']);
    $preview = Environment::factory()->create(['site_id' => $site->id, 'type' => 'preview', 'slug' => 'pr-1']);
    $pinned = Environment::factory()->create(['site_id' => $site->id, 'type' => 'development', 'slug' => 'qa', 'deploy_mode' => 'manual']);

    expect($production->fresh()->deploy_mode)->toBe('manual')
        ->and($develop->fresh()->deploy_mode)->toBe('auto')
        ->and($preview->fresh()->deploy_mode)->toBe('auto')
        ->and($pinned->fresh()->deploy_mode)->toBe('manual');
});

test('a dedicated site without a server gets a plain-English error', function (): void {
    config(['lifna.pod.enabled' => true]);
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('sites.store'), [
        'name' => 'Acme Shop', 'slug' => 'acme-shop', 'type' => 'new', 'hosting' => 'dedicated',
    ])->assertSessionHasErrors(['server_id' => 'Pick one of your servers for this site, or order one first.']);
});

test('servers that cannot take a new site say why', function (): void {
    $ordered = Server::factory()->make(['status' => 'pending', 'user_id' => 1, 'provider' => 'hetzner', 'ordered_at' => now(), 'provider_server_id' => null]);
    $creating = Server::factory()->make(['status' => 'pending', 'provider' => 'hetzner', 'provider_server_id' => '42']);
    $oldAgent = Server::factory()->make(['status' => 'active', 'provider' => 'hetzner', 'capabilities' => []]);
    $ready = Server::factory()->make(['status' => 'active', 'provider' => 'hetzner', 'capabilities' => ['environment.ensure@1']]);

    expect($ordered->newSiteBlocker())->toContain('confirming your order')
        ->and($creating->newSiteBlocker())->toContain('Being set up')
        ->and($oldAgent->newSiteBlocker())->toContain('Updating its Pod agent')
        ->and($ready->newSiteBlocker())->toBeNull();
});

test('server usage leaves out figures the agent has not reported', function (): void {
    expect(Server::factory()->make(['capacity' => ['cpu_cores' => 4]])->usageSummary())->toBeNull()
        ->and(Server::factory()->make(['capacity' => ['memory_bytes' => 100, 'memory_used_bytes' => 40]])->usageSummary())->toBe('Memory 40%')
        ->and(Server::factory()->make(['capacity' => [
            'memory_bytes' => 100, 'memory_used_bytes' => 40, 'disk_bytes' => 200, 'disk_used_bytes' => 50,
        ]])->usageSummary())->toBe('Memory 40% · Disk 25%');
});

test('a brand-new account is welcomed rather than welcomed back', function (): void {
    $user = User::factory()->create(['name' => 'Sam Newcustomer']);

    $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertSee('Welcome, Sam')->assertDontSee('Welcome back');

    Site::factory()->create(['user_id' => $user->id]);
    $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertSee('Welcome back, Sam');
});
