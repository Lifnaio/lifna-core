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

    public function stopExpired(): int
    {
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
                $this->stop($env, null, "Stopped after {$label} to save resources. Start it again when you need it.");
                $stopped++;
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $stopped;
    }

    public function stop(Environment $env, ?User $user, string $reason): void
    {
        $site = $env->site instanceof Site ? $env->site : null;
        $action = $this->recorder->start('restart', $site, $env, $user, "Stopping preview {$env->name}");
        $env->update(['status' => 'pausing']);

        $result = $this->provisioner->pauseEnvironment($env);
        if (! ($result['success'] ?? false)) {
            $env->update(['status' => 'active']);
            $action->fail('Could not stop the preview: ' . ($result['output'] ?? 'unknown error'));

            throw new RuntimeException('Could not stop preview ' . $env->name . '.');
        }

        $env->update(['status' => 'paused', 'health_ok' => false, 'health_message' => $reason]);
        $action->succeed($reason);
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
