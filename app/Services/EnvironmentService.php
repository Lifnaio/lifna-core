<?php

namespace App\Services;

use App\Jobs\CreateEnvironmentJob;
use App\Jobs\EnsureTenantCertificatesJob;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;

class EnvironmentService
{
    public function __construct(
        private readonly SiteProvisioningService $provisioner,
        private readonly ActionRecorder $recorder,
    ) {}

    /**
     * Production's version is mirrored onto the site, because exports, Pilot and new environments read the site's PHP.
     */
    public function changePhpVersion(Environment $env, string $version, ?User $user): void
    {
        $site = Site::query()->findOrFail($env->site_id);
        $env->update(['php_version' => $version]);

        if ($env->isProduction()) {
            $site->update(['php_version' => $version]);
        }

        if (blank($env->server_path)) {
            return;
        }

        $action = $this->recorder->start('restart', $site, $env, $user, "Restart {$env->name} on PHP {$version}");
        try {
            $env->refresh();
            if (! $this->provisioner->createEnvironment($site, $env)) {
                $env->refresh();
                $action->fail($env->health_message ?: 'Container restart failed after the PHP change.');

                return;
            }

            $env->update(['status' => 'active', 'health_message' => null]);
            $action->succeed("Restarted {$env->name} on PHP {$version}.");
        } catch (\Throwable $e) {
            $action->fail("PHP change restart failed: {$e->getMessage()}");
        }
    }

    public function createProductionEnvironment(Site $site): Environment
    {
        // firstOrCreate, not create — provisioning jobs can be retried by the queue
        // worker (long composer create-project + drush si runs can outlast the queue's
        // retry_after window). A retry must pick up the existing env row, not crash on
        // the (site_id, slug) unique constraint.
        $env = $site->environments()->firstOrCreate(
            ['slug' => 'main'],
            [
                'name' => 'main',
                'type' => 'production',
                'branch' => $site->git_default_branch,
                'url' => $site->main_url,
                'status' => 'provisioning',
                'php_version' => $site->php_version ?: config('lifna.default_php_version'),
                'is_primary' => true,
            ],
        );

        if (! $this->provisioner->createEnvironment($site, $env)) {
            $env->refresh();

            throw new \RuntimeException($env->health_message ?: "Failed to create production environment for {$site->slug}.");
        }

        $env->update(['status' => 'active']);
        EnsureTenantCertificatesJob::dispatch($env->id)->onQueue('default');

        return $env;
    }

    public function createDevelopEnvironment(Site $site): Environment
    {
        $sourceEnv = $site->productionEnvironment;
        $phpVersion = ($sourceEnv instanceof Environment ? $sourceEnv->php_version : null) ?: $site->php_version ?: config('lifna.default_php_version');
        $env = $site->environments()->firstOrCreate(
            ['slug' => 'develop'],
            [
                'name' => 'develop',
                'type' => 'development',
                'branch' => $site->git_develop_branch,
                'url' => $site->develop_url,
                'status' => 'provisioning',
                'php_version' => $phpVersion,
                'source_environment_id' => $sourceEnv?->id,
            ],
        );

        $this->dispatchProvisionJob($site, $env);

        return $env;
    }

    public function createPreviewEnvironment(
        Site $site,
        string $branch,
        string $sourceEnvSlug = 'main',
    ): Environment {
        if (! $site->canAddTestEnvironment()) {
            throw new \RuntimeException('Maximum preview environments reached (' . config('lifna.max_preview_environments') . ').');
        }

        $slug = $this->sanitiseBranchSlug($branch);
        $url = $site->getPreviewUrl($branch);

        $sourceEnv = $site->environments()->where('slug', $sourceEnvSlug)->first()
            ?? $site->productionEnvironment;

        $env = $site->environments()->create([
            'name' => $branch,
            'slug' => $slug,
            'type' => 'preview',
            'inherit_commands' => true,
            'branch' => $branch,
            'url' => $url,
            'status' => 'provisioning',
            'php_version' => ($sourceEnv instanceof Environment ? $sourceEnv->php_version : null) ?: $site->php_version ?: config('lifna.default_php_version'),
            'source_environment_id' => $sourceEnv?->id,
        ]);

        $this->dispatchProvisionJob($site, $env);
        $site->increment('preview_env_count');

        return $env;
    }

    /**
     * Hand the slow container build + auto-sync off to a queue worker, recording an
     * Action so the env page shows it in Recent actions immediately with progress.
     */
    private function dispatchProvisionJob(Site $site, Environment $env): void
    {
        $action = $this->recorder->start('provision', $site, $env, null, "Provisioning {$env->name} environment");
        $action->update(['status' => 'pending', 'message' => 'Provisioning queued...']);

        CreateEnvironmentJob::dispatch($env, $action->id, autoSyncFromProduction: true)
            ->onQueue('provisioning');
    }

    public function deleteEnvironment(Environment $env): void
    {
        $site = $env->site;

        $env->update(['status' => 'deleting']);
        $this->provisioner->deleteEnvironment($env);

        if ($env->isPreview()) {
            $site->decrement('preview_env_count');
        }

        $env->delete(); // soft delete record
        app(TraefikRouter::class)->regenerate();
    }

    public function performHealthCheck(Environment $env): array
    {
        $result = $this->provisioner->runHealthCheck($env);

        $env->recordHealth($result);

        return $result;
    }

    private function sanitiseBranchSlug(string $branch): string
    {
        return substr((string) preg_replace('/[^a-z0-9\-]/', '-', strtolower($branch)), 0, 63);
    }

    /**
     * Recreates every running environment so container env vars and lifna.settings.php
     * pick up a site-wide settings change.
     */
    public function restartAll(Site $site, string $reason, ?User $user): void
    {
        foreach ($site->environments()->whereNotNull('server_path')->get() as $env) {
            if (! $env instanceof Environment) {
                continue;
            }

            $action = $this->recorder->start('restart', $site, $env, $user, "Auto-restart {$env->name} ({$reason})");
            try {
                $ok = $this->provisioner->createEnvironment($site, $env);
                $env->refresh();
                if (! $ok) {
                    $action->fail($env->health_message ?: "Auto-restart failed after {$reason}.");

                    continue;
                }

                $env->update(['status' => 'active', 'health_message' => null]);
                $action->succeed("Restarted {$env->name} after {$reason}.");
            } catch (\Throwable $e) {
                $action->fail("Auto-restart failed: {$e->getMessage()}");
            }
        }

        if (! $site->environments()->where('status', 'failed')->exists()) {
            $site->update(['status' => 'active']);
        }
    }
}
