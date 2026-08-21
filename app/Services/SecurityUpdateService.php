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
        $run = $this->prepareCheckRun($site);

        $run->update([
            'status' => 'checking',
            'started_at' => now(),
            'finished_at' => null,
            'branch_name' => null,
            'source_branch' => null,
            'update_environment_id' => null,
            'log' => null,
        ]);

        $run->appendLog("Update check started for {$site->slug}");

        try {
            $this->performUpdateCheck($run, $site);
        } catch (\Throwable $e) {
            $run->update(['status' => 'failed', 'finished_at' => now()]);
            $run->appendLog('Error: ' . $e->getMessage());
            Log::error('Site update check failed', ['run_id' => $run->id, 'error' => $e->getMessage()]);
        }

        return $run->refresh();
    }

    private function prepareCheckRun(Site $site): SecurityUpdateRun
    {
        $selectionRuns = $site->securityUpdateRuns()
            ->where('status', 'packages_found')
            ->latest('started_at')
            ->latest('id')
            ->get();

        /** @var SecurityUpdateRun|null $run */
        $run = $selectionRuns->shift();
        $selectionRuns->each->delete();

        if ($run instanceof SecurityUpdateRun) {
            $run->packages()->delete();

            return $run;
        }

        $run = $site->securityUpdateRuns()->create();
        if (! $run instanceof SecurityUpdateRun) {
            throw new \RuntimeException('Could not create update check run.');
        }

        return $run;
    }

    // Discovery phase: find available packages and pause for user selection.
    private function performUpdateCheck(SecurityUpdateRun $run, Site $site): void
    {
        $packages = $this->provisioner->availableDrupalUpdates($site, $site->update_policy ?? 'security');

        if ($packages === []) {
            $run->update(['status' => 'no_updates', 'finished_at' => now()]);
            $run->appendLog('No updates available for the configured policy.');

            return;
        }

        foreach ($packages as $pkg) {
            $run->packages()->create($pkg);
        }

        // Pause here — user chooses which packages and which branch before we proceed.
        $run->update(['status' => 'packages_found']);
        $run->appendLog('Found ' . count($packages) . ' available update(s). Awaiting package selection.');
    }

    // Apply phase: triggered by the user after selecting packages and target branch.
    public function applyUpdates(SecurityUpdateRun $run, array $selectedPackageIds, string $sourceBranch): void
    {
        if (! $run->isAwaitingSelection()) {
            throw new \RuntimeException('This run is not awaiting package selection.');
        }

        $site = $run->site;
        $branchName = 'lifna-site-updates/' . now()->format('Y-m-d-His') . '-' . $run->id;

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

    public function retry(SecurityUpdateRun $run): void
    {
        if ($run->status !== 'failed') {
            throw new \RuntimeException('Only failed update runs can be retried.');
        }

        /** @var array<int, int> $selectedPackageIds */
        $selectedPackageIds = $run->packages()
            ->where('selected', true)
            ->pluck('id')
            ->all();
        if ($selectedPackageIds === []) {
            throw new \RuntimeException('This failed run has no selected packages to retry.');
        }

        /** @var Site $site */
        $site = $run->site()->firstOrFail();
        $sourceBranch = $run->source_branch ?: $site->git_default_branch;

        /** @var Environment|null $updateEnvironment */
        $updateEnvironment = $run->updateEnvironment()->first();
        if ($updateEnvironment instanceof Environment) {
            try {
                $this->environmentService->deleteEnvironment($updateEnvironment);
            } catch (\Throwable $e) {
                $run->appendLog('Previous test environment cleanup failed; continuing with a fresh retry. ' . $e->getMessage());
                Log::warning('Site update retry cleanup failed', [
                    'run_id' => $run->id,
                    'environment_id' => $updateEnvironment->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $run->update([
            'status' => 'packages_found',
            'branch_name' => null,
            'source_branch' => $sourceBranch,
            'update_environment_id' => null,
            'finished_at' => null,
        ]);
        $run->appendLog("Retrying failed update run from {$sourceBranch}.");

        $this->applyUpdates($run->refresh(), $selectedPackageIds, $sourceBranch);
    }

    private function buildAndDeploy(SecurityUpdateRun $run, Site $site, string $branchName, string $sourceBranch): void
    {
        $sourceEnv = $site->environments()
            ->where('branch', $sourceBranch)
            ->whereNotNull('server_path')
            ->first();

        if (! $sourceEnv) {
            throw new \RuntimeException("No provisioned environment found for branch {$sourceBranch}.");
        }

        $usesGit = in_array($site->type, ['github', 'gitlab'], true) && filled($site->git_remote_url);
        if ($usesGit) {
            $created = $this->provisioner->createBranch($site, $branchName, $sourceBranch);
            if (! $created) {
                throw new \RuntimeException("Could not create update branch {$branchName} from {$sourceBranch}.");
            }
            $run->appendLog("Created update branch: {$branchName}");
        } else {
            $run->appendLog("Preparing update copy from {$sourceEnv->name}. This Lifna-created site is not connected to a Git remote.");
        }

        // Create ephemeral update environment
        $run->update(['status' => 'building']);
        $envSlug = 'site-upd-' . now()->format('YmdHis') . '-' . $run->id;
        $updateEnv = $site->environments()->create([
            'name' => 'site-update-' . now()->format('YmdHis') . '-' . $run->id,
            'slug' => $envSlug,
            'type' => 'update',
            'branch' => $branchName,
            'url' => $this->testEnvironmentUrl($site, $envSlug),
            'status' => 'provisioning',
        ]);
        if (! $updateEnv instanceof Environment) {
            throw new \RuntimeException('Could not create update environment record.');
        }

        if (! $this->provisioner->createEnvironment($site, $updateEnv)) {
            $message = $updateEnv->fresh()?->health_message ?: 'Container creation failed.';
            throw new \RuntimeException("Could not create test environment: {$message}");
        }
        $run->update(['update_environment_id' => $updateEnv->id]);

        $run->appendLog("Copying codebase from {$sourceEnv->name}...");
        $codeSync = $this->provisioner->syncCodebase($sourceEnv, $updateEnv);
        if (! $codeSync['success']) {
            throw new \RuntimeException('Codebase sync failed: ' . trim((string) $codeSync['output']));
        }

        $run->appendLog("Copying database and files from {$sourceEnv->name}...");
        $owner = $site->user;
        if (! $owner) {
            throw new \RuntimeException('Site has no owner for update snapshot.');
        }

        $sourceSnapshot = $this->backupService->createManualBackup($site, $sourceEnv, $owner);
        if ($sourceSnapshot->status !== 'complete') {
            $updateEnv->update(['status' => 'failed']);

            $message = "Source snapshot failed ({$sourceSnapshot->status}).";
            $notes = trim((string) $sourceSnapshot->notes);
            if ($notes !== '') {
                $message .= ' ' . trim(substr($notes, -4000));
            }

            throw new \RuntimeException($message);
        }
        $dbRestore = $this->provisioner->restoreDatabase($updateEnv, $sourceSnapshot->db_path);
        if (! $dbRestore['success']) {
            throw new \RuntimeException('Database restore failed: ' . trim((string) $dbRestore['output']));
        }
        $filesRestore = $this->provisioner->restoreFiles($updateEnv, $sourceSnapshot->files_path);
        if (! $filesRestore['success']) {
            throw new \RuntimeException('Files restore failed: ' . trim((string) $filesRestore['output']));
        }

        /** @var \Illuminate\Database\Eloquent\Collection<int, \App\Models\SecurityUpdatePackage> $selectedPackages */
        $selectedPackages = $run->packages()
            ->where('selected', true)
            ->get(['package_name', 'new_version']);
        $constraintVersions = $this->composerConstraintVersions($selectedPackages
            ->filter(fn ($package): bool => filled($package->new_version))
            ->mapWithKeys(fn ($package): array => [$package->package_name => $package->new_version])
            ->all());
        /** @var array<int, string> $packageNames */
        $packageNames = $selectedPackages->pluck('package_name')
            ->filter(fn ($package): bool => is_string($package))
            ->values()
            ->all();
        $packages = $this->composerUpdatePackages($packageNames);

        $constraintResult = $this->provisioner->updateComposerConstraints($updateEnv, $constraintVersions);
        if (! $constraintResult['success']) {
            $run->update(['status' => 'failed', 'finished_at' => now()]);
            $run->appendLog('composer constraint update failed: ' . trim(substr((string) $constraintResult['output'], -4000)));
            $updateEnv->update(['status' => 'failed']);

            return;
        }

        $constraintOutput = trim(substr((string) $constraintResult['output'], -2000));
        if ($constraintOutput !== '') {
            $run->appendLog($constraintOutput);
        }

        $composerResult = $this->runComposerUpdate($run, $updateEnv, $packages);
        if (! $composerResult['success']) {
            $run->update(['status' => 'failed', 'finished_at' => now()]);
            $run->appendLog('composer update failed: ' . trim(substr((string) $composerResult['output'], -4000)));
            $updateEnv->update(['status' => 'failed']);

            return;
        }
        $run->appendLog(trim(substr((string) $composerResult['output'], -2000)) ?: 'composer update completed.');

        $this->runDrushOrFail($run, $updateEnv, 'updb -y', 'Database updates');
        $this->clearInstallerMarker($updateEnv);
        $this->runDrushOrFail($run, $updateEnv, 'cache:rebuild', 'Cache rebuild');

        if ($usesGit) {
            $this->configureGitAuthor($updateEnv);
            $this->provisioner->runGitCommand($updateEnv, ['add', 'composer.json', 'composer.lock']);
            $commit = $this->provisioner->runGitCommand($updateEnv, ['commit', '-m', 'Apply Lifna Drupal updates']);
            if (! $commit['success'] && ! str_contains((string) $commit['output'], 'nothing to commit')) {
                throw new \RuntimeException('Could not commit update branch: ' . trim((string) $commit['output']));
            }
            $push = $this->provisioner->runGitCommand($updateEnv, ['push', 'origin', $branchName]);
            if (! $push['success']) {
                throw new \RuntimeException('Could not push update branch: ' . trim((string) $push['output']));
            }
        }

        $run->update(['status' => 'deploying']);
        $health = $this->provisioner->runHealthCheck($updateEnv);
        $run->appendLog('Health check: ' . $health['message']);
        $updateEnv->update(['status' => 'active', 'health_ok' => $health['success']]);
        if (! $health['success']) {
            $run->update(['status' => 'failed', 'finished_at' => now()]);
            $run->appendLog('Test environment failed health checks. Updates were not approved automatically.');

            return;
        }

        $run->approval()->create(['decision' => 'pending']);
        $run->update(['status' => 'awaiting_approval', 'finished_at' => now()]);
        $run->appendLog('Test environment ready. Awaiting approval before merge.');

        if ($owner = $run->site->user) {
            $owner->notify(new \App\Notifications\SecurityUpdateReadyNotification($run));
        }
    }

    /**
     * @param  array<int, string>  $packages
     * @return array<int, string>
     */
    private function composerUpdatePackages(array $packages): array
    {
        $packages = array_values(array_filter(array_unique($packages)));

        if (in_array('drupal/core-recommended', $packages, true)) {
            return array_values(array_unique(array_diff([
                ...$packages,
                'drupal/core-composer-scaffold',
                'drupal/core-project-message',
            ], ['drupal/core'])));
        }

        return $packages;
    }

    /**
     * @param  array<int, string>  $packages
     * @return array{success: bool, output: string, exit_code: int}
     */
    private function runComposerUpdate(SecurityUpdateRun $run, Environment $updateEnv, array $packages): array
    {
        $run->appendLog('Running composer update ' . implode(' ', $packages) . '...');
        $result = $this->composerResult($this->provisioner->runComposerUpdate($updateEnv, $packages));
        if ($result['success']) {
            return $result;
        }

        $lockedPackages = $this->lockedDrupalPackagesRequestedByComposer((string) $result['output']);
        $retryPackages = array_values(array_unique([...$packages, ...$lockedPackages]));
        if ($lockedPackages === [] || $retryPackages === $packages) {
            return $result;
        }

        $run->appendLog('Composer needs locked package(s) allowed to move: ' . implode(', ', $lockedPackages) . '. Retrying...');
        $run->appendLog('Running composer update ' . implode(' ', $retryPackages) . '...');

        return $this->composerResult($this->provisioner->runComposerUpdate($updateEnv, $retryPackages));
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array{success: bool, output: string, exit_code: int}
     */
    private function composerResult(array $result): array
    {
        $success = $result['success'] ?? false;
        $output = $result['output'] ?? '';
        $exitCode = $result['exit_code'] ?? 1;

        return [
            'success' => $success === true,
            'output' => is_string($output) ? $output : '',
            'exit_code' => is_int($exitCode) ? $exitCode : 1,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function lockedDrupalPackagesRequestedByComposer(string $output): array
    {
        preg_match_all(
            '/\\b(drupal\\/[a-z0-9_.-]+) is locked to version [^\\n]+ update of this package was not requested/i',
            $output,
            $matches,
        );

        return array_values(array_unique($matches[1]));
    }

    /**
     * @param  array<string, string>  $packageVersions
     * @return array<string, string>
     */
    private function composerConstraintVersions(array $packageVersions): array
    {
        $coreRecommendedVersion = $packageVersions['drupal/core-recommended'] ?? null;
        if ($coreRecommendedVersion !== null) {
            unset($packageVersions['drupal/core']);
            $packageVersions['drupal/core-composer-scaffold'] = $coreRecommendedVersion;
            $packageVersions['drupal/core-project-message'] = $coreRecommendedVersion;
        }

        return $packageVersions;
    }

    private function configureGitAuthor(Environment $env): void
    {
        $configuredName = config('lifna.platform_smtp.from_name', 'Lifna');
        $configuredEmail = config('lifna.platform_smtp.from_address', 'noreply@lifna.io');
        $name = is_string($configuredName) && $configuredName !== '' ? $configuredName : 'Lifna';
        $email = is_string($configuredEmail) && $configuredEmail !== '' ? $configuredEmail : 'noreply@lifna.io';

        foreach ([['user.name', $name], ['user.email', $email]] as [$key, $value]) {
            $result = $this->provisioner->runGitCommand($env, ['config', $key, $value]);
            if (! $result['success']) {
                throw new \RuntimeException('Could not configure git author: ' . trim((string) $result['output']));
            }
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

        try {
            $this->mergeAndDeploy($run);
        } catch (\Throwable $e) {
            $run->update(['status' => 'failed', 'finished_at' => now()]);
            $run->appendLog('Error: ' . $e->getMessage());
            Log::error('Site update approval failed', ['run_id' => $run->id, 'error' => $e->getMessage()]);
        }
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

        $usesGit = in_array($site->type, ['github', 'gitlab'], true) && filled($site->git_remote_url);
        if (! $usesGit) {
            $prodEnv = $site->productionEnvironment;
            $updateEnv = $run->updateEnvironment;
            if (! $prodEnv || ! $updateEnv) {
                $run->update(['status' => 'failed']);
                $run->appendLog('Could not find production or test environment.');

                return;
            }

            $this->backupService->createPreDeployBackup($site, $prodEnv);
            $sync = $this->provisioner->syncCodebase($updateEnv, $prodEnv);
            if (! $sync['success']) {
                $run->update(['status' => 'failed']);
                $run->appendLog('Code sync to production failed: ' . trim((string) $sync['output']));

                return;
            }
            $this->runDrushOrFail($run, $prodEnv, 'updb -y', 'Production database updates');
            $this->clearInstallerMarker($prodEnv);
            $this->runDrushOrFail($run, $prodEnv, 'cache:rebuild', 'Production cache rebuild');
            $prodEnv->update(['last_deploy_at' => now(), 'health_ok' => true]);
            $run->update(['status' => 'merged']);
            $run->appendLog('Updates applied to main environment.');

            $this->environmentService->deleteEnvironment($updateEnv);

            return;
        }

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

    private function testEnvironmentUrl(Site $site, string $envSlug): string
    {
        $configuredDomain = config('lifna.test_site_domain', 'lifna.site');
        $domain = is_string($configuredDomain) && $configuredDomain !== '' ? $configuredDomain : 'lifna.site';
        $host = $envSlug . '.' . $site->slug . '.' . $domain;
        $isLocal = str_ends_with($domain, '.test');
        $scheme = $isLocal ? 'http' : 'https';
        $port = $isLocal ? ':' . config('lifna.local_port') : '';

        return "{$scheme}://{$host}{$port}";
    }

    private function runDrushOrFail(SecurityUpdateRun $run, Environment $env, string $command, string $label): void
    {
        $run->appendLog("{$label}: drush {$command}");

        $result = $this->provisioner->runDrushCommand($env, $command);
        if (! $result['success']) {
            throw new \RuntimeException("{$label} failed: " . trim(substr((string) $result['output'], -4000)));
        }
    }

    private function clearInstallerMarker(Environment $env): void
    {
        $this->provisioner->runDrushCommand(
            $env,
            'php:eval "if (defined(\'DRUPAL_ROOT\')) { @unlink(DRUPAL_ROOT . \'/../.lifna-install-pending\'); }"',
        );
    }
}
