<?php

namespace App\Jobs;

use App\Models\Environment;
use App\Services\ActionRecorder;
use App\Services\SiteProvisioningService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class CreateEnvironmentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(
        private readonly Environment $environment,
        private readonly int $actionId,
        private readonly bool $autoSyncFromProduction = true,
    ) {}

    public function handle(SiteProvisioningService $provisioner, ActionRecorder $recorder): void
    {
        $env = $this->environment->fresh();
        $site = $env->site;
        $action = \App\Models\Action::find($this->actionId);

        try {
            $action?->update(['status' => 'running', 'started_at' => $action->started_at ?? now()]);
            $action?->progress(10, 'Provisioning Docker container...');

            $ok = $provisioner->createEnvironment($site, $env);
            if (! $ok) {
                $env->refresh();
                $env->update(['status' => 'failed']);
                $action?->fail($env->health_message ?: 'Container creation failed. Check Docker runner logs for details.');

                return;
            }

            // Production envs auto-create the upstream branch; non-prod inherit
            if ($env->isDevelopment()) {
                $action?->progress(40, 'Creating develop branch...');
                $provisioner->createBranch($site, $env->branch, $site->git_default_branch);
            }

            if ($this->autoSyncFromProduction && $site->productionEnvironment && $site->productionEnvironment->id !== $env->id) {
                $action?->succeed('Environment created. Copying the site into it next.');
                $env->update(['status' => 'syncing', 'health_message' => 'Initial clone from production queued...']);
                SyncEnvironmentJob::dispatch($site->productionEnvironment, $env, $site->user_id, 'full')->onQueue('default');
            } else {
                $env->update(['status' => 'active']);
                EnsureTenantCertificatesJob::dispatch($env->id)->onQueue('default');
                $action?->succeed("Environment {$env->name} ready.");
            }
        } catch (\Throwable $e) {
            Log::error('CreateEnvironmentJob failed', ['env' => $env->slug, 'error' => $e->getMessage()]);
            $env->update(['status' => 'failed']);
            $action?->fail('Provision error: ' . $e->getMessage());
        }
    }
}
