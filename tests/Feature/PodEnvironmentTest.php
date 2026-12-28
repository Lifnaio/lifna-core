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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

beforeEach(function (): void {
    config(['lifna.pod.enabled' => true]);
    $this->runner = new class(app(PodJobService::class)) extends PodJobRunner
    {
        /** @var list<array{server: string, operation: string, params: array<string, mixed>, environment: int|null}> */
        public array $calls = [];

        /** @var array<string, array{success: bool, result?: array<string, mixed>, error?: string|null}> */
        public array $responses = [];

        public function run(Server $server, string $operation, array $params, ?Environment $environment = null, int $timeoutSeconds = 600, bool $idempotent = true, int $operationVersion = 1): array
        {
            $this->calls[] = ['server' => $server->slug, 'operation' => $operation, 'params' => $params, 'environment' => $environment?->id, 'timeout' => $timeoutSeconds, 'idempotent' => $idempotent, 'version' => $operationVersion];
            $response = $this->responses[$operation] ?? ['success' => true, 'result' => []];

            return [
                'success' => $response['success'],
                'result' => $response['result'] ?? [],
                'error' => $response['error'] ?? null,
                'job' => new PodJob(['job_id' => 'test', 'operation' => $operation, 'status' => $response['status'] ?? ($response['success'] ? 'succeeded' : 'failed')]),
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
        ->and($call['params']['redis']['image'])->toBe('valkey/valkey:9-alpine')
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
        ->and($this->runner->calls[3]['params']['volumes'])->toBe(['lifna-acme-main-1-data', "lifna-acme-main-{$env->site_id}-meilisearch-data", "lifna-acme-main-{$env->site_id}-rabbitmq-data", 'lifna-acme-main-1-git'])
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

test('a deletion finishes on an install without docker that uses the real driver', function (): void {
    config(['lifna.docker.enabled' => false]);
    app()->bind(SiteProvisioningService::class, fn (): SiteProvisioningService => RoutingSiteProvisioningService::wrap(new RealSiteProvisioningService));
    $env = podHostedEnvironment(envAttributes: ['server_path' => 'lifna-acme-main-1-data']);
    $site = $env->site;
    $request = app(App\Services\DeletionService::class)->requestSiteDeletion($site->user, $site, 'No longer needed');

    app(App\Services\DeletionService::class)->processSiteDeletion($request);

    expect($request->fresh()->status)->toBe('completed', (string) $request->fresh()->processing_log)
        ->and(Site::withTrashed()->find($site->id))->toBeNull();
});

test('operations pods do not support yet stop instead of running on core docker', function (): void {
    $env = podHostedEnvironment();

    expect(fn () => app(SiteProvisioningService::class)->activateRelease($env, '/tmp/release.tar.gz'))
        ->toThrow(ServerExecutionUnavailableException::class, 'Release deploys is not available for environments on Pods yet')
        ->and($this->runner->calls)->toBe([]);
});

test('codebase sync between pods copies the composer files through core and installs', function (): void {
    $source = podHostedEnvironment(capabilities: ['environment.ensure@1', 'environment.exec@1']);
    $otherPod = Server::factory()->create(['slug' => 'pod-2', 'capabilities' => ['environment.ensure@1', 'environment.exec@1']]);
    $target = Environment::factory()->for($source->site)->create(['slug' => 'develop', 'server_id' => $otherPod->id, 'server_path' => null])->fresh();
    $this->runner->responses['environment.exec'] = ['success' => true, 'result' => ['exit_code' => 0, 'stdout' => '{"name":"acme/site"}', 'stderr' => '']];

    $result = app(SiteProvisioningService::class)->syncCodebase($source, $target);

    $calls = collect($this->runner->calls);
    expect($result['success'])->toBeTrue()
        ->and($calls->pluck('server')->all())->toBe(['pod-1', 'pod-1', 'pod-2', 'pod-2', 'pod-2'])
        ->and($calls[0]['params']['argv'])->toBe(['cat', 'composer.json'])
        ->and($calls[1]['params']['argv'])->toBe(['cat', 'composer.lock'])
        ->and($calls[2]['params'])->toMatchArray(['container' => 'lifna-acme-develop', 'argv' => ['sh', '-c', 'cat > "$1"', 'sh', 'composer.json'], 'stdin' => '{"name":"acme/site"}'])
        ->and($calls[4]['params']['argv'][2])->toContain('composer install');
});

test('codebase sync on a pod stops when a composer file is too large to read in one command', function (): void {
    $env = podHostedEnvironment(capabilities: ['environment.ensure@1', 'environment.exec@1']);
    $this->runner->responses['environment.exec'] = ['success' => true, 'result' => ['exit_code' => 0, 'stdout' => '{', 'stderr' => '', 'stdout_truncated' => true]];

    $result = app(SiteProvisioningService::class)->syncCodebase($env, $env);

    expect($result['success'])->toBeFalse()
        ->and($result['output'])->toContain('Could not read composer.json')
        ->and($this->runner->calls)->toHaveCount(1);
});

test('commands on a pod whose agent predates environment.exec ask for an agent update', function (): void {
    $env = podHostedEnvironment();

    expect(fn () => app(SiteProvisioningService::class)->runDeployCommand($env, 'drush cr'))
        ->toThrow(ServerExecutionUnavailableException::class, 'needs an agent update to run commands')
        ->and($this->runner->calls)->toBe([]);
});

test('deploy and build commands run as an argv in the environment container on the pod', function (): void {
    $env = podHostedEnvironment(capabilities: ['environment.ensure@1', 'environment.exec@1']);
    $this->runner->responses['environment.exec'] = ['success' => true, 'result' => ['exit_code' => 0, 'stdout' => 'Cache rebuild complete.', 'stderr' => '']];

    $result = app(SiteProvisioningService::class)->runDeployCommand($env, 'drush cr');
    app(SiteProvisioningService::class)->runBuildCommand($env, 'npm ci');

    expect($result)->toBe(['success' => true, 'output' => 'Cache rebuild complete.', 'exit_code' => 0])
        ->and($this->runner->calls[0]['params'])->toBe(['site' => 'acme', 'container' => 'lifna-acme-main', 'argv' => ['sh', '-lc', 'drush cr']])
        ->and($this->runner->calls[1]['params']['env'])->toBe(['NPM_CONFIG_CACHE' => '/tmp/.npm']);
});

test('composer audit on a pod returns the JSON unredacted and treats advisory exit codes as success', function (): void {
    $env = podHostedEnvironment(capabilities: ['environment.ensure@1', 'environment.exec@1']);
    $json = json_encode(['advisories' => ['drupal/core' => [['title' => 'Access bypass via password reset token']]]]);
    $this->runner->responses['environment.exec'] = ['success' => true, 'result' => ['exit_code' => 1, 'stdout' => $json, 'stderr' => 'Found 1 security vulnerability']];

    $result = app(SiteProvisioningService::class)->runComposerAudit($env);

    expect($result['success'])->toBeTrue()
        ->and($result['output'])->toBe($json)
        ->and($this->runner->calls[0]['params']['argv'])->toBe(['composer', 'audit', '--format=json', '--no-interaction']);
});

test('composer update and SQL on a pod pass their environment and stdin', function (): void {
    $env = podHostedEnvironment(capabilities: ['environment.ensure@1', 'environment.exec@1']);
    $provisioner = app(SiteProvisioningService::class);

    $provisioner->runComposerUpdate($env, ['drupal/core', 'drupal/core']);
    $provisioner->runSqlOnDrupalDb($env, 'UPDATE users SET status = 1;');

    expect($this->runner->calls[0]['params']['argv'])->toBe(['composer', 'update', 'drupal/core', '--with-all-dependencies', '--no-interaction', '--prefer-dist', '--optimize-autoloader'])
        ->and($this->runner->calls[0]['params']['env'])->toBe(['COMPOSER_ALLOW_SUPERUSER' => '1', 'COMPOSER_NO_SECURITY_BLOCKING' => '1'])
        ->and($this->runner->calls[1]['params'])->toMatchArray(['argv' => ['vendor/bin/drush', 'sql:cli'], 'stdin' => 'UPDATE users SET status = 1;']);
});

test('git fetch on a pod refreshes the mirror and then the checkout, never passing the token into the container', function (): void {
    $github = Mockery::mock(GitHubService::class);
    $github->shouldReceive('siteToken')->andReturn('ghs_repotoken123');
    app()->instance(GitHubService::class, $github);
    $env = podHostedEnvironment(
        ['type' => 'github', 'git_provider' => 'github', 'git_remote_url' => 'https://github.com/acme/site.git'],
        [],
        ['environment.ensure@1', 'git.fetch@1', 'environment.exec@1'],
    );
    $this->runner->responses['environment.exec'] = ['success' => true, 'result' => ['exit_code' => 0, 'stdout' => '', 'stderr' => '']];

    expect(app(SiteProvisioningService::class)->runGitCommand($env, ['fetch', '--prune', 'origin'])['success'])->toBeTrue();

    expect(array_column($this->runner->calls, 'operation'))->toBe(['git.fetch', 'environment.exec', 'environment.exec'])
        ->and($this->runner->calls[0]['params']['token'])->toBe('ghs_repotoken123')
        ->and($this->runner->calls[1]['params']['argv'])->toBe(['git', 'fetch', '--prune', '/var/lib/lifna-git', '+refs/heads/*:refs/remotes/origin/*'])
        ->and(json_encode(array_slice($this->runner->calls, 1)))->not->toContain('ghs_repotoken123');
});

test('git push on a pod goes through git.push with a write token and then syncs the checkout', function (): void {
    $github = Mockery::mock(GitHubService::class);
    $github->shouldReceive('siteToken')->andReturn('ghs_writetoken456');
    app()->instance(GitHubService::class, $github);
    $env = podHostedEnvironment(
        ['type' => 'github', 'git_provider' => 'github', 'git_remote_url' => 'https://github.com/acme/site.git'],
        [],
        ['environment.ensure@1', 'git.fetch@1', 'git.push@1', 'environment.exec@1'],
    );
    $this->runner->responses['environment.exec'] = ['success' => true, 'result' => ['exit_code' => 0, 'stdout' => '', 'stderr' => '']];

    expect(app(SiteProvisioningService::class)->runGitCommand($env, ['push', '-u', 'origin', 'pilot/security/run-7'])['success'])->toBeTrue();

    expect(array_column($this->runner->calls, 'operation'))->toBe(['git.push', 'environment.exec', 'environment.exec', 'environment.exec'])
        ->and($this->runner->calls[0]['params'])->toMatchArray([
            'volume' => "lifna-acme-main-{$env->site_id}-data",
            'mirror' => "lifna-acme-main-{$env->site_id}-git",
            'token' => 'ghs_writetoken456',
            'source' => 'pilot/security/run-7',
            'destination' => 'pilot/security/run-7',
        ])
        ->and($this->runner->calls[3]['params']['argv'])->toBe(['git', 'branch', '--set-upstream-to=origin/pilot/security/run-7', 'pilot/security/run-7']);
});

test('a pod environment reports the PHP version installed in its container', function (): void {
    $env = podHostedEnvironment(capabilities: ['environment.ensure@1', 'environment.exec@1']);
    $this->runner->responses['environment.exec'] = ['success' => true, 'result' => ['exit_code' => 0, 'stdout' => "8.4.12\n", 'stderr' => '']];

    expect(app(SiteProvisioningService::class)->runtimePhpVersion($env))->toBe('8.4.12')
        ->and(end($this->runner->calls)['params']['argv'])->toBe(['php', '-r', 'echo PHP_VERSION;']);
});

test('a pod that cannot run commands reports no PHP version instead of erroring', function (): void {
    $env = podHostedEnvironment();

    expect(app(SiteProvisioningService::class)->runtimePhpVersion($env))->toBeNull();
});

test('local git commands on a pod run in the checkout and a hard reset keeps the lifna settings include', function (): void {
    $env = podHostedEnvironment(envAttributes: ['drupal_docroot' => '/var/www/html/web'], capabilities: ['environment.ensure@1', 'environment.exec@1']);
    $this->runner->responses['environment.exec'] = ['success' => true, 'result' => ['exit_code' => 0, 'stdout' => "abc123\n", 'stderr' => '']];

    expect(app(SiteProvisioningService::class)->runGitCommand($env, ['rev-parse', 'HEAD'])['output'])->toBe("abc123\n");
    app(SiteProvisioningService::class)->runGitCommand($env, ['reset', '--hard', 'origin/main']);

    $argvs = array_map(fn (array $call): array => $call['params']['argv'], array_slice($this->runner->calls, 1));
    expect($argvs[1])->toBe(['git', 'reset', '--hard', 'origin/main'])
        ->and($argvs[0][0])->toBe('sh')
        ->and($argvs[2][2])->toContain('LIFNA_SETTINGS_INCLUDE')
        ->and($argvs[2][2])->toContain("docroot='/var/www/html/web'");
});

test('preparing runtime config on a pod writes lifna.settings.php and keeps the include', function (): void {
    $env = podHostedEnvironment(envAttributes: ['drupal_docroot' => '/var/www/html/web'], capabilities: ['environment.ensure@1', 'environment.exec@1']);
    $this->runner->responses['environment.exec'] = ['success' => true, 'result' => ['exit_code' => 0, 'stdout' => '', 'stderr' => '']];

    $result = app(SiteProvisioningService::class)->prepareRuntimeConfig($env);

    $call = end($this->runner->calls);
    expect($result)->toBe(['success' => true, 'output' => 'Drupal runtime config refreshed.', 'exit_code' => 0])
        ->and($call['operation'])->toBe('environment.exec')
        ->and($call['params']['argv'][0])->toBe('sh')
        ->and($call['params']['argv'][2])->toContain('LIFNA_SETTINGS_INCLUDE')
        ->and($call['params']['argv'][2])->toContain("cat > '/var/www/html/web/sites/default/lifna.settings.php'")
        ->and($call['params']['stdin'])->toStartWith('<?php');
});

test('repairing runtime config on a pod refreshes the settings the same way', function (): void {
    $env = podHostedEnvironment(capabilities: ['environment.ensure@1', 'environment.exec@1']);
    $this->runner->responses['environment.exec'] = ['success' => true, 'result' => ['exit_code' => 0, 'stdout' => '', 'stderr' => '']];

    expect(app(SiteProvisioningService::class)->repairRuntimeConfig($env)['success'])->toBeTrue()
        ->and(end($this->runner->calls)['params']['argv'][2])->toContain('lifna.settings.php');
});

test('runtime config on a pod reports a failed write without throwing', function (): void {
    $env = podHostedEnvironment(capabilities: ['environment.ensure@1', 'environment.exec@1']);
    $this->runner->responses['environment.exec'] = ['success' => true, 'result' => ['exit_code' => 1, 'stdout' => '', 'stderr' => 'Permission denied']];

    $result = app(SiteProvisioningService::class)->prepareRuntimeConfig($env);

    expect($result['success'])->toBeFalse()
        ->and($result['output'])->toContain('Permission denied');
});

test('runtime config on a pod whose agent cannot run commands is a warning, not an error', function (): void {
    $env = podHostedEnvironment();

    $result = app(SiteProvisioningService::class)->prepareRuntimeConfig($env);

    expect($result['success'])->toBeFalse()
        ->and($result['output'])->toContain('needs an agent update')
        ->and($this->runner->calls)->toBe([]);
});

test('scrubbing git credentials on a pod has nothing to do', function (): void {
    $env = podHostedEnvironment();

    expect(app(SiteProvisioningService::class)->scrubGitCredentials($env)['success'])->toBeTrue()
        ->and($this->runner->calls)->toBe([]);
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

    $this->artisan('lifna:env-place', ['site' => 'acme', 'env' => 'main', 'server' => 'pod-1'])
        ->expectsOutputToContain('lifna:env-move acme main pod-1')
        ->assertFailed();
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

test('pod job params can hold a codebase sync payload', function (): void {
    $pod = Server::factory()->create(['capabilities' => ['environment.exec@1']]);
    $lock = str_repeat('{"name":"drupal/core","version":"11.2.1"},', 8000);

    $job = app(PodJobService::class)->dispatch($pod, 'environment.exec', ['argv' => ['sh', '-c', 'cat > "$1"', 'sh', 'composer.lock'], 'stdin' => $lock]);

    expect(strlen($lock))->toBeGreaterThan(65535)
        ->and($job->fresh()->params['stdin'])->toBe($lock)
        ->and(file_get_contents(database_path('migrations/2026_12_16_223000_widen_pod_job_params.php')))->toContain("longText('params')");
});

test('a tag-only runner image on a pod is never reported current, because the pod may hold an old copy', function (): void {
    config(['lifna.docker.runner_images' => ['8.4' => 'ghcr.io/lifnaio/drupal-runner:8.4'] + config('lifna.docker.runner_images')]);
    $env = podHostedEnvironment(['php_version' => '8.4']);
    $this->runner->responses['environment.health'] = ['success' => true, 'result' => ['exists' => true, 'image' => 'ghcr.io/lifnaio/drupal-runner:8.4']];

    expect(app(SiteProvisioningService::class)->refreshRunnerContainer($env)['stale'])->toBeTrue();
});

test('pod environments get a memory cap so one site cannot starve the others', function (): void {
    config(['lifna.pod.environment_memory' => '1536m']);
    $env = podHostedEnvironment();
    $this->runner->responses['environment.ensure'] = ['success' => true, 'result' => ['docroot' => '/var/www/html/web', 'healthy' => true]];

    app(SiteProvisioningService::class)->createEnvironment($env->site, $env);

    expect($this->runner->calls[0]['params']['limits'])->toBe(['memory' => '1536m']);
});

test('pod environments send no limits when the memory cap is turned off', function (): void {
    config(['lifna.pod.environment_memory' => '']);
    $env = podHostedEnvironment();
    $this->runner->responses['environment.ensure'] = ['success' => true, 'result' => ['docroot' => '/var/www/html/web', 'healthy' => true]];

    app(SiteProvisioningService::class)->createEnvironment($env->site, $env);

    expect($this->runner->calls[0]['params']['limits'])->toBeNull();
});

test('a pod health check still asks drush whether drupal is installed when the front page errors', function (): void {
    $env = podHostedEnvironment();
    $this->runner->responses['environment.health'] = ['success' => true, 'result' => ['exists' => true, 'running' => true, 'http_status' => 500]];
    $this->runner->responses['environment.drush'] = ['success' => true, 'result' => ['exit_code' => 0, 'output' => "Successful\n"]];

    $health = app(SiteProvisioningService::class)->runHealthCheck($env);

    expect($health['success'])->toBeFalse()
        ->and($health['drush_status'])->toBeTrue()
        ->and(array_column($this->runner->calls, 'operation'))->toBe(['environment.health', 'environment.drush']);
});

test('a pod health check skips drush when the container is not running', function (): void {
    $env = podHostedEnvironment();
    $this->runner->responses['environment.health'] = ['success' => true, 'result' => ['exists' => true, 'running' => false]];

    $health = app(SiteProvisioningService::class)->runHealthCheck($env);

    expect($health['drush_status'])->toBeFalse()
        ->and(array_column($this->runner->calls, 'operation'))->toBe(['environment.health']);
});

test('creating a branch for a pod site goes through the production checkout and its mirror', function (): void {
    $github = Mockery::mock(GitHubService::class);
    $github->shouldReceive('siteToken')->andReturn('ghs_token789');
    app()->instance(GitHubService::class, $github);
    $env = podHostedEnvironment(
        ['type' => 'github', 'git_provider' => 'github', 'git_remote_url' => 'https://github.com/acme/site.git'],
        ['type' => 'production'],
        ['environment.ensure@1', 'git.fetch@1', 'git.push@1', 'environment.exec@1'],
    );
    $this->runner->responses['environment.exec'] = ['success' => true, 'result' => ['exit_code' => 0, 'stdout' => '', 'stderr' => '']];

    expect(app(SiteProvisioningService::class)->createBranch($env->site, 'pilot/security/run-9', 'main'))->toBeTrue();

    $operations = array_column($this->runner->calls, 'operation');
    $argvs = collect($this->runner->calls)->where('operation', 'environment.exec')->pluck('params.argv')->all();
    expect($operations[0])->toBe('git.fetch')
        ->and($operations)->toContain('git.push')
        ->and($argvs)->toContain(['git', 'branch', 'pilot/security/run-9', 'origin/main']);
});

function pinnedRunner(string $char = 'a'): array
{
    $digest = 'sha256:' . str_repeat($char, 64);
    $pinned = "ghcr.io/lifnaio/drupal-runner:8.4@{$digest}";
    config(['lifna.docker.runner_images' => ['8.4' => $pinned] + config('lifna.docker.runner_images'), 'lifna.docker.runner_refresh_backup_hours' => 0]);

    return [$pinned, $digest];
}

function runnerHealth(string $imageId, array $repoDigests, array $extra = []): array
{
    return ['success' => true, 'result' => array_merge(['exists' => true, 'running' => true, 'image' => 'ghcr.io/lifnaio/drupal-runner:8.4', 'image_id' => $imageId, 'repo_digests' => $repoDigests], $extra)];
}

const REFRESH_CAPS = ['environment.ensure@1', 'environment.refresh-runner@1'];

test('a pod environment whose image carries the pinned digest is current', function (): void {
    [, $digest] = pinnedRunner();
    $env = podHostedEnvironment(['php_version' => '8.4'], [], REFRESH_CAPS);
    $this->runner->responses['environment.health'] = runnerHealth('sha256:local', ["ghcr.io/lifnaio/drupal-runner@{$digest}"]);

    $result = app(SiteProvisioningService::class)->refreshRunnerContainer($env, recreate: true);

    expect($result['outcome'])->toBe('already_current')
        ->and($result['stale'])->toBeFalse()
        ->and(array_column($this->runner->calls, 'operation'))->toBe(['environment.health']);
});

test('a matching image name alone does not count as current', function (): void {
    [$pinned] = pinnedRunner();
    $env = podHostedEnvironment(['php_version' => '8.4'], [], REFRESH_CAPS);
    // An older agent only reports the reference string, which a moved tag or a label could fake.
    $this->runner->responses['environment.health'] = ['success' => true, 'result' => ['exists' => true, 'image' => $pinned]];

    $result = app(SiteProvisioningService::class)->refreshRunnerContainer($env);

    expect($result['stale'])->toBeTrue()
        ->and($result['output'])->toContain('cannot report verified image digests');
});

test('listing never changes anything and an update goes through the transactional refresh', function (): void {
    [$pinned, $digest] = pinnedRunner('b');
    $env = podHostedEnvironment(['php_version' => '8.4'], ['url' => 'https://acme.pod.example.com'], REFRESH_CAPS);
    $this->runner->responses['environment.health'] = runnerHealth('sha256:old', ['ghcr.io/lifnaio/drupal-runner@sha256:' . str_repeat('0', 64)]);

    $listed = app(SiteProvisioningService::class)->refreshRunnerContainer($env);
    expect($listed['stale'])->toBeTrue()
        ->and(array_column($this->runner->calls, 'operation'))->toBe(['environment.health']);

    $this->runner->responses['environment.refresh-runner'] = ['success' => true, 'result' => ['outcome' => 'updated', 'previous_image_id' => 'sha256:old', 'resulting_image_id' => 'sha256:new', 'php_version' => '8.4.20', 'requested_digest' => $digest]];
    $result = app(SiteProvisioningService::class)->refreshRunnerContainer($env, recreate: true);
    $call = collect($this->runner->calls)->firstWhere('operation', 'environment.refresh-runner');

    expect($result)->toMatchArray(['success' => true, 'recreated' => true, 'stale' => false, 'outcome' => 'updated', 'previous_image_id' => 'sha256:old', 'resulting_image_id' => 'sha256:new'])
        ->and($result['output'])->toContain('PHP 8.4.20')
        ->and(array_column($this->runner->calls, 'operation'))->not->toContain('environment.ensure')
        ->and($call['idempotent'])->toBeFalse()
        ->and($call['timeout'])->toBeGreaterThan(1800)
        ->and($call['params'])->toMatchArray([
            'site' => 'acme', 'container' => 'lifna-acme-main', 'network' => 'lifna-acme-net', 'image' => $pinned,
            'require_digest' => true, 'php_version' => '8.4',
        ])
        ->and($call['params']['volume'])->toBe("lifna-acme-main-{$env->site_id}-data")
        ->and($call['params'])->not->toHaveKey('env')
        ->and($env->fresh()->runner_update_outcome)->toBe('updated');
});

test('an older pod agent is never sent the unsafe recreate', function (): void {
    pinnedRunner('c');
    $env = podHostedEnvironment(['php_version' => '8.4']);
    $this->runner->responses['environment.health'] = runnerHealth('sha256:old', []);

    $result = app(SiteProvisioningService::class)->refreshRunnerContainer($env, recreate: true);

    expect($result['outcome'])->toBe('preflight_failed')
        ->and($result['success'])->toBeFalse()
        ->and($result['output'])->toContain('environment.refresh-runner@1')
        ->and($result['output'])->toContain('runs agent v')
        ->and($result['output'])->toContain('lifna:upgrade-pod-agents --server=')
        ->and(array_column($this->runner->calls, 'operation'))->toBe(['environment.health'])
        ->and($env->fresh()->status)->toBe('active');
});

test('a runner without a trusted digest is not rolled out', function (): void {
    config(['lifna.docker.runner_images' => ['8.4' => 'registry.example.com/runner:8.4'] + config('lifna.docker.runner_images'), 'lifna.docker.runner_refresh_backup_hours' => 0]);
    $env = podHostedEnvironment(['php_version' => '8.4'], [], REFRESH_CAPS);
    $this->runner->responses['environment.health'] = runnerHealth('sha256:old', []);

    $result = app(SiteProvisioningService::class)->refreshRunnerContainer($env, recreate: true);

    expect($result['outcome'])->toBe('preflight_failed')
        ->and($result['output'])->toContain('No trusted digest')
        ->and(array_column($this->runner->calls, 'operation'))->toBe(['environment.health']);
});

test('a rolled back update leaves the site running but still stale', function (): void {
    pinnedRunner('d');
    $env = podHostedEnvironment(['php_version' => '8.4'], [], REFRESH_CAPS);
    $this->runner->responses['environment.health'] = runnerHealth('sha256:old', []);
    $this->runner->responses['environment.refresh-runner'] = ['success' => false, 'error' => 'runner refresh failed at health_app and was rolled back', 'result' => [
        'outcome' => 'rolled_back', 'failed_stage' => 'health_app', 'previous_image_id' => 'sha256:old', 'resulting_image_id' => 'sha256:old',
        'rollback' => ['ok' => true, 'health' => ['app_status' => 200, 'drush' => true]],
    ]];

    $result = app(SiteProvisioningService::class)->refreshRunnerContainer($env, recreate: true);
    $env->refresh();

    expect($result)->toMatchArray(['success' => false, 'stale' => true, 'recreated' => false, 'outcome' => 'rolled_back', 'failed_stage' => 'health_app', 'resulting_image_id' => 'sha256:old'])
        ->and($result['rollback_health'])->toBe(['app_status' => 200, 'drush' => true])
        ->and($result['output'])->toContain('may still be vulnerable')
        ->and($env->status)->toBe('active')
        ->and($env->runner_update_outcome)->toBe('rolled_back');
});

test('a failed rollback marks the environment failed', function (): void {
    pinnedRunner('e');
    $env = podHostedEnvironment(['php_version' => '8.4'], [], REFRESH_CAPS);
    $this->runner->responses['environment.health'] = runnerHealth('sha256:old', []);
    $this->runner->responses['environment.refresh-runner'] = ['success' => false, 'error' => 'the rollback failed', 'result' => ['outcome' => 'rollback_failed', 'failed_stage' => 'start_candidate']];

    $result = app(SiteProvisioningService::class)->refreshRunnerContainer($env, recreate: true);
    $env->refresh();

    expect($result['outcome'])->toBe('rollback_failed')
        ->and($env->status)->toBe('failed')
        ->and($env->health_message)->toContain('manual recovery');
});

test('a preflight failure on the pod leaves the environment alone', function (): void {
    pinnedRunner('f');
    $env = podHostedEnvironment(['php_version' => '8.4'], [], REFRESH_CAPS);
    $this->runner->responses['environment.health'] = runnerHealth('sha256:old', []);
    $this->runner->responses['environment.refresh-runner'] = ['success' => false, 'error' => 'could not pull: registry unreachable', 'result' => ['outcome' => 'preflight_failed', 'failed_stage' => 'prepare_image']];

    $result = app(SiteProvisioningService::class)->refreshRunnerContainer($env, recreate: true);

    expect($result['outcome'])->toBe('preflight_failed')
        ->and($result['output'])->toContain('was not changed')
        ->and($env->fresh()->status)->toBe('active');
});

test('losing contact with the pod reports recovery as pending', function (): void {
    pinnedRunner('1');
    $env = podHostedEnvironment(['php_version' => '8.4'], [], REFRESH_CAPS);
    $this->runner->responses['environment.health'] = runnerHealth('sha256:old', []);
    $this->runner->responses['environment.refresh-runner'] = ['success' => false, 'status' => 'running', 'error' => 'The Pod did not finish environment.refresh-runner in time.'];

    $result = app(SiteProvisioningService::class)->refreshRunnerContainer($env, recreate: true);

    expect($result['outcome'])->toBe('recovery_pending')
        ->and($result['success'])->toBeFalse()
        ->and($env->fresh()->status)->toBe('active');
});

test('an unresolved earlier refresh blocks another until the pod shows it recovered', function (): void {
    pinnedRunner('2');
    $env = podHostedEnvironment(['php_version' => '8.4'], [], REFRESH_CAPS);
    PodJob::create(['job_id' => 'old-job', 'server_id' => $env->server_id, 'environment_id' => $env->id, 'operation' => 'environment.refresh-runner', 'operation_version' => 1,
        'params' => [], 'idempotency_key' => 'k', 'status' => 'running', 'timeout_seconds' => 60, 'expires_at' => now()->addHour()]);

    $result = app(SiteProvisioningService::class)->refreshRunnerContainer($env, recreate: true);
    expect($result['outcome'])->toBe('recovery_pending')
        ->and($this->runner->calls)->toBe([]);

    PodJob::where('job_id', 'old-job')->update(['status' => 'lost']);
    $this->runner->responses['environment.health'] = runnerHealth('sha256:old', [], ['runner_transaction' => ['id' => 'abc', 'stage' => 'rollback_failed', 'unresolved' => true]]);
    expect(app(SiteProvisioningService::class)->refreshRunnerContainer($env, recreate: true)['outcome'])->toBe('recovery_pending')
        ->and(array_column($this->runner->calls, 'operation'))->toBe(['environment.health']);

    $this->runner->responses['environment.health'] = runnerHealth('sha256:old', []);
    $this->runner->responses['environment.refresh-runner'] = ['success' => true, 'result' => ['outcome' => 'updated']];
    expect(app(SiteProvisioningService::class)->refreshRunnerContainer($env, recreate: true)['outcome'])->toBe('updated');
});

test('production needs a recent backup before its runner is replaced', function (): void {
    pinnedRunner('3');
    config(['lifna.docker.runner_refresh_backup_hours' => 24]);
    $env = podHostedEnvironment(['php_version' => '8.4'], ['type' => 'production'], REFRESH_CAPS);
    $this->runner->responses['environment.health'] = runnerHealth('sha256:old', []);
    $this->runner->responses['environment.refresh-runner'] = ['success' => true, 'result' => ['outcome' => 'updated']];

    $result = app(SiteProvisioningService::class)->refreshRunnerContainer($env, recreate: true);
    expect($result['outcome'])->toBe('preflight_failed')
        ->and($result['output'])->toContain('completed backup')
        ->and(array_column($this->runner->calls, 'operation'))->not->toContain('environment.refresh-runner');

    $env->site->backups()->create(['environment_id' => $env->id, 'type' => 'manual', 'status' => 'complete', 'storage_disk' => 'local']);
    expect(app(SiteProvisioningService::class)->refreshRunnerContainer($env, recreate: true)['outcome'])->toBe('updated');
});

test('the patched php minimum is sent to the pod', function (): void {
    pinnedRunner('4');
    config(['lifna.docker.runner_minimum_php' => '8.3.31 8.4.20']);
    $env = podHostedEnvironment(['php_version' => '8.4'], [], REFRESH_CAPS);
    $this->runner->responses['environment.health'] = runnerHealth('sha256:old', []);
    $this->runner->responses['environment.refresh-runner'] = ['success' => true, 'result' => ['outcome' => 'updated']];

    app(SiteProvisioningService::class)->refreshRunnerContainer($env, recreate: true);

    expect(collect($this->runner->calls)->firstWhere('operation', 'environment.refresh-runner')['params']['minimum_php'])->toBe('8.4.20');
});

test('a docker failure on the pod is not mistaken for a missing container', function (): void {
    pinnedRunner('5');
    $env = podHostedEnvironment(['php_version' => '8.4'], [], REFRESH_CAPS);
    $this->runner->responses['environment.health'] = ['success' => false, 'error' => 'could not inspect lifna-acme-main: Cannot connect to the Docker daemon'];

    $result = app(SiteProvisioningService::class)->refreshRunnerContainer($env, recreate: true);

    expect($result['success'])->toBeFalse()
        ->and($result['output'])->toContain('Could not inspect')
        ->and(array_column($this->runner->calls, 'operation'))->toBe(['environment.health']);
});

test('pods are sent the runner pinned to its published digest, so they fetch a rebuilt image', function (): void {
    $digest = 'sha256:' . str_repeat('f', 64);
    config(['lifna.docker.resolve_runner_digests' => true, 'lifna.docker.runner_images' => ['8.4' => 'ghcr.io/lifnaio/drupal-runner:8.4'] + config('lifna.docker.runner_images')]);
    Cache::flush();
    Http::fake([
        'ghcr.io/token*' => Http::response(['token' => 'anon']),
        'ghcr.io/v2/*' => Http::response('', 200, ['Docker-Content-Digest' => $digest]),
    ]);
    $env = podHostedEnvironment(['php_version' => '8.4']);

    app(SiteProvisioningService::class)->createEnvironment($env->site, $env);
    $ensure = collect($this->runner->calls)->firstWhere('operation', 'environment.ensure');

    expect($ensure['params']['image'])->toBe("ghcr.io/lifnaio/drupal-runner:8.4@{$digest}");

    $this->runner->responses['environment.health'] = runnerHealth('sha256:x', ["ghcr.io/lifnaio/drupal-runner@{$digest}"]);
    expect(app(SiteProvisioningService::class)->refreshRunnerContainer($env)['stale'])->toBeFalse();
});

function connectablePodEnvironment(array $capabilities, array $envAttributes = []): Environment
{
    $github = Mockery::mock(GitHubService::class);
    $github->shouldReceive('siteToken')->andReturn('ghs_repotoken123');
    app()->instance(GitHubService::class, $github);

    return podHostedEnvironment(
        ['type' => 'github', 'git_provider' => 'github', 'git_remote_url' => 'https://github.com/acme/site.git', 'git_default_branch' => 'main', 'db_driver' => 'sqlite', 'hosting' => 'dedicated'],
        array_merge(['branch' => 'main', 'server_path' => 'lifna-acme-main-data', 'status' => 'active'], $envAttributes),
        $capabilities,
    );
}

test('connecting a repository on a live pod site swaps in a runner with the mirror only once it is healthy', function (): void {
    $env = connectablePodEnvironment(['environment.ensure@1', 'environment.exec@1', 'git.fetch@1', 'environment.refresh-runner@1', 'environment.refresh-runner@2']);
    $this->runner->responses['environment.refresh-runner'] = ['success' => true, 'result' => ['outcome' => 'updated', 'adds_git_mirror' => true]];
    $this->runner->responses['environment.exec'] = ['success' => true, 'result' => ['exit_code' => 0, 'stdout' => "main\ntrunk\n", 'stderr' => '']];

    $result = app(SiteProvisioningService::class)->connectRepository($env);

    expect($result['success'])->toBeTrue($result['output'])
        ->and($result['branches'])->toBe(['main', 'trunk'])
        ->and(array_column($this->runner->calls, 'operation'))->toBe(['environment.exec', 'git.fetch', 'environment.refresh-runner', 'environment.exec', 'environment.exec', 'environment.exec'])
        ->and(array_column($this->runner->calls, 'operation'))->not->toContain('environment.ensure');
    $attach = $this->runner->calls[0]['params'];
    $refresh = $this->runner->calls[2];
    expect($attach['argv'][2])->toContain('LIFNA_SENSITIVE')
        ->and($attach['env'])->toMatchArray(['LIFNA_BRANCH' => 'main', 'LIFNA_ORIGIN' => 'https://github.com/acme/site.git'])
        ->and(json_encode($attach))->not->toContain('ghs_repotoken123')
        ->and($refresh['version'])->toBe(2)
        ->and($refresh['params']['git']['mirror_volume'])->toEndWith('-git')
        ->and($refresh['params']['container'])->toBe('lifna-acme-main')
        ->and(json_encode($refresh['params']))->not->toContain('ghs_repotoken123');
});

test('a live pod site whose agent cannot swap runners is refused before anything changes', function (): void {
    $env = connectablePodEnvironment(['environment.ensure@1', 'environment.exec@1', 'git.fetch@1', 'environment.refresh-runner@1']);

    $result = app(SiteProvisioningService::class)->connectRepository($env);

    expect($result['success'])->toBeFalse()
        ->and($result['output'])->toStartWith('Nothing was changed.')
        ->and($result['output'])->toContain('environment.refresh-runner@2')
        ->and($this->runner->calls)->toBe([]);
});

test('when the replacement runner fails its checks the site keeps its current container', function (): void {
    $env = connectablePodEnvironment(['environment.ensure@1', 'environment.exec@1', 'git.fetch@1', 'environment.refresh-runner@2']);
    $this->runner->responses['environment.refresh-runner'] = ['success' => false, 'error' => 'health_app: HTTP 500', 'result' => ['outcome' => 'rolled_back']];
    $this->runner->responses['environment.exec'] = ['success' => true, 'result' => ['exit_code' => 0, 'stdout' => '', 'stderr' => '']];

    $result = app(SiteProvisioningService::class)->connectRepository($env);

    expect($result['success'])->toBeFalse()
        ->and($result['output'])->toContain('kept running on its current container')
        ->and(array_column($this->runner->calls, 'operation'))->not->toContain('environment.ensure');
});

test('a stopped pod environment has no visitors, so it is recreated with the mirror', function (): void {
    $env = connectablePodEnvironment(['environment.ensure@1', 'environment.exec@1', 'git.fetch@1'], ['status' => 'paused']);
    $this->runner->responses['environment.ensure'] = ['success' => true, 'result' => ['docroot' => '/var/www/html/web', 'healthy' => true]];
    $this->runner->responses['environment.exec'] = ['success' => true, 'result' => ['exit_code' => 0, 'stdout' => "main\n", 'stderr' => '']];

    $result = app(SiteProvisioningService::class)->connectRepository($env);

    expect($result['success'])->toBeTrue($result['output'])
        ->and(array_column($this->runner->calls, 'operation'))->toBe(['environment.exec', 'git.fetch', 'environment.ensure', 'environment.exec', 'environment.exec', 'environment.exec'])
        ->and($this->runner->calls[2]['params']['git']['mirror_volume'])->toEndWith('-git');
});

test('rolling back a repository connection on a pod restores the checkout in the container', function (): void {
    $env = podHostedEnvironment([], ['server_path' => 'lifna-acme-main-data'], ['environment.ensure@1', 'environment.exec@1']);
    $this->runner->responses['environment.exec'] = ['success' => true, 'result' => ['exit_code' => 0, 'stdout' => '', 'stderr' => '']];

    $result = app(SiteProvisioningService::class)->finishRepositoryConnection($env, rollBack: true);

    expect($result['success'])->toBeTrue()
        ->and($this->runner->calls[0]['operation'])->toBe('environment.exec')
        ->and($this->runner->calls[0]['params']['argv'][2])->toContain('mv .lifna-connect/git .git');
});

test('starting the installer over on a pod empties an unfinished install only', function (string $stdout, int $exit, bool $success, string $message): void {
    $env = podHostedEnvironment(['db_driver' => 'mariadb'], ['db_name' => 'acme_main', 'db_user' => 'acme_main', 'drupal_installed_at' => null], ['environment.ensure@1', 'environment.exec@1']);
    $this->runner->responses['environment.exec'] = ['success' => true, 'result' => ['exit_code' => $exit, 'stdout' => $stdout, 'stderr' => $exit === 0 ? '' : 'Could not read the database.']];

    $result = app(SiteProvisioningService::class)->restartBrowserInstall($env);

    expect($result['success'])->toBe($success)
        ->and($result['message'])->toContain($message);
})->with([
    'unfinished' => ['lifna-emptied', 0, true, 'Emptied the'],
    'installed' => ['lifna-installed', 0, false, 'already installed'],
    'unreadable' => ['', 1, false, 'Could not read the database'],
    'unclear answer' => ['', 0, false, 'no clear answer'],
]);

test('starting the installer over never touches a site already marked as installed', function (): void {
    $env = podHostedEnvironment(['db_driver' => 'mariadb'], ['db_name' => 'acme_main', 'db_user' => 'acme_main', 'drupal_installed_at' => now()], ['environment.ensure@1', 'environment.exec@1']);

    expect(app(SiteProvisioningService::class)->restartBrowserInstall($env)['success'])->toBeFalse()
        ->and($this->runner->calls)->toBe([]);
});

test('starting the installer over on a pod with an old agent explains itself', function (): void {
    $env = podHostedEnvironment(['db_driver' => 'mariadb'], ['db_name' => 'acme_main', 'db_user' => 'acme_main', 'drupal_installed_at' => null]);

    expect(app(SiteProvisioningService::class)->restartBrowserInstall($env))->toMatchArray(['success' => false])
        ->and($this->runner->calls)->toBe([]);
});
