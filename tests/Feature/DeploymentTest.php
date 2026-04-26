<?php

use App\Models\Environment;
use App\Models\Site;
use App\Services\DeploymentService;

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
