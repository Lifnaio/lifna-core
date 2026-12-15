<?php

use App\Models\Agency;
use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Services\PodJobService;
use App\Services\PodPlacementService;

beforeEach(function (): void {
    config([
        'lifna.pod.enabled' => true,
        'lifna.pod.core_url' => 'https://app.lifna.test',
        'lifna.pod.agent_version' => 'v0.1.0',
    ]);
    $this->user = User::factory()->create();
});

test('customers see only their own servers', function (): void {
    Server::factory()->create(['name' => 'Mine', 'user_id' => $this->user->id]);
    Server::factory()->create(['name' => 'Someone else', 'user_id' => User::factory()->create()->id]);
    Server::factory()->create(['name' => 'Lifna shared']);

    $this->actingAs($this->user)->get(route('servers.index'))
        ->assertOk()->assertSee('Mine')->assertDontSee('Someone else')->assertDontSee('Lifna shared');
});

test('connecting a server makes it the customer\'s and shows a one-time install command', function (): void {
    $this->actingAs($this->user)->post(route('servers.store'), ['name' => 'My box', 'pool' => 'shared', 'owner' => 'me'])
        ->assertRedirect(route('servers.index'))
        ->assertSessionHas('install_command', fn (string $command): bool => str_contains($command, "'--token' 'lpe_"));

    $server = Server::where('name', 'My box')->sole();
    expect($server->user_id)->toBe($this->user->id)
        ->and($server->agency_id)->toBeNull()
        ->and($server->provider)->toBe('manual');
});

test('an agency owner can connect a server for the whole agency, others cannot', function (): void {
    $agency = Agency::factory()->create(['owner_id' => $this->user->id]);
    $this->actingAs($this->user)->post(route('servers.store'), ['name' => 'Agency box', 'pool' => 'production', 'owner' => 'agency']);
    expect(Server::where('name', 'Agency box')->sole()->agency_id)->toBe($agency->id);

    $this->actingAs(User::factory()->create())->post(route('servers.store'), ['name' => 'Sneaky', 'pool' => 'shared', 'owner' => 'agency'])
        ->assertSessionHasErrors('owner');
    expect(Server::where('name', 'Sneaky')->exists())->toBeFalse();
});

test('customers can only disconnect their own empty servers', function (): void {
    $other = Server::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->actingAs($this->user)->delete(route('servers.destroy', $other))->assertNotFound();
    $shared = Server::factory()->create();
    $this->actingAs($this->user)->delete(route('servers.destroy', $shared))->assertNotFound();

    $mine = Server::factory()->create(['user_id' => $this->user->id, 'provider' => 'manual']);
    $this->actingAs($this->user)->delete(route('servers.destroy', $mine))->assertSessionHas('success');
    expect($mine->fresh()->isRevoked())->toBeTrue();
});

test('the page is closed while pods are off', function (): void {
    config(['lifna.pod.enabled' => false]);

    $this->actingAs($this->user)->get(route('servers.index'))->assertOk()->assertSee('Coming soon');
    $this->actingAs($this->user)->post(route('servers.store'), ['name' => 'x', 'pool' => 'shared', 'owner' => 'me'])->assertNotFound();
});

test('a customer\'s own server runs only the sites they put on it', function (): void {
    $mine = Server::factory()->create(['pool' => 'shared', 'status' => 'active', 'user_id' => $this->user->id, 'capabilities' => ['environment.ensure@1', 'environment.health@1']]);
    $sharedPod = Server::factory()->create(['pool' => 'production', 'status' => 'active', 'capabilities' => ['environment.ensure@1']]);

    $own = Environment::factory()->for(Site::factory()->create(['user_id' => $this->user->id, 'db_driver' => 'sqlite', 'hosting' => 'dedicated', 'server_id' => $mine->id]))->create(['type' => 'production', 'server_path' => null]);
    $ownShared = Environment::factory()->for(Site::factory()->create(['user_id' => $this->user->id, 'db_driver' => 'sqlite']))->create(['type' => 'production', 'server_path' => null]);
    expect(app(PodPlacementService::class)->choose($ownShared)?->id)->toBe($sharedPod->id);

    $theirs = Environment::factory()->for(Site::factory()->create(['db_driver' => 'sqlite']))->create(['type' => 'preview', 'server_path' => null]);

    expect(app(PodPlacementService::class)->choose($own)?->id)->toBe($mine->id)
        ->and(app(PodPlacementService::class)->choose($theirs))->toBeNull();

    $theirs->update(['server_id' => $mine->id]);
    expect(fn () => app(PodJobService::class)->dispatch($mine, 'environment.health', [], $theirs))
        ->toThrow(InvalidArgumentException::class, 'dedicated to another customer');
});
