<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Action;
use App\Models\PodJob;

/**
 * Closes a cron run whose Lifna process was stopped, usually by an update of Lifna itself. The Pod carries on
 * without it and still reports back, so its own record says how the run really ended.
 */
class InterruptedCronRun
{
    public const string UNKNOWN = 'Lifna stopped following this run, most likely because Lifna itself was being updated. Drupal cron may still have finished.';

    /** False while the Pod is still running it, so the caller can look again later. */
    public function settle(Action $action): bool
    {
        $job = $this->podJob($action);
        if ($job instanceof PodJob && ! $job->isFinal()) {
            return false;
        }

        $exit = $job?->status === 'succeeded' ? ($job->result['exit_code'] ?? null) : null;
        $output = $job?->result['output'] ?? null;
        $output = is_string($output) ? trim($output) : '';
        $finished = $job->finished_at ?? now();
        [$status, $message] = match (true) {
            $exit === 0 => ['success', 'Cron finished on the site while Lifna was being updated.'],
            is_int($exit) => ['failed', 'drush cron failed: ' . $output],
            default => ['cancelled', self::UNKNOWN],
        };

        // Only while it is still open, so a run that finished a moment ago keeps its own result.
        $closed = Action::query()->whereKey($action->id)->whereIn('status', ['pending', 'running'])->update([
            'status' => $status,
            'message' => substr($message, 0, 480),
            'heartbeat_at' => null,
            'finished_at' => $finished,
            'duration_seconds' => $job instanceof PodJob && $action->started_at ? (int) abs($action->started_at->diffInSeconds($finished)) : null,
        ]);
        if ($closed === 1) {
            $action->refresh()->appendLog($output !== '' ? $output . "\n" . $message : $message);
        }

        return true;
    }

    private function podJob(Action $action): ?PodJob
    {
        if ($action->environment_id === null || $action->started_at === null) {
            return null;
        }

        // Params are encrypted, so the command can only be matched after loading.
        return PodJob::query()
            ->where('environment_id', $action->environment_id)
            ->where('operation', 'environment.drush')
            ->whereBetween('created_at', [$action->started_at, $action->started_at->copy()->addMinute()])
            ->oldest('id')
            ->get()
            ->first(fn (PodJob $job): bool => ($job->params['command'] ?? null) === 'cron');
    }
}
