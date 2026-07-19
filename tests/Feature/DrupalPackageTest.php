<?php

use App\Models\User;
use Illuminate\Support\Facades\Http;

test('drupal_package defaults to drupal/cms when creating a new site', function (): void {
    Spatie\Permission\Models\Role::findOrCreate('customer');
    $user = User::factory()->create();
    $user->assignRole('customer');

    $this->actingAs($user)->post('/sites', [
        'name' => 'My Site',
        'slug' => 'my-site',
        'type' => 'new',
    ]);

    $site = $user->sites()->where('slug', 'my-site')->first();
    expect($site)->not->toBeNull()
        ->and($site->drupal_package)->toBe('drupal/cms');
});

test('drupal_package can be set to drupal core', function (): void {
    Spatie\Permission\Models\Role::findOrCreate('customer');
    $user = User::factory()->create();
    $user->assignRole('customer');

    $this->actingAs($user)->post('/sites', [
        'name' => 'Core Site',
        'slug' => 'core-site',
        'type' => 'new',
        'drupal_package' => 'drupal/recommended-project',
    ]);

    expect($user->sites()->where('slug', 'core-site')->first()->drupal_package)
        ->toBe('drupal/recommended-project');
});

test('imported sites force drupal/cms package value', function (): void {
    Spatie\Permission\Models\Role::findOrCreate('customer');
    Http::fake([
        'https://api.github.com/repos/example/repo' => Http::response([
            'full_name' => 'example/repo',
            'clone_url' => 'https://github.com/example/repo.git',
            'default_branch' => 'main',
            'private' => false,
        ], 200),
    ]);

    $user = User::factory()->create();
    $user->assignRole('customer');
    $user->forceFill([
        'github_id' => '12345',
        'github_username' => 'octocat',
        'github_connected_at' => now(),
    ]);
    $user->github_token = 'gho_connected_token';
    $user->save();

    $this->actingAs($user)->post('/sites', [
        'name' => 'Imported',
        'slug' => 'imported',
        'type' => 'github',
        'github_repository' => 'example/repo',
        'drupal_package' => 'drupal/recommended-project', // should be ignored
    ]);

    expect($user->sites()->where('slug', 'imported')->first()->drupal_package)
        ->toBe('drupal/cms');
});
