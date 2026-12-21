<?php

use App\Models\Environment;
use App\Models\Site;

test('site env_vars are encrypted at rest', function (): void {
    $site = Site::factory()->create();
    $site->env_vars = ['PROJECT_KEY' => 'proj-secret'];
    $site->save();

    $raw = DB::table('sites')->where('id', $site->id)->value('env_vars');
    expect($raw)->not->toContain('proj-secret');
    expect($site->fresh()->getEnvVarsDecrypted())->toBe(['PROJECT_KEY' => 'proj-secret']);
});

test('resolvedEnvVars merges site → ancestors → self with later layers winning', function (): void {
    $site = Site::factory()->create();
    $site->env_vars = ['SHARED' => 'site-value', 'SITE_ONLY' => 'from-site'];
    $site->save();

    $main = Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'slug' => 'main']);
    $main->env_vars = ['SHARED' => 'main-overrides-site', 'MAIN_ONLY' => 'from-main'];
    $main->save();

    $preview = Environment::factory()->create([
        'site_id' => $site->id,
        'type' => 'development',
        'slug' => 'feature',
        'source_environment_id' => $main->id,
    ]);
    $preview->env_vars = ['SHARED' => 'preview-wins'];
    $preview->save();

    $resolved = $preview->fresh()->load('site', 'source')->resolvedEnvVars();

    expect($resolved)->toMatchArray([
        'SHARED' => 'preview-wins',           // self overrides parent
        'MAIN_ONLY' => 'from-main',           // inherited from parent env
        'SITE_ONLY' => 'from-site',           // inherited from site
    ]);
});

test('a preview gets only site-wide and its own variables until its source shares with previews', function (): void {
    $site = Site::factory()->create();
    $site->env_vars = ['SITE_ONLY' => 'from-site'];
    $site->save();

    $main = Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'slug' => 'main']);
    $main->env_vars = ['STRIPE_SECRET_KEY' => 'sk_live_x'];
    $main->save();

    $preview = Environment::factory()->create([
        'site_id' => $site->id,
        'type' => 'preview',
        'slug' => 'pr-1',
        'source_environment_id' => $main->id,
    ]);
    $preview->env_vars = ['OWN' => 'yes'];
    $preview->save();

    expect($main->fresh()->share_env_vars_with_previews)->toBeFalse()
        ->and($preview->fresh()->load('site', 'source')->resolvedEnvVars())->toBe(['SITE_ONLY' => 'from-site', 'OWN' => 'yes']);

    $main->update(['share_env_vars_with_previews' => true]);

    expect($preview->fresh()->load('site', 'source')->resolvedEnvVars())
        ->toMatchArray(['SITE_ONLY' => 'from-site', 'STRIPE_SECRET_KEY' => 'sk_live_x', 'OWN' => 'yes']);
});

test('resolvedEnvVarsWithSource tags each key with its origin layer', function (): void {
    $site = Site::factory()->create();
    $site->env_vars = ['SITE_KEY' => 'a'];
    $site->save();

    $main = Environment::factory()->create(['site_id' => $site->id, 'slug' => 'main']);
    $main->env_vars = ['SITE_KEY' => 'b', 'MAIN_KEY' => 'c'];
    $main->save();

    $preview = Environment::factory()->create([
        'site_id' => $site->id,
        'slug' => 'preview',
        'source_environment_id' => $main->id,
    ]);
    $preview->env_vars = ['MAIN_KEY' => 'd'];
    $preview->save();

    $sourced = $preview->fresh()->load('site', 'source')->resolvedEnvVarsWithSource();

    expect($sourced['SITE_KEY']['source'])->toBe('parent:main');
    expect($sourced['SITE_KEY']['value'])->toBe('b');
    expect($sourced['MAIN_KEY']['source'])->toBe('self');
    expect($sourced['MAIN_KEY']['value'])->toBe('d');
});

test('ancestor chain is cycle-safe', function (): void {
    // Manually construct a cycle: a → b → a (shouldn't ever happen, but the
    // walker must not infinite-loop).
    $site = Site::factory()->create();
    $a = Environment::factory()->create(['site_id' => $site->id, 'slug' => 'a']);
    $b = Environment::factory()->create(['site_id' => $site->id, 'slug' => 'b', 'source_environment_id' => $a->id]);
    DB::table('environments')->where('id', $a->id)->update(['source_environment_id' => $b->id]);

    $resolved = $b->fresh()->load('site', 'source')->resolvedEnvVars();
    expect($resolved)->toBeArray(); // Just must not hang.
});

test('manual deploy mode triggers env var staging on prod', function (): void {
    $site = Site::factory()->create();
    $env = Environment::factory()->create([
        'site_id' => $site->id,
        'type' => 'production',
        'deploy_mode' => 'manual',
    ]);

    expect($env->envVarsAreStaged())->toBeTrue();

    $env->update(['deploy_mode' => 'auto']);
    expect($env->fresh()->envVarsAreStaged())->toBeFalse();
});

test('envVarPendingDiff reports added/changed/removed correctly', function (): void {
    $env = Environment::factory()->create();
    $env->env_vars = ['KEEP' => '1', 'CHANGE' => 'old', 'REMOVE' => 'gone'];
    $env->pending_env_vars = ['KEEP' => '1', 'CHANGE' => 'new', 'ADD' => 'fresh'];
    $env->save();

    $diff = $env->fresh()->envVarPendingDiff();
    expect($diff['added'])->toBe(['ADD']);
    expect($diff['changed'])->toBe(['CHANGE']);
    expect($diff['removed'])->toBe(['REMOVE']);
});

test('clearing pending_env_vars to null reports an empty diff', function (): void {
    $env = Environment::factory()->create();
    $env->env_vars = ['FOO' => '1'];
    $env->pending_env_vars = null;
    $env->save();

    $diff = $env->fresh()->envVarPendingDiff();
    expect($diff)->toBe(['added' => [], 'changed' => [], 'removed' => []]);
});

test('an ancestor that keeps its variables to itself is skipped when resolving', function (): void {
    $site = Site::factory()->create();
    $site->env_vars = ['A' => 'site'];
    $site->save();
    $main = Environment::factory()->for($site)->create(['slug' => 'main', 'env_vars_inheritable' => false]);
    $main->env_vars = ['A' => 'main', 'B' => 'main'];
    $main->save();
    $child = Environment::factory()->for($site)->create(['slug' => 'child', 'source_environment_id' => $main->id]);

    expect($child->fresh()->resolvedEnvVars())->toBe(['A' => 'site'])
        ->and($child->fresh()->resolvedEnvVarsWithSource()['A']['source'])->toBe('site')
        ->and($main->fresh()->resolvedEnvVars())->toBe(['A' => 'main', 'B' => 'main']);
});

test('environments share their variables by default', function (): void {
    $env = Environment::factory()->create();

    expect($env->fresh()->env_vars_inheritable)->toBeTrue();
});
