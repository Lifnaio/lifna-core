<?php

use App\Models\Environment;
use App\Models\Site;
use App\Models\User;

test('owner can attach a domain to a non-prod env', function (): void {
    $owner = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $owner->id]);
    $env = Environment::factory()->create([
        'site_id' => $site->id,
        'type' => 'preview',
        'slug' => 'feature-x',
    ]);

    $this->actingAs($owner)
        ->post(route('environments.domain', [$site->slug, $env->slug]), [
            'custom_domain' => 'staging.example.com',
        ])
        ->assertRedirect();

    expect($env->fresh()->custom_domain)->toBe('staging.example.com');
    expect($env->fresh()->domain_status)->toBe('pending');
});

test('attaching a domain to production is rejected', function (): void {
    $owner = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $owner->id]);
    $env = Environment::factory()->create([
        'site_id' => $site->id,
        'type' => 'production',
    ]);

    $this->actingAs($owner)
        ->post(route('environments.domain', [$site->slug, $env->slug]), [
            'custom_domain' => 'example.com',
        ])
        ->assertSessionHasErrors('error');

    expect($env->fresh()->custom_domain)->toBeNull();
});

test('non-owner cannot attach a domain', function (): void {
    $site = Site::factory()->create();
    $env = Environment::factory()->create(['site_id' => $site->id, 'type' => 'preview']);

    $this->actingAs(User::factory()->create())
        ->post(route('environments.domain', [$site->slug, $env->slug]), [
            'custom_domain' => 'staging.example.com',
        ])
        ->assertForbidden();
});

test('removing a domain clears all verification fields', function (): void {
    $owner = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $owner->id]);
    $env = Environment::factory()->create([
        'site_id' => $site->id,
        'type' => 'preview',
        'custom_domain' => 'staging.example.com',
        'custom_domain_verified' => true,
        'domain_status' => 'verified',
        'ssl_status' => 'active',
    ]);

    $this->actingAs($owner)
        ->delete(route('environments.domain.remove', [$site->slug, $env->slug]))
        ->assertRedirect();

    $env->refresh();
    expect($env->custom_domain)->toBeNull();
    expect($env->custom_domain_verified)->toBeFalse();
    expect($env->domain_status)->toBe('none');
    expect($env->ssl_status)->toBe('none');
});

test('invalid domain format is rejected', function (): void {
    $owner = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $owner->id]);
    $env = Environment::factory()->create(['site_id' => $site->id, 'type' => 'preview']);

    $this->actingAs($owner)
        ->post(route('environments.domain', [$site->slug, $env->slug]), [
            'custom_domain' => 'not a real domain',
        ])
        ->assertSessionHasErrors('custom_domain');
});
