<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\PilotTaskState;
use App\Jobs\StartPilotEnvironmentJob;
use App\Models\Environment;
use App\Models\PilotTask;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class PilotEnvironmentService
{
    public function __construct(private readonly SiteProvisioningService $provisioner, private readonly TraefikRouter $router, private readonly EnvironmentService $environments) {}

    public function queueStart(PilotTask $task, User $user): void
    {
        $lock = Cache::lock('pilot-preparation:' . $task->id, 1860);
        abort_unless($lock->get() === true, 409, 'Security update run is busy; retry starting the preview.');
        try {
            $this->recordStart($task, $user);
        } finally {
            $lock->release();
        }
    }

    private function recordStart(PilotTask $task, User $user): void
    {
        DB::transaction(function () use ($task, $user): void {
            $task = PilotTask::whereKey($task->id)->lockForUpdate()->firstOrFail();
            abort_unless($task->state === PilotTaskState::ReadyForReview, 409);
            $environment = Environment::whereKey($task->environment_id)->lockForUpdate()->firstOrFail();
            abort_unless($environment->site_id === $task->site_id && $environment->type === 'update', 409);
            abort_unless(in_array($environment->status, ['paused', 'failed'], true), 409);
            $action = app(ActionRecorder::class)->start('restart', $task->site, $environment, $user, 'Start security update preview');
            $environment->update(['status' => 'provisioning', 'health_message' => 'Manual preview startup queued.']);
            StartPilotEnvironmentJob::dispatch($task->id, $action->id)->onQueue('provisioning')->afterCommit();
        });
    }

    public function pause(Environment $environment): void
    {
        $result = $this->provisioner->pauseEnvironment($environment);
        if (! ($result['success'] ?? false)) {
            throw new RuntimeException('Could not stop security update environment: ' . ($result['output'] ?? 'Unknown error'));
        }
        $environment->update(['status' => 'paused', 'health_ok' => false, 'health_message' => 'Inactive. Start manually to preview this update.']);
        $this->router->regenerate();
    }

    /** Deletes the run's preview (container, files and database). Returns false while a security update job still holds the run. */
    public function discard(PilotTask $task, string $message): bool
    {
        $lock = Cache::lock('pilot-preparation:' . $task->id, 1860);
        if (! $lock->get()) {
            return false;
        }
        try {
            $task->refresh();
            $environment = $task->environment;
            if (! $environment instanceof Environment) {
                return true;
            }
            if ($environment->type !== 'update' || $environment->site_id !== $task->site_id) {
                throw new RuntimeException("Environment {$environment->id} is not a security update preview for run #{$task->id}; refusing to delete it.");
            }
            $this->environments->deleteEnvironment($environment);
            $task->update(['environment_id' => null]);
            $task->events()->create([
                'site_id' => $task->site_id,
                'type' => 'environment_cleaned',
                'status' => 'complete',
                'message' => $message,
            ]);

            return true;
        } finally {
            $lock->release();
        }
    }
}
