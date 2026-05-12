<?php

use App\Models\Site;
use App\Services\EnvironmentService;
use App\Services\MockSiteProvisioningService;
use App\Services\SiteProvisioningService;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
});

test('main and develop branch mapping', function () {
    $site = Site::factory()->create([
        'git_default_branch' => 'main',
        'git_develop_branch' => 'develop',
    ]);

    $service = app(EnvironmentService::class);
    $prod = $service->createProductionEnvironment($site);
    $dev = $service->createDevelopEnvironment($site);

    expect($prod->branch)->toBe('main');
    expect($prod->type)->toBe('production');
    expect($dev->branch)->toBe('develop');
    expect($dev->type)->toBe('development');
});

test('production environment urls use lifna domain without local port in production config', function () {
    config([
        'lifna.domain' => 'lifna.io',
        'lifna.local_port' => 8080,
    ]);

    $site = Site::factory()->create([
        'slug' => 'project',
        'git_default_branch' => 'main',
        'git_develop_branch' => 'develop',
    ]);

    $service = app(EnvironmentService::class);

    $prod = $service->createProductionEnvironment($site);
    $dev = $service->createDevelopEnvironment($site);

    expect($prod->fresh()->url)->toBe('https://project.lifna.io');
    expect($dev->url)->toBe('https://develop.project.lifna.io');
});

test('production provisioning failure is surfaced instead of marking env active', function () {
    $site = Site::factory()->create(['slug' => 'broken']);

    $stub = new class extends MockSiteProvisioningService {
        public function createEnvironment(\App\Models\Site $site, \App\Models\Environment $env): bool
        {
            $env->update([
                'status' => 'failed',
                'health_message' => 'runner image missing pdo_mysql',
            ]);

            return false;
        }
    };

    app()->instance(SiteProvisioningService::class, $stub);

    expect(fn () => app(EnvironmentService::class)->createProductionEnvironment($site))
        ->toThrow(RuntimeException::class, 'runner image missing pdo_mysql');

    expect($site->environments()->where('slug', 'main')->first()->status)->toBe('failed');
});

test('max 5 preview environments enforced', function () {
    $site = Site::factory()->create(['preview_env_count' => 0]);

    $service = app(EnvironmentService::class);

    // Create 5 preview environments
    for ($i = 1; $i <= 5; $i++) {
        $service->createPreviewEnvironment($site, "feature/branch-{$i}");
    }

    $site->refresh();
    expect($site->preview_env_count)->toBe(5);
    expect($site->canAddPreviewEnvironment())->toBeFalse();

    // Attempting a 6th should throw
    expect(fn () => $service->createPreviewEnvironment($site, 'feature/overflow'))
        ->toThrow(RuntimeException::class, 'Maximum preview environments reached');
});

test('creating preview environment increments preview count', function () {
    $site = Site::factory()->create(['preview_env_count' => 0]);

    app(EnvironmentService::class)->createPreviewEnvironment($site, 'feature/test-branch');

    $site->refresh();
    expect($site->preview_env_count)->toBe(1);
});

test('deleting preview environment decrements preview count', function () {
    $site = Site::factory()->create(['preview_env_count' => 0]);
    $service = app(EnvironmentService::class);

    $env = $service->createPreviewEnvironment($site, 'feature/to-delete');
    $site->refresh();
    expect($site->preview_env_count)->toBe(1);

    $service->deleteEnvironment($env);
    $site->refresh();
    expect($site->preview_env_count)->toBe(0);
});
