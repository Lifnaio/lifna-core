<?php

use App\Models\Environment;
use App\Models\Site;
use App\Models\User;

test('env-scoped backups index is accessible to the site owner', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id, 'slug' => 'demo']);
    Environment::factory()->create(['site_id' => $site->id, 'slug' => 'main']);

    $this->actingAs($user)
        ->get('/sites/demo/environments/main/backups')
        ->assertOk()
        ->assertSee('Backups');
});

test('site-level /backups route no longer exists', function (): void {
    $user = User::factory()->create();
    Site::factory()->create(['user_id' => $user->id, 'slug' => 'demo']);

    $this->actingAs($user)
        ->get('/sites/demo/backups')
        ->assertNotFound();
});
