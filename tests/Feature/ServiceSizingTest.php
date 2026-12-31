<?php

use App\Enums\ResourcePreset;
use App\Models\Action;
use App\Models\Environment;
use App\Models\PodJob;
use App\Models\Server;
use App\Models\Site;
use App\Models\SiteResource;
use App\Models\User;
use App\Services\EnvironmentMemoryService;
use App\Services\PodJobRunner;
use App\Services\PodJobService;
use App\Services\PodSiteProvisioningService;

beforeEach(function (): void {
    config(['lifna.pod.enabled' => true, 'lifna.pod.environment_memory' => '2g', 'lifna.pod.size_services_on' => 'all']);
    $this->runner = new class(app(PodJobService::class)) extends PodJobRunner
    {
        public array $calls = [];

        public array $refuse = [];

        public function run(Server $server, string $operation, array $params, ?Environment $environment = null, int $timeoutSeconds = 600, bool $idempotent = true, int $operationVersion = 1): array
        {
            $this->calls[] = [$operation, $params];
            $ok = ! in_array($params['site'] ?? null, $this->refuse, true);

            return ['success' => $ok, 'result' => [], 'error' => $ok ? null : 'in use', 'job' => new PodJob(['job_id' => 'test'])];
        }
    };
    app()->instance(PodJobRunner::class, $this->runner);
    $this->server = Server::factory()->create([
        'slug' => 'atlas-1', 'provider' => 'hetzner', 'last_heartbeat_at' => now(),
        'capabilities' => ['environment.ensure@1', 'database.ensure@1', EnvironmentMemoryService::CAPABILITY, EnvironmentMemoryService::SERVICES_CAPABILITY],
        'capacity' => ['memory_bytes' => 15.4 * 1024 ** 3, 'disk_bytes' => 76 * 1024 ** 3],
    ]);
});

function sizedSite(string $slug, ResourcePreset $preset = ResourcePreset::Balanced, string $type = 'production', array $site = []): Environment
{
    $site = Site::where('slug', $slug)->first()
        ?? Site::factory()->create(['slug' => $slug, 'db_driver' => 'mariadb', 'redis_enabled' => true, 'resource_preset' => $preset, 'server_id' => test()->server->id, ...$site]);

    return Environment::factory()->for($site)->create(['slug' => $type === 'production' ? 'main' : 'staging', 'type' => $type, 'server_id' => test()->server->id])->fresh();
}

function syncSizes(): void
{
    app(EnvironmentMemoryService::class)->sync(test()->server->fresh());
}

/** @return array{int|null, int, int, int} web cap, database, cache and CPU weight */
function sizesOf(Environment $env): array
{
    $row = SiteResource::where('site_id', $env->site_id)->firstOrFail();

    return [$env->fresh()->memory_cap_mb, $row->database_mb, $row->cache_mb, $row->database_cpu_shares];
}

function mostPromisedMb(): int
{
    $services = SiteResource::all()->sum(fn (SiteResource $row): float => 768 + ($row->database_mb - 128 + $row->cache_mb - 256) / 0.8);

    return (int) (1024 + $services + Environment::all()->sum(fn (Environment $env): int => $env->memory_cap_mb ?? 2048));
}

test('a site alone on a server splits the spare memory the way its preset says', function (ResourcePreset $preset, array $expected): void {
    $live = sizedSite('acme', $preset);
    sizedSite('acme', type: 'development');

    syncSizes();

    // 15,769 MB, less 1,024 for the system, 768 for the services and 2,048 for each environment, leaves 9,881.
    expect(sizesOf($live))->toBe($expected)->and(mostPromisedMb())->toBeLessThanOrEqual(15769);
})->with([
    'balanced' => [ResourcePreset::Balanced, [6912, 3200, 1024, 2048]],
    'database' => [ResourcePreset::Database, [4352, 5248, 1024, 4096]],
    'web' => [ResourcePreset::Web, [8960, 1664, 1024, 1024]],
]);

test('one site\'s preset never changes what its neighbours have', function (ResourcePreset $preset): void {
    $acme = sizedSite('acme');
    $atlas = sizedSite('atlas');
    syncSizes();
    $before = sizesOf($atlas);

    $acme->site->update(['resource_preset' => $preset]);
    $this->runner->calls = [];
    syncSizes();

    expect(sizesOf($atlas))->toBe($before)
        ->and(collect($this->runner->calls)->pluck('1.site')->unique()->all())->toBe(['acme'])
        ->and(sizesOf($acme)[3])->toBe($before[3])
        ->and(sizesOf($acme))->not->toBe($before)
        ->and(mostPromisedMb())->toBeLessThanOrEqual(15769);
})->with([[ResourcePreset::Database], [ResourcePreset::Web]]);

test('what is promised always fits, however many sites share the server', function (int $sites, bool $spare): void {
    foreach (range(1, $sites) as $i) {
        sizedSite("shop-{$i}", ResourcePreset::cases()[$i % 3]);
    }
    syncSizes();

    $sizes = SiteResource::all();
    expect($sizes)->toHaveCount($sites)
        ->and($spare ? mostPromisedMb() <= 15769 : $sizes->every(fn (SiteResource $row): bool => $row->database_mb === 128 && $row->cache_mb === 256))->toBeTrue()
        ->and(Environment::whereNotNull('memory_cap_mb')->exists())->toBe($spare);
})->with([[1, true], [2, true], [4, true], [8, false]]);

test('memory is taken back before any is given out', function (): void {
    $live = sizedSite('acme');
    $live->update(['memory_cap_mb' => 13824]);

    syncSizes();

    expect(collect($this->runner->calls)->map(fn (array $call): string => $call[0] . ' ' . ($call[1]['limits']['memory'] ?? $call[1]['database']['buffer_pool_mb'] . '/' . $call[1]['cache']['max_memory_mb']))->all())
        ->toBe(['environment.limits 7936m', 'site.resources 128/1152', 'site.resources 3840/1152']);

    $this->runner->calls = [];
    syncSizes();
    expect($this->runner->calls)->toBe([]);
});

test('nobody gets more while a database is still holding on to its memory', function (): void {
    $acme = sizedSite('acme');
    syncSizes();
    $before = sizesOf($acme);
    $atlas = sizedSite('atlas');
    // Its web server gives memory back, but its database doesn't.
    $acme->update(['memory_cap_mb' => null]);
    $this->runner->refuse = ['acme'];

    syncSizes();

    expect(sizesOf($acme)[1])->toBe($before[1])
        ->and($atlas->fresh()->memory_cap_mb)->toBeNull()
        ->and(SiteResource::where('site_id', $atlas->site_id)->exists())->toBeFalse();
});

test('sizes come down before a server gets smaller', function (): void {
    $live = sizedSite('acme');
    syncSizes();

    expect(app(EnvironmentMemoryService::class)->lowerFor($this->server, 8))->toBeTrue()
        ->and(mostPromisedMb())->toBeLessThanOrEqual(7700)
        ->and(sizesOf($live)[1])->toBeLessThan(3840);

    $this->runner->refuse = ['acme'];
    expect(app(EnvironmentMemoryService::class)->lowerFor($this->server, 4))->toBeFalse();
});

test('only servers that are switched on and can do it size their services', function (string $on, array $capabilities, bool $sized): void {
    config(['lifna.pod.size_services_on' => $on]);
    $this->server->update(['capabilities' => ['environment.ensure@1', EnvironmentMemoryService::CAPABILITY, ...$capabilities]]);
    $live = sizedSite('acme');

    syncSizes();

    expect(SiteResource::exists())->toBe($sized)
        // The web server gets everything spare when the database and cache get none of it.
        ->and($live->fresh()->memory_cap_mb)->toBe($sized ? 7936 : 13824);
})->with([
    'all' => ['all', [EnvironmentMemoryService::SERVICES_CAPABILITY], true],
    'named' => ['other-1, atlas-1', [EnvironmentMemoryService::SERVICES_CAPABILITY], true],
    'another server' => ['other-1', [EnvironmentMemoryService::SERVICES_CAPABILITY], false],
    'off' => ['', [EnvironmentMemoryService::SERVICES_CAPABILITY], false],
    'older agent' => ['all', [], false],
]);

test('switching a server off again puts its services back', function (): void {
    $live = sizedSite('acme');
    syncSizes();
    config(['lifna.pod.size_services_on' => '']);

    syncSizes();

    expect(sizesOf($live))->toBe([13824, 128, 256, 1024]);
});

test('a site without a cache or MariaDB leaves that memory to the rest', function (): void {
    $live = sizedSite('acme', site: ['redis_enabled' => false, 'db_driver' => 'sqlite']);
    syncSizes();

    expect($live->fresh()->memory_cap_mb)->toBe(13824)->and(collect($this->runner->calls)->pluck(0)->all())->toBe(['environment.limits']);
});

test('sizes are sent again after a while, in case a restart lost them', function (): void {
    sizedSite('acme');
    syncSizes();
    $this->runner->calls = [];
    $this->travel(7)->hours();
    $this->server->update(['last_heartbeat_at' => now()]);

    syncSizes();

    expect($this->runner->calls)->toHaveCount(1)->and($this->runner->calls[0][0])->toBe('site.resources');
});

test('a new cache starts with its limit, and none where services aren\'t sized', function (string $on, int $limit): void {
    config(['lifna.pod.size_services_on' => $on]);
    $env = sizedSite('acme');

    app(PodSiteProvisioningService::class)->createEnvironment($env->site, $env);

    $ensure = collect($this->runner->calls)->firstWhere(0, 'environment.ensure');
    expect($ensure[1]['redis']['max_memory_mb'])->toBe($limit);
})->with([['all', 1152], ['', 0]]);

test('the owner chooses a preset in settings and sees what each one gives', function (): void {
    $user = User::factory()->create();
    $env = sizedSite('acme', site: ['user_id' => $user->id]);
    $settings = route('sites.settings', ['acme', 'tab' => 'services']);

    $this->actingAs($user)->get($settings)->assertOk()
        ->assertSee('data-resources-form', false)->assertSee('PHP 7.8 GB · MariaDB 3.8 GB · Valkey 1.1 GB')->assertDontSee('other site');

    $this->patch(route('sites.resources.update', 'acme'), ['resource_preset' => 'database'])->assertRedirect($settings . '#resources')->assertSessionHas('success');
    expect($env->site->fresh()->resource_preset)->toBe(ResourcePreset::Database)
        ->and(Action::where('type', 'resource_preset')->sole()->message)->toBe('Memory and CPU set to Database-heavy.');

    $this->patch(route('sites.resources.update', 'acme'), ['resource_preset' => 'everything'])->assertSessionHasErrors('resource_preset');

    sizedSite('atlas');
    $this->get($settings)->assertSee('One other site shares');
});

test('nobody else can change a site\'s preset, and it is hidden where it does nothing', function (): void {
    $user = User::factory()->create();
    $env = sizedSite('acme', site: ['user_id' => $user->id]);

    $this->actingAs(User::factory()->create())->patch(route('sites.resources.update', 'acme'), ['resource_preset' => 'web'])->assertForbidden();

    config(['lifna.pod.size_services_on' => '']);
    $this->actingAs($user)->patch(route('sites.resources.update', 'acme'), ['resource_preset' => 'web'])->assertNotFound();
    $this->get(route('sites.settings', ['acme', 'tab' => 'services']))->assertOk()->assertDontSee('data-resources-form', false);
    expect($env->site->fresh()->resource_preset)->toBe(ResourcePreset::Balanced);
});
