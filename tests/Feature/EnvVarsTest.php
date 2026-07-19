<?php

use App\Models\Environment;
use App\Models\Site;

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
