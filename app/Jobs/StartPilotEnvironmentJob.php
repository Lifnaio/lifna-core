<?php

namespace App\Jobs;

use App\Enums\PilotTaskState;
use App\Models\Action;
use App\Models\Environment;
use App\Models\PilotTask;
use App\Models\Site;
use App\Services\SiteProvisioningService;
use App\Services\TraefikRouter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class StartPilotEnvironmentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 40;

    public int $maxExceptions = 1;

    public int $timeout = 1800;

    public function __construct(public readonly int $taskId, public readonly int $actionId) {}

    public function handle(SiteProvisioningService $provisioner, TraefikRouter $router): void
    {
        $lock = Cache::lock('pilot-preparation:' . $this->taskId, 1860);
        if (! $lock->get()) {
            $this->release(60);

            return;
        }
        try {
            $this->start($provisioner, $router);
        } finally {
            $lock->release();
        }
    }

    private function start(SiteProvisioningService $provisioner, TraefikRouter $router): void
    {
        $action = Action::findOrFail($this->actionId);
        $task = PilotTask::with(['environment', 'site'])->findOrFail($this->taskId);
        $environment = $task->environment;
        $starting = false;
        try {
            if ($task->state !== PilotTaskState::ReadyForReview || ! $environment instanceof Environment || ! $task->site instanceof Site || $environment->site_id !== $task->site_id || $environment->type !== 'update') {
                throw new RuntimeException('This security update preview is no longer available to start.');
            }
            $starting = true;
            // Recreated rather than resumed, because settings changes skip a paused preview's container.
            if (! $provisioner->createEnvironment($task->site, $environment)) {
                throw new RuntimeException($environment->refresh()->health_message ?: 'Preview startup failed.');
            }
            $environment->update(['status' => 'active', 'health_ok' => true, 'health_message' => null]);
            $router->regenerate();
            EnsureTenantCertificatesJob::dispatch($environment->id);
            $action->succeed('Security update preview is running.');
        } catch (\Throwable $exception) {
            if ($starting && $environment instanceof Environment) {
                $provisioner->pauseEnvironment($environment);
                $environment->update(['status' => 'failed', 'health_ok' => false, 'health_message' => $exception->getMessage()]);
            }
            $action->fail($exception->getMessage());
            throw $exception;
        }
    }
}
