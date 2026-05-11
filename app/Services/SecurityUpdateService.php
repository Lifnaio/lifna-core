<?php

namespace App\Services;

use App\Models\Environment;
use App\Models\SecurityUpdateRun;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\Log;

class SecurityUpdateService
{
    public function __construct(
        private readonly SiteProvisioningService $provisioner,
        private readonly BackupService $backupService,
        private readonly DeploymentService $deploymentService,
        private readonly EnvironmentService $environmentService,
    ) {}

    public function checkAndCreateRun(Site $site): SecurityUpdateRun
    {
        $run = $site->securityUpdateRuns()->create([
            'status' => 'checking',
            'started_at' => now(),
        ]);

        $run->appendLog("Update check started for {$site->slug}");

        try {
            $this->performUpdateCheck($run, $site);
        } catch (\Throwable $e) {
            $run->update(['status' => 'failed', 'finished_at' => now()]);
            $run->appendLog('Error: ' . $e->getMessage());
            Log::error('Site update check failed', ['run_id' => $run->id, 'error' => $e->getMessage()]);
        }

        return $run->fresh();
    }

    // Discovery phase: find available packages and pause for user selection.
    private function performUpdateCheck(SecurityUpdateRun $run, Site $site): void
    {
        $mockPackages = $this->getMockUpdates($site);

        if (empty($mockPackages)) {
            $run->update(['status' => 'no_updates', 'finished_at' => now()]);
            $run->appendLog('No updates available for the configured policy.');

            return;
        }

        foreach ($mockPackages as $pkg) {
            $run->packages()->create($pkg);
        }

        // Pause here — user chooses which packages and which branch before we proceed.
        $run->update(['status' => 'packages_found']);
        $run->appendLog('Found ' . count($mockPackages) . ' available update(s). Awaiting package selection.');
    }

    // Apply phase: triggered by the user after selecting packages and target branch.
    public function applyUpdates(SecurityUpdateRun $run, array $selectedPackageIds, string $sourceBranch): void
    {
        if (! $run->isAwaitingSelection()) {
            throw new \RuntimeException('This run is not awaiting package selection.');
        }

        $site = $run->site;
        $branchName = 'lifna-site-updates/' . now()->format('Y-m-d-Hi');

        // Mark selected packages
        $run->packages()->whereIn('id', $selectedPackageIds)->update(['selected' => true]);
        $run->packages()->whereNotIn('id', $selectedPackageIds)->update(['selected' => false]);

        $selectedCount = $run->packages()->where('selected', true)->count();
        if ($selectedCount === 0) {
            throw new \RuntimeException('No packages selected.');
        }

        $run->update([
            'branch_name' => $branchName,
            'source_branch' => $sourceBranch,
        ]);

        $run->appendLog("Applying {$selectedCount} update(s) from {$sourceBranch} → {$branchName}");

        try {
            $this->buildAndDeploy($run, $site, $branchName, $sourceBranch);
        } catch (\Throwable $e) {
            $run->update(['status' => 'failed', 'finished_at' => now()]);
            $run->appendLog('Error: ' . $e->getMessage());
            Log::error('Site update apply failed', ['run_id' => $run->id, 'error' => $e->getMessage()]);
        }
    }

    private function buildAndDeploy(SecurityUpdateRun $run, Site $site, string $branchName, string $sourceBranch): void
    {
        // Create update branch off the chosen source
        $this->provisioner->createBranch($site, $branchName, $sourceBranch);
        $run->appendLog("Created update branch: {$branchName}");

        // Create ephemeral update environment
        $run->update(['status' => 'building']);
        $updateEnv = $site->environments()->create([
            'name' => 'site-update-' . now()->format('YmdHi'),
            'slug' => 'site-upd-' . now()->format('YmdHi'),
            'type' => 'update',
            'branch' => $branchName,
            'url' => 'https://site-upd.' . $site->slug . '.' . config('lifna.domain'),
            'status' => 'provisioning',
        ]);

        $this->provisioner->createEnvironment($site, $updateEnv);
        $run->update(['update_environment_id' => $updateEnv->id]);

        $run->appendLog('Running composer update...');
        $composerResult = $this->provisioner->runComposerInstall($updateEnv);
        if (! $composerResult['success']) {
            $run->update(['status' => 'failed', 'finished_at' => now()]);
            $run->appendLog('composer update failed.');
            $updateEnv->update(['status' => 'failed']);

            return;
        }

        $run->update(['status' => 'deploying']);
        $health = $this->provisioner->runHealthCheck($updateEnv);
        $run->appendLog('Health check: ' . $health['message']);
        $updateEnv->update(['status' => 'active', 'health_ok' => $health['success']]);

        $run->approval()->create(['decision' => 'pending']);
        $run->update(['status' => 'awaiting_approval', 'finished_at' => now()]);
        $run->appendLog('Test environment ready. Awaiting approval before merge.');

        if ($owner = $run->site->user) {
            $owner->notify(new \App\Notifications\SecurityUpdateReadyNotification($run));
        }
    }

    public function approve(SecurityUpdateRun $run, User $user, ?string $notes = null): void
    {
        if (! $run->isPendingApproval()) {
            throw new \RuntimeException('This update run is not awaiting approval.');
        }

        $run->approval()->update([
            'reviewed_by' => $user->id,
            'decision' => 'approved',
            'notes' => $notes,
            'decided_at' => now(),
        ]);

        $run->update(['status' => 'approved']);
        $run->appendLog("Approved by {$user->name}. Merging to {$run->site->git_default_branch}...");

        $this->mergeAndDeploy($run);
    }

    public function reject(SecurityUpdateRun $run, User $user, ?string $notes = null): void
    {
        if (! $run->isPendingApproval()) {
            throw new \RuntimeException('This update run is not awaiting approval.');
        }

        $run->approval()->update([
            'reviewed_by' => $user->id,
            'decision' => 'rejected',
            'notes' => $notes,
            'decided_at' => now(),
        ]);

        $run->update(['status' => 'rejected']);
        $run->appendLog("Rejected by {$user->name}. Update branch cancelled.");

        // Clean up update environment
        if ($run->updateEnvironment) {
            $this->environmentService->deleteEnvironment($run->updateEnvironment);
        }
    }

    private function mergeAndDeploy(SecurityUpdateRun $run): void
    {
        $site = $run->site;
        $run->update(['status' => 'merging']);

        $merged = $this->provisioner->mergeBranch($site, $run->branch_name, $site->git_default_branch);
        if (! $merged) {
            $run->update(['status' => 'failed']);
            $run->appendLog('Merge failed.');

            return;
        }

        $run->appendLog('Merge successful. Deploying to production...');

        $prodEnv = $site->productionEnvironment;
        if ($prodEnv) {
            $this->deploymentService->deploy($site, $prodEnv, $site->git_default_branch, null, 'security_update');
        }

        $run->update(['status' => 'merged']);
        $run->appendLog('Security updates deployed to production.');

        // Clean up update environment
        if ($run->updateEnvironment) {
            $this->environmentService->deleteEnvironment($run->updateEnvironment);
        }
    }

    private function getMockUpdates(Site $site): array
    {
        // MVP: simulate `drush pm:updatestatus`. Real implementation calls the Drupal update API.
        $policy = $site->update_policy ?? 'security';

        $security = [
            [
                'package_name' => 'drupal/metatag',
                'current_version' => '2.2.0',
                'new_version' => '2.2.1',
                'package_type' => 'module',
                'is_security_update' => true,
                'advisory_url' => 'https://www.drupal.org/sa-contrib-2026-018',
                'selected' => true,
            ],
        ];

        $stable = [
            [
                'package_name' => 'drupal/core',
                'current_version' => '11.3.8',
                'new_version' => '11.3.9',
                'package_type' => 'core',
                'is_security_update' => false,
                'advisory_url' => null,
                'selected' => true,
            ],
            [
                'package_name' => 'drupal/canvas',
                'current_version' => '1.3.3',
                'new_version' => '1.4.0',
                'package_type' => 'module',
                'is_security_update' => false,
                'advisory_url' => null,
                'selected' => true,
            ],
            [
                'package_name' => 'drupal/eca',
                'current_version' => '3.1.1',
                'new_version' => '3.1.2',
                'package_type' => 'module',
                'is_security_update' => false,
                'advisory_url' => null,
                'selected' => true,
            ],
            [
                'package_name' => 'drupal/pathauto',
                'current_version' => '8.x-1.14',
                'new_version' => '8.x-1.15',
                'package_type' => 'module',
                'is_security_update' => false,
                'advisory_url' => null,
                'selected' => true,
            ],
            [
                'package_name' => 'drupal/tagify',
                'current_version' => '1.2.50',
                'new_version' => '1.2.51',
                'package_type' => 'module',
                'is_security_update' => false,
                'advisory_url' => null,
                'selected' => true,
            ],
            [
                'package_name' => 'drupal/easy_encryption',
                'current_version' => '1.0.0',
                'new_version' => '1.0.2',
                'package_type' => 'module',
                'is_security_update' => false,
                'advisory_url' => null,
                'selected' => true,
            ],
        ];

        $rc = [
            [
                'package_name' => 'drupal/webform',
                'current_version' => '6.3.0-beta8',
                'new_version' => '6.3.0-beta9',
                'package_type' => 'module',
                'is_security_update' => false,
                'advisory_url' => null,
                'selected' => true,
            ],
            [
                'package_name' => 'drupal/ai',
                'current_version' => '1.3.3',
                'new_version' => '1.3.4',
                'package_type' => 'module',
                'is_security_update' => false,
                'advisory_url' => null,
                'selected' => true,
            ],
        ];

        return match ($policy) {
            'stable' => array_merge($security, $stable),
            'rc'     => array_merge($security, $stable, $rc),
            default  => $security,
        };
    }
}
