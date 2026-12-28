<?php

use App\Models\Environment;
use App\Models\PodJob;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Services\MockSiteProvisioningService;
use App\Services\PodJobRunner;
use App\Services\PodJobService;
use App\Services\RealSiteProvisioningService;
use App\Services\RoutingSiteProvisioningService;
use App\Services\SiteProvisioningService;
use App\Services\SiteSettingsGenerator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

function fakeMeilisearchDocker(string $imageLabel): array
{
    $log = storage_path('framework/testing/docker-log-' . Str::random(8) . '.txt');
    $bin = storage_path('framework/testing/fake-docker-' . Str::random(8));
    File::ensureDirectoryExists(dirname($bin));
    $escapedLog = escapeshellarg($log);
    $labelBranch = $imageLabel === 'missing'
        ? 'exit 1'
        : 'printf ' . escapeshellarg($imageLabel . "\n") . '; exit 0';
    file_put_contents($bin, <<<SH
#!/usr/bin/env sh
echo "\$*" >> {$escapedLog}
case "\$*" in
  inspect*lifna.meilisearch_image*) {$labelBranch} ;;
esac
exit 0
SH);
    chmod($bin, 0755);
    config(['lifna.docker.binary' => $bin, 'lifna.meilisearch.image' => 'getmeili/meilisearch:v1.60.1']);

    return [$bin, $log];
}

test('meilisearch is off by default', function (): void {
    $site = Site::factory()->create();

    expect($site->fresh()->meilisearch_enabled)->toBeFalse();
});

test('each environment gets its own meilisearch master key, stored encrypted', function (): void {
    $site = Site::factory()->create(['meilisearch_enabled' => true]);
    $main = Environment::factory()->for($site)->create(['slug' => 'main']);
    $dev = Environment::factory()->for($site)->create(['slug' => 'dev']);

    $key = $main->ensureMeilisearchMasterKey();

    expect(strlen((string) $key))->toBeGreaterThanOrEqual(16)
        ->and($main->fresh()->ensureMeilisearchMasterKey())->toBe($key)
        ->and($dev->ensureMeilisearchMasterKey())->not->toBe($key)
        ->and(DB::table('environments')->where('id', $main->id)->value('meilisearch_master_key'))->not->toContain($key);
});

test('the runtime spec gives drupal the meilisearch url and key only when enabled', function (): void {
    $site = Site::factory()->create(['slug' => 'acme']);
    $env = Environment::factory()->for($site)->create(['slug' => 'main']);

    $off = (new RealSiteProvisioningService)->runtimeSpec($site, $env);
    expect($off['env']['LIFNA_MEILISEARCH_ENABLED'])->toBe('0')
        ->and($off['env'])->not->toHaveKey('MEILISEARCH_URL')
        ->and($env->fresh()->getMeilisearchMasterKeyDecrypted())->toBeNull();

    $site->update(['meilisearch_enabled' => true]);
    $on = (new RealSiteProvisioningService)->runtimeSpec($site, $env);
    expect($on['env']['LIFNA_MEILISEARCH_ENABLED'])->toBe('1')
        ->and($on['env']['MEILISEARCH_URL'])->toBe('http://lifna-acme-main-meilisearch:7700')
        ->and($on['env']['MEILISEARCH_API_KEY'])->toBe($env->fresh()->getMeilisearchMasterKeyDecrypted());
});

test('a site can point drupal at its own meilisearch with env vars', function (): void {
    $site = Site::factory()->create(['meilisearch_enabled' => true]);
    $env = Environment::factory()->for($site)->create(['env_vars' => ['MEILISEARCH_URL' => 'https://ms-1.meilisearch.io']]);

    $spec = (new RealSiteProvisioningService)->runtimeSpec($site, $env);

    expect($spec['env']['MEILISEARCH_URL'])->toBe('https://ms-1.meilisearch.io');
});

test('tenant settings point the meilisearch search api server at the env vars', function (): void {
    $site = Site::factory()->create(['meilisearch_enabled' => true, 'email_use_platform_relay' => false]);
    $env = Environment::factory()->for($site)->create();

    $out = (new SiteSettingsGenerator)->generate($env->fresh()->load('site'));

    expect($out)->toContain("\$config['search_api.server.meilisearch']['backend_config']['url'] = getenv('MEILISEARCH_URL');")
        ->and($out)->toContain("['api_key'] = getenv('MEILISEARCH_API_KEY');");

    $site->update(['meilisearch_enabled' => false]);
    expect((new SiteSettingsGenerator)->generate($env->fresh()->load('site')))->not->toContain('search_api.server.meilisearch');
});

test('a new meilisearch sidecar is private, memory-limited and keeps its index on a volume', function (): void {
    [$bin, $log] = fakeMeilisearchDocker('missing');
    config(['lifna.meilisearch.memory' => '512m']);
    $site = Site::factory()->create(['slug' => 'demo', 'meilisearch_enabled' => true]);
    $env = Environment::factory()->for($site)->create(['slug' => 'main']);

    $result = (new RealSiteProvisioningService)->ensureMeilisearchSidecar($site, $env);
    $calls = file_get_contents($log);
    $key = $env->fresh()->getMeilisearchMasterKeyDecrypted();

    expect($result['success'])->toBeTrue()
        ->and($calls)->toContain("volume inspect lifna-demo-main-{$site->id}-meilisearch-data")
        ->and($calls)->toContain('run -d --name lifna-demo-main-meilisearch')
        ->and($calls)->toContain('--memory 512m')
        ->and($calls)->toContain("-v lifna-demo-main-{$site->id}-meilisearch-data:/meili_data")
        ->and($calls)->toContain("MEILI_MASTER_KEY={$key}")
        ->and($calls)->toContain('MEILI_ENV=production')
        ->and($calls)->toContain('MEILI_NO_ANALYTICS=true')
        ->and($calls)->toContain('getmeili/meilisearch:v1.60.1')
        ->and($calls)->not->toContain(' -p ')
        ->and($calls)->not->toContain('--publish');

    @unlink($bin);
    @unlink($log);
});

test('a meilisearch sidecar on the configured image keeps running and takes the current memory limit', function (): void {
    [$bin, $log] = fakeMeilisearchDocker('getmeili/meilisearch:v1.60.1');
    config(['lifna.meilisearch.memory' => '1g']);
    $site = Site::factory()->create(['slug' => 'demo', 'meilisearch_enabled' => true]);
    $env = Environment::factory()->for($site)->create(['slug' => 'main']);

    (new RealSiteProvisioningService)->ensureMeilisearchSidecar($site, $env);
    $calls = file_get_contents($log);

    expect($calls)->toContain('start lifna-demo-main-meilisearch')
        ->and($calls)->toContain('update --memory 1g --memory-swap 1g lifna-demo-main-meilisearch')
        ->and($calls)->not->toContain('run -d');

    @unlink($bin);
    @unlink($log);
});

test('a meilisearch sidecar on another image is recreated on the same volume', function (): void {
    [$bin, $log] = fakeMeilisearchDocker('getmeili/meilisearch:v1.59.0');
    $site = Site::factory()->create(['slug' => 'demo', 'meilisearch_enabled' => true]);
    $env = Environment::factory()->for($site)->create(['slug' => 'main']);

    (new RealSiteProvisioningService)->ensureMeilisearchSidecar($site, $env);
    $calls = file_get_contents($log);

    expect($calls)->toContain('rm -f lifna-demo-main-meilisearch')
        ->and($calls)->toContain('MEILI_UPGRADE_DB=true')
        ->and($calls)->not->toContain('volume rm');

    @unlink($bin);
    @unlink($log);
});

test('deleting an environment removes its meilisearch and index', function (): void {
    [$bin, $log] = fakeMeilisearchDocker('missing');
    $site = Site::factory()->create(['slug' => 'demo', 'meilisearch_enabled' => true]);
    $env = Environment::factory()->for($site)->create(['slug' => 'main']);

    (new RealSiteProvisioningService)->deleteEnvironment($env);
    $calls = file_get_contents($log);

    expect($calls)->toContain('rm -f lifna-demo-main-meilisearch')
        ->and($calls)->toContain("volume rm -f lifna-demo-main-{$site->id}-meilisearch-data");

    @unlink($bin);
    @unlink($log);
});

test('owners on a paid plan can turn meilisearch on in site add-ons', function (): void {
    $owner = User::factory()->create();
    $site = Site::factory()->for($owner)->create(['billing_status' => 'active']);

    $this->actingAs($owner)
        ->post(route('sites.addons', $site->slug), ['redis_enabled' => '0', 'meilisearch_enabled' => '1'])
        ->assertRedirect()
        ->assertSessionHas('success');

    expect($site->fresh()->meilisearch_enabled)->toBeTrue();

    $this->actingAs($owner)
        ->get(route('sites.settings', $site->slug))
        ->assertOk()
        ->assertSee('name="meilisearch_enabled"', false)
        ->assertSee('MEILISEARCH_URL')
        ->assertSee('£10.00/mo')
        ->assertDontSee('Available on paid plans');
});

test('free sites cannot turn meilisearch on', function (): void {
    $owner = User::factory()->create();
    $site = Site::factory()->for($owner)->create(['billing_status' => 'free']);

    $this->actingAs($owner)
        ->post(route('sites.addons', $site->slug), ['meilisearch_enabled' => '1'])
        ->assertSessionHasErrors('meilisearch_enabled');

    expect($site->fresh()->meilisearch_enabled)->toBeFalse();

    $this->actingAs($owner)
        ->get(route('sites.settings', $site->slug))
        ->assertOk()
        ->assertSee('Available on paid plans');
});

test('free sites can still save other add-ons and turn meilisearch off', function (): void {
    $owner = User::factory()->create();
    $site = Site::factory()->for($owner)->create(['billing_status' => 'free', 'meilisearch_enabled' => true]);

    $this->actingAs($owner)
        ->post(route('sites.addons', $site->slug), ['redis_enabled' => '1', 'meilisearch_enabled' => '0'])
        ->assertSessionHasNoErrors();

    expect($site->fresh()->meilisearch_enabled)->toBeFalse()
        ->and($site->fresh()->redis_enabled)->toBeTrue();
});

test('meilisearch billing syncs a single stripe item that follows the toggle', function (): void {
    config(['lifna.meilisearch.stripe_price_id' => 'price_meili']);
    $calls = [];
    $subscription = Mockery::mock();
    $subscription->shouldReceive('hasPrice')->with('price_meili')->andReturn(false, true);
    $subscription->shouldReceive('addPrice')->once()->with('price_meili', 1)->andReturnUsing(function () use (&$calls): void {
        $calls[] = 'add';
    });
    $subscription->shouldReceive('removePrice')->once()->with('price_meili')->andReturnUsing(function () use (&$calls): void {
        $calls[] = 'remove';
    });
    $user = Mockery::mock(User::class)->makePartial();
    $user->shouldReceive('subscribed')->with('default')->andReturn(true);
    $user->shouldReceive('subscription')->with('default')->andReturn($subscription);
    $site = Mockery::mock(Site::class)->makePartial();
    $site->shouldReceive('fresh')->andReturnSelf();
    $site->shouldReceive('isBillingExempt')->andReturn(false);
    $site->setRelation('user', $user);

    $site->meilisearch_enabled = true;
    expect(app(App\Services\SiteAddonService::class)->syncMeilisearch($site))->toBeTrue();
    $site->meilisearch_enabled = false;
    expect(app(App\Services\SiteAddonService::class)->syncMeilisearch($site))->toBeTrue()
        ->and($calls)->toBe(['add', 'remove']);
});

test('other users cannot turn meilisearch on', function (): void {
    $site = Site::factory()->create();

    $this->actingAs(User::factory()->create())
        ->post(route('sites.addons', $site->slug), ['meilisearch_enabled' => '1']);

    expect($site->fresh()->meilisearch_enabled)->toBeFalse();
});

test('pods get the meilisearch sidecar spec, or a request to remove it', function (): void {
    config(['lifna.pod.enabled' => true, 'lifna.meilisearch.image' => 'getmeili/meilisearch:v1.60.1', 'lifna.meilisearch.memory' => '512m']);
    $runner = new class(app(PodJobService::class)) extends PodJobRunner
    {
        public array $calls = [];

        public function run(Server $server, string $operation, array $params, ?Environment $environment = null, int $timeoutSeconds = 600, bool $idempotent = true, int $operationVersion = 1): array
        {
            $this->calls[] = ['operation' => $operation, 'params' => $params];

            return ['success' => true, 'result' => ['docroot' => '/var/www/html/web'], 'error' => null, 'job' => new PodJob(['job_id' => 'test', 'operation' => $operation])];
        }
    };
    app()->instance(PodJobRunner::class, $runner);
    app()->bind(SiteProvisioningService::class, fn (): SiteProvisioningService => RoutingSiteProvisioningService::wrap(new MockSiteProvisioningService));
    $pod = Server::factory()->create(['slug' => 'pod-1']);
    $site = Site::factory()->create(['slug' => 'acme', 'db_driver' => 'sqlite', 'meilisearch_enabled' => true]);
    $env = Environment::factory()->for($site)->create(['slug' => 'main', 'server_id' => $pod->id, 'server_path' => null])->fresh();

    app(SiteProvisioningService::class)->createEnvironment($site, $env);
    $params = $runner->calls[0]['params'];
    $key = $env->fresh()->getMeilisearchMasterKeyDecrypted();

    expect($params['meilisearch']['enabled'])->toBeTrue()
        ->and($params['meilisearch']['container'])->toBe('lifna-acme-main-meilisearch')
        ->and($params['meilisearch']['volume'])->toBe("lifna-acme-main-{$site->id}-meilisearch-data")
        ->and($params['meilisearch']['image'])->toBe('getmeili/meilisearch:v1.60.1')
        ->and($params['meilisearch']['memory'])->toBe('512m')
        ->and($params['meilisearch']['env']['MEILI_MASTER_KEY'])->toBe($key)
        ->and($params['env']['MEILISEARCH_URL'])->toBe('http://lifna-acme-main-meilisearch:7700');

    $site->update(['meilisearch_enabled' => false]);
    app(SiteProvisioningService::class)->createEnvironment($site->fresh(), $env->fresh());
    $off = $runner->calls[1]['params']['meilisearch'];

    expect($off)->toBe(['enabled' => false, 'container' => 'lifna-acme-main-meilisearch', 'volume' => "lifna-acme-main-{$site->id}-meilisearch-data"]);
});
