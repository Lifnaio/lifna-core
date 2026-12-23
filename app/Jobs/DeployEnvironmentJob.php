<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Action;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Services\DeploymentService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class DeployEnvironmentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(
        private readonly Site $site,
        private readonly Environment $environment,
        private readonly string $branch,
        private readonly ?User $triggeredBy = null,
        private readonly string $trigger = 'manual',
        private readonly ?int $actionId = null,
        private readonly ?string $commitHash = null,
        private readonly ?string $commitMessage = null,
    ) {}

    public function handle(DeploymentService $deploymentService): void
    {
        // Cancelled while it waited, or handed out again after its worker died: either way it must not run.
        if ($this->actionId !== null && Action::find($this->actionId)?->isRunning() === false) {
            return;
        }

        $deploymentService->deploy(
            $this->site,
            $this->environment,
            $this->branch,
            $this->triggeredBy,
            $this->trigger,
            $this->actionId,
            $this->commitHash,
            $this->commitMessage,
        );
    }

    public function failed(?\Throwable $e): void
    {
        app(DeploymentService::class)->recordWorkerFailure($this->actionId, $e);
    }
}
