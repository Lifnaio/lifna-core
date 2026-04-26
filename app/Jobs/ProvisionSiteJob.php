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

    public int $tries = 3;

    public int $timeout = 300;

    public function __construct(private readonly Site $site) {}

    public function handle(
        SiteProvisioningService $provisioner,
        EnvironmentService $environmentService,
        DeploymentService $deploymentService,
        ActionRecorder $recorder,
    ): void {
        Log::info("Provisioning site: {$this->site->slug}");

        $site = $this->site;
        $action = $recorder->start('provision', $site, null, $site->user, "Provisioning site {$site->name}");

        $site->update(['status' => 'provisioning']);
        $action->progress(5, 'Starting provisioning…');

        try {
            $action->progress(15, 'Preparing site infrastructure…');
            $provisioner->provisionSite($site);

            $action->progress(35, 'Creating production environment (first-time Drupal install — typically 1–3 minutes)…');
            $prodEnv = $environmentService->createProductionEnvironment($site);
            $action->progress(75, "Production environment ready at {$prodEnv->url}.");

            $action->progress(85, 'Running initial deploy…');
            $deploymentService->deploy($site, $prodEnv, $site->git_default_branch, null, 'auto');

            $site->update(['status' => 'active']);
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
