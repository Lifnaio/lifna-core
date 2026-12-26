<?php

namespace App\Jobs;

use App\Models\Action;
use App\Models\Environment;
use App\Models\Site;
use App\Services\SiteProvisioningService;
use App\Services\TraefikRouter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;

class StartPreviewEnvironmentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public readonly int $environmentId, public readonly int $actionId) {}

    public function handle(SiteProvisioningService $provisioner, TraefikRouter $router): void
    {
        $action = Action::findOrFail($this->actionId);
        $env = Environment::with('site')->find($this->environmentId);

        try {
            if (! $env instanceof Environment || ! $env->site instanceof Site || ! $env->isPreview()) {
                throw new RuntimeException('This preview is no longer available to start.');
            }
            // Removed, or recovered as failed, while this job waited in the queue.
            if ($env->status !== 'provisioning') {
                $action->update(['status' => 'cancelled', 'finished_at' => now(), 'message' => "Not started: the preview is {$env->status} now."]);

                return;
            }

            $result = $provisioner->resumeEnvironment($env->site, $env);
            if (! ($result['success'] ?? false)) {
                throw new RuntimeException($result['output'] ?? 'The preview did not start.');
            }

            $env->update(['status' => 'active', 'started_at' => now(), 'health_ok' => true, 'health_message' => null]);
            $router->regenerate();
            $action->succeed('Preview is running.');

            // Pushes made while it was stopped were not deployed, so catch up with the branch. As an automatic
            // deploy it follows the preview's deploy setting: with manual deploys it waits for someone to approve it.
            DeployEnvironmentJob::dispatch($env->site, $env, (string) $env->branch, null, 'auto')->onQueue('deployments');
        } catch (\Throwable $e) {
            if ($env instanceof Environment && $env->fresh()?->status === 'provisioning') {
                $env->update(['status' => 'failed', 'health_ok' => false, 'health_message' => $e->getMessage()]);
            }
            $action->fail($e->getMessage());

            throw $e;
        }
    }
}
