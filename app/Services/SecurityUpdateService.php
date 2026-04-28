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
        $branchName = 'lifna-security-updates/' . now()->format('Y-m-d-Hi');

        $run = $site->securityUpdateRuns()->create([
            'branch_name' => $branchName,
            'status' => 'checking',
            'started_at' => now(),
        ]);

        $run->appendLog("Security update check started for {$site->slug}");

        try {
            $this->performUpdateCheck($run, $site, $branchName);
        } catch (\Throwable $e) {
            $run->update(['status' => 'failed', 'finished_at' => now()]);
            $run->appendLog('Error: ' . $e->getMessage());
            Log::error('Security update check failed', ['run_id' => $run->id, 'error' => $e->getMessage()]);
        }

        return $run->fresh();
    }

    private function performUpdateCheck(SecurityUpdateRun $run, Site $site, string $branchName): void
    {
        // MVP: simulate discovering security updates
        $mockPackages = $this->getMockSecurityUpdates($site);

        if (empty($mockPackages)) {
            $run->update(['status' => 'no_updates', 'finished_at' => now()]);
            $run->appendLog('No security updates available.');

            return;
        }

        $run->update(['status' => 'packages_found']);
        $run->appendLog('Found ' . count($mockPackages) . ' security update(s).');

        foreach ($mockPackages as $pkg) {
            $run->packages()->create($pkg);
            $run->appendLog("Package: {$pkg['package_name']} {$pkg['current_version']} → {$pkg['new_version']}");
        }

        // Create update branch
        $this->provisioner->createBranch($site, $branchName, $site->git_default_branch);
        $run->appendLog("Created update branch: {$branchName}");

        // Create update environment
        $run->update(['status' => 'building']);
        $updateEnv = $site->environments()->create([
            'name' => 'security-update-' . now()->format('YmdHi'),
            'slug' => 'sec-update-' . now()->format('YmdHi'),
            'type' => 'update',
            'branch' => $branchName,
            'url' => 'https://sec-update.' . $site->slug . '.' . config('lifna.domain'),
            'status' => 'provisioning',
        ]);

        $this->provisioner->createEnvironment($site, $updateEnv);
        $run->update(['update_environment_id' => $updateEnv->id]);

        // Simulate composer security update
        $run->appendLog('Running composer update (security only)...');
        $composerResult = $this->provisioner->runComposerInstall($updateEnv);
        if (! $composerResult['success']) {
            $run->update(['status' => 'failed', 'finished_at' => now()]);
            $run->appendLog('composer update failed.');
            $updateEnv->update(['status' => 'failed']);

            return;
        }

        // Deploy and health check
        $run->update(['status' => 'deploying']);
        $health = $this->provisioner->runHealthCheck($updateEnv);
        $run->appendLog('Health check: ' . $health['message']);

        $updateEnv->update(['status' => 'active', 'health_ok' => $health['success']]);

        // Create approval record — default: manual approval required
        $run->approval()->create(['decision' => 'pending']);
        $run->update(['status' => 'awaiting_approval', 'finished_at' => now()]);
        $run->appendLog('Awaiting manual approval before merge to main.');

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

    private function getMockSecurityUpdates(Site $site): array
    {
        // MVP: return simulated packages. Real implementation uses Composer audit/Drupal security API.
        if (rand(0, 2) === 0) {
            return [];
        } // 1 in 3 chance of no updates

        return [
            [
                'package_name' => 'drupal/core',
                'current_version' => '10.2.0',
                'new_version' => '10.2.3',
                'package_type' => 'core',
                'is_security_update' => true,
                'advisory_url' => 'https://www.drupal.org/sa-core-2024-001',
            ],
            [
                'package_name' => 'drupal/token',
                'current_version' => '1.12.0',
                'new_version' => '1.13.0',
                'package_type' => 'module',
                'is_security_update' => true,
                'advisory_url' => null,
            ],
        ];
    }
}
