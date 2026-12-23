<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Action;
use App\Models\Environment;
use App\Models\User;
use App\Services\DeploymentService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ReleaseDeploymentQueueJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    // The same deploy as DeployEnvironmentJob, so the same limit: a shorter one kills it midway.
    public int $timeout = 1800;

    public function __construct(
        private readonly Environment $environment,
        private readonly ?User $triggeredBy = null,
        private readonly ?int $actionId = null,
    ) {}

    public function handle(DeploymentService $deploymentService): void
    {
        // Cancelled while it waited, or handed out again after its worker died: either way it must not run.
        if ($this->actionId !== null && Action::find($this->actionId)?->isRunning() === false) {
            return;
        }

        $deploymentService->flushQueue($this->environment, $this->triggeredBy, $this->actionId);
    }

    public function failed(?\Throwable $e): void
    {
        app(DeploymentService::class)->recordWorkerFailure($this->actionId, $e);
    }
}
