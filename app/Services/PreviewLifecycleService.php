<?php

namespace App\Services;

use App\Jobs\StartPreviewEnvironmentJob;
use App\Models\Action;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Stops branch previews once they have run for the site's chosen time, so
 * forgotten previews don't keep a container running, and starts them again.
 */
class PreviewLifecycleService
{
    public function __construct(
        private readonly SiteProvisioningService $provisioner,
        private readonly ActionRecorder $recorder,
    ) {}

    // Longer than a stop or start ever takes; a preview still "pausing" or "starting" after this was abandoned.
    public const int STUCK_AFTER_MINUTES = 40;

    public function stopExpired(): int
    {
        $this->recoverStuck();
        $stopped = 0;

        $previews = Environment::query()
            ->with('site')
            ->where('type', 'preview')
            ->where('status', 'active')
            ->get()
            ->filter(fn (Environment $env): bool => $env->autoStopsAt()?->lte(now()) ?? false);

        foreach ($previews as $env) {
            try {
                $label = $env->site instanceof Site ? $env->site->previewAutoStopLabel() : 'its time limit';
                if ($this->stop($env, null, "Stopped after {$label} to save resources. Start it again when you need it.")) {
                    $stopped++;
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $stopped;
    }

    /** Returns false when the preview was not running (already stopping, starting, deploying or being removed). */
    public function stop(Environment $env, ?User $user, string $reason): bool
    {
        // Only one of stop, start and remove can move a preview out of its current state.
        $claimed = DB::transaction(function () use ($env): bool {
            $locked = Environment::query()->whereKey($env->id)->lockForUpdate()->first();
            if (! $locked instanceof Environment || $locked->status !== 'active') {
                return false;
            }
            $locked->update(['status' => 'pausing']);

            return true;
        });
        if (! $claimed) {
            return false;
        }
        $env->refresh();

        $site = $env->site instanceof Site ? $env->site : null;
        $action = $this->recorder->start('restart', $site, $env, $user, "Stopping preview {$env->name}");

        try {
            $result = $this->provisioner->pauseEnvironment($env);
        } catch (\Throwable $e) {
            $result = ['success' => false, 'output' => $e->getMessage()];
        }
        if (! ($result['success'] ?? false)) {
            $env->update(['status' => 'active']);
            $action->fail('Could not stop the preview: ' . ($result['output'] ?? 'unknown error'));

            throw new RuntimeException('Could not stop preview ' . $env->name . '.');
        }

        $env->update(['status' => 'paused', 'health_ok' => false, 'health_message' => $reason]);
        $action->succeed($reason);

        return true;
    }

    /**
     * Finishes previews a crashed worker left half way: a stop is tried again, and a start that never
     * reported back is marked failed so it can be started again. Returns how many were recovered.
     */
    public function recoverStuck(): int
    {
        $cutoff = now()->subMinutes(self::STUCK_AFTER_MINUTES);
        $recovered = 0;

        $stuck = Environment::query()->with('site')->where('type', 'preview')
            ->whereIn('status', ['pausing', 'provisioning'])
            ->where('updated_at', '<', $cutoff)
            ->get();

        foreach ($stuck as $env) {
            $claimed = DB::transaction(function () use ($env, $cutoff): ?string {
                $locked = Environment::query()->whereKey($env->id)->lockForUpdate()->first();
                if (! $locked instanceof Environment || $locked->updated_at === null || $locked->updated_at->gte($cutoff)) {
                    return null;
                }
                if ($locked->status === 'pausing') {
                    $locked->touch();

                    return 'pausing';
                }
                // Only restarts: a first build that is still "provisioning" belongs to site provisioning.
                if ($locked->status === 'provisioning' && $locked->started_at !== null) {
                    $locked->update(['status' => 'failed', 'health_ok' => false, 'health_message' => 'Starting the preview did not finish. Start it again.']);

                    return 'provisioning';
                }

                return null;
            });

            if ($claimed === 'pausing') {
                $result = rescue(fn (): array => $this->provisioner->pauseEnvironment($env), ['success' => false, 'output' => 'error'], report: true);
                $env->update(($result['success'] ?? false)
                    ? ['status' => 'paused', 'health_ok' => false, 'health_message' => 'Stopped to save resources. Start it again when you need it.']
                    : ['status' => 'failed', 'health_ok' => false, 'health_message' => 'Stopping the preview did not finish. Start it again, or remove it.']);
            }
            if ($claimed !== null) {
                Action::query()->where('environment_id', $env->id)->where('type', 'restart')->whereIn('status', ['pending', 'running'])
                    ->update(['status' => 'failed', 'finished_at' => now(), 'message' => 'Did not finish; recovered automatically.']);
                $recovered++;
            }
        }

        return $recovered;
    }

    /** Returns null when the preview is already running or starting. */
    public function queueStart(Environment $env, ?User $user, string $message = 'Start preview'): ?Action
    {
        if (! $env->isPreview()) {
            throw new RuntimeException('Only previews can be started this way.');
        }

        return DB::transaction(function () use ($env, $user, $message): ?Action {
            $env = Environment::whereKey($env->id)->lockForUpdate()->firstOrFail();
            if (! in_array($env->status, ['paused', 'failed'], true)) {
                return null;
            }

            $site = $env->site instanceof Site ? $env->site : null;
            $action = $this->recorder->start('restart', $site, $env, $user, $message);
            $env->update(['status' => 'provisioning', 'health_message' => 'Starting the preview.']);
            StartPreviewEnvironmentJob::dispatch($env->id, $action->id)->onQueue('provisioning')->afterCommit();

            return $action;
        });
    }
}
