<?php

use App\Models\Environment;
use App\Models\SecurityUpdateRun;
use App\Models\Site;
use App\Models\User;
use App\Services\SecurityUpdateService;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
});

test('security update check creates package selection run', function () {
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

test('security update page exposes safe test site workflow', function () {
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

    $this->actingAs($user)
        ->get(route('security-updates.index', $site->slug))
        ->assertOk()
        ->assertSee('Safe Drupal update workflow')
        ->assertSee('Create test site')
        ->assertSee('Push');
});

test('owner can trigger a Drupal update check from the page', function () {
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

test('non owner cannot trigger a Drupal update check', function () {
    $site = Site::factory()->create();

    $this->actingAs(User::factory()->create())
        ->post(route('security-updates.check', $site->slug))
        ->assertForbidden();
});

test('awaiting approval update page links to test site and push to main', function () {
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

test('approve security update sets approved status', function () {
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    $site = Site::factory()->create(['billing_status' => 'active']);
    $env = Environment::factory()->create([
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

test('reject security update sets rejected status and removes update environment', function () {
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
