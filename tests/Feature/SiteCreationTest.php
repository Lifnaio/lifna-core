<?php

use App\Jobs\ProvisionSiteJob;
use App\Models\Action;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Services\ActionRecorder;
use App\Services\DeploymentService;
use App\Services\EnvironmentService;
use App\Services\GitHubService;
use App\Services\MockSiteProvisioningService;
use App\Services\RealSiteProvisioningService;
use App\Services\SiteProvisioningService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
});

test('customer can create new Drupal CMS site', function (): void {
    Queue::fake();

    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    $response = $this->actingAs($user)->post(route('sites.store'), [
        'name' => 'My Drupal Site',
        'slug' => 'my-drupal-site',
        'type' => 'new',
    ]);

    $response->assertRedirect();

    $site = Site::where('slug', 'my-drupal-site')->first();
    expect($site)->not->toBeNull();
    expect($site->type)->toBe('new');
    expect($site->status)->toBe('provisioning');
    expect($site->billing_status)->toBe('free');
    expect($site->php_version)->toBe('8.4');
    expect($site->db_driver)->toBe('mariadb');

    Queue::assertPushed(ProvisionSiteJob::class);
});

test('customer can choose PHP runtime version during site creation', function (): void {
    Queue::fake();

    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    $this->actingAs($user)->post(route('sites.store'), [
        'name' => 'Runtime Site',
        'slug' => 'runtime-site',
        'type' => 'new',
        'php_version' => '8.5',
    ])->assertRedirect();

    $site = Site::where('slug', 'runtime-site')->first();

    expect($site->php_version)->toBe('8.5');
});

test('new sites cannot choose legacy PHP 8.3', function (): void {
    Queue::fake();

    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    $this->actingAs($user)
        ->get(route('sites.create'))
        ->assertOk()
        ->assertSee('value="8.4"', false)
        ->assertSee('value="8.5"', false)
        ->assertDontSee('value="8.3"', false);

    $this->actingAs($user)->post(route('sites.store'), [
        'name' => 'Legacy Runtime',
        'slug' => 'legacy-runtime',
        'type' => 'new',
        'php_version' => '8.3',
    ])->assertSessionHasErrors(['php_version']);

    expect(Site::where('slug', 'legacy-runtime')->exists())->toBeFalse();
});

test('site creation form does not expose solr controls', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    $this->actingAs($user)
        ->get(route('sites.create'))
        ->assertOk()
        ->assertSee('PHP version')
        ->assertDontSee('Solr');
});

test('site creation rejects unsupported runtime versions', function (): void {
    Queue::fake();

    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    $this->actingAs($user)->post(route('sites.store'), [
        'name' => 'Old Runtime',
        'slug' => 'old-runtime',
        'type' => 'new',
        'php_version' => '8.2',
    ])->assertSessionHasErrors(['php_version']);

    expect(Site::where('slug', 'old-runtime')->exists())->toBeFalse();
});

test('GitHub import requires a connected account', function (): void {
    Queue::fake();

    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    $this->actingAs($user)->post(route('sites.store'), [
        'name' => 'Imported Site',
        'slug' => 'imported-site',
        'type' => 'github',
        'github_repository' => 'example/drupal-site',
    ])->assertSessionHasErrors(['github_repository']);

    expect(Site::where('slug', 'imported-site')->exists())->toBeFalse();
    Queue::assertNotPushed(ProvisionSiteJob::class);
});

test('customer can import connected GitHub repository', function (): void {
    Queue::fake();

    Http::fake([
        'https://api.github.com/repos/example/private-drupal' => Http::response([
            'full_name' => 'example/private-drupal',
            'clone_url' => 'https://github.com/example/private-drupal.git',
            'default_branch' => 'trunk',
            'private' => true,
        ], 200),
    ]);

    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');
    $user->forceFill([
        'github_id' => '12345',
        'github_username' => 'octocat',
        'github_connected_at' => now(),
    ]);
    $user->github_token = 'gho_connected_token';
    $user->save();

    $response = $this->actingAs($user)->post(route('sites.store'), [
        'name' => 'Private Drupal',
        'slug' => 'private-drupal',
        'type' => 'github',
        'github_repository' => 'example/private-drupal',
        'git_develop_branch' => 'develop',
    ]);

    $response->assertRedirect();

    $site = Site::where('slug', 'private-drupal')->first();
    expect($site)->not->toBeNull();
    expect($site->type)->toBe('github');
    expect($site->git_remote_url)->toBe('https://github.com/example/private-drupal.git');
    expect($site->git_default_branch)->toBe('trunk');
    expect($site->git_provider)->toBe('github');
    expect($site->getGitTokenDecrypted())->toBe('gho_connected_token');

    Queue::assertPushed(ProvisionSiteJob::class);
});

test('github import configures the push webhook when a webhook secret is set', function (): void {
    Queue::fake();
    config()->set('lifna.github.webhook_secret', 'github-webhook-secret');

    Http::fake([
        'https://api.github.com/repos/example/private-drupal' => Http::response([
            'full_name' => 'example/private-drupal',
            'clone_url' => 'https://github.com/example/private-drupal.git',
            'default_branch' => 'main',
            'private' => true,
        ], 200),
        'https://api.github.com/repos/example/private-drupal/hooks?per_page=100' => Http::response([], 200),
        'https://api.github.com/repos/example/private-drupal/hooks' => Http::response(['id' => 123], 201),
    ]);

    $user = User::factory()->create([
        'account_type' => 'customer',
        'github_id' => '12345',
        'github_username' => 'octocat',
        'github_connected_at' => now(),
    ]);
    $user->assignRole('customer');
    $user->github_token = 'gho_connected_token';
    $user->save();

    $this->actingAs($user)->post(route('sites.store'), [
        'name' => 'Private Drupal',
        'slug' => 'private-drupal-hooks',
        'type' => 'github',
        'github_repository' => 'example/private-drupal',
    ])->assertRedirect();

    Http::assertSent(fn ($request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.github.com/repos/example/private-drupal/hooks'
        && $request['name'] === 'web'
        && $request['active'] === true
        && $request['events'] === ['push', 'pull_request']
        && $request['config']['url'] === route('api.github.webhook')
        && $request['config']['secret'] === 'github-webhook-secret'
        && $request->hasHeader('Authorization', 'Bearer gho_connected_token'));
});

test('provision job uses fresh github token from the database', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');
    $site = Site::factory()->for($user)->create([
        'type' => 'github',
        'git_remote_url' => 'https://github.com/example/private-drupal.git',
        'git_provider' => 'github',
        'git_default_branch' => 'main',
        'status' => 'provisioning',
    ]);

    $queuedSiteSnapshot = $site;
    $site->fresh()->update(['git_token' => 'gho_latest_token']);

    $provisioner = new class extends MockSiteProvisioningService
    {
        public ?string $tokenSeenByCreateEnvironment = null;

        public function createEnvironment(Site $site, Environment $env): bool
        {
            $this->tokenSeenByCreateEnvironment = $site->getGitTokenDecrypted();

            return parent::createEnvironment($site, $env);
        }

        public function runGitCommand(Environment $env, array $args): array
        {
            if ($args === ['show', 'origin/main:composer.lock']) {
                return [
                    'success' => true,
                    'output' => json_encode([
                        'packages' => [
                            [
                                'name' => 'drupal/core',
                                'version' => '10.4.0',
                                'require' => ['php' => '^8.3'],
                            ],
                        ],
                    ], JSON_THROW_ON_ERROR),
                    'exit_code' => 0,
                ];
            }

            return parent::runGitCommand($env, $args);
        }
    };
    app()->instance(SiteProvisioningService::class, $provisioner);

    (new ProvisionSiteJob($queuedSiteSnapshot))->handle(
        $provisioner,
        app(EnvironmentService::class),
        app(DeploymentService::class),
        app(ActionRecorder::class),
    );

    expect($provisioner->tokenSeenByCreateEnvironment)->toBe('gho_latest_token');
    expect($site->fresh()->status)->toBe('active');
});

test('GitHub import requires repository selection', function (): void {
    Queue::fake();

    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');
    $user->forceFill([
        'github_id' => '12345',
        'github_username' => 'octocat',
        'github_connected_at' => now(),
    ]);
    $user->github_token = 'gho_connected_token';
    $user->save();

    $this->actingAs($user)->post(route('sites.store'), [
        'name' => 'Missing Repo',
        'slug' => 'missing-repo',
        'type' => 'github',
    ])->assertSessionHasErrors(['github_repository']);

    expect(Site::where('slug', 'missing-repo')->exists())->toBeFalse();
    Queue::assertNotPushed(ProvisionSiteJob::class);
});

test('GitLab import is not accepted while the integration is paused', function (): void {
    Queue::fake();

    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    $this->actingAs($user)->post(route('sites.store'), [
        'name' => 'GitLab Site',
        'slug' => 'gitlab-site',
        'type' => 'gitlab',
        'git_remote_url' => 'https://gitlab.com/example/drupal-site.git',
    ])->assertSessionHasErrors(['type']);

    expect(Site::where('slug', 'gitlab-site')->exists())->toBeFalse();
    Queue::assertNotPushed(ProvisionSiteJob::class);
});

test('free site has no billing at creation', function (): void {
    Queue::fake();

    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    $this->actingAs($user)->post(route('sites.store'), [
        'name' => 'Free Site',
        'slug' => 'free-site',
        'type' => 'new',
    ]);

    $site = Site::where('slug', 'free-site')->first();
    expect($site->billing_status)->toBe('free');
    expect($site->stripe_subscription_id)->toBeNull();
});

test('real provisioner leaves new Drupal sites for browser installer', function (): void {
    $env = Environment::factory()->for(Site::factory())->create();

    expect((new RealSiteProvisioningService)->runtimeSpec($env->site, $env)['env']['LIFNA_AUTO_INSTALL'])->toBe('0');
});

test('runner heal disables Drupal asset aggregation for predictable CSS serving', function (): void {
    $source = file_get_contents(base_path('docker/drupal-runner/lifna-heal.sh'));

    expect($source)
        ->toContain('system.performance')
        ->toContain(".preprocess', false")
        ->toContain('Disabled CSS/JS aggregation');
});

test('runner enables compression and static asset browser caching', function (): void {
    $dockerfile = file_get_contents(base_path('docker/drupal-runner/Dockerfile'));

    expect($dockerfile)
        ->toContain('a2enmod rewrite headers remoteip deflate expires')
        ->toContain('lifna-performance.conf')
        ->toContain('AddOutputFilterByType DEFLATE')
        ->toContain('ExpiresByType text/css "access plus 1 month"')
        ->toContain('ExpiresByType application/javascript "access plus 1 month"');
});

test('runner ships the PHP settings Drupal\'s status report asks for', function (): void {
    $dockerfile = file_get_contents(base_path('docker/drupal-runner/Dockerfile'));

    expect($dockerfile)
        ->toContain('output_buffering = 2"')
        ->toContain('docker-php-ext-install /usr/src/apcu')
        ->toContain('apc.shm_size = 64M');
});

test('runner healthcheck does not depend on Drupal bootstrap', function (): void {
    $dockerfile = file_get_contents(base_path('docker/drupal-runner/Dockerfile'));
    $entrypoint = file_get_contents(base_path('docker/drupal-runner/entrypoint.sh'));

    expect($dockerfile)
        ->toContain('http://localhost/lifna-healthz')
        ->not->toContain('http://localhost/ > /dev/null')
        ->and($entrypoint)
        ->toContain('"${DRUPAL_DOCROOT}/lifna-healthz"')
        ->toContain("printf 'ok\\n'")
        ->toContain('install/bootstrap state');
});

test('runner supports legacy root Drupal docroots without masking missing Drupal', function (): void {
    $entrypoint = file_get_contents(base_path('docker/drupal-runner/entrypoint.sh'));
    $provisioner = file_get_contents(app_path('Services/RealSiteProvisioningService.php'));

    expect($entrypoint)
        ->toContain('DRUPAL_DOCROOT="/var/www/html/web"')
        ->toContain('[ -f /var/www/html/public_html/index.php ] && [ -d /var/www/html/public_html/core ]')
        ->toContain('Apache will serve /var/www/html/public_html')
        ->toContain('[ -f /var/www/html/index.php ] && [ -d /var/www/html/core ]')
        ->toContain('Apache will serve /var/www/html')
        ->toContain('"${DRUPAL_DOCROOT}/lifna-healthz"')
        ->toContain('<Directory \"${DRUPAL_DOCROOT}\">')
        ->and($provisioner)
        ->toContain('waitForDrupalDocroot')
        ->toContain('/var/www/html/web /var/www/html/public_html /var/www/html')
        ->toContain('did not create a Drupal document root');
});

test('composer docroot detection normalizes relative path components', function (string $root, string $expected): void {
    $composer = tempnam(sys_get_temp_dir(), 'lifna-composer-');
    file_put_contents($composer, json_encode(['extra' => ['drupal-scaffold' => ['locations' => ['web-root' => $root]]]]));

    try {
        foreach ([base_path('docker/drupal-runner/entrypoint.sh'), app_path('Services/RealSiteProvisioningService.php')] as $file) {
            $source = file_get_contents($file);
            preg_match("/php -r '\\n(.*?)\\n' 2>\/dev\/null/s", $source, $matches);
            expect($matches)->toHaveCount(2);

            $code = str_replace('"/var/www/html/composer.json"', var_export($composer, true), $matches[1]);
            $process = new Symfony\Component\Process\Process([PHP_BINARY, '-r', $code]);
            $process->mustRun();
            expect($process->getOutput())->toBe($expected);
        }
    } finally {
        unlink($composer);
    }
})->with([
    ['./web', '/var/www/html/web'],
    ['web/', '/var/www/html/web'],
    ['./public_html', '/var/www/html/public_html'],
    ['.', '/var/www/html'],
]);

test('runner hands the cdn visitor hostname to drupal as the forwarded host', function (): void {
    $entrypoint = file_get_contents(base_path('docker/drupal-runner/entrypoint.sh'));

    expect($entrypoint)
        ->toContain('SetEnvIf X-Lifna-Host "^([A-Za-z0-9.-]+)$" LIFNA_PUBLIC_HOST=$1')
        ->toContain('RequestHeader set X-Forwarded-Host "%{LIFNA_PUBLIC_HOST}e" env=LIFNA_PUBLIC_HOST');
});

test('runner redirects pending installs to Drupal installer', function (): void {
    $entrypoint = file_get_contents(base_path('docker/drupal-runner/entrypoint.sh'));
    $heal = file_get_contents(base_path('docker/drupal-runner/lifna-heal.sh'));
    $provisioner = file_get_contents(app_path('Services/RealSiteProvisioningService.php'));

    expect($entrypoint)
        ->toContain('.lifna-install-pending')
        ->toContain('LIFNA_INSTALLER_REDIRECT')
        ->toContain('/core/install.php')
        ->toContain('while [ -f /var/www/html/.lifna-install-pending ]');

    expect($heal)
        ->toContain('placeholder-for-uid-1')
        ->toContain('removed installer redirect marker');

    expect($provisioner)
        ->toContain('clearInstallPendingMarker')
        ->toContain("rm', '-f', '/var/www/html/.lifna-install-pending'");
});

test('runner keeps managed database settings after imported settings', function (): void {
    $entrypoint = file_get_contents(base_path('docker/drupal-runner/entrypoint.sh'));

    expect($entrypoint)
        ->toContain('sed -i "/^\\/\\/ LIFNA_SETTINGS_INCLUDE$/,/^}$/d"')
        ->toContain('lifna.settings.php loader placed last.');
});

test('real provisioner never removes an environment volume during create or retry', function (): void {
    $source = file_get_contents(app_path('Services/RealSiteProvisioningService.php'));
    $createSection = explode('public function deleteEnvironment', $source, 2)[0];

    expect($createSection)
        ->not->toContain("'volume', 'rm', '-f', \$volume");
});

test('real provisioner scopes persistent volumes to site id', function (): void {
    $site = Site::factory()->make(['slug' => 'same-project']);
    $site->id = 42;
    $env = Environment::factory()->make(['slug' => 'main']);

    $provisioner = new RealSiteProvisioningService;
    $volumeName = new ReflectionMethod($provisioner, 'volumeName');
    $mariadbVolumeName = new ReflectionMethod($provisioner, 'mariadbVolumeName');

    expect($volumeName->invoke($provisioner, $site, $env))
        ->toBe('lifna-same-project-main-42-data')
        ->and($mariadbVolumeName->invoke($provisioner, $site))
        ->toBe('lifna-same-project-db-42-data');
});

test('real provisioner keeps an existing recorded legacy environment volume', function (): void {
    $site = Site::factory()->make(['slug' => 'existing-project']);
    $site->id = 42;
    $env = Environment::factory()->make([
        'slug' => 'main',
        'server_path' => 'lifna-existing-project-main-data',
    ]);

    $provisioner = new RealSiteProvisioningService;
    $volumeName = new ReflectionMethod($provisioner, 'volumeName');

    expect($volumeName->invoke($provisioner, $site, $env))
        ->toBe('lifna-existing-project-main-data');
});

test('real provisioner labels runtime resources with database ids', function (): void {
    $source = file_get_contents(app_path('Services/RealSiteProvisioningService.php'));
    $env = Environment::factory()->for(Site::factory())->create();
    $labels = (new RealSiteProvisioningService)->runtimeSpec($env->site, $env)['labels'];

    expect($labels['lifna.site_id'])->toBe((string) $env->site_id)
        ->and($labels['lifna.environment_id'])->toBe((string) $env->id)
        ->and($source)->toContain('{{ with index .Config.Labels "lifna.site_id" }}{{ . }}{{ end }}');
});

test('tenant cleanup only preserves legacy volumes still recorded by active sites', function (): void {
    $source = file_get_contents(app_path('Console/Commands/CleanupTenantsCommand.php'));

    expect($source)
        ->toContain('$expectedVolumes[] = $serverPath')
        ->toContain('! str_contains($env->server_path, \'-\' . $site->id . \'-data\')')
        ->toContain("'lifna-' . \$site['slug'] . '-db-' . \$site['id'] . '-data'")
        ->toContain('$site[\'uses_legacy_volume\'] && $volume === \'lifna-\' . $site[\'slug\'] . \'-db-data\'');
});

test('real provisioner requires github token only before first clone', function (): void {
    $source = file_get_contents(app_path('Services/RealSiteProvisioningService.php'));

    expect($source)
        ->toContain('blank($env->server_path) && blank($gitToken)')
        ->toContain('GitHub token missing. Reconnect GitHub and retry provisioning.');
});

test('runner supports current Drupal commerce platform requirements', function (): void {
    $dockerfile = file_get_contents(base_path('docker/drupal-runner/Dockerfile'));
    $build = file_get_contents(base_path('docker/drupal-runner/build.sh'));
    $workflow = file_get_contents(base_path('.github/workflows/deploy-production.yml'));

    expect($dockerfile)
        ->toContain('ARG PHP_VERSION=8.4')
        ->toContain('FROM public.ecr.aws/docker/library/php:${PHP_VERSION}-apache')
        ->toContain('bcmath')
        ->toContain('PHP_VERSION_ID < 80500 ? "opcache" : ""')
        ->and($build)
        ->toContain('for version in 8.3 8.4 8.5')
        ->toContain('./pull-official.sh "php:${version}-apache"')
        ->toContain('docker build --build-arg')
        ->not->toContain('docker build --pull')
        ->toContain('lifna/drupal-runner:${version}')
        ->toContain('lifna/drupal-runner:1.0')
        ->and($workflow)
        ->toContain('lifna/drupal-runner:8.3')
        ->toContain('lifna/drupal-runner:8.4')
        ->toContain('lifna/drupal-runner:8.5')
        ->toContain('extension_loaded("Zend OPcache")')
        ->toContain('version_compare(PHP_VERSION')
        ->toContain('8.4.1')
        ->toContain('bcmath|pdo_mysql');
});

test('every supported PHP version has a runner image and a weekly rebuild', function (): void {
    $rebuild = file_get_contents(base_path('.github/workflows/rebuild-runner.yml'));

    $images = config('lifna.docker.runner_images');

    foreach (config('lifna.supported_php_versions') as $version) {
        expect($images[$version] ?? null)->toBe("ghcr.io/lifnaio/drupal-runner:{$version}");
    }

    expect(config('lifna.supported_php_versions'))->toContain('8.3', '8.4', '8.5')->not->toContain('8.6')
        ->and(Site::phpVersionsForNewSites())->toBe(['8.4', '8.5'])
        ->and(Site::phpVersionsForNewSites())->toContain(config('lifna.default_php_version'))
        ->and(substr_count($rebuild, 'for version in 8.3 8.4 8.5; do'))->toBe(2);
});

test('runner images are published where pods can pull them', function (): void {
    $publish = file_get_contents(base_path('.github/workflows/runner-image.yml'));
    $build = file_get_contents(base_path('docker/drupal-runner/build.sh'));

    expect($build)->toContain('-t "ghcr.io/lifnaio/drupal-runner:${version}"')
        ->toContain('docker tag lifna/drupal-runner:8.4 ghcr.io/lifnaio/drupal-runner:1.0')
        ->and($publish)->toContain('packages: write')
        ->toContain('docker login ghcr.io')
        ->toContain('for tag in 8.3 8.4 8.5 1.0; do')
        ->toContain('docker push "ghcr.io/lifnaio/drupal-runner:${tag}"')
        ->and(config('lifna.docker.runner_image'))->toBe('ghcr.io/lifnaio/drupal-runner:1.0');
});

test('real provisioner selects runner images from the environment PHP version', function (): void {
    $source = file_get_contents(app_path('Services/RealSiteProvisioningService.php'));

    expect($source)
        ->toContain('runnerImageFor')
        ->toContain('$env->phpVersion()')
        ->toContain("'LIFNA_PHP_VERSION' =>")
        ->not->toContain('LIFNA_SOLR_VERSION')
        ->not->toContain('solrImageFor')
        ->not->toContain('solr-precreate');
});

test('runner keeps composer cache writable on preserved volumes', function (): void {
    $entrypoint = file_get_contents(base_path('docker/drupal-runner/entrypoint.sh'));

    expect($entrypoint)
        ->toContain('Composer home/cache must exist on every boot')
        ->toContain('mkdir -p /var/www/.composer /var/www/.cache')
        ->toContain('chown -R www-data:www-data /var/www/.composer /var/www/.cache /var/www/html');

    expect(strpos($entrypoint, 'Composer home/cache must exist on every boot'))
        ->toBeLessThan(strpos($entrypoint, 'if [ ! -f composer.json ]; then'));
});

test('runner neutralizes imported redis overrides when Lifna redis is disabled', function (): void {
    $heal = file_get_contents(base_path('docker/drupal-runner/lifna-heal.sh'));
    $provisioner = file_get_contents(app_path('Services/RealSiteProvisioningService.php'));

    expect($heal)
        ->toContain('LIFNA_REDIS_ENABLED')
        ->toContain('LIFNA_DISABLED_IMPORTED_REDIS')
        ->toContain('redis.services.yml')
        ->toContain('settings.ddev.redis.php')
        ->and($provisioner)
        ->toContain("'LIFNA_REDIS_ENABLED' =>");
});

test('runner enforces site search and IP access controls', function (): void {
    $source = file_get_contents(app_path('Services/RealSiteProvisioningService.php'));
    $entrypoint = file_get_contents(base_path('docker/drupal-runner/entrypoint.sh'));
    $dockerfile = file_get_contents(base_path('docker/drupal-runner/Dockerfile'));

    expect($source)
        ->toContain("'LIFNA_HIDE_FROM_SEARCH_ENGINES' =>")
        ->toContain("'LIFNA_ACCESS_ALLOWED_IPS' =>")
        ->and($dockerfile)
        ->toContain('remoteip')
        ->and($entrypoint)
        ->toContain('RemoteIPHeader X-Forwarded-For')
        ->toContain('X-Robots-Tag')
        ->toContain('Require ip');
});

test('runner disables PHP assertions for production environments only', function (): void {
    $source = file_get_contents(app_path('Services/RealSiteProvisioningService.php'));
    $entrypoint = file_get_contents(base_path('docker/drupal-runner/entrypoint.sh'));
    $dockerfile = file_get_contents(base_path('docker/drupal-runner/Dockerfile'));

    expect($source)
        ->toContain("'LIFNA_ENVIRONMENT_TYPE' => (string) \$env->type")
        ->and($dockerfile)
        ->toContain('zend.assertions = -1')
        ->and($entrypoint)
        ->toContain('"${LIFNA_ENVIRONMENT_TYPE}" != "production"')
        ->toContain('zend.assertions = 1')
        ->toContain('zend.assertions = -1');
});

test('customer can retry failed site provisioning', function (): void {
    Queue::fake();

    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');
    $site = Site::factory()->for($user)->create([
        'name' => 'Retry Me',
        'slug' => 'retry-me',
        'status' => 'failed',
    ]);
    $env = Environment::factory()->for($site)->create([
        'status' => 'failed',
        'server_path' => null,
        'health_message' => 'Previous provisioning failed.',
    ]);
    $failedAction = Action::create([
        'site_id' => $site->id,
        'environment_id' => $env->id,
        'user_id' => $user->id,
        'type' => 'provision',
        'status' => 'failed',
        'message' => 'Provisioning failed.',
        'started_at' => now()->subMinute(),
        'finished_at' => now(),
    ]);

    $response = $this->actingAs($user)->post(route('actions.retry', [$site->slug, $failedAction->id]));

    $response->assertRedirect();
    expect($site->fresh()->status)->toBe('provisioning');
    expect($env->fresh()->status)->toBe('provisioning');
    expect(Action::where('site_id', $site->id)->where('type', 'provision')->where('status', 'pending')->exists())->toBeTrue();
    Queue::assertPushed(ProvisionSiteJob::class);
});

test('site provisioning retry is blocked while another action is active', function (): void {
    Queue::fake();

    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');
    $site = Site::factory()->for($user)->create(['status' => 'failed']);
    $failedAction = Action::create([
        'site_id' => $site->id,
        'user_id' => $user->id,
        'type' => 'provision',
        'status' => 'failed',
        'message' => 'Provisioning failed.',
    ]);
    Action::create([
        'site_id' => $site->id,
        'user_id' => $user->id,
        'type' => 'deploy',
        'status' => 'running',
        'message' => 'Deploying.',
    ]);

    $response = $this->actingAs($user)->post(route('actions.retry', [$site->slug, $failedAction->id]));

    $response->assertSessionHas('error', 'A provisioning or deployment action is already in progress.');
    expect($site->fresh()->status)->toBe('failed');
    Queue::assertNotPushed(ProvisionSiteJob::class);
});

test('retrying a failed deploy without a provisioned container requeues provisioning', function (): void {
    Queue::fake();

    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');
    $site = Site::factory()->for($user)->create([
        'name' => 'Missing Container',
        'slug' => 'missing-container',
        'status' => 'failed',
    ]);
    $env = Environment::factory()->for($site)->create([
        'status' => 'failed',
        'server_path' => null,
        'branch' => 'main',
    ]);
    $failedDeploy = Action::create([
        'site_id' => $site->id,
        'environment_id' => $env->id,
        'user_id' => $user->id,
        'type' => 'deploy',
        'status' => 'failed',
        'message' => 'composer install failed',
        'metadata' => ['branch' => 'main'],
    ]);

    $response = $this->actingAs($user)->post(route('actions.retry', [$site->slug, $failedDeploy->id]));

    $response->assertRedirect();
    expect($site->fresh()->status)->toBe('provisioning');
    expect($env->fresh()->status)->toBe('provisioning');
    expect(Action::where('site_id', $site->id)->where('type', 'provision')->where('status', 'pending')->exists())->toBeTrue();
    Queue::assertPushed(ProvisionSiteJob::class);
});

test('the GitHub repository picker can be searched and still submits the chosen repository', function (): void {
    $user = User::factory()->create(['account_type' => 'customer', 'github_connected_at' => now(), 'github_token' => 'gho_user']);
    $user->assignRole('customer');
    $github = Mockery::mock(GitHubService::class)->makePartial();
    $github->shouldReceive('repositories')->andReturn([
        ['full_name' => 'acme/kestrel', 'default_branch' => 'main', 'private' => true],
        ['full_name' => 'acme/intranet', 'default_branch' => 'develop', 'private' => false],
    ]);
    $github->shouldReceive('installUrl')->andReturn(null);
    app()->instance(GitHubService::class, $github);

    $html = $this->actingAs($user)->get(route('sites.create'))->assertOk()->getContent();

    expect($html)->toContain('role="combobox"')
        ->and($html)->toContain('placeholder="Search your repositories"')
        ->and($html)->toMatch('/role="option"[^>]*data-value="acme\/kestrel"/')
        ->and($html)->toMatch('/<select id="github_repository" name="github_repository"/')
        ->and($html)->toContain('data-default-branch="develop"');
});
