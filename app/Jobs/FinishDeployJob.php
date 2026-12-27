<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\DeploymentService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Completes a deploy whose worker was killed after every change to the site had been made. */
class FinishDeployJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(private readonly int $actionId) {}

    public function handle(DeploymentService $deployments): void
    {
        $deployments->finishInterrupted($this->actionId);
    }

    public function failed(?\Throwable $e): void
    {
        app(DeploymentService::class)->recordWorkerFailure($this->actionId, $e);
    }
}
