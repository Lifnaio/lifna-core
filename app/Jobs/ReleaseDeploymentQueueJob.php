<?php

declare(strict_types=1);

namespace App\Jobs;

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

    public int $tries = 2;

    public int $timeout = 600;

    public function __construct(
        private readonly Environment $environment,
        private readonly ?User $triggeredBy = null,
        private readonly ?int $actionId = null,
    ) {}

    public function handle(DeploymentService $deploymentService): void
    {
        $deploymentService->flushQueue($this->environment, $this->triggeredBy, $this->actionId);
    }
}
