<?php

use App\Models\Action;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;

test('owner can run a query and gets an Action recorded', function (): void {
    $owner = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $owner->id]);
    $env = Environment::factory()->create(['site_id' => $site->id]);

    $resp = $this->actingAs($owner)
        ->postJson(route('environments.db-console.run', [$site->slug, $env->slug]), [
            'sql' => 'SELECT 1',
        ]);

    $resp->assertOk();
    $resp->assertJson(['success' => true]);

    expect(Action::where('type', 'db_query')->where('site_id', $site->id)->count())->toBe(1);
});

test('non-owner without site access is forbidden', function (): void {
    $other = User::factory()->create();
    $site = Site::factory()->create();   // owned by a different user
    $env = Environment::factory()->create(['site_id' => $site->id]);

    $this->actingAs($other)
        ->postJson(route('environments.db-console.run', [$site->slug, $env->slug]), ['sql' => 'SELECT 1'])
        ->assertForbidden();
});

test('console show page is gated on update permission', function (): void {
    $owner = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $owner->id]);
    $env = Environment::factory()->create(['site_id' => $site->id]);

    $this->actingAs($owner)
        ->get(route('environments.db-console', [$site->slug, $env->slug]))
        ->assertRedirect(route('environments.show', [$site->slug, $env->slug]) . '#database');

    $this->actingAs($owner)
        ->get(route('environments.db-console', [$site->slug, $env->slug, 'modal' => 1]))
        ->assertOk();

    $this->actingAs(User::factory()->create())
        ->get(route('environments.db-console', [$site->slug, $env->slug]))
        ->assertForbidden();
});

test('SQL longer than allowed max is rejected', function (): void {
    $owner = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $owner->id]);
    $env = Environment::factory()->create(['site_id' => $site->id]);

    $this->actingAs($owner)
        ->postJson(route('environments.db-console.run', [$site->slug, $env->slug]), [
            'sql' => str_repeat('a', 17_000),
        ])
        ->assertStatus(422);
});
