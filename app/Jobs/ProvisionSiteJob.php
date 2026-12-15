<?php

namespace App\Jobs;

use App\Models\Site;
use App\Services\ActionRecorder;
use App\Services\DeploymentService;
use App\Services\EnvironmentService;
use App\Services\SiteProvisioningService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ProvisionSiteJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // Provisioning is a long-running, partially side-effecting job (creates Docker
    // volume, container, scaffolds Drupal CMS). We don't auto-retry — a failure
    // is shown to the user with the error and they can re-run from the UI. This
    // also avoids the queue worker re-dispatching mid-run if the job outlasts the
    // queue's retry_after window.
    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(private readonly Site $site, private readonly ?int $actionId = null) {}

    public function handle(
        SiteProvisioningService $provisioner,
        EnvironmentService $environmentService,
        DeploymentService $deploymentService,
        ActionRecorder $recorder,
    ): void {
        $site = $this->site->fresh() ?? $this->site;

        Log::info("Provisioning site: {$site->slug}");

        // Re-use the Action created at dispatch (so the site page sees pending → running),
        // otherwise start a fresh one for direct calls (tests etc).
        $action = $this->actionId ? \App\Models\Action::find($this->actionId) : null;
        if ($action) {
            $action->update(['status' => 'running', 'started_at' => $action->started_at ?? now(), 'message' => "Provisioning site {$site->name}"]);
            $action->appendLog('Picked up by worker.');
        } else {
            $action = $recorder->start('provision', $site, null, $site->user, "Provisioning site {$site->name}");
        }

        $site->update(['status' => 'provisioning']);
        $action->startStep('allocate', 5, 'Allocating resources…');

        try {
            $action->startStep('runtime', 15, 'Preparing runtime and services…');
            $provisioner->provisionSite($site);

            $action->startStep('environment', 35, 'Creating production environment (Drupal scaffold — typically 1–3 minutes)…');
            $prodEnv = $environmentService->createProductionEnvironment($site);
            $action->progress(75, "Production environment ready at {$prodEnv->url}.");

            // A Pod scaffolds the starter or clones the repository and runs composer install, writes
            // the settings and waits for it to be healthy when it creates the environment, and Pods
            // can't run a deploy yet.
            $onPod = $prodEnv->server instanceof \App\Models\Server && ! $prodEnv->server->isLocal();
            if ($onPod) {
                $action->skipStep('deploy');
            } else {
                $action->startStep('deploy', 85, 'Running initial deploy…');
                $deployment = $deploymentService->deploy($site, $prodEnv, $site->git_default_branch, null, 'manual');
                if ($deployment->status !== 'success') {
                    throw new \RuntimeException('Initial deploy failed: ' . trim(substr($deployment->log ?? $deployment->status, -350)));
                }
            }

            $action->startStep('health', 95, 'Performing health checks…');
            $site->update(['status' => 'active']);
            $action->completeStep('health');
            $action->succeed('Provisioning complete.');

            Log::info("Site provisioned successfully: {$site->slug}");
        } catch (\Throwable $e) {
            $site->update(['status' => 'failed']);
            $action->fail('Provisioning failed: ' . $e->getMessage());
            Log::error("Site provisioning failed: {$site->slug}", ['error' => $e->getMessage()]);
            $this->fail($e);
        }
    }
}
