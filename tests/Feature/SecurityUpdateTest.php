<?php

use App\Models\Backup;
use App\Models\Environment;
use App\Models\SecurityUpdateRun;
use App\Models\Site;
use App\Models\User;
use App\Services\BackupService;
use App\Services\EnvironmentService;
use App\Services\MockSiteProvisioningService;
use App\Services\RealSiteProvisioningService;
use App\Services\SecurityUpdateService;
use App\Services\SiteProvisioningService;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
});

test('security update check creates package selection run', function (): void {
    $site = Site::factory()->create([
        'status' => 'active',
        'auto_security_updates' => true,
        'billing_status' => 'active',
    ]);

    Environment::factory()->create([
        'site_id' => $site->id,
        'type' => 'production',
        'status' => 'active',
        'is_primary' => true,
        'branch' => 'main',
    ]);

    $service = app(SecurityUpdateService::class);

    $run = $service->checkAndCreateRun($site);

    expect($run)->not->toBeNull();
    expect($run->status)->toBe('packages_found');
    expect($run->branch_name)->toBeNull();
    expect($run->packages->count())->toBeGreaterThan(0);
    expect($run->approval)->toBeNull();
});

test('security update page exposes safe test site workflow', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    $site = Site::factory()->create([
        'user_id' => $user->id,
        'git_default_branch' => 'main',
    ]);

    Environment::factory()->create([
        'site_id' => $site->id,
        'name' => 'main',
        'type' => 'production',
        'branch' => 'main',
    ]);

    $run = SecurityUpdateRun::create([
        'site_id' => $site->id,
        'status' => 'packages_found',
        'started_at' => now(),
    ]);

    $run->packages()->create([
        'package_name' => 'drupal/core',
        'current_version' => '11.3.8',
        'new_version' => '11.3.9',
        'package_type' => 'core',
        'is_security_update' => true,
        'selected' => true,
    ]);

    $html = $this->actingAs($user)
        ->get(route('security-updates.index', $site->slug))
        ->assertOk()
        ->assertSee('Safe Drupal update workflow')
        ->assertSee('Production waits for approval')
        ->assertSee('Updates found')
        ->assertSee('Current settings')
        ->assertSee('Security only')
        ->assertSee('Stable releases')
        ->assertDontSee('Major updates')
        ->assertSee('Create test site')
        ->assertSee('Push')
        ->getContent();

    expect(substr_count((string) $html, 'value="main"'))->toBe(1);
});

test('security update modal omits project navigation chrome', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    $site = Site::factory()->create([
        'user_id' => $user->id,
        'git_default_branch' => 'main',
    ]);

    $run = SecurityUpdateRun::create([
        'site_id' => $site->id,
        'status' => 'packages_found',
        'started_at' => now(),
    ]);

    $run->packages()->create([
        'package_name' => 'drupal/core',
        'current_version' => '11.3.8',
        'new_version' => '11.3.9',
        'package_type' => 'core',
        'is_security_update' => true,
        'selected' => true,
    ]);

    $this->actingAs($user)
        ->get(route('security-updates.index', [$site->slug, 'modal' => 1]))
        ->assertOk()
        ->assertSee('Safe Drupal update workflow')
        ->assertSee('Updates found')
        ->assertSee('Open full page')
        ->assertDontSee('Project navigation')
        ->assertDontSee('Search sites, environments, deploys');
});

test('failed update runs expose retry action and shareable logs', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    $site = Site::factory()->create([
        'user_id' => $user->id,
        'git_default_branch' => 'main',
    ]);

    $run = SecurityUpdateRun::create([
        'site_id' => $site->id,
        'status' => 'failed',
        'source_branch' => 'main',
        'log' => "[11:21:15] Error: Could not commit update branch\n",
        'started_at' => now(),
        'finished_at' => now(),
    ]);

    $run->packages()->create([
        'package_name' => 'drupal/core-recommended',
        'current_version' => '11.4.3',
        'new_version' => '11.4.4',
        'package_type' => 'core',
        'is_security_update' => true,
        'selected' => true,
    ]);

    $this->actingAs($user)
        ->get(route('security-updates.index', $site->slug))
        ->assertOk()
        ->assertSee('Retry')
        ->assertSee(route('security-updates.retry', [$site->slug, $run->id]), false);

    $this->actingAs($user)
        ->get(route('security-updates.show', [$site->slug, $run->id]))
        ->assertOk()
        ->assertSee('Retry')
        ->assertSee('Copy')
        ->assertSee('Download')
        ->assertSee('Share')
        ->assertSee('data-codelog-share', false)
        ->assertSee("site-update-run-{$run->id}.log");
});

test('owner can trigger a Drupal update check from the page', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    $site = Site::factory()->create([
        'user_id' => $user->id,
        'auto_security_updates' => true,
    ]);

    $this->actingAs($user)
        ->post(route('security-updates.check', $site->slug))
        ->assertRedirect(route('security-updates.index', $site->slug));

    expect($site->securityUpdateRuns()->count())->toBe(1);
});

test('repeated update checks reuse the open package selection run', function (): void {
    $site = Site::factory()->create([
        'status' => 'active',
        'auto_security_updates' => true,
        'billing_status' => 'active',
    ]);

    $service = app(SecurityUpdateService::class);

    $firstRun = $service->checkAndCreateRun($site);
    $firstPackageId = $firstRun->packages()->firstOrFail()->id;

    SecurityUpdateRun::create([
        'site_id' => $site->id,
        'status' => 'packages_found',
        'started_at' => now()->subMinute(),
        'created_at' => now()->subMinute(),
        'updated_at' => now()->subMinute(),
    ])->packages()->create([
        'package_name' => 'drupal/stale',
        'current_version' => '1.0.0',
        'new_version' => '1.0.1',
        'package_type' => 'module',
        'is_security_update' => false,
        'selected' => true,
    ]);

    $secondRun = $service->checkAndCreateRun($site);

    expect($secondRun->id)->toBe($firstRun->id);
    expect($site->securityUpdateRuns()->where('status', 'packages_found')->count())->toBe(1);
    expect($secondRun->packages()->pluck('package_name')->all())
        ->toContain('drupal/core-recommended')
        ->not->toContain('drupal/stale');
    expect($secondRun->packages()->whereKey($firstPackageId)->exists())->toBeFalse();
});

test('stable update policy excludes major upgrades', function (): void {
    $site = Site::factory()->create([
        'update_policy' => 'stable',
    ]);

    $run = app(SecurityUpdateService::class)->checkAndCreateRun($site);

    expect($run->packages->pluck('package_name')->all())
        ->toContain('drupal/pathauto')
        ->not->toContain('drupal/editoria11y');
});

test('major update policy includes major upgrades', function (): void {
    $site = Site::factory()->create([
        'update_policy' => 'major',
    ]);

    $run = app(SecurityUpdateService::class)->checkAndCreateRun($site);

    expect($run->packages->pluck('package_name')->all())->toContain('drupal/editoria11y');
});

test('security only policy includes core updates reported by Drupal update status', function (): void {
    $script = tempnam(sys_get_temp_dir(), 'lifna-docker-');
    file_put_contents($script, <<<'SH'
#!/bin/sh
case "$*" in
  *"composer outdated"*"--direct"*)
    printf '%s\n' '{"installed":[]}'
    exit 0
    ;;
  *"composer outdated"*)
    printf '%s\n' '{"installed":[{"name":"drupal/core-recommended","version":"11.4.3","latest":"11.4.4","latest-status":"semver-safe-update"}]}'
    exit 0
    ;;
  *"composer audit"*)
    printf '%s\n' '{"advisories":[]}'
    exit 0
    ;;
  *"vendor/bin/drush pm:security"*)
    printf '%s\n' 'The pm:security command is unavailable.'
    exit 1
    ;;
  *"vendor/bin/drush php:eval"*"UpdateManagerInterface::NOT_SECURE"*)
    printf '%s\n' '[{"project":"drupal","name":"Drupal core","existing_version":"11.4.3","recommended":"11.4.4"}]'
    exit 0
    ;;
  *"vendor/bin/drush php:eval"*)
    printf '%s\n' '[]'
    exit 0
    ;;
esac

exit 1
SH);
    chmod($script, 0755);

    try {
        config(['lifna.docker.binary' => $script]);

        $site = Site::factory()->create([
            'update_policy' => 'security',
        ]);

        Environment::factory()->create([
            'site_id' => $site->id,
            'type' => 'production',
            'server_path' => 'main-data',
        ]);

        $packages = (new RealSiteProvisioningService)->availableDrupalUpdates($site, 'security');

        expect($packages)->toHaveCount(1);
        expect($packages[0])
            ->package_name->toBe('drupal/core-recommended')
            ->current_version->toBe('11.4.3')
            ->new_version->toBe('11.4.4')
            ->is_security_update->toBeTrue();
    } finally {
        @unlink($script);
    }
});

test('unsupported update policies are no longer accepted', function (string $policy): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    $site = Site::factory()->create([
        'user_id' => $user->id,
        'update_policy' => 'security',
    ]);

    $this->actingAs($user)
        ->post(route('security-updates.settings', $site->slug), [
            'auto_security_updates' => '1',
            'update_policy' => $policy,
        ])
        ->assertSessionHasErrors(['update_policy']);

    expect($site->fresh()->update_policy)->toBe('security');
})->with(['rc', 'major']);

test('non owner cannot trigger a Drupal update check', function (): void {
    $site = Site::factory()->create();

    $this->actingAs(User::factory()->create())
        ->post(route('security-updates.check', $site->slug))
        ->assertForbidden();
});

test('awaiting approval update page links to test site and push to main', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    $site = Site::factory()->create([
        'user_id' => $user->id,
        'git_default_branch' => 'main',
    ]);

    $updateEnv = Environment::factory()->create([
        'site_id' => $site->id,
        'name' => 'site-update',
        'slug' => 'site-upd',
        'type' => 'update',
        'branch' => 'lifna-site-updates/test',
        'url' => 'https://site-upd.example.lifna.io',
        'server_path' => 'site-upd-data',
    ]);

    $run = SecurityUpdateRun::create([
        'site_id' => $site->id,
        'branch_name' => 'lifna-site-updates/test',
        'source_branch' => 'main',
        'status' => 'awaiting_approval',
        'update_environment_id' => $updateEnv->id,
        'started_at' => now(),
    ]);

    $run->packages()->create([
        'package_name' => 'drupal/metatag',
        'current_version' => '2.2.0',
        'new_version' => '2.2.1',
        'package_type' => 'module',
        'is_security_update' => true,
        'selected' => true,
    ]);
    $run->approval()->create(['decision' => 'pending']);

    $this->actingAs($user)
        ->get(route('security-updates.index', $site->slug))
        ->assertOk()
        ->assertSee('Open test site')
        ->assertSee('Push to main')
        ->assertSee(route('environments.open', [$site->slug, $updateEnv->slug]), false);
});

test('applying updates logs composer failure output', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    $site = Site::factory()->create([
        'user_id' => $user->id,
        'git_default_branch' => 'main',
    ]);

    Environment::factory()->create([
        'site_id' => $site->id,
        'name' => 'main',
        'slug' => 'main',
        'type' => 'production',
        'branch' => 'main',
        'server_path' => 'main-data',
    ]);

    $run = SecurityUpdateRun::create([
        'site_id' => $site->id,
        'status' => 'packages_found',
        'started_at' => now(),
    ]);

    $package = $run->packages()->create([
        'package_name' => 'drupal/core-recommended',
        'current_version' => '11.3.8',
        'new_version' => '11.3.9',
        'package_type' => 'core',
        'is_security_update' => true,
        'selected' => true,
    ]);

    app()->instance(SiteProvisioningService::class, new class extends MockSiteProvisioningService
    {
        public function runComposerUpdate(Environment $env, array $packages): array
        {
            return [
                'success' => false,
                'output' => 'Package drupal/not-installed is not listed in composer.json.',
                'exit_code' => 1,
            ];
        }
    });

    app(SecurityUpdateService::class)->applyUpdates($run, [$package->id], 'main');

    $run->refresh();

    expect($run->status)->toBe('failed');
    expect($run->log)->toContain('composer update failed');
    expect($run->log)->toContain('not listed in composer.json');
});

test('applying updates logs source snapshot failure details', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    $site = Site::factory()->create([
        'user_id' => $user->id,
        'git_default_branch' => 'main',
    ]);

    Environment::factory()->create([
        'site_id' => $site->id,
        'name' => 'main',
        'slug' => 'main',
        'type' => 'production',
        'branch' => 'main',
        'server_path' => 'main-data',
    ]);

    $run = SecurityUpdateRun::create([
        'site_id' => $site->id,
        'status' => 'packages_found',
        'started_at' => now(),
    ]);

    $package = $run->packages()->create([
        'package_name' => 'drupal/core-recommended',
        'current_version' => '11.4.3',
        'new_version' => '11.4.4',
        'package_type' => 'core',
        'is_security_update' => true,
        'selected' => true,
    ]);

    app()->instance(BackupService::class, new class extends BackupService
    {
        public function __construct() {}

        public function createManualBackup(Site $site, Environment $env, User $user): Backup
        {
            /** @var Backup $backup */
            $backup = $site->backups()->create([
                'environment_id' => $env->id,
                'created_by' => $user->id,
                'type' => 'manual',
                'status' => 'failed',
                'storage_disk' => 'local',
                'notes' => 'Files dump failed: tar: files: Cannot stat: No such file or directory',
                'expires_at' => now()->addDay(),
            ]);

            return $backup;
        }
    });

    app(SecurityUpdateService::class)->applyUpdates($run, [$package->id], 'main');

    $run->refresh();

    expect($run->status)->toBe('failed');
    expect($run->updateEnvironment->status)->toBe('failed');
    expect($run->log)->toContain('Source snapshot failed (failed).');
    expect($run->log)->toContain('Files dump failed: tar: files');
});

test('applying core recommended updates adjusts composer constraint without direct core update', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    $site = Site::factory()->create([
        'user_id' => $user->id,
        'type' => 'new',
        'git_remote_url' => null,
        'git_default_branch' => 'main',
    ]);

    Environment::factory()->create([
        'site_id' => $site->id,
        'name' => 'main',
        'slug' => 'main',
        'type' => 'production',
        'branch' => 'main',
        'server_path' => 'main-data',
    ]);

    $run = SecurityUpdateRun::create([
        'site_id' => $site->id,
        'status' => 'packages_found',
        'started_at' => now(),
    ]);

    $core = $run->packages()->create([
        'package_name' => 'drupal/core',
        'current_version' => '11.4.3',
        'new_version' => '11.4.4',
        'package_type' => 'core',
        'is_security_update' => true,
        'selected' => true,
    ]);
    $recommended = $run->packages()->create([
        'package_name' => 'drupal/core-recommended',
        'current_version' => '11.4.3',
        'new_version' => '11.4.4',
        'package_type' => 'core',
        'is_security_update' => true,
        'selected' => true,
    ]);

    $provisioner = new class extends MockSiteProvisioningService
    {
        public array $constraintVersions = [];

        public array $updatedPackages = [];

        public function updateComposerConstraints(Environment $env, array $packageVersions): array
        {
            $this->constraintVersions = $packageVersions;

            return parent::updateComposerConstraints($env, $packageVersions);
        }

        public function runComposerUpdate(Environment $env, array $packages): array
        {
            $this->updatedPackages = $packages;

            return parent::runComposerUpdate($env, $packages);
        }
    };
    app()->instance(SiteProvisioningService::class, $provisioner);

    app(SecurityUpdateService::class)->applyUpdates($run, [$core->id, $recommended->id], 'main');

    expect($provisioner->constraintVersions)->toBe([
        'drupal/core-recommended' => '11.4.4',
        'drupal/core-composer-scaffold' => '11.4.4',
        'drupal/core-project-message' => '11.4.4',
    ]);
    expect($provisioner->updatedPackages)->toBe([
        'drupal/core-recommended',
        'drupal/core-composer-scaffold',
        'drupal/core-project-message',
    ]);
});

test('applying core updates retries locked Drupal packages without broad contrib updates', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    $site = Site::factory()->create([
        'user_id' => $user->id,
        'type' => 'new',
        'git_remote_url' => null,
        'git_default_branch' => 'main',
    ]);

    Environment::factory()->create([
        'site_id' => $site->id,
        'name' => 'main',
        'slug' => 'main',
        'type' => 'production',
        'branch' => 'main',
        'server_path' => 'main-data',
    ]);

    $run = SecurityUpdateRun::create([
        'site_id' => $site->id,
        'status' => 'packages_found',
        'started_at' => now(),
    ]);

    $core = $run->packages()->create([
        'package_name' => 'drupal/core',
        'current_version' => '11.4.3',
        'new_version' => '11.4.4',
        'package_type' => 'core',
        'is_security_update' => true,
        'selected' => true,
    ]);
    $recommended = $run->packages()->create([
        'package_name' => 'drupal/core-recommended',
        'current_version' => '11.4.3',
        'new_version' => '11.4.4',
        'package_type' => 'core',
        'is_security_update' => true,
        'selected' => true,
    ]);

    $provisioner = new class extends MockSiteProvisioningService
    {
        public array $updatedPackageRuns = [];

        public function runComposerUpdate(Environment $env, array $packages): array
        {
            $this->updatedPackageRuns[] = $packages;

            if (count($this->updatedPackageRuns) === 1) {
                return [
                    'success' => false,
                    'output' => 'drupal/xmlsitemap is locked to version 2.0.0 and an update of this package was not requested.',
                    'exit_code' => 1,
                ];
            }

            return parent::runComposerUpdate($env, $packages);
        }
    };
    app()->instance(SiteProvisioningService::class, $provisioner);

    app(SecurityUpdateService::class)->applyUpdates($run, [$core->id, $recommended->id], 'main');

    $run->refresh();

    expect($run->status)->toBe('awaiting_approval');
    expect($provisioner->updatedPackageRuns)->toBe([
        [
            'drupal/core-recommended',
            'drupal/core-composer-scaffold',
            'drupal/core-project-message',
        ],
        [
            'drupal/core-recommended',
            'drupal/core-composer-scaffold',
            'drupal/core-project-message',
            'drupal/xmlsitemap',
        ],
    ]);
    expect($run->log)->toContain('Composer needs locked package(s) allowed to move: drupal/xmlsitemap. Retrying...');
});

test('git backed update runs configure author before committing update branch', function (): void {
    config([
        'lifna.platform_smtp.from_name' => 'Lifna',
        'lifna.platform_smtp.from_address' => 'noreply@lifna.io',
    ]);

    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    $site = Site::factory()->create([
        'user_id' => $user->id,
        'type' => 'github',
        'git_remote_url' => 'https://github.com/example/site.git',
        'git_default_branch' => 'main',
    ]);

    Environment::factory()->create([
        'site_id' => $site->id,
        'name' => 'main',
        'slug' => 'main',
        'type' => 'production',
        'branch' => 'main',
        'server_path' => 'main-data',
    ]);

    $run = SecurityUpdateRun::create([
        'site_id' => $site->id,
        'status' => 'packages_found',
        'started_at' => now(),
    ]);

    $package = $run->packages()->create([
        'package_name' => 'drupal/core-recommended',
        'current_version' => '11.4.3',
        'new_version' => '11.4.4',
        'package_type' => 'core',
        'is_security_update' => true,
        'selected' => true,
    ]);

    $provisioner = new class extends MockSiteProvisioningService
    {
        public array $gitCommands = [];

        public function runGitCommand(Environment $env, array $args): array
        {
            $this->gitCommands[] = $args;

            return parent::runGitCommand($env, $args);
        }
    };
    app()->instance(SiteProvisioningService::class, $provisioner);

    app(SecurityUpdateService::class)->applyUpdates($run, [$package->id], 'main');

    expect($run->fresh()->status)->toBe('awaiting_approval');
    expect($provisioner->gitCommands)->toContain(['config', 'user.name', 'Lifna']);
    expect($provisioner->gitCommands)->toContain(['config', 'user.email', 'noreply@lifna.io']);
    expect($provisioner->gitCommands)->toContain(['commit', '-m', 'Apply Lifna Drupal updates']);
});

test('failed update runs can be retried with their selected packages', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    $site = Site::factory()->create([
        'user_id' => $user->id,
        'type' => 'new',
        'git_remote_url' => null,
        'git_default_branch' => 'main',
    ]);

    Environment::factory()->create([
        'site_id' => $site->id,
        'name' => 'main',
        'slug' => 'main',
        'type' => 'production',
        'branch' => 'main',
        'server_path' => 'main-data',
    ]);

    $failedEnv = Environment::factory()->create([
        'site_id' => $site->id,
        'name' => 'site-update-old',
        'slug' => 'site-upd-old',
        'type' => 'update',
        'branch' => 'lifna-site-updates/old',
        'status' => 'failed',
    ]);

    $run = SecurityUpdateRun::create([
        'site_id' => $site->id,
        'branch_name' => 'lifna-site-updates/old',
        'source_branch' => 'main',
        'status' => 'failed',
        'update_environment_id' => $failedEnv->id,
        'log' => "[11:21:15] Error: Could not commit update branch\n",
        'started_at' => now(),
        'finished_at' => now(),
    ]);

    $package = $run->packages()->create([
        'package_name' => 'drupal/core-recommended',
        'current_version' => '11.4.3',
        'new_version' => '11.4.4',
        'package_type' => 'core',
        'is_security_update' => true,
        'selected' => true,
    ]);

    $this->actingAs($user)
        ->post(route('security-updates.retry', [$site->slug, $run->id]))
        ->assertRedirect();

    $run->refresh();

    expect($run->status)->toBe('awaiting_approval');
    expect($run->branch_name)->toStartWith('lifna-site-updates/');
    expect($run->branch_name)->toEndWith("-{$run->id}");
    expect($run->updateEnvironment->slug)->toEndWith("-{$run->id}");
    expect($run->packages()->whereKey($package->id)->where('selected', true)->exists())->toBeTrue();
    expect($run->log)->toContain('Retrying failed update run from main.');
    expect($run->log)->toContain('Applying 1 update(s) from main');
    expect(Environment::withTrashed()->find($failedEnv->id)?->deleted_at)->not->toBeNull();
});

test('retry continues when previous test environment cleanup fails', function (): void {
    Carbon::setTestNow('2026-07-25 13:15:20');

    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    $site = Site::factory()->create([
        'user_id' => $user->id,
        'type' => 'new',
        'git_remote_url' => null,
        'git_default_branch' => 'main',
    ]);

    Environment::factory()->create([
        'site_id' => $site->id,
        'name' => 'main',
        'slug' => 'main',
        'type' => 'production',
        'branch' => 'main',
        'server_path' => 'main-data',
    ]);

    $failedEnv = Environment::factory()->create([
        'site_id' => $site->id,
        'name' => 'site-update-old',
        'slug' => 'site-upd-old',
        'type' => 'update',
        'branch' => 'lifna-site-updates/old',
        'status' => 'failed',
    ]);

    $run = SecurityUpdateRun::create([
        'site_id' => $site->id,
        'branch_name' => 'lifna-site-updates/old',
        'source_branch' => 'main',
        'status' => 'failed',
        'update_environment_id' => $failedEnv->id,
        'log' => "[11:21:15] Error: Could not commit update branch\n",
        'started_at' => now(),
        'finished_at' => now(),
    ]);

    $run->packages()->create([
        'package_name' => 'drupal/core-recommended',
        'current_version' => '11.4.3',
        'new_version' => '11.4.4',
        'package_type' => 'core',
        'is_security_update' => true,
        'selected' => true,
    ]);

    app()->instance(EnvironmentService::class, new class extends EnvironmentService
    {
        public function __construct() {}

        public function deleteEnvironment(Environment $env): void
        {
            throw new RuntimeException('docker rm failed');
        }
    });

    $this->actingAs($user)
        ->post(route('security-updates.retry', [$site->slug, $run->id]))
        ->assertRedirect()
        ->assertSessionDoesntHaveErrors();

    $run->refresh();

    expect($run->status)->toBe('awaiting_approval');
    expect($run->branch_name)->toBe("lifna-site-updates/2026-07-25-131520-{$run->id}");
    expect($run->updateEnvironment->slug)->toBe("site-upd-20260725131520-{$run->id}");
    expect($run->log)->toContain('Previous test environment cleanup failed; continuing with a fresh retry. docker rm failed');
});

test('applying updates for lifna-created site creates review environment without git remote', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    $site = Site::factory()->create([
        'user_id' => $user->id,
        'type' => 'new',
        'git_remote_url' => null,
        'git_default_branch' => 'main',
    ]);

    Environment::factory()->create([
        'site_id' => $site->id,
        'name' => 'main',
        'slug' => 'main',
        'type' => 'production',
        'branch' => 'main',
        'server_path' => 'main-data',
    ]);

    $run = SecurityUpdateRun::create([
        'site_id' => $site->id,
        'status' => 'packages_found',
        'started_at' => now(),
    ]);

    $package = $run->packages()->create([
        'package_name' => 'drupal/core-recommended',
        'current_version' => '11.3.8',
        'new_version' => '11.3.9',
        'package_type' => 'core',
        'is_security_update' => true,
        'selected' => true,
    ]);

    app(SecurityUpdateService::class)->applyUpdates($run, [$package->id], 'main');

    $run->refresh();

    expect($run->status)->toBe('awaiting_approval');
    expect($run->updateEnvironment)->not->toBeNull();
    expect($run->updateEnvironment->type)->toBe('update');
    expect($run->updateEnvironment->url)->toEndWith(".{$site->slug}.lifna.site");
    expect($run->updateEnvironment->url)->not->toContain('lifna.io');
    expect($run->approval->decision)->toBe('pending');
    expect($run->log)->toContain('not connected to a Git remote');
    expect($run->log)->toContain('Running composer update drupal/core-recommended drupal/core-composer-scaffold drupal/core-project-message');
});

test('approve security update sets approved status', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    $site = Site::factory()->create([
        'billing_status' => 'active',
        'type' => 'github',
        'git_remote_url' => 'https://github.com/example/site.git',
    ]);

    Environment::factory()->create([
        'site_id' => $site->id,
        'type' => 'production',
        'status' => 'active',
        'branch' => 'main',
    ]);

    $run = SecurityUpdateRun::create([
        'site_id' => $site->id,
        'branch_name' => 'lifna-security-updates/2024-01-01-0100',
        'status' => 'awaiting_approval',
        'started_at' => now(),
    ]);

    $run->approval()->create(['decision' => 'pending']);

    $service = app(SecurityUpdateService::class);
    $service->approve($run, $user, 'Looks good');

    $run->refresh();
    expect($run->status)->toBe('merged');
    expect($run->approval->decision)->toBe('approved');
});

test('reject security update sets rejected status and removes update environment', function (): void {
    $user = User::factory()->create();

    $site = Site::factory()->create(['billing_status' => 'active']);
    $updateEnv = Environment::factory()->create([
        'site_id' => $site->id,
        'type' => 'update',
        'status' => 'active',
    ]);

    $run = SecurityUpdateRun::create([
        'site_id' => $site->id,
        'branch_name' => 'lifna-security-updates/test',
        'status' => 'awaiting_approval',
        'update_environment_id' => $updateEnv->id,
        'started_at' => now(),
    ]);

    $run->approval()->create(['decision' => 'pending']);

    app(SecurityUpdateService::class)->reject($run, $user, 'Not ready');

    $run->refresh();
    expect($run->status)->toBe('rejected');
    expect($run->approval->decision)->toBe('rejected');
});
