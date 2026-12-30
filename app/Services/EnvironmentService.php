<?php

namespace App\Services;

use App\Jobs\CreateEnvironmentJob;
use App\Jobs\EnsureTenantCertificatesJob;
use App\Jobs\RestartEnvironmentJob;
use App\Models\Action;
use App\Models\Environment;
use App\Models\PilotTask;
use App\Models\Site;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Billing\Workspaces\WorkspaceBilling;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;

class EnvironmentService
{
    public function __construct(
        private readonly SiteProvisioningService $provisioner,
        private readonly ActionRecorder $recorder,
        private readonly WorkspaceBilling $billing,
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

        $this->queueRestart($env, $user, "Restart {$env->name} on PHP {$version}", "Restarted {$env->name} on PHP {$version}.", 'Container restart failed after the PHP change.');
    }

    /**
     * Containers are named lifna-{site}-{environment}, so acme with shop-main and acme-shop with main would share a
     * name. Refused here, so one customer's environment can never stand in the way of another's.
     */
    private function assertContainerNameIsFree(Site $site, string $envSlug): void
    {
        $name = $site->slug . '-' . $envSlug;
        $parts = explode('-', $name);
        $otherSites = [];
        $partCount = count($parts);
        for ($i = 1; $i < $partCount; $i++) {
            $otherSites[implode('-', array_slice($parts, 0, $i))] = implode('-', array_slice($parts, $i));
        }
        unset($otherSites[$site->slug]);

        foreach (Site::query()->whereIn('slug', array_map(strval(...), array_keys($otherSites)))->get() as $other) {
            $suffix = $otherSites[$other->slug];
            if (in_array($suffix, ['db', 'redis', 'net'], true) || $other->environments()->where('slug', $suffix)->exists()) {
                throw new \RuntimeException("The name {$name} is already taken on Lifna. Use a different branch or site name.");
            }
        }
    }

    public function createProductionEnvironment(Site $site): Environment
    {
        $this->assertContainerNameIsFree($site, 'main');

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
        $this->assertContainerNameIsFree($site, 'develop');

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

    /** True only when GitHub's full list of branches lacks this one. If GitHub can't be asked, the setup goes ahead and reports what it finds. */
    public function branchIsMissing(Site $site, string $branch): bool
    {
        if ($site->git_provider !== 'github' || blank($site->git_remote_url)) {
            return false;
        }

        try {
            $branches = app(GitHubService::class)->branches($site);
        } catch (\RuntimeException|ConnectionException $e) {
            Log::warning('Could not check that a preview branch exists', ['site' => $site->slug, 'error' => $e->getMessage()]);

            return false;
        }

        // GitHubService::branches() stops at 1,000, so a longer list proves nothing.
        return count($branches) < 1000 && ! in_array($branch, $branches, true);
    }

    public function createPreviewEnvironment(
        Site $site,
        string $branch,
        ?string $sourceEnvSlug = null,
    ): Environment {
        $workspace = Workspace::forSite($site);
        if ($workspace instanceof Workspace && $site->billing_status === 'server') {
            $this->billing->assertCanAdd($workspace);
        }
        if (! $site->canAddTestEnvironment()) {
            throw new \RuntimeException('Maximum preview environments reached (' . config('lifna.max_preview_environments') . ').');
        }

        $slug = $this->sanitiseBranchSlug($branch);
        $this->assertContainerNameIsFree($site, $slug);
        $url = $site->getPreviewUrl($branch);

        // The copy starts with this environment's data, so a missing one must not quietly become Production's.
        $sourceEnv = Environment::query()->whereBelongsTo($site)
            ->when($sourceEnvSlug !== null, fn ($query) => $query->where('slug', $sourceEnvSlug), fn ($query) => $query->where('type', 'production'))
            ->first();
        if ($sourceEnvSlug !== null && ! $sourceEnv instanceof Environment) {
            throw new \RuntimeException('Choose an existing environment to copy from.');
        }

        $env = $site->environments()->create([
            'name' => $branch,
            'slug' => $slug,
            'type' => 'preview',
            'inherit_build_commands' => true,
            'inherit_deploy_commands' => true,
            // Pushes to a preview's branch wait for someone to deploy them unless the site opted in.
            'deploy_mode' => $site->preview_auto_deploy ? 'auto' : 'manual',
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
    private function dispatchProvisionJob(Site $site, Environment $env, ?User $user = null): void
    {
        $action = $this->recorder->start('provision', $site, $env, $user, "Provisioning {$env->name} environment");
        $action->update(['status' => 'pending', 'message' => 'Provisioning queued...']);

        CreateEnvironmentJob::dispatch($env, $action->id, autoSyncFromProduction: true)
            ->onQueue('provisioning');
    }

    /** Tries again to create an environment that never came up. The site's other environments are left alone. */
    public function retryCreation(Environment $env, ?User $user): void
    {
        if (filled($env->server_path)) {
            throw new \RuntimeException("{$env->name} is already set up.");
        }
        if ($env->actions()->whereIn('status', ['pending', 'running'])->exists()) {
            throw new \RuntimeException("{$env->name} already has something running. Wait for it to finish, then retry.");
        }

        $env->update(['status' => 'provisioning', 'health_message' => null]);
        $this->dispatchProvisionJob(Site::query()->findOrFail($env->site_id), $env, $user);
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
     * A security preview is recreated with the current settings when someone starts it. Restarting it before
     * then would leave a paused one running, possibly with production data that hasn't been scrubbed, or
     * break a run that is still building it.
     */
    public function waitsForNextStart(Environment $env): bool
    {
        return $env->type === 'update'
            && ($env->status === 'paused' || PilotTask::working()->where('environment_id', $env->id)->exists());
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
            if ($this->waitsForNextStart($env)) {
                continue;
            }
            $this->queueRestart($env, $user, "Auto-restart {$env->name} ({$reason})", "Restarted {$env->name} after {$reason}.", "Auto-restart failed after {$reason}.");
        }
    }

    /**
     * Saves the environment's live variables and queues the restart that hands them to the site. Returns null when
     * there is nothing to restart yet: the environment gets its variables when it is first created.
     *
     * @param  array<string, string>  $variables
     */
    public function changeVariables(Environment $env, array $variables, ?User $user, string $label): ?Action
    {
        $previous = $env->getEnvVarsDecrypted();
        $previousPending = $env->getPendingEnvVarsDecrypted();
        $env->setEnvVarsAttribute($variables ?: null);
        $env->setPendingEnvVarsAttribute(null);
        $env->save();

        if (blank($env->server_path)) {
            $this->recorder->start('env_var_change', Site::query()->find($env->site_id), $env, $user, $label)
                ->succeed("{$label}. {$env->name} gets them when it is set up.");

            return null;
        }

        try {
            return $this->queueRestart($env, $user, $label, "{$label} and restarted {$env->name}.", 'The variables are saved, but the restart failed.', 'env_var_change');
        } catch (\Throwable $e) {
            // Without a restart the change would look applied while the site still runs on the old values.
            $env->setEnvVarsAttribute($previous ?: null);
            $env->setPendingEnvVarsAttribute($previousPending);
            $env->save();

            throw $e;
        }
    }

    public function queueRestart(Environment $env, ?User $user, string $label, string $successMessage, string $failureMessage, string $type = 'restart'): Action
    {
        $action = $this->recorder->start($type, Site::query()->find($env->site_id), $env, $user, $label);
        $action->setSteps(RestartEnvironmentJob::STEPS);
        $action->update(['status' => 'pending', 'message' => 'Restart queued.']);

        try {
            RestartEnvironmentJob::dispatch($env->id, $action->id, $successMessage, $failureMessage)->onQueue('provisioning');
        } catch (\Throwable $e) {
            $action->fail('The restart could not be queued, so nothing was restarted.');

            throw $e;
        }

        return $action;
    }
}
