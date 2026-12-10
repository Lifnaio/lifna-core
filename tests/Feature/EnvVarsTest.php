<?php

use App\Models\Environment;
use App\Models\Site;
use App\Models\User;

test('environment env_vars are encrypted at rest', function (): void {
    $site = Site::factory()->create();
    $env = Environment::factory()->create(['site_id' => $site->id]);

    $env->env_vars = ['STRIPE_SECRET_KEY' => 'sk_test_supersecret'];
    $env->save();

    // Raw column value must not be the plaintext
    $raw = DB::table('environments')->where('id', $env->id)->value('env_vars');
    expect($raw)->not->toContain('sk_test_supersecret');

    // Decryption should round-trip
    expect($env->fresh()->getEnvVarsDecrypted())
        ->toBe(['STRIPE_SECRET_KEY' => 'sk_test_supersecret']);
});

test('setting env_vars to null clears storage', function (): void {
    $env = Environment::factory()->create();
    $env->env_vars = ['FOO' => 'bar'];
    $env->save();

    $env->env_vars = null;
    $env->save();

    expect($env->fresh()->getEnvVarsDecrypted())->toBe([]);
});

test('decryption fails gracefully when ciphertext is corrupt', function (): void {
    $env = Environment::factory()->create();
    DB::table('environments')->where('id', $env->id)->update(['env_vars' => 'not-actually-encrypted']);

    expect($env->fresh()->getEnvVarsDecrypted())->toBe([]);
});

test('project variable editor can be opened without JavaScript', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create();
    $site->env_vars = ['PROJECT_KEY' => 'current-value'];
    $site->save();

    $this->actingAs($user)
        ->get(route('sites.env-vars', ['slug' => $site->slug, 'edit' => 'PROJECT_KEY']))
        ->assertOk()
        ->assertSee('Edit PROJECT_KEY')
        ->assertSee('value="PROJECT_KEY"', false)
        ->assertSee('readonly', false)
        ->assertSee('New value (current is encrypted)');
});

test('environment variable editor can override an inherited value without JavaScript', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create();
    $site->env_vars = ['PROJECT_KEY' => 'project-value'];
    $site->save();
    $env = Environment::factory()->for($site)->create();

    $this->actingAs($user)
        ->get(route('environments.env-vars', [
            'slug' => $site->slug,
            'envSlug' => $env->slug,
            'edit' => 'PROJECT_KEY',
        ]))
        ->assertOk()
        ->assertSee('Override PROJECT_KEY')
        ->assertSee('value="PROJECT_KEY"', false)
        ->assertSee('readonly', false)
        ->assertSee('New value (current is encrypted)');
});
