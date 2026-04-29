<?php

use App\Models\Action;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;

test('owner can promote a non-prod env to production', function () {
    $owner = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $owner->id]);
    $prod = Environment::factory()->create([
        'site_id' => $site->id,
        'type' => 'production',
        'slug' => 'main',
        'branch' => 'main',
    ]);
    $dev = Environment::factory()->create([
        'site_id' => $site->id,
        'type' => 'development',
        'slug' => 'develop',
        'branch' => 'develop',
    ]);

    $this->actingAs($owner)
        ->post(route('environments.promote', [$site->slug, $dev->slug]))
        ->assertRedirect()
        ->assertSessionHas('success');

    $action = Action::query()
        ->where('site_id', $site->id)
        ->where('environment_id', $prod->id)
        ->where('type', 'promote')
        ->latest('id')
        ->first();

    expect($action)->not->toBeNull()
        ->and($action->status)->toBe('success')
        ->and($action->metadata)->toMatchArray([
            'source_env'    => 'develop',
            'source_branch' => 'develop',
            'target_branch' => 'main',
        ]);
});

test('cannot promote production to itself', function () {
    $owner = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $owner->id]);
    $prod = Environment::factory()->create([
        'site_id' => $site->id,
        'type' => 'production',
    ]);

    $this->actingAs($owner)
        ->post(route('environments.promote', [$site->slug, $prod->slug]))
        ->assertSessionHasErrors('error');
});

test('promote rejects non-owner', function () {
    $site = Site::factory()->create();
    Environment::factory()->create(['site_id' => $site->id, 'type' => 'production']);
    $dev = Environment::factory()->create([
        'site_id' => $site->id,
        'type' => 'development',
        'slug' => 'develop',
    ]);

    $this->actingAs(User::factory()->create())
        ->post(route('environments.promote', [$site->slug, $dev->slug]))
        ->assertForbidden();
});

test('promote with no production env errors out', function () {
    $owner = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $owner->id]);
    $dev = Environment::factory()->create([
        'site_id' => $site->id,
        'type' => 'development',
        'slug' => 'develop',
    ]);

    $this->actingAs($owner)
        ->post(route('environments.promote', [$site->slug, $dev->slug]))
        ->assertSessionHasErrors('error');
});
