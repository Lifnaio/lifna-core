<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\PilotTaskState;
use App\Jobs\StartPilotEnvironmentJob;
use App\Models\Environment;
use App\Models\PilotTask;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class PilotEnvironmentService
{
    public function __construct(private readonly SiteProvisioningService $provisioner, private readonly TraefikRouter $router) {}

    public function queueStart(PilotTask $task, User $user): void
    {
        DB::transaction(function () use ($task, $user): void {
            $task = PilotTask::whereKey($task->id)->lockForUpdate()->firstOrFail();
            abort_unless($task->state === PilotTaskState::ReadyForReview, 409);
            $environment = Environment::whereKey($task->environment_id)->lockForUpdate()->firstOrFail();
            abort_unless($environment->site_id === $task->site_id && $environment->type === 'update', 409);
            abort_unless(in_array($environment->status, ['paused', 'failed'], true), 409);
            $action = app(ActionRecorder::class)->start('restart', $task->site, $environment, $user, 'Start Pilot preview');
            $environment->update(['status' => 'provisioning', 'health_message' => 'Manual preview startup queued.']);
            StartPilotEnvironmentJob::dispatch($task->id, $action->id)->onQueue('provisioning')->afterCommit();
        });
    }

    public function pause(Environment $environment): void
    {
        $result = $this->provisioner->pauseEnvironment($environment);
        if (! ($result['success'] ?? false)) {
            throw new RuntimeException('Could not stop Pilot environment: ' . ($result['output'] ?? 'Unknown error'));
        }
        $environment->update(['status' => 'paused', 'health_ok' => false, 'health_message' => 'Inactive. Start manually to preview this update.']);
        $this->router->regenerate();
    }
}
