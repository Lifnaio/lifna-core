<?php

use App\Models\Site;
use App\Services\EnvironmentService;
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
