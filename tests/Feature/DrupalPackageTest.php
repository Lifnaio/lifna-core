<?php

use App\Models\User;

test('drupal_package defaults to drupal/cms when creating a new site', function () {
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

test('drupal_package can be set to drupal core', function () {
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

test('imported sites force drupal/cms package value', function () {
    Spatie\Permission\Models\Role::findOrCreate('customer');
    $user = User::factory()->create();
    $user->assignRole('customer');

    $this->actingAs($user)->post('/sites', [
        'name' => 'Imported',
        'slug' => 'imported',
        'type' => 'github',
        'git_remote_url' => 'https://github.com/example/repo.git',
        'drupal_package' => 'drupal/recommended-project', // should be ignored
    ]);

    expect($user->sites()->where('slug', 'imported')->first()->drupal_package)
        ->toBe('drupal/cms');
});
