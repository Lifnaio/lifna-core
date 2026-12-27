<?php

namespace App\Services;

use App\Exceptions\ReleaseArtifactException;
use App\Jobs\DeployEnvironmentJob;
use App\Jobs\FinishDeployJob;
use App\Jobs\SecurityUpdateCheckJob;
use App\Models\Action;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\PodJob;
use App\Models\Release;
use App\Models\Site;
use App\Models\User;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DeploymentService
{
    // A deploy that keeps losing its worker is probably what kills it, so it stops and asks after this many.
    private const int MAX_RESUMES = 2;

    public function __construct(
        private readonly SiteProvisioningService $provisioner,
        private readonly BackupService $backupService,
        private readonly ActionRecorder $recorder,
        private readonly BuildCommandRunner $buildCommandRunner,
        private readonly CdnPurgeService $cdnPurge,
        private readonly ReleaseActivationService $releaseActivation,
        private readonly EnvironmentCommandService $commands,
        private readonly EnvironmentWorkerService $workers,
        private readonly OperationHeartbeat $heartbeat,
    ) {}

    /**
     * Opens the deploy Action and dispatches the job for a user-initiated deploy.
     * Returns null when a deploy is already pending or running on this environment.
     */
    public function queueUserDeploy(Site $site, Environment $env, User $user, string $trigger, string $title): ?Action
    {
        $action = DB::transaction(function () use ($site, $env, $user, $trigger, $title): ?Action {
            /** @var Environment $lockedEnv */
            $lockedEnv = Environment::query()->lockForUpdate()->findOrFail($env->id);
            $hasActiveDeployment = $lockedEnv->actions()
                ->where('type', 'deploy')
                ->whereIn('status', ['pending', 'running'])
                ->exists();

            if ($hasActiveDeployment) {
                return null;
            }

            $action = $this->recorder->start('deploy', $site, $lockedEnv, $user, $title);
            $action->update([
                'status' => 'pending',
                'message' => 'Deployment accepted and queued.',
                'metadata' => [
                    'branch' => $lockedEnv->branch,
                    'trigger' => $trigger,
                ],
            ]);
            $lockedEnv->update(['status' => 'deploying']);

            return $action;
        });

        if ($action instanceof Action) {
            DeployEnvironmentJob::dispatch($site, $env, $env->branch, $user, $trigger, $action->id)
                ->onQueue('deployments');
        }

        return $action;
    }

    /**
     * Promote all queued deployments on this env to a single run.
     * The newest queued deployment (highest id) becomes the "live" one; older queued
     * rows are marked superseded so the audit trail still shows what was waiting.
     */
    public function flushQueue(Environment $env, ?User $user = null, ?int $actionId = null): ?Deployment
    {
        $latest = DB::transaction(function () use ($env, $user): ?Deployment {
            $queued = $env->queuedDeployments()->lockForUpdate()->get();
            if ($queued->isEmpty()) {
                return null;
            }

            $latest = $queued->last(); // oldest() ordering → last is newest
            foreach ($queued as $deployment) {
                if ($deployment->id === $latest->id) {
                    continue;
                }
                $deployment->update(['status' => 'cancelled', 'finished_at' => now()]);
                $deployment->appendLog('Superseded by deployment #' . $latest->id);
                $this->updateCodePushAction($deployment, 'superseded');
            }

            // Claim the newest row before the worker starts the deploy.
            $latest->update([
                'status' => 'pending',
                'started_at' => now(),
                'triggered_by' => $user?->id ?? $latest->triggered_by,
                'trigger' => 'manual',
            ]);
            $this->updateCodePushAction($latest, 'deploying');
            $env->update(['status' => 'deploying']);

            return $latest;
        });

        $action = $actionId ? Action::find($actionId) : null;

        if (! $latest instanceof Deployment) {
            if ($action?->isRunning()) {
                $action->update(['status' => 'cancelled', 'finished_at' => now(), 'message' => 'Nothing left in the queue to deploy.']);
                if ($env->fresh()?->status === 'deploying') {
                    $env->update(['status' => 'active']);
                }
            }

            return null;
        }

        if ($action) {
            $action->update(['status' => 'running', 'started_at' => $action->started_at ?? now(), 'message' => "Deploy {$latest->branch} to {$env->name}"]);
            $action->appendLog('Picked up by worker.');
        } else {
            $action = $this->recorder->start('deploy', $env->site, $env, $user, "Deploy {$latest->branch} to {$env->name} (queue release)");
        }
        $action->update(['metadata' => [...($action->metadata ?? []), 'branch' => $latest->branch, 'trigger' => 'manual', 'deployment_id' => $latest->id]]);

        try {
            $this->runDeployment($latest, $env, $env->site, $action);
        } catch (\Throwable $e) {
            $reason = 'Unexpected error: ' . $e->getMessage();
            $this->failDeployment($latest, $env, $reason);
            $action->fail($reason);
            Log::error('Queued deployment failed', [
                'deployment_id' => $latest->id,
                'error' => $e->getMessage(),
            ]);
        }

        return $latest->fresh();
    }

    public function deploy(
        Site $site,
        Environment $env,
        string $branch,
        ?User $triggeredBy = null,
        string $trigger = 'manual',
        ?int $actionId = null,
        ?string $commitHash = null,
        ?string $commitMessage = null,
    ): Deployment {
        // A repository connection rewrites the checkout and the site's git settings; a deploy in the
        // middle of it would reset code that has not been committed yet.
        if (RepositoryConnectionService::connectionInProgress($site)) {
            $deployment = Deployment::query()->create([
                'site_id' => $site->id,
                'environment_id' => $env->id,
                'triggered_by' => $triggeredBy?->id,
                'branch' => $branch,
                'commit_hash' => $commitHash,
                'status' => 'failed',
                'trigger' => $trigger,
                'started_at' => now(),
                'finished_at' => now(),
                'steps' => [],
            ]);
            $reason = 'A repository is being connected to this site. Deploy again once that has finished.';
            $deployment->appendLog($reason);
            if ($actionId !== null) {
                Action::find($actionId)?->fail($reason);
            }

            return $deployment->refresh();
        }

        // Manual-deploy envs (production by default) don't run auto-triggered deploys.
        // We record a 'queued' Deployment so the env page surfaces "N changes ready"
        // and the user clicks Deploy to actually run it. User-initiated deploys
        // (trigger='manual') always run regardless of mode.
        if ($trigger === 'auto' && $env->holdsAutomaticDeploys()) {
            return $site->deployments()->create([
                'environment_id' => $env->id,
                'triggered_by' => $triggeredBy?->id,
                'branch' => $branch,
                'commit_hash' => $commitHash,
                'commit_message' => $commitMessage,
                'status' => 'queued',
                'trigger' => $trigger,
                'steps' => [],
            ]);
        }

        /** @var Deployment $deployment */
        $deployment = $site->deployments()->create([
            'environment_id' => $env->id,
            'triggered_by' => $triggeredBy?->id,
            'branch' => $branch,
            'commit_hash' => $commitHash,
            'commit_message' => $commitMessage,
            'status' => 'pending',
            'trigger' => $trigger,
            'started_at' => now(),
            'steps' => [],
        ]);

        $this->updateCodePushAction($deployment, 'deploying');
        $env->update(['status' => 'deploying']);

        // Re-use the Action created at dispatch (so the queue → run transition is visible),
        // otherwise start a fresh one for direct/synchronous calls.
        $action = $actionId ? Action::find($actionId) : null;
        if ($action) {
            $action->update(['status' => 'running', 'started_at' => $action->started_at ?? now(), 'message' => "Deploy {$branch} to {$env->name}"]);
            $action->appendLog('Picked up by worker.');
        } else {
            $action = $this->recorder->start('deploy', $site, $env, $triggeredBy, "Deploy {$branch} to {$env->name}");
        }
        $action->update([
            'metadata' => array_filter([
                ...($action->metadata ?? []),
                'branch' => $branch,
                'trigger' => $trigger,
                'commit_hash' => $commitHash,
                'commit_message' => $commitMessage,
                'deployment_id' => $deployment->id,
            ], fn ($value): bool => $value !== null),
        ]);

        try {
            $this->runDeployment($deployment, $env, $site, $action);
        } catch (\Throwable $e) {
            $this->failDeployment($deployment, $env, 'Unexpected error: ' . $e->getMessage());
            $action->fail('Unexpected error: ' . $e->getMessage());
            Log::error('Deployment failed', ['deployment_id' => $deployment->id, 'error' => $e->getMessage()]);
        }

        return $deployment->refresh();
    }

    private function runDeployment(Deployment $deployment, Environment $env, Site $site, Action $action): void
    {
        $this->heartbeat->during($action, fn () => $this->runDeploymentSteps($deployment, $env, $site, $action));
    }

    private function runDeploymentSteps(Deployment $deployment, Environment $env, Site $site, Action $action): void
    {
        $steps = [];

        $action->update(['metadata' => [...($action->metadata ?? []), 'deployment_id' => $deployment->id]]);
        $action->startStep('prepare_release', 5, 'Preparing the release...');

        if (! $this->provisioner instanceof MockSiteProvisioningService && blank($env->server_path)) {
            $reason = 'Environment has no provisioned container. Retry site provisioning before deploying.';
            $deployment->appendLog($reason);
            $this->failDeployment($deployment, $env, $reason);
            $action->update(['log' => $deployment->log]);
            $action->fail($reason);

            return;
        }

        $previousGitHead = null;
        $targetGitHead = $deployment->commit_hash;
        $gitResetArgs = null;
        $release = null;

        // LIFNA_ARTIFACT_DEPLOYS doubles as the kill switch: turned off, every env deploys from Git again.
        $useRelease = $env->usesArtifactDeploys() && config()->boolean('lifna.releases.enabled');
        if ($env->usesArtifactDeploys() && ! $useRelease) {
            $deployment->appendLog('Artifact deploys are switched off for this installation; deploying from Git.');
        }

        if ($useRelease) {
            $release = $this->prepareRelease($deployment, $env, $site, $action, $steps);
            if (! $release instanceof Release) {
                return;
            }
            $targetGitHead = $release->source_commit;
        } elseif (in_array($site->type, ['github', 'gitlab'], true) && $site->git_remote_url) {
            // Git fetch + target preflight. Keep this before backup/reset so an
            // impossible Composer platform never mutates production code.
            $branch = $deployment->branch ?: $env->branch;
            $action->progress(15, "Fetching git origin and preflighting {$branch}");
            $deployment->appendLog("Fetching git origin and preflighting {$branch}...");

            $headResult = $this->provisioner->runGitCommand($env, ['rev-parse', 'HEAD']);
            if ($headResult['success']) {
                $head = trim((string) $headResult['output']);
                $previousGitHead = $head !== '' ? $head : null;
            }

            if ($this->stopIfCancelled($deployment, $action, $steps)) {
                return;
            }

            $fetchResult = $this->provisioner->runGitCommand($env, ['fetch', 'origin']);
            if ($this->stopIfCancelled($deployment, $action, $steps)) {
                return;
            }
            if (! $fetchResult['success']) {
                $steps[] = ['step' => 'git_fetch', 'status' => 'failed', 'output' => $fetchResult['output']];
                $this->failDeployment($deployment, $env, 'git fetch failed: ' . $fetchResult['output']);
                $action->update(['log' => $deployment->log]);
                $action->fail('git fetch failed');

                return;
            }
            $steps[] = ['step' => 'git_fetch', 'status' => 'ok'];

            $targetResult = $this->provisioner->runGitCommand($env, ['rev-parse', "origin/{$branch}"]);
            if ($targetResult['success']) {
                $target = trim((string) $targetResult['output']);
                $targetGitHead = $target !== '' ? $target : $targetGitHead;
            }

            $lockResult = $this->provisioner->runGitCommand($env, ['show', "origin/{$branch}:composer.lock"]);
            $platformFailure = $this->composerPlatformFailureFromLock(
                $env,
                $lockResult['success'] ? (string) $lockResult['output'] : null,
                $lockResult['success'] ? null : (string) $lockResult['output'],
            );
            if ($platformFailure !== null) {
                $message = $platformFailure['message'];
                $reason = $platformFailure['incompatible']
                    ? $this->composerPlatformFailureReason($env)
                    : 'Deploy stopped before changing any code: ' . lcfirst($message);
                $steps[] = ['step' => 'composer_platform_preflight', 'status' => 'failed', 'message' => $message];
                $deployment->appendLog('Composer platform preflight FAILED before checkout: ' . $message);
                $this->failDeployment($deployment, $env, $reason);
                $action->update(['log' => $deployment->log]);
                $action->fail($platformFailure['incompatible'] ? "{$reason}: {$message}" : $reason);

                return;
            }
            $steps[] = ['step' => 'composer_platform_preflight', 'status' => 'ok'];
            $deployment->appendLog('Composer platform preflight passed.');

            $gitResetArgs = ['reset', '--hard', "origin/{$branch}"];
        }

        if ($this->stopIfCancelled($deployment, $action, $steps)) {
            return;
        }

        // Pre-deploy backup for paid/production environments
        if ($env->isProduction() && $site->hasActiveBillingEntitlement()) {
            $action->startStep('backup', 10, 'Creating pre-deployment backup...');
            $deployment->appendLog('Creating pre-deploy backup...');
            $backup = $this->backupService->createPreDeployBackup($site, $env);
            $deployment->update(['pre_deploy_backup_id' => $backup->id]);
            $backupStatus = $backup->status === 'complete' ? 'ok' : 'warning';
            $steps[] = ['step' => 'pre_deploy_backup', 'status' => $backupStatus, 'backup_id' => $backup->id];
            if ($backupStatus === 'warning') {
                $deployment->appendLog('Pre-deploy backup failed: ' . ($backup->notes ?: 'Unknown backup error.'));
                $action->warnStep('backup');
            } else {
                $action->completeStep('backup');
            }
        } else {
            $action->skipStep('backup');
        }

        if ($this->stopIfCancelled($deployment, $action, $steps, changingSite: true)) {
            return;
        }

        if ($gitResetArgs !== null) {
            $branch = $deployment->branch ?: $env->branch;
            $action->startStep('prepare_release', 20, "Preparing release from {$branch}");
            $deployment->appendLog("Resetting git checkout to {$branch}...");
            $resetResult = $this->provisioner->runGitCommand($env, $gitResetArgs);
            $steps[] = ['step' => 'git_reset', 'status' => $resetResult['success'] ? 'ok' : 'failed', 'output' => $resetResult['output']];
            $deployment->appendLog($resetResult['output']);
            if (! $resetResult['success']) {
                $this->failDeployment($deployment, $env, 'git reset failed');
                $action->update(['log' => $deployment->log]);
                $action->fail('git reset failed');

                return;
            }
        }

        if ($release instanceof Release) {
            $action->startStep('prepare_release', 20, "Activating release {$release->uid}");
            $deployment->appendLog("Activating release {$release->uid}...");
            $activation = $this->releaseActivation->activate($release, $env);
            $steps[] = ['step' => 'release_activate', 'status' => $activation['success'] ? 'ok' : 'failed', 'release' => $release->uid, 'output' => $activation['output']];
            $deployment->appendLog($activation['output']);
            if (! $activation['success']) {
                $reason = 'Release activation failed';
                $this->failDeployment($deployment, $env, $reason);
                $action->update(['log' => $deployment->log]);
                $action->fail($reason . ': ' . trim(mb_substr($activation['output'], 0, 350)));

                return;
            }
        }

        $action->completeStep('prepare_release');

        if ($release instanceof Release) {
            // Dependencies and compiled assets are already inside the release.
            $action->skipStep('build');
            $steps[] = ['step' => 'composer_install', 'status' => 'skipped', 'reason' => 'Included in release ' . $release->uid];
        } else {
            // Step 1: build commands (Composer by default)
            $action->startStep('build', 35, 'Running build commands...');
            if ($env->hasCustomBuildCommands()) {
                $deployment->appendLog('Running build commands...');
                $build = $this->commands->runBuild(
                    $env,
                    function (string $line) use ($deployment): void {
                        $deployment->appendLog($line);
                    },
                    function (string $message) use ($action): void {
                        $action->progress(35, $message);
                    },
                );
                $steps = array_merge($steps, $build['steps']);
                if (! $build['success']) {
                    $failedCommand = (string) $build['failed_command'];
                    $lastOutput = end($build['steps'])['output'] ?? '';
                    $output = is_string($lastOutput) ? $lastOutput : '';
                    $reason = preg_match('/^composer\s+install\b/', $failedCommand) === 1
                        ? $this->composerFailureReason($env, $output)
                        : (string) $build['reason'];
                    $this->rollbackCodeBeforeMaintenance($deployment, $env, $previousGitHead, $targetGitHead);
                    $this->failDeployment($deployment, $env, $reason);
                    $action->update(['log' => $deployment->log]);
                    $action->fail($reason . ': ' . trim(substr($output, 0, 350)));

                    return;
                }
            } else {
                $deployment->appendLog('Running composer install...');
                $result = $this->provisioner->runComposerInstall($env);
                $steps[] = ['step' => 'composer_install', 'status' => $result['success'] ? 'ok' : 'failed', 'output' => $result['output']];
                if (! $result['success']) {
                    $reason = $this->composerFailureReason($env, (string) $result['output']);
                    $deployment->appendLog('composer install FAILED: ' . $result['output']);
                    $this->rollbackCodeBeforeMaintenance($deployment, $env, $previousGitHead, $targetGitHead);
                    $this->failDeployment($deployment, $env, $reason);
                    $action->update(['log' => $deployment->log]);
                    $action->fail($reason . ': ' . trim(substr((string) $result['output'], 0, 350)));

                    return;
                }
                $deployment->appendLog($result['output']);
            }
            $action->completeStep('build');
        }

        $action->progress(45, 'Preparing Drupal runtime');
        $deployment->appendLog('Preparing Drupal runtime config...');
        $result = $this->provisioner->prepareRuntimeConfig($env);
        $steps[] = ['step' => 'runtime_config', 'status' => $result['success'] ? 'ok' : 'warning', 'output' => $result['output']];
        if (trim((string) $result['output']) !== '') {
            $deployment->appendLog($result['output']);
        }

        // Build commands already ran when the release was built.
        if (! $release instanceof Release) {
            $buildResult = $this->buildCommandRunner->runForEnvironment(
                $env,
                function (string $line) use ($deployment): void {
                    $deployment->appendLog($line);
                },
                function (string $message) use ($action): void {
                    $action->progress(50, $message);
                },
            );
            $steps = array_merge($steps, $buildResult['steps']);
            if (! $buildResult['success']) {
                $reason = (string) $buildResult['reason'];
                $this->rollbackCodeBeforeMaintenance($deployment, $env, $previousGitHead, $targetGitHead);
                $this->failDeployment($deployment, $env, $reason);
                $action->update(['log' => $deployment->log]);
                $action->fail($reason);

                return;
            }
        }

        // Drupal bootstrap check — drush updb/cim/cr all need a working DB connection.
        // Skip them gracefully on freshly-scaffolded sites that haven't completed the
        // browser installer yet (the user can complete install at the site URL).
        $bootstrap = $this->provisioner->runDrushCommand($env, 'status --field=bootstrap');
        $drupalReady = $bootstrap['success'] && stripos((string) $bootstrap['output'], 'Successful') !== false;
        if ($drupalReady) {
            $env->markDrupalInstalled();
        }

        if (! $drupalReady) {
            $deployment->appendLog('Drupal not yet installed — skipping deploy commands. Complete the browser installer at ' . $env->url);
            $steps[] = ['step' => 'drupal_post_install', 'status' => 'skipped', 'reason' => 'Drupal not installed'];
            if ($env->hasCustomDeployCommands()) {
                $action->skipStep('deploy_commands');
            } else {
                $action->skipStep('updb');
                $action->skipStep('cim');
                $action->skipStep('cr');
            }
            $action->startStep('health', 95, 'Running health checks...');
            $health = $this->provisioner->runHealthCheck($env);
            $steps[] = ['step' => 'health_check', 'status' => $health['success'] ? 'ok' : 'warning', 'message' => $health['message']];
            $deployment->appendLog($health['message']);
            $action->completeStep('health');

            $finished = now();
            $duration = (int) abs($deployment->started_at->diffInSeconds($finished));
            $deployment->update([
                'commit_hash' => $deployment->commit_hash ?: $targetGitHead,
                'status' => 'success',
                'finished_at' => $finished,
                'duration_seconds' => $duration,
                'steps' => $steps,
            ]);
            $deployment->appendLog('Deployment completed (Drupal install still pending).');
            $action->succeed("Code deployed to {$env->name}. Complete the Drupal installer at {$env->url}.");
            $this->updateCodePushAction($deployment, 'deployed');
            $this->supersedeQueuedCoveredBy($deployment);

            $env->update([
                'status' => 'active',
                'last_deploy_at' => $finished,
                'health_ok' => $health['success'],
                'health_message' => $health['message'],
                'current_release_id' => $release?->id,
            ]);
            $site->update(['last_deploy_at' => $finished]);

            return;
        }

        if ($env->hasCustomDeployCommands()) {
            $action->startStep('deploy_commands', 60, 'Running deploy commands...');
            $deployment->appendLog('Running deploy commands...');
            $deploy = $this->commands->runDeploy(
                $env,
                function (string $line) use ($deployment): void {
                    $deployment->appendLog($line);
                },
                function (string $message) use ($action): void {
                    $action->progress(70, $message);
                },
            );
            $steps = array_merge($steps, $deploy['steps']);
            if (! $deploy['success']) {
                $reason = (string) $deploy['reason'];
                $this->failDeployment($deployment, $env, $reason);
                $action->update(['log' => $deployment->log]);
                $action->fail($reason);

                return;
            }
            $purge = $this->cdnPurge->purgeAfterProductionChange($env);
            if ($purge['attempted']) {
                $deployment->appendLog($purge['message']);
            }
            $action->completeStep('deploy_commands');

            $this->finishSuccessfulDeployment($deployment, $env, $site, $action, $steps, $targetGitHead, $release);

            return;
        }

        // Step 3: drush updb
        $action->startStep('updb', 60, 'Applying database updates...');
        $deployment->appendLog('Running drush updb...');
        $result = $this->provisioner->runDrushCommand($env, 'updb -y');
        $steps[] = ['step' => 'drush_updb', 'status' => $result['success'] ? 'ok' : 'failed', 'output' => $result['output']];
        if (! $result['success']) {
            $deployment->appendLog('drush updb FAILED: ' . $result['output']);
            $this->failDeployment($deployment, $env, 'drush updb failed');
            $action->update(['log' => $deployment->log]);
            $action->fail('drush updb failed');

            return;
        }
        $deployment->appendLog($result['output']);
        $action->completeStep('updb');

        // Step 4: drush cim (config import) — only if config/sync has anything to import.
        // Drupal CMS sites without an exported config workflow have an empty sync dir,
        // and drush cim refuses to run on empty (it would delete everything).
        $action->startStep('cim', 75, 'Importing configuration...');
        $deployment->appendLog('Running drush cim...');
        if ($this->commands->configSyncHasFiles($env)) {
            $result = $this->provisioner->runDrushCommand($env, 'cim -y');
            $steps[] = ['step' => 'drush_cim', 'status' => $result['success'] ? 'ok' : 'failed', 'output' => $result['output']];
            if (! $result['success']) {
                $deployment->appendLog('drush cim FAILED: ' . $result['output']);
                $this->failDeployment($deployment, $env, 'drush cim failed');
                $action->update(['log' => $deployment->log]);
                $action->fail('drush cim failed');

                return;
            }
            $deployment->appendLog($result['output']);
            $action->completeStep('cim');
        } else {
            $steps[] = ['step' => 'drush_cim', 'status' => 'skipped', 'reason' => 'config/sync is empty'];
            $deployment->appendLog('Skipping drush cim (no exported config to import).');
            $action->skipStep('cim');
        }

        // Step 5: drush cr (cache rebuild)
        $action->startStep('cr', 85, 'Rebuilding Drupal caches...');
        $deployment->appendLog('Running drush cr...');
        $result = $this->provisioner->runDrushCommand($env, 'cr');
        $steps[] = ['step' => 'drush_cr', 'status' => $result['success'] ? 'ok' : 'failed'];
        $deployment->appendLog($result['output']);
        if (! $result['success']) {
            $deployment->appendLog('drush cr FAILED: ' . $result['output']);
            $this->failDeployment($deployment, $env, 'drush cr failed');
            $action->update(['log' => $deployment->log]);
            $action->fail('drush cr failed');

            return;
        }
        $purge = $this->cdnPurge->purgeAfterProductionChange($env);
        if ($purge['attempted']) {
            $deployment->appendLog($purge['message']);
        }
        $action->completeStep('cr');

        $this->finishSuccessfulDeployment($deployment, $env, $site, $action, $steps, $targetGitHead, $release);
    }

    /** @param  array<int, array<string, mixed>>  $steps */
    private function finishSuccessfulDeployment(Deployment $deployment, Environment $env, Site $site, Action $action, array $steps, ?string $targetGitHead, ?Release $release): void
    {
        // From here a new worker can finish the deploy from what is recorded, should this one be killed.
        $deployment->update(['commit_hash' => $deployment->commit_hash ?: $targetGitHead, 'steps' => $steps]);
        $action->update(['metadata' => [...($action->metadata ?? []), 'finishing' => true]]);

        // Step 6: Health check
        $action->startStep('health', 95, 'Running health checks...');
        $deployment->appendLog('Running health checks...');
        $health = $this->provisioner->runHealthCheck($env);
        $steps[] = ['step' => 'health_check', 'status' => $health['success'] ? 'ok' : 'warning', 'message' => $health['message']];
        $deployment->appendLog($health['message']);
        $action->completeStep('health');

        $this->workers->restartAfterDeploy($env, function (string $line) use ($deployment): void {
            $deployment->appendLog($line);
        });

        $finished = now();
        $duration = (int) abs($deployment->started_at->diffInSeconds($finished));

        $deployment->update([
            'commit_hash' => $deployment->commit_hash ?: $targetGitHead,
            'status' => 'success',
            'finished_at' => $finished,
            'duration_seconds' => $duration,
            'steps' => $steps,
        ]);
        $deployment->appendLog('Deployment completed successfully.');
        $action->update(['log' => $deployment->log]);
        $action->succeed("Deploy {$deployment->branch} to {$env->name} completed in {$duration}s.");
        $this->updateCodePushAction($deployment, 'deployed');
        $this->supersedeQueuedCoveredBy($deployment);

        $env->update([
            'status' => 'active',
            'last_deploy_at' => $finished,
            'health_ok' => $health['success'],
            'health_message' => $health['message'],
            'current_release_id' => $release?->id,
        ]);

        $site->update(['last_deploy_at' => $finished]);
        // The audit re-reads the Drupal version, so the end-of-life warning goes as soon as the upgrade is live.
        if ($env->type === 'production' && $site->pilot_security_updates_enabled && app(EndOfLifeService::class)->endedDrupalMajor($site->refresh()) !== null) {
            SecurityUpdateCheckJob::dispatch($site)->onQueue('security-updates');
        }
    }

    /**
     * Finds or builds the release for this deploy before anything on the environment
     * changes, so a broken build leaves the live code untouched.
     *
     * @param  array<int, array<string, mixed>>  $steps
     */
    private function prepareRelease(Deployment $deployment, Environment $env, Site $site, Action $action, array &$steps): ?Release
    {
        $branch = $deployment->branch ?: $env->branch;
        $action->progress(15, "Preparing release from {$branch}");

        try {
            $release = $this->releaseActivation->releaseFor(
                $site,
                $env,
                $branch,
                $deployment->commit_hash,
                function (string $line) use ($deployment): void {
                    $deployment->appendLog($line);
                },
            );
        } catch (ReleaseArtifactException $e) {
            $reason = 'Release build failed';
            $steps[] = ['step' => 'release_build', 'status' => 'failed', 'message' => $e->getMessage()];
            $deployment->appendLog($reason . ': ' . $e->getMessage());
            $deployment->update(['steps' => $steps]);
            $this->failDeployment($deployment, $env, $reason);
            $action->update(['log' => $deployment->log]);
            $action->fail($reason . ': ' . mb_substr($e->getMessage(), 0, 350));

            return null;
        }

        $steps[] = ['step' => 'release_build', 'status' => 'ok', 'release' => $release->uid];
        $deployment->update(['release_id' => $release->id]);

        return $release;
    }

    /**
     * A deploy resets to origin/{branch}, so any push queued before it started is now live.
     * Without this, a plain "Deploy" on a manual env leaves those rows saying "ready to deploy".
     */
    private function supersedeQueuedCoveredBy(Deployment $deployment): void
    {
        Deployment::query()
            ->where('environment_id', $deployment->environment_id)
            ->where('status', 'queued')
            ->where('id', '!=', $deployment->id)
            ->where('created_at', '<=', $deployment->started_at)
            ->get()
            ->each(function (Deployment $queued) use ($deployment): void {
                $queued->update(['status' => 'cancelled', 'finished_at' => now()]);
                $queued->appendLog('Included in deployment #' . $deployment->id);
                $this->updateCodePushAction($queued, 'deployed');
            });
    }

    /**
     * A running deploy can't be killed from the web app, so it checks for a cancellation itself.
     * With $changingSite it also closes the door: the row lock means a cancel lands either before
     * the live code changes or is refused, never halfway.
     *
     * @param  array<int, array<string, mixed>>  $steps
     *
     * @phpstan-impure the user can cancel between two calls
     */
    private function stopIfCancelled(Deployment $deployment, Action $action, array $steps, bool $changingSite = false): bool
    {
        $status = DB::transaction(function () use ($action, $changingSite): ?string {
            $current = Action::query()->lockForUpdate()->find($action->id);
            if ($current instanceof Action && $this->resumes($current) !== $this->resumes($action)) {
                // Another worker took the deploy over while this one was silent.
                return null;
            }
            if ($changingSite && $current?->isRunning()) {
                $action->update(['metadata' => [...($action->metadata ?? []), 'changing_site' => true]]);
            }

            return $current?->status;
        });
        if (in_array($status, ['pending', 'running'], true)) {
            return false;
        }
        if ($status !== 'cancelled') {
            // The clean-up already closed this deploy as interrupted, records included.
            return true;
        }

        $finished = now();
        $deployment->update([
            'status' => 'cancelled',
            'finished_at' => $finished,
            'duration_seconds' => (int) abs(Carbon::parse($deployment->started_at)->diffInSeconds($finished)),
            'steps' => $steps,
        ]);
        $deployment->appendLog('Cancelled before anything on the site was changed.');
        $this->updateCodePushAction($deployment, 'superseded');

        return true;
    }

    /** A job the queue lost with its worker, for example at the time limit, never reaches the normal failure handling. */
    public function recordWorkerFailure(?int $actionId, ?\Throwable $e): void
    {
        $action = $actionId !== null ? Action::find($actionId) : null;
        if ($action instanceof Action && $e instanceof MaxAttemptsExceededException && $this->resumes($action) > 0) {
            // The queue handing back the dead worker's job, half an hour later. Its replacement has the deploy now.
            return;
        }
        if ($action instanceof Action) {
            $this->recordInterruption($action, $e instanceof TimeoutExceededException
                ? 'The deploy ran out of time and was stopped.'
                : 'The deploy stopped unexpectedly' . ($e instanceof \Throwable ? ': ' . $e->getMessage() : '.'));
        }
    }

    /**
     * Carries on a deploy whose worker is gone, where that is safe: from the start if nothing on the site has
     * changed, or from the health check if everything has. Anything in between is left for a person.
     * Returns null while the Pod is still busy with the dead worker's last step.
     */
    public function resumeInterrupted(Action $action): ?bool
    {
        $metadata = $action->metadata ?? [];
        $deployment = Deployment::find($metadata['deployment_id'] ?? null);
        $env = $action->environment;
        $site = $env?->site;
        $finishing = ($metadata['finishing'] ?? false) === true;
        if (! $deployment instanceof Deployment || $deployment->status !== 'pending' || ! $env instanceof Environment || ! $site instanceof Site
            || $this->resumes($action) >= self::MAX_RESUMES
            || (! $finishing && ($metadata['changing_site'] ?? false) === true)) {
            return false;
        }

        $podJobs = PodJob::where('environment_id', $env->id);
        if ((clone $podJobs)->whereIn('status', PodJob::ACTIVE)->exists()) {
            return null;
        }

        $resumed = DB::transaction(function () use ($action, $finishing): bool {
            $current = Action::query()->lockForUpdate()->find($action->id);
            // Cancelled, closed, or its worker turned out to be alive.
            if (! $current instanceof Action || $current->status !== 'running' || $current->getRawOriginal('heartbeat_at') !== $action->getRawOriginal('heartbeat_at')) {
                return false;
            }
            $current->update([
                'heartbeat_at' => null,
                'metadata' => [...array_diff_key($current->metadata ?? [], $finishing ? [] : ['deployment_id' => true]), 'resumes' => $this->resumes($current) + 1],
                ...$finishing ? [] : [
                    'status' => 'pending',
                    'progress' => 0,
                    'message' => 'Interrupted, most likely because Lifna itself was being updated. Starting again.',
                    'steps' => array_map(fn (array $step): array => ['key' => $step['key'], 'label' => $step['label'], 'status' => 'pending'], $current->steps ?? []),
                ],
            ]);

            return true;
        });
        if (! $resumed) {
            return null;
        }

        $podJobs->where('status', 'queued')->get()->each(fn (PodJob $job) => app(PodJobService::class)->cancel($job));
        $action->refresh();
        if ($finishing) {
            $action->appendLog('The deploy was interrupted at its last step. Finishing it.');
            $deployment->appendLog('Interrupted, most likely because Lifna itself was being updated. Finishing the deploy.');
            FinishDeployJob::dispatch($action->id)->onQueue('deployments');

            return true;
        }

        $action->appendLog('Interrupted before anything on the site was changed. Starting again.');
        $finished = now();
        $deployment->update(['status' => 'cancelled', 'finished_at' => $finished, 'duration_seconds' => (int) abs(Carbon::parse($deployment->started_at)->diffInSeconds($finished))]);
        $deployment->appendLog('Interrupted before anything on the site was changed. Started again as a new deployment.');
        DeployEnvironmentJob::dispatch($site, $env, (string) $deployment->branch, User::find($deployment->triggered_by), (string) $deployment->trigger, $action->id, $deployment->commit_hash, $deployment->commit_message)
            ->onQueue('deployments');

        return true;
    }

    /** The last part of a deploy, run again by a new worker after the first one was killed during it. */
    public function finishInterrupted(int $actionId): void
    {
        $action = Action::find($actionId);
        $deployment = Deployment::find($action?->metadata['deployment_id'] ?? null);
        $env = $action?->environment;
        $site = $env?->site;
        if (! $action instanceof Action || ! $action->isRunning() || ($action->metadata['finishing'] ?? false) !== true
            || ! $deployment instanceof Deployment || $deployment->status !== 'pending' || ! $env instanceof Environment || ! $site instanceof Site) {
            return;
        }

        try {
            $this->heartbeat->during($action, fn () => $this->finishSuccessfulDeployment($deployment, $env, $site, $action, is_array($deployment->steps) ? $deployment->steps : [], $deployment->commit_hash, Release::find($deployment->release_id)));
        } catch (\Throwable $e) {
            $this->failDeployment($deployment, $env, 'Unexpected error: ' . $e->getMessage());
            $action->fail('Unexpected error: ' . $e->getMessage());
            Log::error('Finishing an interrupted deployment failed', ['deployment_id' => $deployment->id, 'error' => $e->getMessage()]);
        }
    }

    private function resumes(Action $action): int
    {
        $resumes = $action->metadata['resumes'] ?? 0;

        return is_int($resumes) ? $resumes : 0;
    }

    /** Closes every record of a deploy whose worker is gone and says whether the site was touched. */
    public function recordInterruption(Action $action, string $reason): void
    {
        $changedSite = DB::transaction(function () use ($action): ?bool {
            $current = Action::query()->lockForUpdate()->find($action->id);
            if (! $current instanceof Action || ! $current->isRunning()) {
                return null;
            }
            $current->update(['status' => 'failed', 'heartbeat_at' => null]);

            return ($current->metadata['changing_site'] ?? false) === true;
        });
        if ($changedSite === null) {
            return;
        }

        $action->refresh();
        $reason .= $changedSite
            ? ' It had already started changing the site, so check the site, then deploy again.'
            : ' Nothing on the site was changed. Deploy again.';
        $deployment = Deployment::find($action->metadata['deployment_id'] ?? null);
        $env = $action->environment;
        if ($deployment instanceof Deployment && $env instanceof Environment && $deployment->status === 'pending') {
            $health = $env->only(['health_ok', 'health_message']);
            $this->failDeployment($deployment, $env, $reason);
            if (! $changedSite) {
                $env->update(['status' => 'active', ...$health]);
            }
        } elseif ($env?->status === 'deploying') {
            $env->update(['status' => 'active']);
        }
        $action->fail($reason);
    }

    private function failDeployment(Deployment $deployment, Environment $env, string $reason): void
    {
        $finished = now();
        $deployment->update([
            'status' => 'failed',
            'finished_at' => $finished,
            'duration_seconds' => (int) abs($deployment->started_at->diffInSeconds($finished)),
        ]);
        $deployment->appendLog("DEPLOYMENT FAILED: {$reason}");
        $this->updateCodePushAction($deployment, 'failed');
        $env->update([
            'status' => 'failed',
            'health_ok' => false,
            'health_message' => $reason,
        ]);

        // Notify the site owner so they can investigate
        if ($owner = $env->site->user) {
            $owner->notify(new \App\Notifications\DeployFailedNotification($deployment));
        }
    }

    private function rollbackCodeBeforeMaintenance(Deployment $deployment, Environment $env, ?string $previousGitHead, ?string $targetGitHead): void
    {
        $rollbackGitHead = $this->rollbackGitHeadBeforeMaintenance($deployment, $env, $previousGitHead, $targetGitHead);

        if ($rollbackGitHead === null) {
            $deployment->appendLog('No earlier successful commit is known for rollback.');

            return;
        }

        $deployment->appendLog("Rolling code back to commit {$rollbackGitHead} because deploy failed before Drupal maintenance.");
        $rollback = $this->provisioner->runGitCommand($env, ['reset', '--hard', $rollbackGitHead]);
        if ($rollback['success']) {
            $deployment->appendLog(trim((string) $rollback['output']) ?: 'Code rollback completed.');

            return;
        }

        $deployment->appendLog('Code rollback failed: ' . trim((string) $rollback['output']));
    }

    private function rollbackGitHeadBeforeMaintenance(Deployment $deployment, Environment $env, ?string $previousGitHead, ?string $targetGitHead): ?string
    {
        if ($previousGitHead !== null && ! $this->gitHashesMatch($previousGitHead, $targetGitHead)) {
            return $previousGitHead;
        }

        /** @var string|null $lastSuccessfulGitHead */
        $lastSuccessfulGitHead = Deployment::query()
            ->where('environment_id', $env->id)
            ->where('id', '<', $deployment->id)
            ->where('branch', $deployment->branch)
            ->where('status', 'success')
            ->whereNotNull('commit_hash')
            ->latest('id')
            ->value('commit_hash');

        if ($lastSuccessfulGitHead && ! $this->gitHashesMatch($lastSuccessfulGitHead, $targetGitHead)) {
            return $lastSuccessfulGitHead;
        }

        return null;
    }

    private function gitHashesMatch(?string $left, ?string $right): bool
    {
        if ($left === null || $right === null) {
            return false;
        }

        return str_starts_with($left, $right) || str_starts_with($right, $left);
    }

    private function updateCodePushAction(Deployment $deployment, string $deploymentStatus): void
    {
        $query = Action::query()
            ->where('environment_id', $deployment->environment_id)
            ->where('type', 'code_push');

        if ($deployment->commit_hash) {
            $query->where('metadata->commit_hash', $deployment->commit_hash);
        } else {
            $query->where('metadata->deployment_id', $deployment->id);
        }

        $action = $query->latest('id')->first();
        if (! $action instanceof Action) {
            return;
        }

        $metadata = $action->metadata ?? [];
        $metadata['deployment_status'] = $deploymentStatus;
        $metadata['deployment_id'] = $deployment->id;

        if ($deployment->commit_hash) {
            $metadata['commit_hash'] = $deployment->commit_hash;
            $metadata['commit_url'] = Site::find($deployment->site_id)?->gitCommitUrl($deployment->commit_hash);
        }

        $action->update(['metadata' => $metadata]);
    }

    /**
     * Only an `incompatible` failure means the dependencies really need another PHP; the
     * others mean the check itself could not run.
     *
     * @return array{message: string, incompatible: bool}|null
     */
    private function composerPlatformFailureFromLock(Environment $env, ?string $composerLock, ?string $readFailure = null): ?array
    {
        if (blank($composerLock) || ! str_starts_with(ltrim($composerLock), '{')) {
            $details = trim((string) $readFailure);
            $suffix = $details !== '' ? " Git output: {$details}" : '';

            return ['message' => "Unable to inspect target composer.lock before checkout.{$suffix}", 'incompatible' => false];
        }

        try {
            /** @var array<string, mixed> $lock */
            $lock = json_decode($composerLock, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return ['message' => 'Target composer.lock is not valid JSON.', 'incompatible' => false];
        }

        $phpVersion = $this->runtimePhpPatchVersion($env);
        if ($phpVersion === null) {
            return ['message' => "Could not read the PHP version running in {$env->name}'s container. Nothing was changed; retry the deploy, and if it keeps failing check that the container is running.", 'incompatible' => false];
        }

        $platformPhp = data_get($lock, 'platform.php');
        if (is_string($platformPhp) && $platformPhp !== '' && ! $this->phpVersionSatisfies($phpVersion, $platformPhp)) {
            return ['message' => "Root composer platform requires php {$platformPhp}, but {$env->name} is using PHP {$phpVersion}.", 'incompatible' => true];
        }

        foreach (['packages', 'packages-dev'] as $section) {
            $packages = $lock[$section] ?? [];
            if (! is_array($packages)) {
                continue;
            }

            foreach ($packages as $package) {
                if (! is_array($package)) {
                    continue;
                }

                $constraint = data_get($package, 'require.php');
                if (! is_string($constraint)) {
                    continue;
                }
                if ($constraint === '') {
                    continue;
                }
                if ($this->phpVersionSatisfies($phpVersion, $constraint)) {
                    continue;
                }

                $name = is_string($package['name'] ?? null) ? $package['name'] : 'A locked package';
                $version = is_string($package['version'] ?? null) ? ' ' . $package['version'] : '';

                return ['message' => "{$name}{$version} requires php {$constraint}, but {$env->name} is using PHP {$phpVersion}.", 'incompatible' => true];
            }
        }

        return null;
    }

    /** The configured minor release does not identify the container's installed patch, so ask the container. */
    private function runtimePhpPatchVersion(Environment $env): ?string
    {
        // One retry: a container exec can fail transiently (e.g. a Pod job timing out) without anything being wrong.
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $version = $this->provisioner->runtimePhpVersion($env);
            if ($version !== null && preg_match('/^\d+\.\d+\.\d+(?:[-+][A-Za-z0-9.-]+)?$/', $version) === 1) {
                return $version;
            }
        }

        return null;
    }

    private function phpVersionSatisfies(string $phpVersion, string $constraint): bool
    {
        $alternatives = preg_split('/\s*\|\|?\s*/', trim($constraint)) ?: [];

        foreach ($alternatives as $alternative) {
            if ($alternative === '' || $this->phpVersionSatisfiesAll($phpVersion, $alternative)) {
                return true;
            }
        }

        return false;
    }

    private function phpVersionSatisfiesAll(string $phpVersion, string $constraint): bool
    {
        $constraint = trim($constraint);
        if ($constraint === '') {
            return true;
        }

        if (preg_match('/^(.+?)\s+-\s+(.+)$/', $constraint, $matches) === 1) {
            $version = $this->normalisePhpVersionForComposer($phpVersion);

            return version_compare($version, $this->normalisePhpVersionForComposer($matches[1]), '>=')
                && version_compare($version, $this->normalisePhpVersionForComposer($matches[2]), '<=');
        }

        $tokens = preg_split('/[\s,]+/', $constraint) ?: [];

        foreach ($tokens as $token) {
            if ($token === '') {
                continue;
            }
            if ($token === '*') {
                continue;
            }

            if (! $this->phpVersionSatisfiesToken($phpVersion, $token)) {
                return false;
            }
        }

        return true;
    }

    private function phpVersionSatisfiesToken(string $phpVersion, string $token): bool
    {
        $token = (string) preg_replace('/@[A-Za-z0-9_.-]+$/', '', $token);

        if (str_starts_with($token, '^')) {
            return $this->phpVersionInCaretRange($phpVersion, substr($token, 1));
        }

        if (str_starts_with($token, '~')) {
            return $this->phpVersionInTildeRange($phpVersion, substr($token, 1));
        }

        if (preg_match('/(?:^|\.)(?:\*|x|X)(?:$|\.)/', $token) === 1) {
            return $this->phpVersionInWildcardRange($phpVersion, $token);
        }

        if (preg_match('/^(>=|<=|>|<|={1,2}|!=)\s*(.+)$/', $token, $matches) === 1) {
            $operator = $matches[1] === '==' ? '=' : $matches[1];

            return version_compare($this->normalisePhpVersionForComposer($phpVersion), $this->normalisePhpVersionForComposer($matches[2]), $operator);
        }

        if (preg_match('/^\d+(?:\.\d+){0,2}$/', $token) === 1) {
            return version_compare($this->normalisePhpVersionForComposer($phpVersion), $this->normalisePhpVersionForComposer($token), '=');
        }

        return false;
    }

    private function phpVersionInCaretRange(string $phpVersion, string $constraintVersion): bool
    {
        $lower = $this->normalisePhpVersionForComposer($constraintVersion);
        $parts = $this->phpVersionParts($lower);
        $upper = ($parts[0] + 1) . '.0.0';

        if ($parts[0] === 0 && $parts[1] > 0) {
            $upper = '0.' . ($parts[1] + 1) . '.0';
        } elseif ($parts[0] === 0 && $parts[1] === 0) {
            $upper = '0.0.' . ($parts[2] + 1);
        }

        $version = $this->normalisePhpVersionForComposer($phpVersion);

        return version_compare($version, $lower, '>=') && version_compare($version, $upper, '<');
    }

    private function phpVersionInTildeRange(string $phpVersion, string $constraintVersion): bool
    {
        $lower = $this->normalisePhpVersionForComposer($constraintVersion);
        $parts = $this->phpVersionParts($lower);
        $specifiedParts = substr_count($constraintVersion, '.') + 1;
        $upper = $specifiedParts >= 3
            ? $parts[0] . '.' . ($parts[1] + 1) . '.0'
            : ($parts[0] + 1) . '.0.0';

        $version = $this->normalisePhpVersionForComposer($phpVersion);

        return version_compare($version, $lower, '>=') && version_compare($version, $upper, '<');
    }

    private function phpVersionInWildcardRange(string $phpVersion, string $constraint): bool
    {
        $segments = explode('.', str_replace(['x', 'X'], '*', $constraint));
        $stable = [];

        foreach ($segments as $segment) {
            if ($segment === '*') {
                break;
            }

            $stable[] = (int) $segment;
        }

        if ($stable === []) {
            return true;
        }

        $lower = $this->normalisePhpVersionForComposer(implode('.', $stable));
        $upperParts = $this->phpVersionParts($lower);
        $bumpIndex = count($stable) - 1;
        $upperParts[$bumpIndex]++;
        for ($index = $bumpIndex + 1; $index < 3; $index++) {
            $upperParts[$index] = 0;
        }

        $upper = implode('.', $upperParts);
        $version = $this->normalisePhpVersionForComposer($phpVersion);

        return version_compare($version, $lower, '>=') && version_compare($version, $upper, '<');
    }

    private function normalisePhpVersionForComposer(string $phpVersion): string
    {
        if (preg_match('/\d+(?:\.\d+){0,2}/', $phpVersion, $matches) !== 1) {
            return $phpVersion;
        }

        $parts = explode('.', $matches[0]);
        while (count($parts) < 3) {
            $parts[] = '0';
        }

        return implode('.', array_slice($parts, 0, 3));
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private function phpVersionParts(string $phpVersion): array
    {
        $parts = array_map(intval(...), explode('.', $this->normalisePhpVersionForComposer($phpVersion)));

        return [$parts[0] ?? 0, $parts[1] ?? 0, $parts[2] ?? 0];
    }

    private function composerFailureReason(Environment $env, string $output): string
    {
        if (
            str_contains($output, 'requires php')
            && (
                str_contains($output, 'your php version')
                || str_contains($output, 'does not satisfy that requirement')
                || str_contains($output, 'does not match your PHP version')
            )
        ) {
            return "composer install failed: project dependencies are not compatible with PHP {$env->php_version}";
        }

        return 'composer install failed';
    }

    private function composerPlatformFailureReason(Environment $env): string
    {
        return "composer install failed: project dependencies are not compatible with PHP {$env->php_version}";
    }
}
