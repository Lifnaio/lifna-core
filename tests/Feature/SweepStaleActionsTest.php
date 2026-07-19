<?php

use App\Models\Action;
use App\Models\Environment;

test('stale running action is marked failed and env unblocked', function (): void {
    $env = Environment::factory()->create(['status' => 'syncing']);
    $action = Action::create([
        'site_id' => $env->site_id,
        'environment_id' => $env->id,
        'type' => 'sync',
        'status' => 'running',
        'progress' => 50,
        'message' => 'In progress',
        'started_at' => now()->subHour(),
    ]);
    // Eloquent ignores updated_at on insert; force it via raw SQL to back-date.
    DB::table('actions')->where('id', $action->id)->update(['updated_at' => now()->subHour()]);

    $this->artisan('lifna:sweep-stale-actions', ['--minutes' => 10])->assertExitCode(0);

    expect($action->fresh()->status)->toBe('failed')
        ->and($env->fresh()->status)->toBe('active');
});

test('recently-updated running action is left alone', function (): void {
    $env = Environment::factory()->create(['status' => 'syncing']);
    $action = Action::create([
        'site_id' => $env->site_id,
        'environment_id' => $env->id,
        'type' => 'sync',
        'status' => 'running',
        'progress' => 50,
        'message' => 'In progress',
        'started_at' => now(),
    ]);

    $this->artisan('lifna:sweep-stale-actions', ['--minutes' => 10])->assertExitCode(0);

    expect($action->fresh()->status)->toBe('running')
        ->and($env->fresh()->status)->toBe('syncing');
});
