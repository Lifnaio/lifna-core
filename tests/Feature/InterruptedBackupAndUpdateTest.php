<?php

use App\Enums\PilotTaskState;
use App\Jobs\CreateBackupJob;
use App\Jobs\PreparePilotSecurityUpdateJob;
use App\Models\Action;
use App\Models\Backup;
use App\Models\Environment;
use App\Models\PilotTask;
use App\Models\PodJob;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Services\BackupService;
use App\Services\OperationHeartbeat;
use App\Services\PodJobRunner;
use App\Services\PodJobService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

/** @return array{Site, Environment, Backup, Action} */
function runningBackup(array $attributes = []): array
{
    Queue::fake();
    $site = Site::factory()->create();
    $env = Environment::factory()->for($site)->create(['status' => 'active']);
    $backup = app(BackupService::class)->queueManualBackup($site, $env, User::factory()->create());
    $backup->update(['status' => 'running', ...$attributes]);

    return [$site, $env, $backup, Action::where('type', 'backup')->sole()];
}

function interruptedUpdateRun(PilotTaskState $state = PilotTaskState::EnvironmentBuilding): PilotTask
{
    Queue::fake();
    $site = Site::factory()->create();
    $env = Environment::factory()->for($site)->create(['server_id' => Server::factory()->create(['capabilities' => ['git.fetch@1']])->id]);

    return PilotTask::create([
        'site_id' => $site->id, 'type' => 'security_update', 'state' => $state, 'branch' => 'pilot/security/1',
        'environment_id' => $env->id, 'heartbeat_at' => now()->subMinutes(3),
    ]);
}

test('a backup whose worker died is closed within minutes and says to take it again', function (): void {
    [, $env, $backup, $action] = runningBackup(['heartbeat_at' => now()->subMinutes(3)]);

    $this->artisan('lifna:sweep-stale-actions', ['--minutes' => 35])->assertExitCode(0);

    expect($backup->fresh()->status)->toBe('failed')
        ->and($backup->fresh()->failure_reason)->toContain('Take the backup again')
        ->and($action->fresh()->status)->toBe('failed')
        ->and($env->fresh()->status)->toBe('active');
});

test('a backup that is alive, or away from a Pod and recent, is left running', function (?int $secondsAgo): void {
    [, , $backup, $action] = runningBackup(['heartbeat_at' => $secondsAgo === null ? null : now()->subSeconds($secondsAgo)]);

    $this->artisan('lifna:sweep-stale-actions', ['--minutes' => 35])->assertExitCode(0);

    expect($backup->fresh()->status)->toBe('running')->and($action->fresh()->isRunning())->toBeTrue();
})->with([30, null]);

test('a backup away from a Pod is closed after the longer wait', function (): void {
    [, , $backup] = runningBackup();
    Backup::whereKey($backup->id)->toBase()->update(['updated_at' => now()->subHour()]);

    $this->artisan('lifna:sweep-stale-actions', ['--minutes' => 35])->assertExitCode(0);

    expect($backup->fresh()->status)->toBe('failed');
});

test('a backup job handed out again after its backup was closed does nothing', function (): void {
    [$site, $env, $backup, $action] = runningBackup(['status' => 'failed']);

    (new CreateBackupJob($site, $env, 'manual', null, $backup, $action->id))->handle(app(BackupService::class));

    expect($backup->fresh()->status)->toBe('failed');
});

test('a backup inside a deploy keeps both heartbeats going, and only the backup rests when it ends', function (): void {
    [, $env, $backup, $action] = runningBackup();
    $pod = Server::factory()->create(['capabilities' => ['git.fetch@1']]);
    $env->update(['server_id' => $pod->id]);
    $seen = [];
    Sleep::fake();
    Sleep::whenFakingSleep(function () use (&$seen, $action, $backup): void {
        $seen[] = [$action->fresh()->heartbeat_at !== null, $backup->fresh()->heartbeat_at !== null];
        PodJob::query()->update(['status' => 'succeeded']);
    });
    $wait = fn () => app(PodJobRunner::class)->run($pod, 'git.fetch', [], $env->fresh());

    app(OperationHeartbeat::class)->during($action, function () use ($backup, $wait): void {
        app(OperationHeartbeat::class)->during($backup, $wait);
        $wait();
    });

    expect($seen)->toBe([[true, true], [true, false]])
        ->and($action->fresh()->heartbeat_at)->toBeNull()
        ->and($backup->fresh()->heartbeat_at)->toBeNull();
});

test('an interrupted security update carries on from where it was', function (): void {
    $task = interruptedUpdateRun();
    $lock = PreparePilotSecurityUpdateJob::lockName($task->id);
    Cache::lock($lock, 1860)->get();
    PreparePilotSecurityUpdateJob::dispatch($task->id);
    Queue::assertPushed(PreparePilotSecurityUpdateJob::class, 1);

    $this->artisan('lifna:sweep-stale-actions', ['--minutes' => 35])->assertExitCode(0);
    $this->artisan('lifna:sweep-stale-actions', ['--minutes' => 35])->assertExitCode(0);

    Queue::assertPushed(PreparePilotSecurityUpdateJob::class, 2);
    Queue::assertPushedOn('security-updates', PreparePilotSecurityUpdateJob::class);
    expect(Cache::lock($lock, 10)->get())->toBeTrue()
        ->and($task->fresh()->state)->toBe(PilotTaskState::EnvironmentBuilding)
        ->and($task->events()->where('type', 'task_resumed')->count())->toBe(1);
});

test('an interrupted security update waits for the Pod to finish its last step', function (): void {
    $task = interruptedUpdateRun();
    $job = app(PodJobService::class)->dispatch($task->environment->server, 'git.fetch', [], $task->environment);
    $job->update(['status' => 'running']);

    $this->artisan('lifna:sweep-stale-actions', ['--minutes' => 35])->assertExitCode(0);
    Queue::assertNotPushed(PreparePilotSecurityUpdateJob::class);

    $job->update(['status' => 'lost']);
    $this->artisan('lifna:sweep-stale-actions', ['--minutes' => 35])->assertExitCode(0);
    Queue::assertPushed(PreparePilotSecurityUpdateJob::class, 1);
});

test('a cancelled security update is not started again', function (): void {
    interruptedUpdateRun(PilotTaskState::Cancelled);

    $this->artisan('lifna:sweep-stale-actions', ['--minutes' => 35])->assertExitCode(0);

    Queue::assertNotPushed(PreparePilotSecurityUpdateJob::class);
});
