<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ServerExecutionUnavailableException;
use App\Jobs\RunScheduledWorkerJob;
use App\Jobs\SyncEnvironmentWorkersJob;
use App\Models\Environment;
use App\Models\EnvironmentWorker;
use App\Models\EnvironmentWorkerRun;
use App\Models\Site;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Queue workers, custom processes and scheduled jobs per environment. Continuous workers run
 * in containers beside the environment's own (see SiteProvisioningService::syncWorkers);
 * scheduled jobs run inside the environment's container whenever their cron expression is due.
 */
class EnvironmentWorkerService
{
    public function __construct(
        private readonly SiteProvisioningService $provisioner,
        private readonly ActionRecorder $recorder,
    ) {}

    /** @param  array<string, mixed>  $data */
    public function save(Environment $env, ?User $user, array $data, ?EnvironmentWorker $worker = null): EnvironmentWorker
    {
        $attributes = $this->attributes($data);
        $creating = ! $worker instanceof EnvironmentWorker;
        $before = $creating ? null : $this->describe($worker);
        $wasContinuous = ! $creating && $worker->isContinuous();

        $worker ??= new EnvironmentWorker(['environment_id' => $env->id]);
        $worker->fill($attributes);
        if (! $worker->isDirty() && ! $creating) {
            return $worker;
        }
        $worker->save();

        $verb = $creating ? 'Added' : 'Updated';
        $action = $this->start($env, $user, "{$verb} {$worker->typeLabel()} \"{$worker->name}\" on {$env->name}");
        if ($before !== null) {
            $action->appendLog("Before:\n{$before}");
        }
        $action->appendLog(($creating ? '' : "After:\n") . $this->describe($worker));
        $action->succeed("{$verb} {$worker->typeLabel()} \"{$worker->name}\" on {$env->name}.");

        if ($worker->isContinuous() || $wasContinuous) {
            SyncEnvironmentWorkersJob::dispatch($env);
        }

        return $worker;
    }

    public function delete(Environment $env, ?User $user, EnvironmentWorker $worker): void
    {
        $action = $this->start($env, $user, "Removed {$worker->typeLabel()} \"{$worker->name}\" from {$env->name}");
        $action->appendLog($this->describe($worker));
        $continuous = $worker->isContinuous();
        $worker->delete();
        $action->succeed("Removed {$worker->typeLabel()} \"{$worker->name}\" from {$env->name}.");

        if ($continuous) {
            SyncEnvironmentWorkersJob::dispatch($env);
        }
    }

    /** @return array{success: bool, output: string} */
    public function sync(Environment $env, bool $restart = false): array
    {
        try {
            $result = $this->provisioner->syncWorkers($env, $restart);
        } catch (ServerExecutionUnavailableException $e) {
            return ['success' => false, 'output' => $e->getMessage()];
        }

        return ['success' => $result['success'], 'output' => (string) $result['output']];
    }

    /** Long-running processes keep the code they started with, so a deploy replaces them. */
    public function restartAfterDeploy(Environment $env, Closure $appendLog): void
    {
        if ($env->workers()->where('enabled', true)->where('type', '!=', 'schedule')->doesntExist()) {
            return;
        }

        $appendLog('Restarting workers on the new release...');
        $result = $this->sync($env, restart: true);
        $appendLog($result['success'] ? $result['output'] : 'Workers did not all restart: ' . $result['output']);
    }

    /**
     * @return array<int, array<int, string>>
     */
    public function statuses(Environment $env): array
    {
        try {
            return $this->provisioner->workerStatuses($env);
        } catch (ServerExecutionUnavailableException) {
            return [];
        }
    }

    /**
     * Where a continuous worker stands, from the states of its process containers.
     *
     * @param  array<int, array<int, string>>  $statuses
     * @return array{key: string, tone: string, label: string}
     */
    public function workerState(EnvironmentWorker $worker, Environment $env, array $statuses): array
    {
        $states = collect($statuses[$worker->id] ?? []);
        $running = $states->filter(fn (string $state): bool => $state === 'running')->count();
        $stopped = $states->filter(fn (string $state): bool => in_array($state, ['exited', 'dead'], true))->count();

        return match (true) {
            ! $worker->enabled => ['key' => 'paused', 'tone' => 'neutral', 'label' => 'Paused'],
            ! $this->provisioner->supportsWorkers($env) => ['key' => 'unsupported', 'tone' => 'neutral', 'label' => 'Not available on this server'],
            $env->status !== 'active' => ['key' => 'waiting', 'tone' => 'neutral', 'label' => 'Starts with ' . $env->label()],
            $running === $worker->processes => ['key' => 'running', 'tone' => 'success', 'label' => 'Running'],
            $states->contains('restarting') => ['key' => 'restarting', 'tone' => 'warning', 'label' => 'Restarting'],
            $stopped > 0 && $running === 0 => ['key' => 'failed', 'tone' => 'danger', 'label' => 'Stopped'],
            $running > 0 => ['key' => 'partial', 'tone' => 'warning', 'label' => "{$running} of {$worker->processes} running"],
            default => ['key' => 'starting', 'tone' => 'warning', 'label' => 'Starting'],
        };
    }

    /**
     * Where a scheduled job stands, from its latest run.
     *
     * @return array{key: string, tone: string, label: string}
     */
    public function jobState(EnvironmentWorker $job, ?EnvironmentWorkerRun $latest = null): array
    {
        return match (true) {
            ! $job->enabled => ['key' => 'paused', 'tone' => 'neutral', 'label' => 'Paused'],
            $latest?->status === 'running' && $latest->started_at->greaterThan(now()->subMinutes(20)) => ['key' => 'running', 'tone' => 'info', 'label' => 'Running now'],
            $job->last_run_at === null => ['key' => 'never', 'tone' => 'neutral', 'label' => 'Not run yet'],
            $job->last_run_ok === false => ['key' => 'failed', 'tone' => 'danger', 'label' => 'Last run failed'],
            default => ['key' => 'succeeded', 'tone' => 'success', 'label' => 'Last run succeeded'],
        };
    }

    public function dispatchDueSchedules(?\DateTimeInterface $at = null): int
    {
        $at ??= now();
        $dispatched = 0;
        $workers = EnvironmentWorker::query()
            ->where('type', 'schedule')
            ->where('enabled', true)
            ->whereHas('environment', fn ($query) => $query->where('status', 'active'))
            ->get();

        foreach ($workers as $worker) {
            if ($worker->isDue($at)) {
                RunScheduledWorkerJob::dispatch($worker);
                $dispatched++;
            }
        }

        return $dispatched;
    }

    /** @return array{success: bool, output: string, skipped: bool} */
    public function runSchedule(EnvironmentWorker $worker, string $trigger = 'schedule', ?int $userId = null): array
    {
        $env = $worker->environment;
        if (! $env instanceof Environment) {
            return ['success' => false, 'output' => 'The environment no longer exists.', 'skipped' => true];
        }

        // The job was queued while the environment was on. It may have been paused, or the schedule switched off, since.
        if ($env->status !== 'active' || ($trigger === 'schedule' && ! $worker->enabled)) {
            $reason = $env->status !== 'active' ? "{$env->label()} is not running." : 'this job was paused.';
            $worker->runs()->create([
                'trigger' => $trigger, 'user_id' => $userId, 'status' => 'skipped', 'started_at' => now(), 'finished_at' => now(),
                'duration_seconds' => 0, 'output' => "Skipped: {$reason}",
            ]);

            return ['success' => true, 'output' => $reason, 'skipped' => true];
        }

        // A run that outlasts its interval would otherwise start a second copy on top of itself. Held for longer than the
        // queue job may take, so it can't expire under a run that is still going.
        $lock = Cache::lock("environment-worker-schedule-{$worker->id}", 1020);
        if (! $lock->get()) {
            $worker->runs()->create([
                'trigger' => $trigger, 'user_id' => $userId, 'status' => 'skipped', 'started_at' => now(), 'finished_at' => now(),
                'duration_seconds' => 0, 'output' => 'Skipped: the previous run is still going.',
            ]);

            return ['success' => true, 'output' => 'The previous run is still going.', 'skipped' => true];
        }

        // Holding the lock means nothing else is running, so a run still marked as running was cut off.
        $worker->runs()->where('status', 'running')->update(['status' => 'failed', 'finished_at' => now(), 'output' => 'This run was interrupted before it finished.']);
        $run = $worker->runs()->create(['trigger' => $trigger, 'user_id' => $userId, 'status' => 'running', 'started_at' => now()]);

        try {
            try {
                $result = $this->provisioner->runDeployCommand($env, $worker->commandLine());
            } catch (ServerExecutionUnavailableException $e) {
                $result = ['success' => false, 'output' => $e->getMessage()];
            }
            $output = trim(is_scalar($result['output']) ? (string) $result['output'] : '');
            $kept = mb_substr((new LogRedactor)->redact($output), -4000);
            $worker->update([
                'last_run_at' => now(),
                'last_run_ok' => $result['success'],
                'last_run_output' => $kept,
            ]);
            $run->update([
                'status' => $result['success'] ? 'succeeded' : 'failed',
                'finished_at' => now(),
                'duration_seconds' => (int) $run->started_at->diffInSeconds(now(), true),
                'output' => $kept,
            ]);
            $this->pruneRuns($worker);

            return ['success' => $result['success'], 'output' => $output, 'skipped' => false];
        } finally {
            $lock->release();
        }
    }

    private function pruneRuns(EnvironmentWorker $worker): void
    {
        $keep = $worker->runs()->latest('started_at')->latest('id')->limit(EnvironmentWorkerRun::KEEP_PER_WORKER)->pluck('id');
        $worker->runs()->whereNotIn('id', $keep)->delete();
    }

    /**
     * The last lines a continuous worker printed, redacted like every other log Lifna shows.
     *
     * @return array{state: string, output: string}
     */
    public function logs(EnvironmentWorker $worker, int $lines = 200): array
    {
        $env = $worker->environment;
        if (! $env instanceof Environment) {
            return ['state' => 'failed', 'output' => 'The environment no longer exists.'];
        }
        if (! $this->provisioner->supportsWorkers($env)) {
            return ['state' => 'unavailable', 'output' => ''];
        }

        try {
            $result = $this->provisioner->workerLogs($env, $worker, $lines);
        } catch (ServerExecutionUnavailableException $e) {
            return ['state' => 'failed', 'output' => $e->getMessage()];
        }
        $output = (new LogRedactor)->redact(trim($result['output']));

        return ['state' => $result['success'] ? 'ok' : 'failed', 'output' => $output];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data): array
    {
        $text = fn (string $key, string $default = ''): string => is_scalar($data[$key] ?? null) ? trim((string) $data[$key]) : $default;
        $number = fn (string $key, int $default): int => is_numeric($data[$key] ?? null) ? (int) $data[$key] : $default;

        $type = $text('type');
        $queues = $type === 'queue'
            ? array_values(array_unique(array_filter(preg_split('/[\s,]+/', $text('queues')) ?: [])))
            : null;

        return [
            'name' => $text('name'),
            'type' => $type,
            'queues' => $queues,
            'command' => $type === 'queue' ? null : $text('command'),
            'schedule' => $type === 'schedule' ? preg_replace('/\s+/', ' ', $text('schedule')) : null,
            'timezone' => $type === 'schedule' && $text('timezone', 'UTC') !== 'UTC' ? $text('timezone') : null,
            'time_limit' => $type === 'queue' ? $number('time_limit', 60) : 0,
            'sleep' => $type === 'schedule' ? 0 : $number('sleep', 10),
            'processes' => $type === 'schedule' ? 1 : $number('processes', 1),
            'enabled' => (bool) ($data['enabled'] ?? true),
        ];
    }

    private function describe(EnvironmentWorker $worker): string
    {
        $lines = ["Name: {$worker->name}", "Type: {$worker->typeLabel()}", "Command: {$worker->commandLine()}"];
        if ($worker->isSchedule()) {
            $lines[] = "Schedule: {$worker->schedule}";
        } else {
            $lines[] = "Processes: {$worker->processes}";
            $lines[] = "Restart delay: {$worker->sleep}s";
        }
        $lines[] = 'Enabled: ' . ($worker->enabled ? 'yes' : 'no');

        return implode("\n", $lines);
    }

    private function start(Environment $env, ?User $user, string $message): \App\Models\Action
    {
        $site = $env->site;

        return $this->recorder->start('workers_change', $site instanceof Site ? $site : null, $env, $user, $message);
    }
}
