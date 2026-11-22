<?php

use App\Models\Action;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;

test('top chrome no longer shows global search', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee('action="' . route('search') . '"', false)
        ->assertDontSee('name="q"', false)
        ->assertDontSee('Search sites, environments, deploys');
});

test('search returns scoped sites environments and activity', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    $site = Site::factory()->create([
        'user_id' => $user->id,
        'name' => 'Whisky Club',
        'slug' => 'whisky-club',
    ]);
    $environment = Environment::factory()->create([
        'site_id' => $site->id,
        'name' => 'Feature checkout',
        'slug' => 'feature-checkout',
        'branch' => 'feature/checkout',
    ]);
    $action = Action::create([
        'site_id' => $site->id,
        'environment_id' => $environment->id,
        'user_id' => $user->id,
        'type' => 'deploy',
        'status' => 'failed',
        'message' => 'Checkout deploy failed',
    ]);

    $otherSite = Site::factory()->create([
        'user_id' => $otherUser->id,
        'name' => 'Whisky Private',
        'slug' => 'whisky-private',
    ]);
    Environment::factory()->create([
        'site_id' => $otherSite->id,
        'name' => 'Feature hidden',
        'slug' => 'feature-hidden',
        'branch' => 'feature/hidden',
    ]);

    $this->actingAs($user)
        ->get(route('search', ['q' => 'checkout']))
        ->assertOk()
        ->assertSee('Results for')
        ->assertSee('Whisky Club')
        ->assertSee('Feature checkout')
        ->assertSee('Checkout deploy failed')
        ->assertSee(route('sites.show', $site->slug), false)
        ->assertSee(route('environments.show', [$site->slug, $environment->slug]), false)
        ->assertSee(route('actions.show', [$site->slug, $action]), false)
        ->assertDontSee('Whisky Private')
        ->assertDontSee('Feature hidden');
});
