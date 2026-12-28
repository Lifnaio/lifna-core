<?php

use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;

test('a server page shows health, capacity for the whole server, then the sites it runs', function (): void {
    config(['lifna.pod.enabled' => true]);
    $user = User::factory()->create();
    $server = Server::factory()->create([
        'name' => 'fernhill-01',
        'user_id' => $user->id,
        'status' => 'active',
        'capacity' => ['memory_bytes' => 100, 'memory_used_bytes' => 40, 'disk_bytes' => 200, 'disk_used_bytes' => 50],
    ]);
    $site = Site::factory()->for($user)->create(['name' => 'Fernhill Dental', 'slug' => 'fernhill']);
    Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'name' => 'main', 'server_id' => $server->id]);

    $this->actingAs($user)
        ->get(route('servers.show', $server))
        ->assertOk()
        ->assertSeeInOrder(['data-server-health', 'data-server-capacity', 'data-server-sites'], false)
        ->assertSee('For the whole server')
        ->assertSee('Is the server healthy?')
        ->assertSee('40%')
        ->assertSee('Disk used')
        ->assertSee('Sites on this server')
        ->assertSee('Fernhill Dental')
        ->assertSee(route('environments.show', ['fernhill', 'main']), false);

    $this->actingAs($user)->get(route('servers.index'))->assertOk()->assertSee(route('servers.show', $server), false);
});

test('the servers list shows each server with its sites, use and cost, and counts sites on shared hosting', function (): void {
    config(['lifna.pod.enabled' => true]);
    $user = User::factory()->create();
    $server = Server::factory()->create([
        'name' => 'fernhill-01',
        'user_id' => $user->id,
        'status' => 'active',
        'reboot_required' => true,
        'provider' => 'hetzner',
        'monthly_price_pence' => 5900,
        'capacity' => ['memory_bytes' => 100, 'memory_used_bytes' => 61, 'disk_bytes' => 100, 'disk_used_bytes' => 43],
    ]);
    $site = Site::factory()->for($user)->create(['name' => 'Fernhill Dental', 'hosting' => 'dedicated', 'server_id' => $server->id]);
    Environment::factory()->for($site)->create(['type' => 'production', 'server_id' => $server->id]);
    Environment::factory()->for($site)->create(['type' => 'development', 'slug' => 'develop', 'name' => 'develop', 'server_id' => $server->id]);
    Site::factory()->for($user)->create(['hosting' => 'shared']);

    $this->actingAs($user)
        ->get(route('servers.index'))
        ->assertOk()
        ->assertSee('Restart needed')
        ->assertSee('1 site · 2 environments')
        ->assertSee('61%')
        ->assertSee('43%')
        ->assertSee('£59.00 / month')
        ->assertSee('1 site also runs on Lifna’s own servers', false);

    // The same price wherever the server is shown.
    $this->actingAs($user)->get(route('servers.show', $server))->assertOk()->assertSee('£59.00 / month');
    $this->actingAs($user)->get(route('sites.create'))->assertOk()->assertSee('£59.00 a month, shared by every site on it');
});

test('a server page offers a new site on that server, and the new site form picks it', function (): void {
    config(['lifna.pod.enabled' => true]);
    $user = User::factory()->create();
    $server = Server::factory()->create(['name' => 'fernhill-01', 'user_id' => $user->id, 'status' => 'active', 'capabilities' => ['environment.ensure@1']]);
    Server::factory()->create(['name' => 'fernhill-02', 'user_id' => $user->id, 'status' => 'active', 'capabilities' => ['environment.ensure@1']]);

    $this->actingAs($user)
        ->get(route('servers.show', $server))
        ->assertOk()
        ->assertSee(route('sites.create', ['server' => $server->id]));

    $form = $this->actingAs($user)->get(route('sites.create', ['server' => $server->id]))->assertOk()->getContent();
    expect(preg_match('/name="server_id" value="' . $server->id . '"[^>]*checked/s', (string) $form))->toBe(1);
});

test('a server page is hidden from people who do not own the server', function (): void {
    config(['lifna.pod.enabled' => true]);
    $server = Server::factory()->create(['user_id' => User::factory()->create()->id, 'status' => 'active']);

    $this->actingAs(User::factory()->create())->get(route('servers.show', $server))->assertNotFound();
});

test('the server page counts sites and environments separately', function (): void {
    config(['lifna.pod.enabled' => true]);
    $user = User::factory()->create();
    $server = Server::factory()->create(['name' => 'fernhill-01', 'user_id' => $user->id, 'status' => 'active']);
    $site = Site::factory()->for($user)->create(['name' => 'Fernhill Dental', 'hosting' => 'dedicated', 'server_id' => $server->id]);
    Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'status' => 'active', 'server_id' => $server->id]);
    Environment::factory()->for($site)->create(['type' => 'development', 'slug' => 'develop', 'status' => 'active', 'server_id' => $server->id]);

    $this->actingAs($user)->get(route('servers.show', $server))
        ->assertOk()
        ->assertSee('1 site')
        ->assertSee('2 of 2 environments running')
        ->assertDontSee('2 running');
});

test('a server that is online and needs a restart reads the same on every page', function (): void {
    config()->set('lifna.pod.enabled', true);
    $user = User::factory()->create();
    $server = Server::factory()->create([
        'user_id' => $user->id, 'status' => 'active', 'reboot_required' => true, 'last_heartbeat_at' => now(), 'capabilities' => ['environment.ensure@1'],
    ]);

    foreach ([route('servers.index'), route('sites.create'), route('servers.show', $server)] as $url) {
        $this->actingAs($user)->get($url)->assertOk()->assertSee('Online')->assertSeeInOrder(['Online', 'estart needed']);
    }

    // An unreachable server says so. The waiting restart is not the news.
    $server->update(['status' => 'offline']);
    $this->actingAs($user)->get(route('servers.index'))->assertSee('Offline')->assertDontSee('Restart needed');
});

test('a new site on a server is offered the address it will really get', function (): void {
    config(['lifna.pod.enabled' => true, 'lifna.domain' => 'platform.test', 'lifna.pod.domain' => 'sites.test']);

    $this->actingAs(User::factory()->create())->get(route('sites.create'))->assertOk()
        ->assertSee('your-site.sites.test')
        ->assertDontSee('your-site.platform.test')
        ->assertDontSee('data-new-site-steps', false);
});
