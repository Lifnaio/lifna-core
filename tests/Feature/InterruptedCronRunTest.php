<?php

use App\Models\Action;
use App\Models\Environment;
use App\Models\PodJob;
use App\Models\Server;
use App\Services\InterruptedCronRun;
use App\Services\LifnaManagedCron;
use App\Services\MockSiteProvisioningService;
use App\Services\SiteProvisioningService;

beforeEach(function (): void {
    $this->env = Environment::factory()->create(['type' => 'production', 'status' => 'active', 'server_id' => Server::factory()]);
    $this->cron = fn (array $attributes = []): Action => Action::create([
        'site_id' => $this->env->site_id, 'environment_id' => $this->env->id, 'type' => 'cron', 'status' => 'running',
        'message' => 'Scheduled Drupal cron on main', 'started_at' => now()->subMinutes(3), 'heartbeat_at' => now()->subMinutes(3), ...$attributes,
    ]);
    $this->podJob = function (string $status, ?array $result = null, string $command = 'cron'): PodJob {
        $job = PodJob::create([
            'job_id' => "job-{$command}", 'server_id' => $this->env->server_id, 'environment_id' => $this->env->id, 'operation' => 'environment.drush',
            'operation_version' => 1, 'params' => ['command' => $command], 'idempotency_key' => "key-{$command}", 'status' => $status, 'timeout_seconds' => 300,
            'expires_at' => now()->addHour(), 'result' => $result, 'finished_at' => $result === null ? null : now()->subMinutes(3)->addSeconds(6),
        ]);
        PodJob::query()->whereKey($job->id)->update(['created_at' => now()->subMinutes(3)->addSecond()]);

        return $job;
    };
});

test('a cron run cut off by a Lifna update takes the result its Pod reported', function (int $exit, string $status, string $message): void {
    $this->freezeSecond();
    $action = ($this->cron)();
    ($this->podJob)('succeeded', ['exit_code' => 1, 'output' => 'Another command'], 'status');
    ($this->podJob)('succeeded', ['exit_code' => $exit, 'output' => 'Drush said this']);

    $this->artisan('lifna:sweep-stale-actions', ['--minutes' => 35])->assertExitCode(0);

    expect($action->fresh())
        ->status->toBe($status)
        ->message->toBe($message)
        ->duration_seconds->toBe(6)
        ->log->toContain('Drush said this');
})->with([
    'finished' => [0, 'success', 'Cron finished on the site while Lifna was being updated.'],
    'failed' => [1, 'failed', 'drush cron failed: Drush said this'],
]);

test('a cut-off cron run stays open while its Pod is still running it', function (): void {
    $action = ($this->cron)();
    ($this->podJob)('running');

    $this->artisan('lifna:sweep-stale-actions', ['--minutes' => 35])->assertExitCode(0);

    expect($action->fresh()->status)->toBe('running');
});

test('a cut-off cron run with no known result is not called failed', function (): void {
    $action = ($this->cron)(['heartbeat_at' => null]);
    Action::query()->whereKey($action->id)->update(['updated_at' => now()->subHour()]);

    $this->artisan('lifna:sweep-stale-actions', ['--minutes' => 35])->assertExitCode(0);

    expect($action->fresh())->status->toBe('cancelled')->message->toBe(InterruptedCronRun::UNKNOWN)
        ->and(app(LifnaManagedCron::class)->lastRun($this->env))->toBeNull();
});

test('a cron run that is still being followed is left alone', function (): void {
    $action = ($this->cron)(['heartbeat_at' => now()->subSeconds(20)]);

    $this->artisan('lifna:sweep-stale-actions', ['--minutes' => 35])->assertExitCode(0);

    expect($action->fresh()->status)->toBe('running');
});

test('scheduled cron waits until Drupal has been installed', function (): void {
    app()->instance(SiteProvisioningService::class, new MockSiteProvisioningService);
    $this->env->update(['drupal_installed_at' => null, 'last_deploy_at' => null]);

    $this->artisan('lifna:run-drupal-cron')->assertExitCode(0);
    expect(Action::where('type', 'cron')->count())->toBe(0);

    $this->env->update(['drupal_installed_at' => now()]);

    $this->artisan('lifna:run-drupal-cron')->assertExitCode(0);
    expect(Action::where('type', 'cron')->sole()->status)->toBe('success');
});
