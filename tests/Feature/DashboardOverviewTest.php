<?php

use App\Models\Action;
use App\Models\Environment;
use App\Models\SecurityUpdatePackage;
use App\Models\SecurityUpdateRun;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\DB;

test('dashboard failed deploy and security update cards link to overview pages', function (): void {
    $user = User::factory()->create();
    Site::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('href="' . route('dashboard.failed-deploys') . '"', false)
        ->assertSee('href="' . route('dashboard.security-updates') . '"', false);
});

test('failed deploy overview lists only current user failed deploys from the last day', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id, 'name' => 'Client Portal']);
    $otherSite = Site::factory()->create(['user_id' => $otherUser->id, 'name' => 'Other Portal']);
    $environment = Environment::factory()->create(['site_id' => $site->id, 'name' => 'Production']);

    $visibleAction = Action::create([
        'site_id' => $site->id,
        'environment_id' => $environment->id,
        'user_id' => $user->id,
        'type' => 'deploy',
        'status' => 'failed',
        'message' => 'Composer install failed',
        'created_at' => now()->subHour(),
        'updated_at' => now()->subHour(),
    ]);
    $oldAction = Action::create([
        'site_id' => $site->id,
        'type' => 'deploy',
        'status' => 'failed',
        'message' => 'Old failure',
    ]);
    DB::table('actions')
        ->where('id', $oldAction->id)
        ->update(['created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);
    Action::create([
        'site_id' => $otherSite->id,
        'type' => 'deploy',
        'status' => 'failed',
        'message' => 'Someone else failure',
    ]);

    $this->actingAs($user)
        ->get(route('dashboard.failed-deploys'))
        ->assertOk()
        ->assertSee('Client Portal')
        ->assertSee('Production')
        ->assertSee('Composer install failed')
        ->assertSee(route('actions.show', [$site->slug, $visibleAction->id]), false)
        ->assertDontSee('Old failure')
        ->assertDontSee('Someone else failure')
        ->assertDontSee('Other Portal');
});

test('security updates overview lists only current user updates awaiting approval', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id, 'name' => 'Main Site']);
    $otherSite = Site::factory()->create(['user_id' => $otherUser->id, 'name' => 'Other Site']);
    $environment = Environment::factory()->create(['site_id' => $site->id, 'name' => 'Update test']);

    $visibleRun = SecurityUpdateRun::create([
        'site_id' => $site->id,
        'update_environment_id' => $environment->id,
        'status' => 'awaiting_approval',
    ]);
    SecurityUpdatePackage::create([
        'security_update_run_id' => $visibleRun->id,
        'package_name' => 'drupal/core',
        'package_type' => 'core',
        'is_security_update' => true,
    ]);
    SecurityUpdateRun::create([
        'site_id' => $site->id,
        'status' => 'merged',
    ]);
    SecurityUpdateRun::create([
        'site_id' => $otherSite->id,
        'status' => 'awaiting_approval',
    ]);

    $this->actingAs($user)
        ->get(route('dashboard.security-updates'))
        ->assertOk()
        ->assertSee('Main Site')
        ->assertSee('1 security package')
        ->assertSee('Update test')
        ->assertSee(route('security-updates.show', [$site->slug, $visibleRun->id]), false)
        ->assertDontSee('Other Site');
});
