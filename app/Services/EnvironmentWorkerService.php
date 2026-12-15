<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ServerExecutionUnavailableException;
use App\Jobs\RunScheduledWorkerJob;
use App\Jobs\SyncEnvironmentWorkersJob;
use App\Models\Environment;
use App\Models\EnvironmentWorker;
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
    public function runSchedule(EnvironmentWorker $worker): array
    {
        $env = $worker->environment;
        if (! $env instanceof Environment) {
            return ['success' => false, 'output' => 'The environment no longer exists.', 'skipped' => true];
        }

        // A run that outlasts its interval would otherwise start a second copy on top of itself.
        $lock = Cache::lock("environment-worker-schedule-{$worker->id}", 900);
        if (! $lock->get()) {
            return ['success' => true, 'output' => 'The previous run is still going.', 'skipped' => true];
        }

        try {
            try {
                $result = $this->provisioner->runDeployCommand($env, $worker->commandLine());
            } catch (ServerExecutionUnavailableException $e) {
                $result = ['success' => false, 'output' => $e->getMessage()];
            }
            $output = trim(is_scalar($result['output']) ? (string) $result['output'] : '');
            $worker->update([
                'last_run_at' => now(),
                'last_run_ok' => $result['success'],
                'last_run_output' => mb_substr($output, -4000),
            ]);

            return ['success' => $result['success'], 'output' => $output, 'skipped' => false];
        } finally {
            $lock->release();
        }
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
