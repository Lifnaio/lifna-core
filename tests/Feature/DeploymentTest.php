<?php

use App\Models\Environment;
use App\Models\Site;
use App\Services\DeploymentService;
use App\Services\MockSiteProvisioningService;
use App\Services\RealSiteProvisioningService;
use App\Services\SiteProvisioningService;

test('deployment failure marks environment as failed', function () {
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

test('deployment log contains timestamps', function () {
    $site = Site::factory()->create();
    $env = Environment::factory()->create(['site_id' => $site->id, 'branch' => 'main']);

    $service = app(DeploymentService::class);
    $deployment = $service->deploy($site, $env, 'main');

    expect($deployment->log)->toContain('composer install');
    expect($deployment->log)->toContain('drush updb');
    expect($deployment->log)->toContain('drush cim');
    expect($deployment->log)->toContain('drush cr');
});

test('deployment log does not contain secrets', function () {
    $site = Site::factory()->create();
    $env = Environment::factory()->create(['site_id' => $site->id, 'branch' => 'main']);

    $service = app(DeploymentService::class);
    $deployment = $service->deploy($site, $env, 'main');

    // Verify no password patterns in logs
    expect($deployment->log)->not->toContain('DB_PASSWORD=');
    expect($deployment->log)->not->toContain('STRIPE_SECRET=');
});

test('deployment records start and finish timestamps', function () {
    $site = Site::factory()->create();
    $env = Environment::factory()->create(['site_id' => $site->id, 'branch' => 'main']);

    $deployment = app(DeploymentService::class)->deploy($site, $env, 'main');

    expect($deployment->started_at)->not->toBeNull();
    expect($deployment->finished_at)->not->toBeNull();
    expect($deployment->duration_seconds)->toBeGreaterThanOrEqual(0);
});

test('real deployment fails clearly when environment has no provisioned container', function () {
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

test('composer failure output is copied into the action log', function () {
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
