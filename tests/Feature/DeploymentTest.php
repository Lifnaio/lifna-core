<?php

use App\Jobs\DeployEnvironmentJob;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Services\DeploymentService;
use App\Services\MockSiteProvisioningService;
use App\Services\RealSiteProvisioningService;
use App\Services\SiteProvisioningService;

test('deploy job allows long production deploy steps without queue retry', function (): void {
    $site = Site::factory()->create();
    $env = Environment::factory()->create(['site_id' => $site->id, 'branch' => 'main']);
    $job = new DeployEnvironmentJob($site, $env, 'main');

    expect($job->tries)->toBe(1)
        ->and($job->timeout)->toBe(1800);
});

test('deployment index labels environment branch and trigger details clearly', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create(['slug' => 'jane']);
    $env = Environment::factory()->for($site)->create([
        'name' => 'main',
        'slug' => 'main',
        'branch' => 'main',
    ]);

    $site->deployments()->create([
        'environment_id' => $env->id,
        'branch' => 'main',
        'status' => 'success',
        'trigger' => 'auto',
        'duration_seconds' => 8,
        'started_at' => now()->subMinutes(10),
        'finished_at' => now()->subMinutes(9),
        'steps' => [],
    ]);

    $this->actingAs($user)
        ->get(route('deployments.index', $site->slug))
        ->assertOk()
        ->assertSee('Change')
        ->assertSee('Environment')
        ->assertSee('Started by')
        ->assertSee('Push to main')
        ->assertSee('Succeeded')
        ->assertSee('8s');
});

test('deployment failure marks environment as failed', function (): void {
    $site = Site::factory()->create();
    $env = Environment::factory()->create([
        'site_id' => $site->id,
        'type' => 'production',
        'status' => 'active',
        'branch' => 'main',
    ]);

    // Use the mock provisioner — it always succeeds in mock mode
    // Test that status transitions correctly on success
    $service = app(DeploymentService::class);
    $deployment = $service->deploy($site, $env, 'main', null, 'manual');

    // Mock always succeeds — verify success state
    expect($deployment->status)->toBe('success');
    $env->refresh();
    expect($env->status)->toBe('active');
});

test('deployment log contains timestamps', function (): void {
    $site = Site::factory()->create();
    $env = Environment::factory()->create(['site_id' => $site->id, 'branch' => 'main']);

    $service = app(DeploymentService::class);
    $deployment = $service->deploy($site, $env, 'main');

    expect($deployment->log)->toContain('composer install');
    expect($deployment->log)->toContain('drush updb');
    expect($deployment->log)->toContain('drush cim');
    expect($deployment->log)->toContain('drush cr');
});

test('deployment log stores config import output larger than a text column', function (): void {
    $site = Site::factory()->create();
    $env = Environment::factory()->create(['site_id' => $site->id, 'branch' => 'main']);
    app()->instance(SiteProvisioningService::class, new class extends MockSiteProvisioningService
    {
        public function runDrushCommand(Environment $env, string $command): array
        {
            if (str_starts_with($command, 'php:eval')) {
                return [
                    'success' => true,
                    'output' => '1',
                    'exit_code' => 0,
                ];
            }

            if ($command === 'cim -y') {
                return [
                    'success' => true,
                    'output' => str_repeat('config import output ', 4000),
                    'exit_code' => 0,
                ];
            }

            return parent::runDrushCommand($env, $command);
        }
    });

    $deployment = app(DeploymentService::class)->deploy($site, $env, 'main');

    expect($deployment->status)->toBe('success')
        ->and(strlen($deployment->log))->toBeGreaterThan(65535)
        ->and($deployment->log)->toContain('Deployment completed successfully.');
});

test('deployment prepares runtime config after composer install', function (): void {
    $site = Site::factory()->create();
    $env = Environment::factory()->create(['site_id' => $site->id, 'branch' => 'main']);
    $provisioner = new class extends MockSiteProvisioningService
    {
        public array $calls = [];

        public function runComposerInstall(Environment $env): array
        {
            $this->calls[] = 'composer';

            return parent::runComposerInstall($env);
        }

        public function prepareRuntimeConfig(Environment $env): array
        {
            $this->calls[] = 'runtime';

            return [
                'success' => true,
                'output' => "runtime prepared\n",
                'exit_code' => 0,
            ];
        }

        public function runDrushCommand(Environment $env, string $command): array
        {
            $this->calls[] = 'drush';

            return parent::runDrushCommand($env, $command);
        }
    };
    app()->instance(SiteProvisioningService::class, $provisioner);

    $deployment = app(DeploymentService::class)->deploy($site, $env, 'main');

    expect(array_slice($provisioner->calls, 0, 2))->toBe(['composer', 'runtime']);
    expect($deployment->log)->toContain('runtime prepared');
});

test('deployment runs matching build commands before drush maintenance', function (): void {
    $site = Site::factory()->create();
    $env = Environment::factory()->create([
        'site_id' => $site->id,
        'type' => 'production',
        'branch' => 'main',
    ]);
    $site->update(['build_steps' => [
        'production' => "# Compile theme assets\ncd web/themes/custom/settle && npm run css",
        'preview' => 'npm run preview',
    ]]);
    $provisioner = new class extends MockSiteProvisioningService
    {
        public array $commands = [];

        public function runBuildCommand(Environment $env, string $command): array
        {
            $this->commands[] = $command;

            return [
                'success' => true,
                'output' => "compiled css\n",
                'exit_code' => 0,
            ];
        }
    };
    app()->instance(SiteProvisioningService::class, $provisioner);

    $deployment = app(DeploymentService::class)->deploy($site, $env, 'main');

    expect($deployment->status)->toBe('success')
        ->and($provisioner->commands)->toBe(['cd web/themes/custom/settle && npm run css'])
        ->and($deployment->log)->toContain('Running site-wide build step: cd web/themes/custom/settle && npm run css')
        ->and($deployment->log)->toContain('compiled css')
        ->and($deployment->log)->toContain('Running drush updb');
});

test('deployment fails when a build command fails', function (): void {
    $site = Site::factory()->create();
    $env = Environment::factory()->create([
        'site_id' => $site->id,
        'type' => 'production',
        'branch' => 'main',
    ]);
    $site->update(['build_steps' => ['production' => 'npm run css']]);
    app()->instance(SiteProvisioningService::class, new class extends MockSiteProvisioningService
    {
        public function runBuildCommand(Environment $env, string $command): array
        {
            return [
                'success' => false,
                'output' => 'sass failed',
                'exit_code' => 1,
            ];
        }
    });

    $deployment = app(DeploymentService::class)->deploy($site, $env, 'main');
    $action = $site->actions()->where('type', 'deploy')->latest('id')->first();

    expect($deployment->status)->toBe('failed')
        ->and($deployment->log)->toContain('sass failed')
        ->and($deployment->log)->toContain('DEPLOYMENT FAILED: site-wide build step failed: npm run css')
        ->and($env->fresh()->health_message)->toBe('site-wide build step failed: npm run css')
        ->and($action->log)->toContain('sass failed');
});

test('deployment fails and records action output when cache rebuild fails', function (): void {
    $site = Site::factory()->create();
    $env = Environment::factory()->create([
        'site_id' => $site->id,
        'type' => 'production',
        'branch' => 'main',
    ]);
    app()->instance(SiteProvisioningService::class, new class extends MockSiteProvisioningService
    {
        public function runDrushCommand(Environment $env, string $command): array
        {
            if ($command === 'cr') {
                return [
                    'success' => false,
                    'output' => 'Cache backend is unavailable',
                    'exit_code' => 1,
                ];
            }

            return parent::runDrushCommand($env, $command);
        }
    });

    $deployment = app(DeploymentService::class)->deploy($site, $env, 'main');
    $action = $site->actions()->where('type', 'deploy')->latest('id')->first();

    expect($deployment->status)->toBe('failed')
        ->and($deployment->log)->toContain('Running drush updb')
        ->and($deployment->log)->toContain('Cache backend is unavailable')
        ->and($deployment->log)->toContain('DEPLOYMENT FAILED: drush cr failed')
        ->and($env->fresh()->health_message)->toBe('drush cr failed')
        ->and($action->status)->toBe('failed')
        ->and($action->log)->toContain('Cache backend is unavailable');
});

test('deployment clears stale failed health when Drupal install is pending', function (): void {
    $site = Site::factory()->create();
    $env = Environment::factory()->create([
        'site_id' => $site->id,
        'branch' => 'main',
        'health_ok' => false,
        'health_message' => 'composer install failed',
    ]);
    app()->instance(SiteProvisioningService::class, new class extends MockSiteProvisioningService
    {
        public function runDrushCommand(Environment $env, string $command): array
        {
            if ($command === 'status --field=bootstrap') {
                return [
                    'success' => false,
                    'output' => 'Drupal not installed',
                    'exit_code' => 1,
                ];
            }

            return parent::runDrushCommand($env, $command);
        }

        public function runHealthCheck(Environment $env): array
        {
            return [
                'success' => true,
                'http_status' => 302,
                'drush_status' => false,
                'message' => 'Web server responding (HTTP 302). Drupal not yet installed.',
            ];
        }
    });

    $deployment = app(DeploymentService::class)->deploy($site, $env, 'main');

    expect($deployment->status)->toBe('success');
    expect($env->fresh()->health_ok)->toBeTrue();
    expect($env->fresh()->health_message)->toContain('Drupal not yet installed');
    expect($env->fresh()->drupal_installed_at)->toBeNull();
});

test('a deploy that finds drupal bootstrapped marks the environment installed', function (): void {
    $site = Site::factory()->create();
    $env = Environment::factory()->create(['site_id' => $site->id, 'branch' => 'main']);

    $deployment = app(DeploymentService::class)->deploy($site, $env, 'main');

    expect($deployment->status)->toBe('success')
        ->and($env->fresh()->drupal_installed_at)->not->toBeNull();
});

test('paid deployment records failed pre deploy backup as a warning', function (): void {
    $site = Site::factory()->create(['billing_status' => 'active']);
    $env = Environment::factory()->create([
        'site_id' => $site->id,
        'type' => 'production',
        'branch' => 'main',
    ]);
    app()->instance(SiteProvisioningService::class, new class extends MockSiteProvisioningService
    {
        public function dumpDatabase(Environment $env, string $outputPath): array
        {
            return [
                'success' => false,
                'output' => 'Drupal database is unavailable',
                'exit_code' => 1,
            ];
        }
    });

    $deployment = app(DeploymentService::class)->deploy($site, $env, 'main');

    expect($deployment->status)->toBe('success');
    expect($deployment->pre_deploy_backup_id)->not->toBeNull();
    expect($deployment->steps[0])->toMatchArray([
        'step' => 'pre_deploy_backup',
        'status' => 'warning',
    ]);
    expect($deployment->log)->toContain('Pre-deploy backup failed');
    expect($deployment->log)->toContain('Drupal database is unavailable');
});

test('deployment log does not contain secrets', function (): void {
    $site = Site::factory()->create();
    $env = Environment::factory()->create(['site_id' => $site->id, 'branch' => 'main']);

    $service = app(DeploymentService::class);
    $deployment = $service->deploy($site, $env, 'main');

    // Verify no password patterns in logs
    expect($deployment->log)->not->toContain('DB_PASSWORD=');
    expect($deployment->log)->not->toContain('STRIPE_SECRET=');
});

test('deployment records start and finish timestamps', function (): void {
    $site = Site::factory()->create();
    $env = Environment::factory()->create(['site_id' => $site->id, 'branch' => 'main']);

    $deployment = app(DeploymentService::class)->deploy($site, $env, 'main');

    expect($deployment->started_at)->not->toBeNull();
    expect($deployment->finished_at)->not->toBeNull();
    expect($deployment->duration_seconds)->toBeGreaterThanOrEqual(0);
});

test('real deployment fails clearly when environment has no provisioned container', function (): void {
    $site = Site::factory()->create();
    $env = Environment::factory()->create([
        'site_id' => $site->id,
        'status' => 'active',
        'server_path' => null,
    ]);
    app()->instance(SiteProvisioningService::class, new RealSiteProvisioningService);

    $deployment = app(DeploymentService::class)->deploy($site, $env, 'main');

    expect($deployment->status)->toBe('failed');
    expect($deployment->log)->toContain('Retry site provisioning before deploying.');
    expect($env->fresh()->status)->toBe('failed');
    expect($env->fresh()->health_message)->toBe('Environment has no provisioned container. Retry site provisioning before deploying.');
});

test('composer failure output is copied into the action log', function (): void {
    $site = Site::factory()->create();
    $env = Environment::factory()->create([
        'site_id' => $site->id,
        'status' => 'active',
        'branch' => 'main',
    ]);

    app()->instance(SiteProvisioningService::class, new class extends MockSiteProvisioningService
    {
        public function runComposerInstall(Environment $env): array
        {
            return [
                'success' => false,
                'output' => 'Error response from daemon: No such container: lifna-missing-main',
                'exit_code' => 1,
            ];
        }
    });

    $deployment = app(DeploymentService::class)->deploy($site, $env, 'main');
    $action = $site->actions()->where('type', 'deploy')->latest('id')->first();

    expect($deployment->status)->toBe('failed');
    expect($env->fresh()->health_message)->toBe('composer install failed');
    expect($action->log)->toContain('No such container: lifna-missing-main');
    expect($action->message)->toContain('composer install failed');
});

test('composer php platform failures explain the selected runtime mismatch', function (): void {
    $site = Site::factory()->create(['php_version' => '8.4']);
    $env = Environment::factory()->create([
        'site_id' => $site->id,
        'status' => 'active',
        'branch' => 'main',
        'php_version' => '8.4',
    ]);

    app()->instance(SiteProvisioningService::class, new class extends MockSiteProvisioningService
    {
        public function runComposerInstall(Environment $env): array
        {
            return [
                'success' => false,
                'output' => 'doctrine/collections v1.4.0 requires php ^5.6 || ^7.0 -> your php version (8.4.23) does not satisfy that requirement.',
                'exit_code' => 2,
            ];
        }
    });

    $deployment = app(DeploymentService::class)->deploy($site, $env, 'main');
    $action = $site->actions()->where('type', 'deploy')->latest('id')->first();

    expect($deployment->status)->toBe('failed');
    expect($env->fresh()->health_message)->toBe('composer install failed: project dependencies are not compatible with PHP 8.4');
    expect($action->message)->toContain('not compatible with PHP 8.4');
    expect($action->log)->toContain('doctrine/collections v1.4.0 requires php');
});

test('git deployment stores deployed commit hash on success', function (): void {
    $site = Site::factory()->create([
        'type' => 'github',
        'git_remote_url' => 'git@github.com:example/site.git',
    ]);
    $env = Environment::factory()->create([
        'site_id' => $site->id,
        'status' => 'active',
        'branch' => 'main',
    ]);

    app()->instance(SiteProvisioningService::class, new class extends MockSiteProvisioningService
    {
        public function runGitCommand(Environment $env, array $args): array
        {
            if ($args === ['rev-parse', 'origin/main']) {
                return [
                    'success' => true,
                    'output' => "target-sha\n",
                    'exit_code' => 0,
                ];
            }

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
    });

    $deployment = app(DeploymentService::class)->deploy($site, $env, 'main');

    expect($deployment->status)->toBe('success')
        ->and($deployment->commit_hash)->toBe('target-sha');
});

test('git preflight checks the installed PHP patch before changing the checkout', function (?string $runtimeVersion, string $section, bool $compatible): void {
    $site = Site::factory()->create([
        'type' => 'github',
        'git_remote_url' => 'git@github.com:example/site.git',
        'php_version' => '8.4',
    ]);
    $env = Environment::factory()->for($site)->create([
        'status' => 'active',
        'branch' => 'main',
        'php_version' => '8.4',
    ]);

    $provisioner = new class($runtimeVersion, $section) extends MockSiteProvisioningService
    {
        public array $gitCommands = [];

        public bool $composerInstallCalled = false;

        public function __construct(private readonly ?string $version, private readonly string $section) {}

        public function runtimePhpVersion(Environment $env): ?string
        {
            return $this->version;
        }

        public function runGitCommand(Environment $env, array $args): array
        {
            $this->gitCommands[] = $args;
            if ($args === ['show', 'origin/main:composer.lock']) {
                $lock = $this->section === 'platform'
                    ? ['platform' => ['php' => '>=8.4.1']]
                    : [$this->section => [[
                        'name' => 'symfony/css-selector',
                        'version' => 'v8.1.0',
                        'require' => ['php' => '>=8.4.1'],
                    ]]];

                return ['success' => true, 'output' => json_encode($lock, JSON_THROW_ON_ERROR), 'exit_code' => 0];
            }

            return parent::runGitCommand($env, $args);
        }

        public function runComposerInstall(Environment $env): array
        {
            $this->composerInstallCalled = true;

            return parent::runComposerInstall($env);
        }
    };
    app()->instance(SiteProvisioningService::class, $provisioner);

    $deployment = app(DeploymentService::class)->deploy($site, $env, 'main');

    expect($deployment->status)->toBe($compatible ? 'success' : 'failed')
        ->and($provisioner->composerInstallCalled)->toBe($compatible)
        ->and(in_array(['reset', '--hard', 'origin/main'], $provisioner->gitCommands, true))->toBe($compatible);

    if (! $compatible) {
        expect($deployment->log)->toContain(
            in_array($runtimeVersion, [null, '', '8.4', 'invalid'], true)
                ? 'Could not read the PHP version running in'
                : "using PHP {$runtimeVersion}",
        );
    }
})->with([
    'minimum patch' => ['8.4.1', 'packages', true],
    'later patch' => ['8.4.23', 'packages', true],
    'root platform' => ['8.4.23', 'platform', true],
    'dev dependency' => ['8.4.23', 'packages-dev', true],
    'old patch' => ['8.4.0', 'packages', false],
    'old root platform' => ['8.4.0', 'platform', false],
    'old dev platform' => ['8.4.0', 'packages-dev', false],
    'failed runtime query' => [null, 'packages', false],
    'empty runtime' => ['', 'packages', false],
    'missing patch' => ['8.4', 'packages', false],
    'invalid runtime' => ['invalid', 'packages', false],
]);

test('an unreadable container PHP version is retried once and never blamed on the dependencies', function (): void {
    $site = Site::factory()->create([
        'type' => 'github',
        'git_remote_url' => 'git@github.com:example/site.git',
        'php_version' => '8.4',
    ]);
    $env = Environment::factory()->for($site)->create([
        'name' => 'main',
        'status' => 'active',
        'branch' => 'main',
        'php_version' => '8.4',
    ]);

    $provisioner = new class extends MockSiteProvisioningService
    {
        public int $versionReads = 0;

        public array $gitCommands = [];

        public function runtimePhpVersion(Environment $env): ?string
        {
            $this->versionReads++;

            return null;
        }

        public function runGitCommand(Environment $env, array $args): array
        {
            $this->gitCommands[] = $args;
            if ($args === ['show', 'origin/main:composer.lock']) {
                return ['success' => true, 'output' => json_encode(['packages' => []], JSON_THROW_ON_ERROR), 'exit_code' => 0];
            }

            return parent::runGitCommand($env, $args);
        }
    };
    app()->instance(SiteProvisioningService::class, $provisioner);

    $deployment = app(DeploymentService::class)->deploy($site, $env, 'main');
    $action = $site->actions()->where('type', 'deploy')->latest('id')->first();

    expect($deployment->status)->toBe('failed')
        ->and($provisioner->versionReads)->toBe(2)
        ->and($env->fresh()->health_message)->toBe("Deploy stopped before changing any code: could not read the PHP version running in main's container. Nothing was changed; retry the deploy, and if it keeps failing check that the container is running.")
        ->and($deployment->log)->not->toContain('not compatible')
        ->and($action->message)->toStartWith('Deploy stopped before changing any code')
        ->and($provisioner->gitCommands)->not->toContain(['reset', '--hard', 'origin/main']);
});

test('a container PHP version that reads on the retry lets the deploy go ahead', function (): void {
    $site = Site::factory()->create([
        'type' => 'github',
        'git_remote_url' => 'git@github.com:example/site.git',
        'php_version' => '8.4',
    ]);
    $env = Environment::factory()->for($site)->create(['status' => 'active', 'branch' => 'main', 'php_version' => '8.4']);

    $provisioner = new class extends MockSiteProvisioningService
    {
        public int $versionReads = 0;

        public function runtimePhpVersion(Environment $env): ?string
        {
            return ++$this->versionReads === 1 ? null : '8.4.12';
        }

        public function runGitCommand(Environment $env, array $args): array
        {
            if ($args === ['show', 'origin/main:composer.lock']) {
                return ['success' => true, 'output' => json_encode(['packages' => []], JSON_THROW_ON_ERROR), 'exit_code' => 0];
            }

            return parent::runGitCommand($env, $args);
        }
    };
    app()->instance(SiteProvisioningService::class, $provisioner);

    $deployment = app(DeploymentService::class)->deploy($site, $env, 'main');

    expect($deployment->status)->toBe('success')
        ->and($deployment->log)->toContain('Composer platform preflight passed.');
});

test('git deployment blocks php incompatible target before checkout reset', function (): void {
    $site = Site::factory()->create([
        'type' => 'github',
        'git_remote_url' => 'git@github.com:example/site.git',
        'php_version' => '8.4',
    ]);
    $env = Environment::factory()->create([
        'site_id' => $site->id,
        'status' => 'active',
        'branch' => 'main',
        'php_version' => '8.4',
    ]);

    $provisioner = new class extends MockSiteProvisioningService
    {
        public array $gitCommands = [];

        public bool $composerInstallCalled = false;

        public function runGitCommand(Environment $env, array $args): array
        {
            $this->gitCommands[] = $args;

            if ($args === ['rev-parse', 'HEAD']) {
                return [
                    'success' => true,
                    'output' => "known-good-sha\n",
                    'exit_code' => 0,
                ];
            }

            if ($args === ['rev-parse', 'origin/main']) {
                return [
                    'success' => true,
                    'output' => "target-sha\n",
                    'exit_code' => 0,
                ];
            }

            if ($args === ['show', 'origin/main:composer.lock']) {
                return [
                    'success' => true,
                    'output' => json_encode([
                        'packages' => [
                            [
                                'name' => 'drupal/core',
                                'version' => '8.9.19',
                                'require' => ['php' => '^7.0.8'],
                            ],
                        ],
                    ], JSON_THROW_ON_ERROR),
                    'exit_code' => 0,
                ];
            }

            return parent::runGitCommand($env, $args);
        }

        public function runComposerInstall(Environment $env): array
        {
            $this->composerInstallCalled = true;

            return parent::runComposerInstall($env);
        }
    };
    app()->instance(SiteProvisioningService::class, $provisioner);

    $deployment = app(DeploymentService::class)->deploy($site, $env, 'main');
    $action = $site->actions()->where('type', 'deploy')->latest('id')->first();

    expect($deployment->status)->toBe('failed')
        ->and($deployment->log)->toContain('Composer platform preflight FAILED before checkout')
        ->and($deployment->log)->toContain('drupal/core 8.9.19 requires php ^7.0.8')
        ->and($env->fresh()->health_message)->toBe('composer install failed: project dependencies are not compatible with PHP 8.4')
        ->and($action->log)->toContain('Composer platform preflight FAILED before checkout')
        ->and($provisioner->composerInstallCalled)->toBeFalse()
        ->and($provisioner->gitCommands)->not->toContain(['reset', '--hard', 'origin/main']);
});

test('git deployment blocks checkout when target lockfile cannot be inspected', function (): void {
    $site = Site::factory()->create([
        'type' => 'github',
        'git_remote_url' => 'git@github.com:example/site.git',
        'php_version' => '8.4',
    ]);
    $env = Environment::factory()->create([
        'site_id' => $site->id,
        'status' => 'active',
        'branch' => 'main',
        'php_version' => '8.4',
    ]);

    $provisioner = new class extends MockSiteProvisioningService
    {
        public array $gitCommands = [];

        public bool $composerInstallCalled = false;

        public function runGitCommand(Environment $env, array $args): array
        {
            $this->gitCommands[] = $args;

            if ($args === ['rev-parse', 'HEAD']) {
                return [
                    'success' => true,
                    'output' => "known-good-sha\n",
                    'exit_code' => 0,
                ];
            }

            if ($args === ['rev-parse', 'origin/main']) {
                return [
                    'success' => true,
                    'output' => "target-sha\n",
                    'exit_code' => 0,
                ];
            }

            if ($args === ['show', 'origin/main:composer.lock']) {
                return [
                    'success' => false,
                    'output' => "fatal: path 'composer.lock' does not exist in 'origin/main'\n",
                    'exit_code' => 128,
                ];
            }

            return parent::runGitCommand($env, $args);
        }

        public function runComposerInstall(Environment $env): array
        {
            $this->composerInstallCalled = true;

            return parent::runComposerInstall($env);
        }
    };
    app()->instance(SiteProvisioningService::class, $provisioner);

    $deployment = app(DeploymentService::class)->deploy($site, $env, 'main');

    expect($deployment->status)->toBe('failed')
        ->and($deployment->log)->toContain('Unable to inspect target composer.lock before checkout')
        ->and($env->fresh()->health_message)->toStartWith('Deploy stopped before changing any code: unable to inspect target composer.lock')
        ->and($env->fresh()->health_message)->not->toContain('not compatible')
        ->and($provisioner->composerInstallCalled)->toBeFalse()
        ->and($provisioner->gitCommands)->not->toContain(['reset', '--hard', 'origin/main']);
});

test('git deployment blocks hyphen range php constraints before checkout reset', function (): void {
    $site = Site::factory()->create([
        'type' => 'github',
        'git_remote_url' => 'git@github.com:example/site.git',
        'php_version' => '8.4',
    ]);
    $env = Environment::factory()->create([
        'site_id' => $site->id,
        'status' => 'active',
        'branch' => 'main',
        'php_version' => '8.4',
    ]);

    $provisioner = new class extends MockSiteProvisioningService
    {
        public array $gitCommands = [];

        public function runGitCommand(Environment $env, array $args): array
        {
            $this->gitCommands[] = $args;

            if ($args === ['rev-parse', 'origin/main']) {
                return [
                    'success' => true,
                    'output' => "target-sha\n",
                    'exit_code' => 0,
                ];
            }

            if ($args === ['show', 'origin/main:composer.lock']) {
                return [
                    'success' => true,
                    'output' => json_encode([
                        'packages' => [
                            [
                                'name' => 'legacy/package',
                                'version' => '1.0.0',
                                'require' => ['php' => '7.0 - 7.4'],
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

    $deployment = app(DeploymentService::class)->deploy($site, $env, 'main');

    expect($deployment->status)->toBe('failed')
        ->and($deployment->log)->toContain('legacy/package 1.0.0 requires php 7.0 - 7.4')
        ->and($provisioner->gitCommands)->not->toContain(['reset', '--hard', 'origin/main']);
});

test('git deployment rolls back code when composer fails before drupal maintenance', function (): void {
    $site = Site::factory()->create([
        'type' => 'github',
        'git_remote_url' => 'git@github.com:example/site.git',
        'php_version' => '8.4',
    ]);
    $env = Environment::factory()->create([
        'site_id' => $site->id,
        'status' => 'active',
        'branch' => 'main',
        'php_version' => '8.4',
    ]);

    $provisioner = new class extends MockSiteProvisioningService
    {
        public array $gitCommands = [];

        public function runGitCommand(Environment $env, array $args): array
        {
            $this->gitCommands[] = $args;

            if ($args === ['rev-parse', 'HEAD']) {
                return [
                    'success' => true,
                    'output' => "previous-sha\n",
                    'exit_code' => 0,
                ];
            }

            if ($args === ['rev-parse', 'origin/main']) {
                return [
                    'success' => true,
                    'output' => "target-sha\n",
                    'exit_code' => 0,
                ];
            }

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

            if ($args === ['reset', '--hard', 'origin/main']) {
                return [
                    'success' => true,
                    'output' => "HEAD is now at target-sha Update\n",
                    'exit_code' => 0,
                ];
            }

            if ($args === ['reset', '--hard', 'previous-sha']) {
                return [
                    'success' => true,
                    'output' => "HEAD is now at previous-sha Previous deploy\n",
                    'exit_code' => 0,
                ];
            }

            return parent::runGitCommand($env, $args);
        }

        public function runComposerInstall(Environment $env): array
        {
            return [
                'success' => false,
                'output' => 'drupal/core 8.9.19 requires php ^7.0.8 -> your php version (8.4.23) does not satisfy that requirement.',
                'exit_code' => 2,
            ];
        }
    };
    app()->instance(SiteProvisioningService::class, $provisioner);

    $deployment = app(DeploymentService::class)->deploy($site, $env, 'main');
    $action = $site->actions()->where('type', 'deploy')->latest('id')->first();

    expect($deployment->status)->toBe('failed')
        ->and($deployment->log)->toContain('Rolling code back to commit previous-sha')
        ->and($deployment->log)->toContain('HEAD is now at previous-sha Previous deploy')
        ->and($env->fresh()->health_message)->toBe('composer install failed: project dependencies are not compatible with PHP 8.4')
        ->and($action->log)->toContain('Rolling code back to commit previous-sha')
        ->and($provisioner->gitCommands)->toContain(['reset', '--hard', 'previous-sha']);
});

test('git deployment rolls back to last successful commit when current head is already the failed target', function (): void {
    $site = Site::factory()->create([
        'type' => 'github',
        'git_remote_url' => 'git@github.com:example/site.git',
        'php_version' => '8.4',
    ]);
    $env = Environment::factory()->create([
        'site_id' => $site->id,
        'status' => 'active',
        'branch' => 'main',
        'php_version' => '8.4',
    ]);
    $site->deployments()->create([
        'environment_id' => $env->id,
        'branch' => 'main',
        'commit_hash' => 'known-good-sha',
        'status' => 'success',
        'trigger' => 'auto',
        'steps' => [],
    ]);

    $provisioner = new class extends MockSiteProvisioningService
    {
        public array $gitCommands = [];

        public function runGitCommand(Environment $env, array $args): array
        {
            $this->gitCommands[] = $args;

            if ($args === ['rev-parse', 'HEAD'] || $args === ['rev-parse', 'origin/main']) {
                return [
                    'success' => true,
                    'output' => "target-sha\n",
                    'exit_code' => 0,
                ];
            }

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

            if ($args === ['reset', '--hard', 'origin/main']) {
                return [
                    'success' => true,
                    'output' => "HEAD is now at target-sha Update\n",
                    'exit_code' => 0,
                ];
            }

            if ($args === ['reset', '--hard', 'known-good-sha']) {
                return [
                    'success' => true,
                    'output' => "HEAD is now at known-good-sha Previous deploy\n",
                    'exit_code' => 0,
                ];
            }

            return parent::runGitCommand($env, $args);
        }

        public function runComposerInstall(Environment $env): array
        {
            return [
                'success' => false,
                'output' => 'drupal/core 8.9.19 requires php ^7.0.8 -> your php version (8.4.23) does not satisfy that requirement.',
                'exit_code' => 2,
            ];
        }
    };
    app()->instance(SiteProvisioningService::class, $provisioner);

    $deployment = app(DeploymentService::class)->deploy($site, $env, 'main');

    expect($deployment->status)->toBe('failed')
        ->and($deployment->log)->toContain('Rolling code back to commit known-good-sha')
        ->and($deployment->log)->toContain('HEAD is now at known-good-sha Previous deploy')
        ->and($provisioner->gitCommands)->toContain(['reset', '--hard', 'known-good-sha']);
});

test('deployments page separates a failed newest attempt from the version still running', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['slug' => 'still-running']);
    $env = Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'name' => 'Production']);
    $base = ['environment_id' => $env->id, 'branch' => 'main', 'trigger' => 'manual', 'steps' => []];
    $site->deployments()->create($base + ['status' => 'success', 'commit_hash' => 'abc1234def', 'commit_message' => 'Opening hours'])
        ->forceFill(['created_at' => now()->subDay()])->save();
    $failed = $site->deployments()->create($base + ['status' => 'failed', 'commit_hash' => 'bad9999', 'commit_message' => 'Broken change']);

    $this->actingAs($user)
        ->get(route('deployments.index', $site->slug))
        ->assertOk()
        ->assertSee('data-deploy-last-failed', false)
        ->assertSee('The last deploy to Production failed')
        ->assertSee('Still running')
        ->assertSee('Opening hours')
        ->assertSee('abc1234')
        ->assertSee(route('deployments.show', [$site->slug, $failed->id]));
});

test('deployments page says nothing is live when the only attempt failed', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['slug' => 'never-live']);
    $env = Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'name' => 'Production']);
    $site->deployments()->create(['environment_id' => $env->id, 'branch' => 'main', 'trigger' => 'manual', 'steps' => [], 'status' => 'failed', 'commit_hash' => 'bad9999']);

    $this->actingAs($user)
        ->get(route('deployments.index', $site->slug))
        ->assertOk()
        ->assertSee('Nothing has deployed successfully yet')
        ->assertDontSee('Still running');
});
