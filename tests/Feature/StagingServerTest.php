<?php

declare(strict_types=1);

use App\Jobs\MoveEnvironmentJob;
use App\Jobs\ProvisionSiteJob;
use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Infrastructure\PodHostService;
use App\Services\PodPlacementService;
use App\Services\ServerTransferService;
use App\Services\StagingServerService;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

const STAGING_CAPABILITIES = ['environment.ensure@1', 'git.fetch@1', 'database.ensure@1', 'environment.exec@1', 'environment.drush@1', 'environment.backup@1', 'environment.restore@1'];

beforeEach(function (): void {
    Notification::fake();
    config([
        'lifna.pod.enabled' => true,
        'lifna.backup.enabled' => true,
        'lifna.backup.encryption_key' => base64_encode(random_bytes(32)),
        'lifna.backup_offsite.disk' => 's3',
        'filesystems.disks.s3.driver' => 's3',
        'filesystems.disks.s3.bucket' => 'test',
        'filesystems.disks.s3.key' => 'test',
        'filesystems.disks.s3.secret' => 'test',
        'filesystems.disks.s3.region' => 'test',
    ]);
    $this->owner = User::factory()->create();
    $this->live = stagingTestServer($this->owner, 'server-1');
    $this->spare = stagingTestServer($this->owner, 'server-2');
    $this->site = Site::factory()->for($this->owner)->create([
        'type' => 'github', 'git_provider' => 'github', 'git_remote_url' => 'https://github.com/acme/orchard.git', 'db_driver' => 'mariadb',
        'hosting' => 'dedicated', 'server_id' => $this->live->id, 'status' => 'active', 'billing_status' => 'server',
    ]);
});

function stagingTestServer(User $owner, string $name, array $attributes = []): Server
{
    return Server::factory()->create(['name' => $name, 'slug' => $name . '-' . $owner->id, 'pool' => 'shared', 'status' => 'active', 'provider' => 'hetzner', 'user_id' => $owner->id,
        'workspace_id' => Workspace::forUser($owner)->id, 'capabilities' => STAGING_CAPABILITIES, ...$attributes]);
}

function stagingTestEnvironment(Site $site, string $type, ?Server $server = null): Environment
{
    return Environment::factory()->for($site)->create(['type' => $type, 'name' => ucfirst($type), 'slug' => $type, 'status' => 'active', 'server_id' => $server?->id, 'server_path' => $server instanceof Server ? '/srv/' . $type : null]);
}

test('only the live site goes on the live server once a staging server is chosen', function (): void {
    $this->site->update(['staging_server_id' => $this->spare->id]);
    $placement = app(PodPlacementService::class);

    expect($placement->choose(stagingTestEnvironment($this->site, 'production'))?->id)->toBe($this->live->id);
    foreach (['development', 'preview', 'update'] as $type) {
        expect($placement->choose(stagingTestEnvironment($this->site, $type))?->id)->toBe($this->spare->id);
    }
});

test('a staging server that is offline is not swapped for the live one', function (): void {
    $this->site->update(['staging_server_id' => $this->spare->id]);
    $this->spare->update(['status' => 'offline']);

    expect(app(PodPlacementService::class)->choose(stagingTestEnvironment($this->site, 'preview')))->toBeNull();
});

test('choosing a staging server moves the test copies already there and never the live site', function (): void {
    Queue::fake();
    $production = stagingTestEnvironment($this->site, 'production', $this->live);
    $development = stagingTestEnvironment($this->site, 'development', $this->live);
    stagingTestEnvironment($this->site, 'update', $this->live);

    $this->actingAs($this->owner)->patch(route('sites.staging-server.update', $this->site->slug), ['staging_server_id' => $this->spare->id, 'move_existing' => '1'])
        ->assertSessionHasNoErrors()->assertSessionMissing('error');

    expect($this->site->fresh()->staging_server_id)->toBe($this->spare->id)
        ->and($this->site->actions()->where('type', 'staging_server')->value('status'))->toBe('success');
    Queue::assertPushed(MoveEnvironmentJob::class, 1);
    expect($development->actions()->where('type', 'move')->exists())->toBeTrue()->and($production->actions()->where('type', 'move')->exists())->toBeFalse();
});

test('existing copies stay put when that is asked for, and going back moves them to the live server', function (): void {
    Queue::fake();
    stagingTestEnvironment($this->site, 'development', $this->live);
    $this->actingAs($this->owner)->patch(route('sites.staging-server.update', $this->site->slug), ['staging_server_id' => $this->spare->id, 'move_existing' => '0']);
    Queue::assertNothingPushed();
    $this->get(route('sites.settings', [$this->site->slug, 'tab' => 'plan']))->assertOk()->assertSee('Not on the chosen server yet: Development.');

    $this->site->environments()->update(['server_id' => $this->spare->id]);
    $this->patch(route('sites.staging-server.update', $this->site->slug), ['staging_server_id' => '', 'move_existing' => '1'])->assertSessionHasNoErrors();
    expect($this->site->fresh()->staging_server_id)->toBeNull();
    Queue::assertPushed(MoveEnvironmentJob::class, 1);
});

test('a copy that cannot move is named with the reason', function (): void {
    Queue::fake();
    stagingTestEnvironment($this->site, 'development', $this->live)->update(['status' => 'paused']);

    $this->actingAs($this->owner)->patch(route('sites.staging-server.update', $this->site->slug), ['staging_server_id' => $this->spare->id, 'move_existing' => '1'])
        ->assertSessionHas('error', fn (string $message): bool => str_contains($message, 'Development stayed where it is'));
});

test('staging cannot go on someone else’s server, one kept for live sites or one that is not ready', function (): void {
    $others = stagingTestServer(User::factory()->create(), 'server-1');
    $liveOnly = stagingTestServer($this->owner, 'server-3', ['pool' => 'production']);
    $pending = stagingTestServer($this->owner, 'server-4', ['status' => 'pending']);

    foreach ([$others, $liveOnly, $pending, $this->live] as $server) {
        $this->actingAs($this->owner)->patch(route('sites.staging-server.update', $this->site->slug), ['staging_server_id' => $server->id])
            ->assertSessionHasErrors('staging_server_id');
    }
    expect($this->site->fresh()->staging_server_id)->toBeNull();

    $this->actingAs(User::factory()->create())->patch(route('sites.staging-server.update', $this->site->slug), ['staging_server_id' => $this->spare->id])->assertForbidden();
});

test('a new site can start with its staging on a second server', function (): void {
    Queue::fake();
    $this->actingAs($this->owner)->get(route('sites.create'))->assertOk()->assertSee('data-staging-server', false);
    $form = ['starter' => 'drupal/cms', 'name' => 'Harbour', 'slug' => 'harbour-test', 'server_id' => $this->live->id];

    $this->post(route('sites.store'), [...$form, 'staging_server_id' => stagingTestServer(User::factory()->create(), 'server-1')->id])->assertSessionHasErrors('staging_server_id');
    $this->post(route('sites.store'), [...$form, 'staging_server_id' => $this->spare->id])->assertSessionHasNoErrors();
    expect(Site::where('slug', 'harbour-test')->firstOrFail()->staging_server_id)->toBe($this->spare->id);

    $this->post(route('sites.store'), [...$form, 'slug' => 'harbour-two', 'staging_server_id' => $this->live->id])->assertSessionHasNoErrors();
    expect(Site::where('slug', 'harbour-two')->firstOrFail()->staging_server_id)->toBeNull();
    Queue::assertPushed(ProvisionSiteJob::class, 2);
});

test('removing the staging server puts new copies back with the live site', function (): void {
    $this->site->update(['staging_server_id' => $this->spare->id]);
    $this->spare->update(['provider' => 'manual']);
    app(PodHostService::class)->destroy($this->spare);

    expect($this->site->fresh()->staging_server_id)->toBeNull();
});

test('a staging server does not stay with a site whose owner no longer has it', function (): void {
    $this->site->update(['staging_server_id' => $this->spare->id]);
    $buyer = User::factory()->create();
    $transfers = app(ServerTransferService::class);
    [$offer] = $transfers->offer($this->live, $this->owner, $buyer->email);
    $transfers->accept($offer, $buyer, Workspace::forUser($buyer));

    expect($this->site->fresh())->user_id->toBe($buyer->id)->staging_server_id->toBeNull();
});

test('the site page says where staging runs', function (): void {
    stagingTestEnvironment($this->site, 'production', $this->live);
    $this->actingAs($this->owner)->get(route('sites.show', $this->site->slug))->assertOk()->assertSee('on the same server');
    $this->site->update(['staging_server_id' => $this->spare->id]);
    $this->get(route('sites.show', $this->site->slug))->assertOk()->assertSeeInOrder(['Staging and previews:', 'server-2']);
    expect(app(StagingServerService::class)->choices($this->site->fresh(), $this->owner)->modelKeys())->toBe([$this->spare->id]);
});
