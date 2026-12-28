<?php

use App\Models\Agency;
use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Services\Infrastructure\PodHostService;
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

test('where connecting is offered, it makes the server the customer\'s and shows a one-time install command', function (): void {
    config(['lifna.dedicated.customer_providers' => ['hetzner', 'manual']]);
    $this->actingAs($this->user)->post(route('servers.store'), ['pool' => 'shared', 'owner' => 'me'])
        ->assertRedirect(route('servers.index'))
        ->assertSessionHas('install_command', fn (string $command): bool => str_contains($command, "'--token' 'lpe_"));

    $server = Server::where('name', 'server-1')->sole();
    expect($server->user_id)->toBe($this->user->id)
        ->and($server->agency_id)->toBeNull()
        ->and($server->provider)->toBe('manual');
});

test('an agency owner can connect a server for the whole agency, others cannot', function (): void {
    config(['lifna.dedicated.customer_providers' => ['hetzner', 'manual']]);
    $agency = Agency::factory()->create(['owner_id' => $this->user->id]);
    $this->actingAs($this->user)->post(route('servers.store'), ['pool' => 'production', 'owner' => 'agency']);
    expect(Server::where('name', 'server-1')->sole()->agency_id)->toBe($agency->id);

    $this->actingAs(User::factory()->create())->post(route('servers.store'), ['pool' => 'shared', 'owner' => 'agency'])
        ->assertSessionHasErrors('owner');
    expect(Server::count())->toBe(1);
});

test('customers are refused every provider except Hetzner, whatever the form sends', function (array $order): void {
    config(['lifna.digitalocean.api_token' => 'do-test-token']);
    Agency::factory()->create(['owner_id' => $this->user->id]);

    $this->actingAs($this->user)->post(route('servers.store'), ['pool' => 'shared', ...$order])
        ->assertSessionHasErrors(['provider' => 'New servers can only be created at Hetzner Cloud.'])
        ->assertSessionMissing('install_command');

    expect(Server::count())->toBe(0);
})->with([
    'connecting their own' => [['provider' => 'manual']],
    'connecting one for an agency' => [['provider' => 'manual', 'owner' => 'agency']],
    'DigitalOcean' => [['provider' => 'digitalocean', 'server_type' => 's-4vcpu-8gb', 'location' => 'lon1']],
    'no provider named' => [[]],
]);

test('a server connected or ordered elsewhere before stays listed, with its own page and a way to remove it', function (string $provider, string $label): void {
    $server = Server::factory()->create(['name' => 'older-box', 'user_id' => $this->user->id, 'provider' => $provider, 'status' => 'active', 'capabilities' => ['environment.ensure@1']]);

    $this->actingAs($this->user)->get(route('servers.index'))->assertOk()->assertSee('older-box')->assertSee($label);
    $this->get(route('servers.show', $server))->assertOk()->assertSee('older-box');
    $this->get(route('sites.create'))->assertOk()->assertSee('data-server-option="' . $server->slug . '"', false);
})->with([['manual', 'Connected by you'], ['digitalocean', 'DigitalOcean']]);

test('customers can only disconnect their own empty servers', function (): void {
    $other = Server::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->actingAs($this->user)->delete(route('servers.destroy', $other))->assertNotFound();
    $shared = Server::factory()->create();
    $this->actingAs($this->user)->delete(route('servers.destroy', $shared))->assertNotFound();

    $mine = Server::factory()->create(['user_id' => $this->user->id, 'provider' => 'manual']);
    $this->actingAs($this->user)->delete(route('servers.destroy', $mine))->assertSessionHas('success');
    expect($mine->fresh()->isRevoked())->toBeTrue();
});

test('a server at a provider is only deleted once its name is typed', function (): void {
    $hosts = $this->spy(PodHostService::class);
    $server = Server::factory()->create(['name' => 'acme-01', 'user_id' => $this->user->id, 'provider' => 'hetzner', 'provider_server_id' => '7', 'status' => 'active']);
    $this->actingAs($this->user)->get(route('servers.index'))->assertOk()->assertSee('data-confirm-name="acme-01"', false);

    $this->delete(route('servers.destroy', $server))->assertSessionHasErrors('confirm_name');
    $this->delete(route('servers.destroy', $server), ['confirm_name' => 'acme-02'])->assertSessionHasErrors('confirm_name');
    $hosts->shouldNotHaveReceived('destroy');

    $this->delete(route('servers.destroy', $server), ['confirm_name' => 'acme-01'])->assertSessionHas('success');
    $hosts->shouldHaveReceived('destroy')->once();
});

test('disconnecting your own machine does not ask for its name', function (): void {
    Server::factory()->create(['name' => 'office-box', 'user_id' => $this->user->id, 'provider' => 'manual', 'status' => 'active']);

    $this->actingAs($this->user)->get(route('servers.index'))->assertOk()->assertSee('office-box')->assertDontSee('data-confirm-name', false);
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
