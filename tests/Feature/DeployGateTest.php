<?php

use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Services\DeploymentService;

test('auto-triggered deploy on a manual env queues instead of running', function (): void {
    $site = Site::factory()->create();
    $env = Environment::factory()->create([
        'site_id' => $site->id,
        'type' => 'production',
        'deploy_mode' => 'manual',
        'branch' => 'main',
    ]);

    $deployment = app(DeploymentService::class)->deploy(
        site: $site,
        env: $env,
        branch: 'main',
        triggeredBy: null,
        trigger: 'auto',
        commitHash: 'abc123',
        commitMessage: 'feat: new thing',
    );

    expect($deployment->status)->toBe('queued');
    expect($deployment->commit_hash)->toBe('abc123');
    expect($deployment->started_at)->toBeNull();
});

test('auto-triggered deploy on an auto env runs immediately', function (): void {
    $site = Site::factory()->create();
    $env = Environment::factory()->create([
        'site_id' => $site->id,
        'type' => 'development',
        'deploy_mode' => 'auto',
        'branch' => 'develop',
    ]);

    $deployment = app(DeploymentService::class)->deploy(
        site: $site, env: $env, branch: 'develop', trigger: 'auto',
    );

    expect($deployment->status)->not->toBe('queued');
    expect($deployment->started_at)->not->toBeNull();
});

test('user-initiated deploy always runs even on a manual env', function (): void {
    $site = Site::factory()->create();
    $env = Environment::factory()->create(['site_id' => $site->id, 'deploy_mode' => 'manual']);
    $user = User::factory()->create();

    $deployment = app(DeploymentService::class)->deploy(
        site: $site, env: $env, branch: $env->branch, triggeredBy: $user, trigger: 'manual',
    );

    expect($deployment->status)->not->toBe('queued');
});

test('flushQueue runs the newest queued deployment and cancels older ones', function (): void {
    $site = Site::factory()->create();
    $env = Environment::factory()->create([
        'site_id' => $site->id, 'deploy_mode' => 'manual', 'type' => 'production',
    ]);

    $svc = app(DeploymentService::class);
    $svc->deploy($site, $env, 'main', null, 'auto', commitHash: 'old1');
    $svc->deploy($site, $env, 'main', null, 'auto', commitHash: 'old2');
    $latest = $svc->deploy($site, $env, 'main', null, 'auto', commitHash: 'new3');

    $released = $svc->flushQueue($env, User::factory()->create());

    expect($released->id)->toBe($latest->id);
    expect($released->status)->not->toBe('queued');

    $cancelled = Deployment::whereIn('commit_hash', ['old1', 'old2'])->get();
    expect($cancelled->pluck('status')->toArray())->each->toBe('cancelled');
});

test('flushQueue returns null when there is nothing to release', function (): void {
    $env = Environment::factory()->create();
    expect(app(DeploymentService::class)->flushQueue($env))->toBeNull();
});
