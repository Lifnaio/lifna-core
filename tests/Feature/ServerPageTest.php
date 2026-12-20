<?php

use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;

test('a server page shows health, capacity for the whole server, then the sites it runs', function (): void {
    config(['lifna.pod.enabled' => true]);
    $user = User::factory()->create();
    $server = Server::factory()->create([
        'name' => 'northgate-01',
        'user_id' => $user->id,
        'status' => 'active',
        'capacity' => ['memory_bytes' => 100, 'memory_used_bytes' => 40, 'disk_bytes' => 200, 'disk_used_bytes' => 50],
    ]);
    $site = Site::factory()->for($user)->create(['name' => 'Northgate Dental', 'slug' => 'northgate']);
    Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'name' => 'main', 'server_id' => $server->id]);

    $this->actingAs($user)
        ->get(route('servers.show', $server))
        ->assertOk()
        ->assertSeeInOrder(['data-server-health', 'data-server-capacity', 'data-server-sites'], false)
        ->assertSee('Figures are for the whole server')
        ->assertSee('aria-valuenow="40"', false)
        ->assertSee('aria-valuenow="25"', false)
        ->assertSee('Northgate Dental')
        ->assertSee(route('environments.show', ['northgate', 'main']), false);

    $this->actingAs($user)->get(route('servers.index'))->assertOk()->assertSee(route('servers.show', $server), false);
});

test('a server page is hidden from people who do not own the server', function (): void {
    config(['lifna.pod.enabled' => true]);
    $server = Server::factory()->create(['user_id' => User::factory()->create()->id, 'status' => 'active']);

    $this->actingAs(User::factory()->create())->get(route('servers.show', $server))->assertNotFound();
});
