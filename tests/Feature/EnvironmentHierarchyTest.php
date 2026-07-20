<?php

use App\Models\Environment;
use App\Models\Site;
use App\Models\User;

test('preview env stores its source environment', function (): void {
    $site = Site::factory()->create();
    $main = Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'slug' => 'main']);
    $preview = Environment::factory()->create([
        'site_id' => $site->id,
        'type' => 'preview',
        'slug' => 'feature-x',
        'source_environment_id' => $main->id,
    ]);

    expect($preview->source->id)->toBe($main->id)
        ->and($main->children->pluck('id'))->toContain($preview->id);
});

test('environment without source has no parent', function (): void {
    $env = Environment::factory()->create(['source_environment_id' => null]);
    expect($env->source)->toBeNull();
});

test('site owner can change a non production environment parent', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create();
    $main = Environment::factory()->for($site)->create([
        'type' => 'production',
        'slug' => 'main',
        'name' => 'main',
    ]);
    $develop = Environment::factory()->for($site)->create([
        'type' => 'development',
        'slug' => 'develop',
        'name' => 'develop',
        'source_environment_id' => $main->id,
    ]);
    $hotfix = Environment::factory()->for($site)->create([
        'type' => 'preview',
        'slug' => 'hotfix',
        'name' => 'hotfix',
        'source_environment_id' => $main->id,
    ]);

    $this->actingAs($user)
        ->post(route('environments.parent', [$site->slug, $hotfix->slug]), [
            'source' => $develop->slug,
        ])
        ->assertRedirect()
        ->assertSessionHas('success', 'hotfix now branches from develop.');

    expect($hotfix->fresh()->source_environment_id)->toBe($develop->id);
});

test('environment parent cannot be changed to itself or a descendant', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create();
    $main = Environment::factory()->for($site)->create([
        'type' => 'production',
        'slug' => 'main',
    ]);
    $develop = Environment::factory()->for($site)->create([
        'type' => 'development',
        'slug' => 'develop',
        'source_environment_id' => $main->id,
    ]);
    $preview = Environment::factory()->for($site)->create([
        'type' => 'preview',
        'slug' => 'feature',
        'source_environment_id' => $develop->id,
    ]);

    $this->actingAs($user)
        ->post(route('environments.parent', [$site->slug, $develop->slug]), [
            'source' => $develop->slug,
        ])
        ->assertSessionHasErrors(['source']);

    $this->actingAs($user)
        ->post(route('environments.parent', [$site->slug, $develop->slug]), [
            'source' => $preview->slug,
        ])
        ->assertSessionHasErrors(['source']);

    expect($develop->fresh()->source_environment_id)->toBe($main->id);
});
