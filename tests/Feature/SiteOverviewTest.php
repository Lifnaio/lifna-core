<?php

use App\Models\Environment;
use App\Models\Site;
use App\Models\User;

test('site overview keeps essentials focused and surfaces a trial-aware live plan', function () {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create();

    $this->actingAs($user)
        ->get(route('sites.show', $site->slug))
        ->assertOk()
        ->assertSee('Live trial')
        ->assertSee('£25/mo')
        ->assertSee('after trial')
        ->assertSee('Activate Live plan')
        ->assertSee('Activate — £25/mo')
        ->assertSee(route('sites.billing.activate', $site->slug), false)
        ->assertSee('Essentials')
        ->assertSee('Redis')
        ->assertSee('Custom domain')
        ->assertSee('Available on Live')
        ->assertSee('Settings')
        ->assertSee('Variables')
        ->assertSee(route('sites.settings', $site->slug), false)
        ->assertSee(route('sites.env-vars', $site->slug), false)
        ->assertDontSee('Site info')
        ->assertDontSee('Quick links')
        ->assertDontSee('Go live with the paid plan')
        ->assertDontSee('View plan options')
        ->assertDontSee('Launch')
        ->assertDontSee('Custom domains are included on Live')
        ->assertDontSee('Manage runtime')
        ->assertDontSee('Save add-ons')
        ->assertDontSee('Upgrade to MariaDB');
});

test('site overview renders environments as a parent tree', function () {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create();
    $production = Environment::factory()->for($site)->create([
        'name' => 'main',
        'slug' => 'main',
        'type' => 'production',
        'branch' => 'main',
        'url' => 'https://main.example.test',
    ]);
    $develop = Environment::factory()->for($site)->create([
        'name' => 'develop',
        'slug' => 'develop',
        'type' => 'development',
        'branch' => 'develop',
        'url' => 'https://develop.example.test',
        'source_environment_id' => $production->id,
    ]);
    Environment::factory()->for($site)->create([
        'name' => 'feature/tree',
        'slug' => 'feature-tree',
        'type' => 'preview',
        'branch' => 'feature/tree',
        'url' => 'https://feature-tree.example.test',
        'source_environment_id' => $develop->id,
    ]);

    $this->actingAs($user)
        ->get(route('sites.show', $site->slug))
        ->assertOk()
        ->assertSee('Environment tree')
        ->assertSee('Production is the root')
        ->assertSee('2/5 test slots')
        ->assertSee('PROD')
        ->assertSee('TEST')
        ->assertSee('PREVIEW')
        ->assertSee('main')
        ->assertSee('develop')
        ->assertSee('feature/tree')
        ->assertSee('Add environment')
        ->assertDontSee('Promote to production')
        ->assertDontSee('Live environment');
});

test('environment branch promotion endpoint is removed', function () {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create();
    $develop = Environment::factory()->for($site)->create([
        'name' => 'develop',
        'slug' => 'develop',
        'type' => 'development',
    ]);

    $this->actingAs($user)
        ->post("/sites/{$site->slug}/environments/{$develop->slug}/promote")
        ->assertNotFound();
});
