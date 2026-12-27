<?php

use App\Models\Agency;
use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Services\MockSiteProvisioningService;
use App\Services\PodJobRunner;
use App\Services\PodJobService;
use App\Services\PodPlacementService;
use App\Services\RoutingSiteProvisioningService;

beforeEach(function (): void {
    config(['lifna.pod.enabled' => true]);
});

function placementPod(array $attributes = []): Server
{
    return Server::factory()->create(array_merge([
        'status' => 'active',
        'capabilities' => ['environment.ensure@1', 'environment.health@1'],
    ], $attributes));
}

function placeableEnvironment(string $type = 'production', array $siteAttributes = []): Environment
{
    $site = Site::factory()->create(array_merge(['db_driver' => 'sqlite'], $siteAttributes));

    return Environment::factory()->for($site)->create(['type' => $type, 'server_id' => null, 'server_path' => null]);
}

test('production environments go to production pods and previews to preview pods', function (): void {
    $production = placementPod(['pool' => 'production']);
    $preview = placementPod(['pool' => 'preview']);
    $placement = app(PodPlacementService::class);

    expect($placement->choose(placeableEnvironment('production'))?->id)->toBe($production->id)
        ->and($placement->choose(placeableEnvironment('development'))?->id)->toBe($preview->id)
        ->and($placement->choose(placeableEnvironment('preview'))?->id)->toBe($preview->id);
});

test('a role-specific pod is preferred over an any-environment pod, then the emptier one', function (): void {
    placementPod(['pool' => 'shared']);
    $busy = placementPod(['pool' => 'production']);
    Environment::factory()->for(Site::factory())->create(['server_id' => $busy->id]);
    $empty = placementPod(['pool' => 'production']);

    expect(app(PodPlacementService::class)->choose(placeableEnvironment())?->id)->toBe($empty->id);
});

test('an any-environment pod takes work when no role-specific pod exists', function (): void {
    $shared = placementPod(['pool' => 'shared']);

    expect(app(PodPlacementService::class)->choose(placeableEnvironment('preview'))?->id)->toBe($shared->id);
});

test('pods that are not ready, cannot run environments or belong to another customer are skipped', function (): void {
    placementPod(['pool' => 'production', 'status' => 'pending']);
    placementPod(['pool' => 'production', 'status' => 'degraded']);
    placementPod(['pool' => 'production', 'capabilities' => ['environment.health@1']]);
    placementPod(['pool' => 'production', 'agency_id' => Agency::factory()->create()->id]);
    placementPod(['pool' => 'preview']);

    expect(app(PodPlacementService::class)->choose(placeableEnvironment()))->toBeNull();
});

test('a dedicated site goes only to the server its owner picked', function (): void {
    $agency = Agency::factory()->create();
    placementPod(['pool' => 'production']);
    $own = placementPod(['pool' => 'shared', 'agency_id' => $agency->id]);

    expect(app(PodPlacementService::class)->choose(placeableEnvironment('production', ['agency_id' => $agency->id, 'hosting' => 'dedicated', 'server_id' => $own->id]))?->id)->toBe($own->id)
        ->and(app(PodPlacementService::class)->choose(placeableEnvironment('preview', ['agency_id' => $agency->id, 'hosting' => 'dedicated', 'server_id' => $own->id]))?->id)->toBe($own->id);

    $own->update(['status' => 'offline']);
    expect(app(PodPlacementService::class)->choose(placeableEnvironment('production', ['agency_id' => $agency->id, 'hosting' => 'dedicated', 'server_id' => $own->id])))->toBeNull();
});

test('a shared site never lands on a customer\'s own server', function (): void {
    $agency = Agency::factory()->create();
    placementPod(['pool' => 'shared', 'agency_id' => $agency->id]);
    $shared = placementPod(['pool' => 'production']);

    expect(app(PodPlacementService::class)->choose(placeableEnvironment('production', ['agency_id' => $agency->id]))?->id)->toBe($shared->id)
        ->and(app(PodPlacementService::class)->choose(placeableEnvironment('preview', ['agency_id' => $agency->id])))->toBeNull();
});

test('sites pods cannot host yet stay on the core host', function (): void {
    placementPod(['pool' => 'production']);

    expect(app(PodPlacementService::class)->choose(placeableEnvironment('production', ['db_driver' => 'mariadb'])))->toBeNull()
        ->and(app(PodPlacementService::class)->choose(placeableEnvironment('production', ['type' => 'github', 'git_remote_url' => 'https://github.com/a/b.git'])))->toBeNull();
});

test('nothing is placed while pods are turned off', function (): void {
    placementPod(['pool' => 'production']);
    config(['lifna.pod.enabled' => false]);

    expect(app(PodPlacementService::class)->choose(placeableEnvironment()))->toBeNull();
});

test('creating a new environment places it on the chosen pod; an existing one stays put', function (): void {
    $pod = placementPod(['pool' => 'production']);
    $runner = new class(app(PodJobService::class)) extends PodJobRunner
    {
        public array $operations = [];

        public function run(Server $server, string $operation, array $params, ?Environment $environment = null, int $timeoutSeconds = 600, bool $idempotent = true, int $operationVersion = 1): array
        {
            $this->operations[] = $operation;

            return ['success' => true, 'result' => ['docroot' => '/var/www/html/web'], 'error' => null, 'job' => new App\Models\PodJob];
        }
    };
    app()->instance(PodJobRunner::class, $runner);
    $provisioner = RoutingSiteProvisioningService::wrap(new MockSiteProvisioningService);

    $fresh = placeableEnvironment();
    expect($provisioner->createEnvironment($fresh->site, $fresh))->toBeTrue()
        ->and($fresh->fresh()->server_id)->toBe($pod->id)
        ->and($runner->operations)->toBe(['environment.ensure']);

    $existing = placeableEnvironment();
    $existing->update(['server_path' => 'lifna-x-main-1-data']);
    $provisioner->createEnvironment($existing->site, $existing);
    expect($existing->fresh()->server_id)->toBeNull()
        ->and($runner->operations)->toHaveCount(1);
});

test('a pooled server handed to the owner of the sites on it keeps taking their new environments, and nobody else\'s', function (): void {
    $env = placeableEnvironment('preview');
    $adopted = placementPod(['pool' => 'shared', 'user_id' => $env->site->user_id]);
    $placement = app(PodPlacementService::class);

    expect($placement->choose($env)?->id)->toBe($adopted->id)
        ->and($placement->choose(placeableEnvironment('preview')))->toBeNull();
});

test('an owner\'s only server takes their previews and security updates whatever its pooled role was', function (): void {
    $preview = placeableEnvironment('preview');
    $own = placementPod(['pool' => 'production', 'user_id' => $preview->site->user_id]);
    $update = Environment::factory()->for($preview->site)->create(['type' => 'update', 'slug' => 'security-1', 'server_id' => null, 'server_path' => null]);
    $placement = app(PodPlacementService::class);

    expect($placement->choose($preview)?->id)->toBe($own->id)
        ->and($placement->choose($update)?->id)->toBe($own->id)
        // Lifna's own production servers still never take a preview.
        ->and($placement->choose(placeableEnvironment('preview')))->toBeNull();

    $previews = placementPod(['pool' => 'preview', 'user_id' => $preview->site->user_id]);
    expect($placement->choose($preview)?->id)->toBe($previews->id);
});
