<?php

use App\Exceptions\ServerExecutionUnavailableException;
use App\Models\Environment;
use App\Models\PodJob;
use App\Models\Server;
use App\Models\Site;
use App\Services\ExecutionTargetResolver;
use App\Services\GitHubService;
use App\Services\MockSiteProvisioningService;
use App\Services\PodJobRunner;
use App\Services\PodJobService;
use App\Services\PodSiteProvisioningService;
use App\Services\RealSiteProvisioningService;
use App\Services\RoutingSiteProvisioningService;
use App\Services\SiteProvisioningService;
use Illuminate\Support\Sleep;

beforeEach(function (): void {
    config(['lifna.pod.enabled' => true]);
    $this->runner = new class(app(PodJobService::class)) extends PodJobRunner
    {
        /** @var list<array{server: string, operation: string, params: array<string, mixed>, environment: int|null}> */
        public array $calls = [];

        /** @var array<string, array{success: bool, result?: array<string, mixed>, error?: string|null}> */
        public array $responses = [];

        public function run(Server $server, string $operation, array $params, ?Environment $environment = null, int $timeoutSeconds = 600, bool $idempotent = true): array
        {
            $this->calls[] = ['server' => $server->slug, 'operation' => $operation, 'params' => $params, 'environment' => $environment?->id];
            $response = $this->responses[$operation] ?? ['success' => true, 'result' => []];

            return [
                'success' => $response['success'],
                'result' => $response['result'] ?? [],
                'error' => $response['error'] ?? null,
                'job' => new PodJob(['job_id' => 'test', 'operation' => $operation]),
            ];
        }
    };
    app()->instance(PodJobRunner::class, $this->runner);
    // TestCase binds the mock directly; wrap it the way AppServiceProvider does in production.
    app()->bind(SiteProvisioningService::class, fn (): SiteProvisioningService => RoutingSiteProvisioningService::wrap(new MockSiteProvisioningService));
});

function podHostedEnvironment(array $siteAttributes = [], array $envAttributes = [], array $capabilities = ['environment.ensure@1']): Environment
{
    $pod = Server::factory()->create(['slug' => 'pod-1', 'capabilities' => $capabilities]);
    $site = Site::factory()->create(array_merge(['slug' => 'acme', 'db_driver' => 'sqlite', 'redis_enabled' => true], $siteAttributes));

    return Environment::factory()->for($site)->create(array_merge(['slug' => 'main', 'server_id' => $pod->id, 'server_path' => null], $envAttributes))->fresh();
}

test('runtime spec is the container core would run, with user env vars overriding defaults', function (): void {
    $site = Site::factory()->create(['slug' => 'acme']);
    $env = Environment::factory()->for($site)->create(['slug' => 'main', 'env_vars' => ['STRIPE_KEY' => 'sk_test', 'LIFNA_SITE_NAME' => 'Override']]);

    $spec = (new RealSiteProvisioningService)->runtimeSpec($site, $env);

    expect($spec['container'])->toBe('lifna-acme-main')
        ->and($spec['volume'])->toBe("lifna-acme-main-{$site->id}-data")
        ->and($spec['labels']['lifna.site'])->toBe('acme')
        ->and($spec['labels']['traefik.http.routers.lifna-acme-main.rule'])->toContain('acme.')
        ->and($spec['env']['STRIPE_KEY'])->toBe('sk_test')
        ->and($spec['env']['LIFNA_SITE_NAME'])->toBe('Override')
        ->and($spec['env'])->toHaveKey('LIFNA_ADMIN_PASS');
});

test('the provisioner routes through pods only when the pod protocol is on', function (): void {
    config(['lifna.pod.enabled' => false]);
    expect(app(SiteProvisioningService::class))->toBeInstanceOf(MockSiteProvisioningService::class);

    config(['lifna.pod.enabled' => true]);
    expect(app(SiteProvisioningService::class))->toBeInstanceOf(RoutingSiteProvisioningService::class);
});

test('local environments still use the local provisioner when routing is on', function (): void {
    $env = Environment::factory()->for(Site::factory())->create();

    expect(app(SiteProvisioningService::class)->createEnvironment($env->site, $env))->toBeTrue()
        ->and($this->runner->calls)->toBe([]);
});

test('resolver sends active pods to the pod provisioner and refuses offline ones', function (): void {
    $env = podHostedEnvironment();
    expect(app(ExecutionTargetResolver::class)->for($env))->toBeInstanceOf(PodSiteProvisioningService::class);

    $env->server->update(['status' => 'offline']);
    expect(fn () => app(ExecutionTargetResolver::class)->for($env->fresh()))
        ->toThrow(ServerExecutionUnavailableException::class, 'offline');

    config(['lifna.pod.enabled' => false]);
    $env->server->update(['status' => 'active']);
    expect(fn () => app(ExecutionTargetResolver::class)->for($env->fresh()))
        ->toThrow(ServerExecutionUnavailableException::class, 'turned off');
});

test('creating a pod environment sends the full runtime spec and records where it landed', function (): void {
    $env = podHostedEnvironment(envAttributes: ['env_vars' => ['STRIPE_KEY' => 'sk_live_1']]);
    $this->runner->responses['environment.ensure'] = ['success' => true, 'result' => ['docroot' => '/var/www/html/web', 'healthy' => true]];

    expect(app(SiteProvisioningService::class)->createEnvironment($env->site, $env))->toBeTrue();

    $call = $this->runner->calls[0];
    expect($call['operation'])->toBe('environment.ensure')
        ->and($call['server'])->toBe('pod-1')
        ->and($call['environment'])->toBe($env->id)
        ->and($call['params']['site'])->toBe('acme')
        ->and($call['params']['container'])->toBe('lifna-acme-main')
        ->and($call['params']['network'])->toBe('lifna-acme-net')
        ->and($call['params']['env']['STRIPE_KEY'])->toBe('sk_live_1')
        ->and($call['params']['settings_php'])->toStartWith('<?php')
        ->and($call['params']['redis']['container'])->toBe('lifna-acme-redis')
        ->and($call['params']['redis']['password'])->toBe($env->site->fresh()->getRedisPasswordDecrypted());

    $env->refresh();
    expect($env->server_path)->toBe("lifna-acme-main-{$env->site_id}-data")
        ->and($env->drupal_docroot)->toBe('/var/www/html/web')
        ->and($env->url)->toContain('acme.');
});

test('pod environments ask for public routing once an ACME email is set', function (): void {
    config(['lifna.pod.acme_email' => 'ops@example.com', 'lifna.pod.router_image' => 'traefik:v3.6']);
    $env = podHostedEnvironment();
    $this->runner->responses['environment.ensure'] = ['success' => true, 'result' => ['docroot' => '/var/www/html/web', 'healthy' => true]];

    app(SiteProvisioningService::class)->createEnvironment($env->site, $env);

    $params = $this->runner->calls[0]['params'];
    expect($params['routing'])->toBe(['image' => 'traefik:v3.6', 'acme_email' => 'ops@example.com'])
        ->and($params['labels']['traefik.http.routers.lifna-acme-main.tls.certresolver'])->toBe('letsencrypt');
});

test('pod environments are not routed publicly without an ACME email', function (): void {
    config(['lifna.pod.acme_email' => null]);
    $env = podHostedEnvironment();
    $this->runner->responses['environment.ensure'] = ['success' => true, 'result' => ['docroot' => '/var/www/html/web', 'healthy' => true]];

    app(SiteProvisioningService::class)->createEnvironment($env->site, $env);

    expect($this->runner->calls[0]['params']['routing'])->toBeNull();
});

test('a failed pod create marks the environment failed with the pod error', function (): void {
    $env = podHostedEnvironment();
    $this->runner->responses['environment.ensure'] = ['success' => false, 'error' => 'lifna-acme-main did not become healthy'];

    expect(app(SiteProvisioningService::class)->createEnvironment($env->site, $env))->toBeFalse();
    expect($env->fresh()->status)->toBe('failed')
        ->and($env->fresh()->health_message)->toContain('did not become healthy');
});

test('sites a pod cannot host yet are refused before any job is sent', function (array $site, array $envAttributes, string $reason): void {
    $env = podHostedEnvironment($site, $envAttributes);

    expect(app(SiteProvisioningService::class)->createEnvironment($env->site, $env))->toBeFalse()
        ->and($this->runner->calls)->toBe([])
        ->and($env->fresh()->health_message)->toContain($reason);
})->with([
    'git on an older agent' => [['type' => 'github', 'git_provider' => 'github', 'git_remote_url' => 'https://github.com/acme/site.git', 'db_driver' => 'mariadb'], [], 'needs an agent update'],
    'mariadb on an older agent' => [['db_driver' => 'mariadb'], [], 'needs an agent update'],
    'git over ssh' => [['type' => 'git', 'git_remote_url' => 'git@github.com:acme/site.git'], [], 'https'],
    'multi-line env' => [[], ['env_vars' => ['KEY' => "line1\nline2"]], 'multi-line'],
]);

test('a GitHub site on a pod gets its database, its repository and then its container', function (): void {
    $github = Mockery::mock(GitHubService::class);
    $github->shouldReceive('siteToken')->andReturn('ghs_repotoken123');
    app()->instance(GitHubService::class, $github);
    $env = podHostedEnvironment(
        ['type' => 'github', 'git_provider' => 'github', 'git_remote_url' => 'https://github.com/acme/site.git', 'git_default_branch' => 'main', 'db_driver' => 'mariadb'],
        ['branch' => 'main'],
        ['environment.ensure@1', 'git.fetch@1', 'database.ensure@1'],
    );
    $this->runner->responses['environment.ensure'] = ['success' => true, 'result' => ['docroot' => '/var/www/html/web', 'healthy' => true]];

    expect(app(SiteProvisioningService::class)->createEnvironment($env->site, $env))->toBeTrue();

    $site = $env->site->fresh();
    $env->refresh();
    expect(array_column($this->runner->calls, 'operation'))->toBe(['database.ensure', 'git.fetch', 'environment.ensure']);

    [$database, $fetch, $ensure] = array_column($this->runner->calls, 'params');
    expect($database)->toMatchArray([
        'container' => 'lifna-acme-db',
        'volume' => "lifna-acme-db-{$site->id}-data",
        'database' => 'drupal_main',
        'user' => $env->db_user,
        'password' => $env->getDbPasswordDecrypted(),
        'root_password' => $site->getDbRootPasswordDecrypted(),
    ])->and($fetch)->toMatchArray([
        'volume' => "lifna-acme-main-{$site->id}-git",
        'url' => 'https://github.com/acme/site.git',
        'token' => 'ghs_repotoken123',
    ])->and($ensure['git'])->toBe([
        'mirror_volume' => "lifna-acme-main-{$site->id}-git",
        'url' => 'https://github.com/acme/site.git',
        'branch' => 'main',
    ])->and($ensure['settings_php'])->toContain("'host'      => 'lifna-acme-db'")
        ->and(json_encode($ensure))->not->toContain('ghs_repotoken123')
        ->and($env->status)->not->toBe('failed');
});

test('a GitHub site on a pod without a token fails before cloning', function (): void {
    $github = Mockery::mock(GitHubService::class);
    $github->shouldReceive('siteToken')->andReturn(null);
    app()->instance(GitHubService::class, $github);
    $env = podHostedEnvironment(
        ['type' => 'github', 'git_provider' => 'github', 'git_remote_url' => 'https://github.com/acme/site.git', 'db_driver' => 'sqlite'],
        [],
        ['environment.ensure@1', 'git.fetch@1'],
    );

    expect(app(SiteProvisioningService::class)->createEnvironment($env->site, $env))->toBeFalse()
        ->and(array_column($this->runner->calls, 'operation'))->toBe([])
        ->and($env->fresh()->health_message)->toContain('GitHub token missing');
});

test('a pod environment shows its pod hostname while it is still being created', function (): void {
    config(['lifna.domain' => 'lifna.io', 'lifna.pod.domain' => 'lifna.site']);
    $env = podHostedEnvironment([], ['url' => 'https://acme.lifna.io'], ['environment.ensure@1', 'database.ensure@1']);
    $env->site->update(['db_driver' => 'mariadb']);
    $this->runner->responses['database.ensure'] = ['success' => false, 'error' => 'still starting'];

    app(SiteProvisioningService::class)->createEnvironment($env->site->fresh(), $env);

    expect($env->fresh()->url)->toBe('https://acme.lifna.site');
});

test('a failed fetch marks the environment failed without starting it', function (): void {
    $github = Mockery::mock(GitHubService::class);
    $github->shouldReceive('siteToken')->andReturn('ghs_repotoken123');
    app()->instance(GitHubService::class, $github);
    $env = podHostedEnvironment(
        ['type' => 'github', 'git_provider' => 'github', 'git_remote_url' => 'https://github.com/acme/site.git', 'db_driver' => 'mariadb'],
        [],
        ['environment.ensure@1', 'git.fetch@1', 'database.ensure@1'],
    );
    $this->runner->responses['git.fetch'] = ['success' => false, 'error' => 'fetching https://github.com/acme/site.git failed: repository not found'];

    expect(app(SiteProvisioningService::class)->createEnvironment($env->site, $env))->toBeFalse()
        ->and(array_column($this->runner->calls, 'operation'))->toBe(['database.ensure', 'git.fetch'])
        ->and($env->fresh()->health_message)->toContain('repository not found');
});

test('drush on a pod returns the exit code and output from the container', function (): void {
    $env = podHostedEnvironment();
    $this->runner->responses['environment.drush'] = ['success' => true, 'result' => ['exit_code' => 1, 'output' => 'not installed']];

    $result = app(SiteProvisioningService::class)->runDrushCommand($env, 'status');

    expect($result)->toBe(['success' => false, 'output' => 'not installed', 'exit_code' => 1])
        ->and($this->runner->calls[0]['params'])->toBe(['site' => 'acme', 'container' => 'lifna-acme-main', 'command' => 'status']);
});

test('pause, resume and delete use the matching pod operations', function (): void {
    $env = podHostedEnvironment(envAttributes: ['server_path' => 'lifna-acme-main-1-data']);
    $this->runner->responses['environment.health'] = ['success' => true, 'result' => ['exists' => true]];
    $provisioner = app(SiteProvisioningService::class);

    expect($provisioner->pauseEnvironment($env)['success'])->toBeTrue()
        ->and($provisioner->resumeEnvironment($env->site, $env)['success'])->toBeTrue()
        ->and($provisioner->deleteEnvironment($env))->toBeTrue();

    expect(array_column($this->runner->calls, 'operation'))->toBe(['environment.stop', 'environment.health', 'environment.start', 'resources.remove'])
        ->and($this->runner->calls[3]['params']['volumes'])->toBe(['lifna-acme-main-1-data', "lifna-acme-main-{$env->site_id}-meilisearch-data", 'lifna-acme-main-1-git'])
        ->and($env->fresh()->status)->toBe('deleting');
});

test('resuming an environment the pod does not have creates it', function (): void {
    $env = podHostedEnvironment();
    $this->runner->responses['environment.health'] = ['success' => true, 'result' => ['exists' => false]];

    app(SiteProvisioningService::class)->resumeEnvironment($env->site, $env);

    expect(array_column($this->runner->calls, 'operation'))->toBe(['environment.health', 'environment.ensure']);
});

test('deleting a site removes its sidecars from the pods that hosted it', function (): void {
    $env = podHostedEnvironment();

    app(SiteProvisioningService::class)->deleteSite($env->site);

    expect($this->runner->calls)->toHaveCount(2)
        ->and($this->runner->calls[1]['params'])->toBe(['site' => 'acme', 'containers' => ['lifna-acme-redis', 'lifna-acme-db'], 'volumes' => []]);
});

test('operations pods do not support yet stop instead of running on core docker', function (): void {
    $env = podHostedEnvironment();

    expect(fn () => app(SiteProvisioningService::class)->runComposerInstall($env))
        ->toThrow(ServerExecutionUnavailableException::class, 'not available for environments on Pods yet')
        ->and(fn () => app(SiteProvisioningService::class)->runDeployCommand($env, 'drush cr'))
        ->toThrow(ServerExecutionUnavailableException::class, 'Deploy commands');
});

test('pods refuse to run workers but let environments without any carry on', function (): void {
    $env = podHostedEnvironment();
    $provisioner = app(SiteProvisioningService::class);

    expect($provisioner->syncWorkers($env)['success'])->toBeTrue()
        ->and($provisioner->workerStatuses($env))->toBe([]);

    App\Models\EnvironmentWorker::factory()->for($env)->create();

    expect(fn () => $provisioner->syncWorkers($env))->toThrow(ServerExecutionUnavailableException::class, 'Running workers is not available')
        ->and(app(App\Services\EnvironmentWorkerService::class)->sync($env))->toBe(['success' => false, 'output' => 'Running workers is not available for environments on Pods yet.'])
        ->and($this->runner->calls)->toBe([]);
});

test('the job runner returns a finished job and cancels one that runs out of time', function (): void {
    Sleep::fake();
    $server = Server::factory()->create(['capabilities' => ['environment.health@1']]);
    $jobs = app(PodJobService::class);
    $runner = new PodJobRunner($jobs);

    $done = $jobs->dispatch($server, 'environment.health', ['container' => 'lifna-a-main']);
    $done->update(['status' => 'succeeded', 'result' => ['exists' => true]]);
    expect($runner->await($done, 10))->toMatchArray(['success' => true, 'result' => ['exists' => true], 'error' => null]);

    $stuck = $jobs->dispatch($server, 'environment.health', ['container' => 'lifna-a-main']);
    $outcome = $runner->await($stuck, 0);
    expect($outcome['success'])->toBeFalse()
        ->and($outcome['error'])->toContain('did not finish')
        ->and($stuck->fresh()->status)->toBe('cancelled');
});

test('placing a new environment on a pod creates it there', function (): void {
    $pod = Server::factory()->create(['slug' => 'pod-1', 'capabilities' => ['environment.ensure@1']]);
    $site = Site::factory()->create(['slug' => 'acme', 'db_driver' => 'sqlite']);
    $env = Environment::factory()->for($site)->create(['slug' => 'main', 'server_path' => null]);

    $this->artisan('lifna:env-place', ['site' => 'acme', 'env' => 'main', 'server' => 'pod-1'])->assertSuccessful();

    expect($env->fresh()->server_id)->toBe($pod->id)
        ->and($env->fresh()->status)->toBe('active')
        ->and($this->runner->calls[0]['operation'])->toBe('environment.ensure');
});

test('placing an environment that already has data needs --fresh', function (): void {
    Server::factory()->create(['slug' => 'pod-1', 'capabilities' => ['environment.ensure@1']]);
    $site = Site::factory()->create(['slug' => 'acme', 'db_driver' => 'sqlite']);
    $env = Environment::factory()->for($site)->create(['slug' => 'main', 'server_path' => 'lifna-acme-main-1-data']);

    $this->artisan('lifna:env-place', ['site' => 'acme', 'env' => 'main', 'server' => 'pod-1'])->assertFailed();
    expect($env->fresh()->server_id)->toBeNull();

    $this->artisan('lifna:env-place', ['site' => 'acme', 'env' => 'main', 'server' => 'pod-1', '--fresh' => true, '--force' => true])->assertSuccessful();
    expect($env->fresh()->server_id)->not->toBeNull();
});

test('a dedicated pod only takes environments of its own customer', function (): void {
    $agency = App\Models\Agency::factory()->create();
    $pod = Server::factory()->create(['slug' => 'pod-dedicated', 'agency_id' => $agency->id, 'capabilities' => ['environment.health@1']]);
    $other = Site::factory()->create(['slug' => 'other', 'db_driver' => 'sqlite']);
    Environment::factory()->for($other)->create(['slug' => 'preview', 'server_path' => null]);

    $this->artisan('lifna:env-place', ['site' => 'other', 'env' => 'preview', 'server' => 'pod-dedicated'])->assertFailed();

    $env = Environment::factory()->for($other)->create(['server_id' => $pod->id]);
    expect(fn () => app(PodJobService::class)->dispatch($pod, 'environment.health', [], $env))
        ->toThrow(InvalidArgumentException::class, 'dedicated to another customer');

    $own = Environment::factory()->for(Site::factory()->create(['agency_id' => $agency->id]))->create(['server_id' => $pod->id]);
    expect(app(PodJobService::class)->dispatch($pod, 'environment.health', [], $own)->server_id)->toBe($pod->id);
});
