<?php

namespace App\Jobs;

use App\Enums\PilotTaskState;
use App\Exceptions\PilotNeedsReviewException;
use App\Models\Environment;
use App\Models\PilotTask;
use App\Models\PilotValidationResult;
use App\Models\SecurityFinding;
use App\Models\Site;
use App\Models\User;
use App\Notifications\PilotSecurityNeedsReviewNotification;
use App\Notifications\PilotSecurityReadyNotification;
use App\Services\AdvisoryExceptions;
use App\Services\BackupService;
use App\Services\ComposerAuditParser;
use App\Services\DatabaseSanitizerService;
use App\Services\DependencyCheckService;
use App\Services\GitHubService;
use App\Services\JavaScriptSecurityFixer;
use App\Services\OperationHeartbeat;
use App\Services\PilotEnvironmentService;
use App\Services\PilotSecurityService;
use App\Services\PodBackupService;
use App\Services\Repositories\RepositoryProvider;
use App\Services\Repositories\RepositoryProviderFactory;
use App\Services\SiteProvisioningService;
use Composer\Semver\Semver;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class PreparePilotSecurityUpdateJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // Waiting on repository CI releases the job every poll, and each release counts
    // as an attempt, so bound the job by time and by real exceptions instead.
    public int $maxExceptions = PilotTask::MAX_REPAIR_ATTEMPTS;

    public int $backoff = 300;

    public int $timeout = 1800;

    private const int CI_POLL_SECONDS = 120;

    private const array COMMITTABLE_FILES = ['composer.json', 'composer.lock', 'patches.lock.json'];

    private const array RUNTIME_FILES = ['lifna.settings.php', '/drush/drush.yml', 'lifna-healthz', '.lifna-*'];

    private const int CI_GRACE_MINUTES = 5;

    private const int CI_MAX_WAIT_HOURS = 6;

    public function __construct(public readonly int $taskId) {}

    public function uniqueId(): string
    {
        return "pilot-security-task:{$this->taskId}";
    }

    public static function lockName(int $taskId): string
    {
        return 'pilot-preparation:' . $taskId;
    }

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours(self::CI_MAX_WAIT_HOURS + 6);
    }

    public function handle(RepositoryProviderFactory $providers, SiteProvisioningService $provisioner, BackupService $backups): void
    {
        $lock = Cache::lock(self::lockName($this->taskId), $this->timeout + 60);
        if (! $lock->get()) {
            $this->release(60);

            return;
        }
        try {
            $task = PilotTask::findOrFail($this->taskId);
            app(OperationHeartbeat::class)->during($task, fn () => $this->prepare($providers, $provisioner, $backups));
        } finally {
            $lock->release();
        }
    }

    private function prepare(RepositoryProviderFactory $providers, SiteProvisioningService $provisioner, BackupService $backups): void
    {
        $task = PilotTask::query()->with(['site.productionEnvironment', 'finding', 'findings', 'environment'])->findOrFail($this->taskId);
        $site = $task->site;
        $findings = $task->advisoryFindings();
        $branch = $task->branch;
        if (! $site instanceof Site || $findings->isEmpty() || ! is_string($branch) || blank($branch)) {
            throw new RuntimeException('Security update run is missing its site, finding or branch.');
        }

        if (! $site->pilot_security_updates_enabled || in_array($task->state, [PilotTaskState::ReadyForReview, PilotTaskState::Resolved, PilotTaskState::Cancelled, PilotTaskState::Superseded, PilotTaskState::NeedsReview], true)) {
            return;
        }

        try {
            $provider = $providers->for($site);
            $task->update(['provider' => $provider->name(), 'repository' => $site->git_remote_url ?: $site->git_repo_path]);
            if (in_array($task->state, [PilotTaskState::Detected, PilotTaskState::Failed], true)) {
                $task->transitionTo(PilotTaskState::Planning, $task->fixesJavaScript() ? 'Lifna selected targeted npm and Yarn updates.' : 'Lifna selected a targeted Composer update.');
            }
            if ($task->state === PilotTaskState::Planning) {
                $provider->createBranch($site, $branch, $site->git_default_branch ?: 'main');
                $task->transitionTo(PilotTaskState::BranchCreated, 'Security update branch created.', ['branch' => $branch]);
            }

            $environment = $task->environment;
            if (! $environment instanceof Environment) {
                $slug = 'security-' . $task->id;
                $testDomain = config('lifna.test_site_domain', config('lifna.domain'));
                $sourceEnvironment = $site->productionEnvironment;
                $environment = $site->environments()->firstOrCreate(['slug' => $slug], [
                    'name' => $slug,
                    'type' => 'update',
                    'branch' => $branch,
                    'url' => 'https://' . $slug . '-' . $site->slug . '.' . (is_scalar($testDomain) ? (string) $testDomain : 'lifna.site'),
                    'status' => 'provisioning',
                    'deploy_mode' => 'manual',
                    'php_version' => $site->php_version,
                    'source_environment_id' => $sourceEnvironment instanceof Environment ? $sourceEnvironment->id : null,
                ]);
                if (! $environment instanceof Environment) {
                    throw new RuntimeException('Security update environment could not be recorded.');
                }
                $task->update(['environment_id' => $environment->id, 'expires_at' => now()->addDays(7)]);
            }

            if ($task->state === PilotTaskState::BranchCreated) {
                $task->transitionTo(PilotTaskState::UpdateApplied, 'Targeted dependency update started.');
            }
            if ($task->state === PilotTaskState::UpdateApplied) {
                $task->transitionTo(PilotTaskState::EnvironmentBuilding, 'Temporary security environment is building.');
                if (! $provisioner->createEnvironment($site, $environment)) {
                    $freshEnvironment = $environment->fresh();
                    $this->assertPatchesApply($freshEnvironment instanceof Environment ? (string) $freshEnvironment->health_message : '');
                    throw new RuntimeException($freshEnvironment instanceof Environment && filled($freshEnvironment->health_message) ? $freshEnvironment->health_message : 'Environment build failed.');
                }

                $sourceEnvironment = $site->productionEnvironment;
                if ($sourceEnvironment instanceof Environment) {
                    $sync = $provisioner->syncCodebase($sourceEnvironment, $environment);
                    $this->assertSuccessful($sync, 'Codebase sync');
                }
            }

            if ($task->state === PilotTaskState::EnvironmentBuilding) {
                $checkout = $provisioner->runGitCommand($environment, ['checkout', $branch]);
                $this->assertSuccessful($checkout, 'Git checkout');
                $checkedOut = $provisioner->runGitCommand($environment, ['branch', '--show-current']);
                $this->assertSuccessful($checkedOut, 'Git branch check');
                if (trim((string) $checkedOut['output']) !== $branch) {
                    throw new RuntimeException("Security update environment is not on {$branch}; refusing to update the wrong branch.");
                }
                if ($task->fixesJavaScript()) {
                    $committable = $this->applyJavaScriptFixes($task, $findings, $provisioner, $environment);
                } else {
                    $committable = self::COMMITTABLE_FILES;
                    $packages = $findings->flatMap(fn (SecurityFinding $finding): array => $this->updatePackages($finding->package))->unique()->values()->all();
                    $update = $provisioner->runComposerUpdate($environment, $packages);
                    $this->validation($task, 'composer_update', $update);
                    $this->assertSuccessful($update, 'Targeted Composer update');
                    $findings = $this->includeOtherFixableAdvisories($task, $findings, $provisioner, $environment);
                    $this->applyMajorUpgrades($task, $findings, $provisioner, $environment);
                    $this->applyFixedBranches($task, $findings, $provisioner, $environment);
                    $findings = $this->separateBlockedAdvisories($task, $findings, $provisioner, $environment);
                    foreach ($findings as $finding) {
                        $this->recordUpdatedVersion($finding, $provisioner, $environment);
                    }
                }
                $provisioner->runGitCommand($environment, ['config', 'user.name', 'Lifna Security Updates']);
                $provisioner->runGitCommand($environment, ['config', 'user.email', 'pilot@lifna.io']);
                $this->excludeRuntimeFiles($provisioner, $environment);
                // The preview container carries Lifna runtime files (lifna.settings.php with
                // database and mail credentials, drush.yml with the preview URL, a patched
                // settings.php). Only the dependency files may ever reach the customer's repo.
                $changes = $provisioner->runGitCommand($environment, ['status', '--porcelain', '--', ...$committable]);
                $this->assertSuccessful($changes, 'Git change detection');
                if (trim((string) $changes['output']) === '') {
                    // A retry after a later step failed finds the update already committed on the branch.
                    if (! $this->branchDiffersFromBase($task, $provisioner, $environment)) {
                        throw new PilotNeedsReviewException(($task->fixesJavaScript() ? 'The npm and Yarn update' : 'Composer') . ' completed without changing any files. The selected security update may already be present on the base branch; no pull request was created.');
                    }
                } else {
                    $this->assertSuccessful($provisioner->runGitCommand($environment, ['reset', '--quiet']), 'Git unstage');
                    $changed = array_values(array_filter($committable, fn (string $file): bool => str_contains((string) $changes['output'], $file)));
                    $this->assertSuccessful($provisioner->runGitCommand($environment, ['add', '--', ...$changed]), 'Git stage');
                    $staged = $provisioner->runGitCommand($environment, ['diff', '--cached', '--name-status']);
                    $this->assertSuccessful($staged, 'Git staged change detection');
                    if (trim((string) $staged['output']) === '') {
                        throw new PilotNeedsReviewException('Dependency changes could not be staged, likely because they are ignored. No pull request was created.');
                    }
                    $commit = $provisioner->runGitCommand($environment, ['commit', '-m', "Lifna | Security updates for run {$task->id}"]);
                    $this->assertSuccessful($commit, 'Git commit');
                }
                $this->assertSuccessful($provisioner->runGitCommand($environment, ['push', 'origin', $branch]), 'Git push');
                $this->assertReviewableDiff($task, $provisioner, $environment);
                $this->copyProductionData($task, $provisioner, $backups, $environment);
                $sha = $provisioner->runGitCommand($environment, ['rev-parse', 'HEAD']);
                $task->update(['commit_sha' => $sha['success'] ? trim((string) $sha['output']) : null]);
                $this->recordCodeChanges($task, $provisioner, $environment);
                $task->transitionTo(PilotTaskState::Testing, 'Validation started.');
            }

            if ($task->state === PilotTaskState::Testing) {
                $javascript = $task->fixesJavaScript();
                $commands = [
                    'composer_validate' => 'composer validate --no-check-publish --no-interaction',
                    'drupal_bootstrap' => 'vendor/bin/drush status --fields=bootstrap --format=json',
                    'database_updates' => 'vendor/bin/drush updatedb:status --format=json',
                ];
                if ($javascript) {
                    unset($commands['composer_validate']);
                }
                foreach ($commands as $type => $command) {
                    $result = $provisioner->runBuildCommand($environment, $command);
                    $this->validation($task, $type, $result);
                    $this->assertSuccessful($result, str($type)->headline());
                    if ($type === 'database_updates' && $this->hasPendingDatabaseUpdates((string) $result['output'])) {
                        throw new PilotNeedsReviewException('Database updates are still pending after drush updb.');
                    }
                }
                $this->recordConfigChanges($task, $provisioner, $environment);
                if (! $javascript) {
                    $audit = $provisioner->runComposerAudit($environment);
                    $this->validation($task, 'composer_audit_resolved', [
                        'success' => $audit['success'] && is_array(json_decode($audit['output'], true)),
                        'output' => trim($audit['output'] . "\n" . $audit['error_output']),
                    ]);
                    foreach ($findings as $finding) {
                        $this->assertComposerAuditResolved($audit, $finding, $provisioner, $environment);
                    }
                }
                $health = $provisioner->runHealthCheck($environment);
                $healthResult = ['success' => $health['success'], 'output' => $health['message'], 'exit_code' => $health['success'] ? 0 : 1];
                $this->validation($task, 'smoke_test', $healthResult);
                $this->assertSuccessful($healthResult, 'Smoke test');
                app(PilotEnvironmentService::class)->pause($environment);

                // Open the review first so pull_request-triggered CI runs before any merge decision.
                $review = $provider->openReview($task);
                if ($review) {
                    $task->update(['pull_request_number' => $review['number'], 'pull_request_url' => $review['url']]);
                }
                $checks = $provider->checks($task->refresh());
                $this->recordChecks($task, $checks);
                if ($this->hasFailedRequiredChecks($checks)) {
                    throw new PilotNeedsReviewException('Required repository CI failed.');
                }
                if ($review === null && $checks === []) {
                    $task->update(['ci_status' => 'not_configured']);
                    $this->ready($task, $provider);

                    return;
                }
                $task->update(['ci_status' => 'pending']);
                $task->transitionTo(PilotTaskState::CiPending, 'Waiting for repository CI.');
                $this->release(self::CI_POLL_SECONDS);

                return;
            }

            if ($task->state === PilotTaskState::CiPending) {
                try {
                    $checks = $provider->checks($task);
                } catch (\Throwable $exception) {
                    // A GitHub API blip must not restart the whole preparation from scratch.
                    Log::warning('Pilot could not read repository CI; polling again', ['task_id' => $task->id, 'error' => $exception->getMessage()]);
                    $this->release(self::CI_POLL_SECONDS);

                    return;
                }
                $this->recordChecks($task, $checks);
                if ($this->hasFailedRequiredChecks($checks)) {
                    throw new PilotNeedsReviewException('Required repository CI failed.');
                }
                $waitingSince = $task->events()->where('status', PilotTaskState::CiPending->value)->latest('id')->first()?->created_at;
                $waitedMinutes = $waitingSince ? now()->diffInMinutes($waitingSince, true) : 0;
                if ($checks === [] && $waitedMinutes >= self::CI_GRACE_MINUTES) {
                    $task->update(['ci_status' => 'not_configured']);
                    $this->ready($task, $provider);

                    return;
                }
                if ($checks === [] || $this->hasPendingChecks($checks)) {
                    if ($waitedMinutes >= self::CI_MAX_WAIT_HOURS * 60) {
                        throw new PilotNeedsReviewException('Repository CI did not finish within ' . self::CI_MAX_WAIT_HOURS . ' hours.');
                    }
                    $this->release(self::CI_POLL_SECONDS);

                    return;
                }
                $task->update(['ci_status' => 'passed']);
                $this->ready($task, $provider);
            }
        } catch (\Throwable $exception) {
            $task->refresh();
            $attempts = $exception instanceof PilotNeedsReviewException
                ? PilotTask::MAX_REPAIR_ATTEMPTS
                : min(PilotTask::MAX_REPAIR_ATTEMPTS, $task->repair_attempts + 1);
            $task->update(['repair_attempts' => $attempts]);
            $state = $attempts >= PilotTask::MAX_REPAIR_ATTEMPTS ? PilotTaskState::NeedsReview : PilotTaskState::Failed;
            $task->transitionTo($state, $exception->getMessage(), [
                'repair_attempts' => $attempts,
                'awaiting_release' => $exception instanceof PilotNeedsReviewException && $exception->awaitingRelease,
            ]);
            Log::error('Pilot security preparation failed', ['task_id' => $task->id, 'state' => $state->value, 'error' => $exception->getMessage()]);
            $user = $site->user;
            if ($state === PilotTaskState::NeedsReview && ! $task->notified_at && $user instanceof User) {
                $user->notify(new PilotSecurityNeedsReviewNotification($task));
                $task->update(['notified_at' => now()]);
            }
            if ($state === PilotTaskState::Failed) {
                throw $exception;
            }
        } finally {
            $environment = $task->refresh()->environment;
            if ($environment instanceof Environment && $environment->status !== 'paused') {
                app(PilotEnvironmentService::class)->pause($environment);
            }
        }
    }

    public function failed(?\Throwable $exception): void
    {
        $task = PilotTask::with('environment')->find($this->taskId);
        if (! $task instanceof PilotTask || in_array($task->state, [PilotTaskState::ReadyForReview, PilotTaskState::Cancelled, PilotTaskState::Superseded, PilotTaskState::Resolved], true)) {
            return;
        }
        if ($task->environment instanceof Environment) {
            app(PilotEnvironmentService::class)->pause($task->environment);
        }
        $task->transitionTo(PilotTaskState::NeedsReview, $exception?->getMessage() ?? 'Preparing the update failed.');
    }

    private function recordCodeChanges(PilotTask $task, SiteProvisioningService $provisioner, Environment $environment): void
    {
        $site = $task->site;
        $base = $site instanceof Site && filled($site->git_default_branch) ? $site->git_default_branch : 'main';
        $stat = $provisioner->runGitCommand($environment, ['diff', '--stat', "origin/{$base}...HEAD"]);
        $names = $provisioner->runGitCommand($environment, ['diff', '--name-status', "origin/{$base}...HEAD"]);

        $output = trim((string) ($stat['output'] ?? ''));
        $nameOutput = trim((string) ($names['output'] ?? ''));
        if ($nameOutput !== '') {
            $output .= ($output === '' ? '' : "\n\n") . "Changed files:\n" . $nameOutput;
        }

        if ($output === '') {
            $output = 'No code changes were detected against the default branch.';
        }

        PilotValidationResult::updateOrCreate(
            ['pilot_task_id' => $task->id, 'type' => 'code_changes', 'name' => null],
            [
                'status' => ($stat['success'] ?? false) && ($names['success'] ?? false) ? 'passed' : 'failed',
                'output' => substr($output, 0, 10000),
                'reference_url' => $task->githubCompareUrl(),
                'started_at' => now(),
                'completed_at' => now(),
            ],
        );
    }

    private function recordConfigChanges(PilotTask $task, SiteProvisioningService $provisioner, Environment $environment): void
    {
        $result = $provisioner->runBuildCommand($environment, 'vendor/bin/drush config:status --format=json');
        $output = is_scalar($result['output'] ?? null) ? trim((string) $result['output']) : '';
        $changes = $this->configChangesFromOutput($output);
        $hasChanges = $changes !== [];
        $status = ($result['success'] ?? false) ? ($hasChanges ? 'needs_review' : 'passed') : 'failed';

        PilotValidationResult::updateOrCreate(
            ['pilot_task_id' => $task->id, 'type' => 'config_changes', 'name' => null],
            [
                'status' => $status,
                'output' => $hasChanges
                    ? substr("Drupal configuration changes detected:\n" . implode("\n", $changes), 0, 10000)
                    : ($output !== '' ? substr($output, 0, 10000) : 'No Drupal configuration changes were detected.'),
                'started_at' => now(),
                'completed_at' => now(),
            ],
        );
    }

    /**
     * Fingerprints every stored config object, collections included, straight from the
     * config table. Comparing `config:status` lines missed update hooks that changed config
     * production had already drifted on, and a full `config:export` per snapshot failed on
     * some sites.
     *
     * @return array<string, string>
     */
    private function configSnapshot(SiteProvisioningService $provisioner, Environment $environment): array
    {
        $php = 'foreach (\\Drupal::database()->query("SELECT collection, name, data FROM {config}") as $row) { '
            . 'echo sha1($row->data), "  ", $row->collection === "" ? "" : str_replace(".", "/", $row->collection) . "/", $row->name, PHP_EOL; }';
        $result = $provisioner->runBuildCommand($environment, "vendor/bin/drush php:eval '{$php}' 2>&1");
        $output = trim((string) ($result['output'] ?? ''));
        if (! ($result['success'] ?? false)) {
            throw new RuntimeException('Could not read Drupal config: ' . ($output !== '' ? substr($output, 0, 2000) : 'drush exited with code ' . ($result['exit_code'] ?? 'unknown') . ' and no output.'));
        }

        preg_match_all('/^([0-9a-f]{40})  (\S+)$/m', $output, $matches, PREG_SET_ORDER);
        if ($matches === []) {
            throw new RuntimeException('Could not read Drupal config: the config table returned no rows. ' . substr($output, 0, 2000));
        }

        return collect($matches)->mapWithKeys(fn (array $match): array => [$match[2] => $match[1]])->all();
    }

    /**
     * @param  array<string, string>  $before
     * @param  array<string, string>  $after
     * @return list<string>
     */
    private function configSnapshotChanges(array $before, array $after): array
    {
        $changes = [];
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $name) {
            $changes[] = match (true) {
                ! isset($before[$name]) => "{$name} (added)",
                ! isset($after[$name]) => "{$name} (removed)",
                $before[$name] !== $after[$name] => "{$name} (changed)",
                default => null,
            };
        }
        $changes = array_values(array_filter($changes));
        sort($changes);

        return $changes;
    }

    /**
     * Deploys run `drush updb` then `drush cim`, so config that an update hook changed
     * would be reverted from config/sync unless it ships in the PR. Only config the
     * update changed is exported; existing production drift stays out of the PR.
     *
     * @param  list<string>  $changes
     */
    private function exportUpdatedConfig(PilotTask $task, SiteProvisioningService $provisioner, Environment $environment, array $changes): void
    {
        if ($changes === []) {
            PilotValidationResult::updateOrCreate(
                ['pilot_task_id' => $task->id, 'type' => 'config_export', 'name' => null],
                ['status' => 'passed', 'output' => 'Database updates did not change any Drupal configuration.', 'started_at' => now(), 'completed_at' => now()],
            );

            return;
        }

        $names = array_values(array_unique(array_map(fn (string $change): string => (string) preg_replace('/ \(.*\)$/', '', $change), $changes)));
        $copies = implode(' ', array_map(escapeshellarg(...), $names));
        $script = 'set -e; sync=$(vendor/bin/drush php:eval \'echo realpath(\\Drupal\\Core\\Site\\Settings::get("config_sync_directory") ?? "");\'); '
            . 'if [ -z "$sync" ] || ! ls "$sync"/*.yml >/dev/null 2>&1; then echo "lifna:no-config-sync"; exit 0; fi; '
            . 'dest=$(mktemp -d); vendor/bin/drush config:export --destination="$dest" -y >/dev/null; '
            . 'for name in ' . $copies . '; do if [ -f "$dest/$name.yml" ]; then mkdir -p "$(dirname "$sync/$name.yml")"; cp "$dest/$name.yml" "$sync/$name.yml"; else rm -f "$sync/$name.yml"; fi; done; '
            . 'rm -rf "$dest"; git reset --quiet; git add -A -- "$sync"';
        $export = $provisioner->runBuildCommand($environment, $script);
        $this->assertSuccessful($export, 'Config export');
        $usesConfigSync = preg_match('/^lifna:no-config-sync$/m', (string) $export['output']) !== 1;

        if ($usesConfigSync) {
            $staged = $provisioner->runGitCommand($environment, ['diff', '--cached', '--name-only']);
            $this->assertSuccessful($staged, 'Config export staging');
            if (trim((string) $staged['output']) !== '') {
                $this->assertSuccessful($provisioner->runGitCommand($environment, ['commit', '-m', "Lifna | Export config changed by database updates for run {$task->id}"]), 'Config export commit');
                $branch = (string) $task->branch;
                $this->assertSuccessful($provisioner->runGitCommand($environment, ['push', 'origin', $branch]), 'Config export push');
            }
        }

        PilotValidationResult::updateOrCreate(
            ['pilot_task_id' => $task->id, 'type' => 'config_export', 'name' => null],
            [
                'status' => 'needs_review',
                'output' => substr(($usesConfigSync
                    ? "Database updates changed this configuration. It was exported to config sync and committed to the pull request:\n"
                    : "Database updates changed this configuration. The site has no config sync directory, so nothing was exported:\n") . implode("\n", $changes), 0, 10000),
                'started_at' => now(),
                'completed_at' => now(),
            ],
        );
    }

    private function excludeRuntimeFiles(SiteProvisioningService $provisioner, Environment $environment): void
    {
        $patterns = implode(' ', array_map(escapeshellarg(...), self::RUNTIME_FILES));
        $provisioner->runBuildCommand($environment, 'mkdir -p .git/info && for p in ' . $patterns . '; do grep -qxF "$p" .git/info/exclude 2>/dev/null || echo "$p" >> .git/info/exclude; done');
    }

    private function hasPendingDatabaseUpdates(string $output): bool
    {
        $start = strcspn($output, '[{');
        $data = $start < strlen($output) ? json_decode(substr($output, $start), true) : null;

        return is_array($data) && $data !== [];
    }

    /** @return list<string> */
    private function configChangesFromOutput(string $output): array
    {
        $data = json_decode($output, true);
        if (is_array($data)) {
            $changes = [];
            foreach ($data as $key => $value) {
                if (is_array($value) && (array_key_exists('name', $value) || array_key_exists('config_name', $value))) {
                    $formatted = $this->formatConfigChange($value, $key);
                    if ($formatted) {
                        $changes[] = $formatted;
                    }

                    continue;
                }

                if (is_array($value)) {
                    foreach ($value as $itemKey => $item) {
                        $formatted = $this->formatConfigChange($item, $itemKey);
                        if ($formatted) {
                            $changes[] = $formatted;
                        }
                    }

                    continue;
                }

                $formatted = $this->formatConfigChange($value, $key);
                if ($formatted) {
                    $changes[] = $formatted;
                }
            }

            return [...array_unique($changes)];
        }

        $changes = [];
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '' && ! str_contains(strtolower($line), 'no differences')) {
                $changes[] = $line;
            }
        }

        return $changes;
    }

    private function formatConfigChange(mixed $item, string|int $fallback): ?string
    {
        if (is_string($item)) {
            return trim($item) !== '' ? trim($item) : null;
        }

        if (! is_array($item)) {
            return null;
        }

        $name = $item['name'] ?? $item['config_name'] ?? $item['collection'] ?? $fallback;
        $state = $item['state'] ?? $item['change'] ?? $item['operation'] ?? $item['status'] ?? null;
        if (! is_scalar($name)) {
            return null;
        }

        return is_scalar($state) && filled((string) $state)
            ? trim((string) $name) . ' (' . trim((string) $state) . ')'
            : trim((string) $name);
    }

    private function copyProductionData(PilotTask $task, SiteProvisioningService $provisioner, BackupService $backups, Environment $target): void
    {
        $site = $task->site;
        $source = $site instanceof Site ? $site->productionEnvironment : null;
        if (! $site instanceof Site || ! $source instanceof Environment || $source->id === $target->id) {
            return;
        }

        $target->update([
            'status' => 'syncing',
            'health_message' => "Copying production data into {$target->name}...",
        ]);

        $snapshot = $backups->createPreSyncBackup($site, $source);
        if ($snapshot->status !== 'complete') {
            $reason = trim((string) ($snapshot->failure_reason ?: $snapshot->notes));
            if (PodBackupService::isLastingFailure($reason)) {
                // The commit is already pushed, so the run page can still show it. It never goes on to
                // review from here: green CI could merge it without its database updates being tried.
                $this->recordCodeChanges($task, $provisioner, $target);
                throw new PilotNeedsReviewException("The updated packages are on branch {$task->branch}, but Lifna could not test them because it could not copy production. {$reason} Fix that, then rerun this update.");
            }
            throw new RuntimeException('Production data sync failed: source snapshot did not complete (' . $snapshot->status . ')' . ($reason !== '' ? ': ' . $reason : '.'));
        }
        $pods = app(PodBackupService::class);
        $onPod = $pods->handles($target);
        if ($onPod !== $snapshot->isPodArchive()) {
            $backups->discardBackup($snapshot);

            throw new RuntimeException('Production data sync failed: copying data between a Pod and a server that is not a Pod is not available yet.');
        }
        if (! $onPod && (! is_string($snapshot->db_path) || blank($snapshot->db_path) || ! is_string($snapshot->files_path) || blank($snapshot->files_path))) {
            throw new RuntimeException('Production data sync failed: source snapshot did not include database and files archives.');
        }

        // The snapshot only exists to seed this preview; kept for the full retention
        // window, one full production copy per Pilot run filled the disk.
        try {
            if ($onPod) {
                // The copy is scrubbed of personal data below.
                $pods->restore($snapshot, $target, sanitisedAfter: true);
            } else {
                $dbRestore = $provisioner->restoreDatabase($target, (string) $snapshot->db_path);
                $this->assertSuccessful($dbRestore, 'Production database restore');

                $filesRestore = $provisioner->restoreFiles($target, (string) $snapshot->files_path);
                $this->assertSuccessful($filesRestore, 'Production files restore');
            }
        } finally {
            $backups->discardBackup($snapshot);
        }

        $before = $this->configSnapshot($provisioner, $target);
        $updates = $provisioner->runDrushCommand($target, 'updb -y');
        $this->validation($task, 'database_update_run', $updates);
        if (! ($updates['success'] ?? false)) {
            $output = $updates['output'] ?? '';

            throw new PilotNeedsReviewException('drush updb failed on a copy of production: ' . substr(is_scalar($output) ? (string) $output : '', 0, 2000));
        }
        $this->exportUpdatedConfig($task, $provisioner, $target, $this->configSnapshotChanges($before, $this->configSnapshot($provisioner, $target)));
        $cache = $provisioner->runDrushCommand($target, 'cache:rebuild');
        $this->assertSuccessful($cache, 'Drupal cache rebuild after production data sync');

        $sanitize = app(DatabaseSanitizerService::class)->sanitize($target);
        $this->validation($task, 'production_data_sync', [
            'success' => (bool) ($sanitize['success'] ?? true),
            'output' => 'Production database and files copied into the security update environment. ' . trim((string) ($sanitize['output'] ?? '')),
            'exit_code' => (int) ($sanitize['exit_code'] ?? 0),
        ]);

        $target->update([
            'status' => 'active',
            'health_ok' => true,
            'health_message' => "Production data copied into {$target->name}.",
        ]);
    }

    private function ready(PilotTask $task, RepositoryProvider $provider): void
    {
        if (blank($task->pull_request_number)) {
            $review = $provider->openReview($task);
            if ($review) {
                $task->update(['pull_request_number' => $review['number'], 'pull_request_url' => $review['url']]);
            }
        }
        $task->transitionTo(PilotTaskState::ReadyForReview, 'Security update passed validation and is ready for review.');
        $configChanged = $task->validations()->where('type', 'config_export')->where('status', 'needs_review')->exists();
        if ($configChanged) {
            $task->events()->create([
                'site_id' => $task->site_id,
                'type' => 'auto_merge_skipped',
                'status' => 'ready_for_review',
                'message' => 'Database updates changed Drupal configuration, so the pull request is waiting for a person to review it.',
            ]);
        }
        $majorUpgrade = $task->majorUpgrades() !== [];
        if ($majorUpgrade) {
            $task->events()->create([
                'site_id' => $task->site_id,
                'type' => 'auto_merge_skipped',
                'status' => 'ready_for_review',
                'message' => 'This update includes a major version upgrade, so the pull request is waiting for a person to review it carefully.',
            ]);
        }
        if ($provider->name() === 'github' && $task->ci_status === 'passed' && ! $configChanged && ! $majorUpgrade) {
            try {
                app(GitHubService::class)->mergeSecurityPullRequest($task->refresh());
                $task->transitionTo(PilotTaskState::Resolved, 'GitHub CI passed and the security update pull request was merged.');
                app(PilotSecurityService::class)->markAwaitingDeploy($task);
                // Queued, not run here: this job holds the run's lock, so the discard waits until it finishes.
                DiscardPilotEnvironmentJob::dispatch($task->id, 'Temporary security environment deleted now that the pull request is merged.')->onQueue('provisioning');

                return;
            } catch (\Throwable $exception) {
                // Branch protection or required reviews can block the merge; the PR stays open for a person.
                $task->events()->create([
                    'site_id' => $task->site_id,
                    'type' => 'auto_merge_failed',
                    'status' => 'ready_for_review',
                    'message' => 'Lifna could not merge the pull request automatically, so it is waiting for review. ' . $exception->getMessage(),
                ]);
                Log::warning('Pilot security pull request could not be merged automatically', ['task_id' => $task->id, 'error' => $exception->getMessage()]);
            }
        }
        $site = $task->site;
        $user = $site instanceof Site ? $site->user : null;
        if (! $task->notified_at && $user instanceof User) {
            $user->notify(new PilotSecurityReadyNotification($task));
            $task->update(['notified_at' => now()]);
        }
    }

    /** @param list<array{name: string, status: string, conclusion: string|null, required: bool, url: string|null}> $checks */
    private function recordChecks(PilotTask $task, array $checks): void
    {
        foreach ($checks as $check) {
            PilotValidationResult::updateOrCreate(
                ['pilot_task_id' => $task->id, 'type' => 'repository_ci', 'name' => $check['name']],
                ['status' => $check['status'] === 'completed' ? ($this->checkPassed($check) ? 'passed' : 'failed') : 'pending', 'required' => $check['required'], 'reference_url' => $check['url']],
            );
        }
    }

    /** @param array{name: string, status: string, conclusion: string|null, required: bool, url: string|null} $check */
    private function checkPassed(array $check): bool
    {
        return in_array($check['conclusion'], ['success', 'neutral', 'skipped'], true);
    }

    private function branchDiffersFromBase(PilotTask $task, SiteProvisioningService $provisioner, Environment $environment): bool
    {
        $site = $task->site;
        $base = $site instanceof Site && filled($site->git_default_branch) ? $site->git_default_branch : 'main';
        $this->assertSuccessful($provisioner->runGitCommand($environment, ['fetch', 'origin', $base]), 'Git base fetch');
        $diff = $provisioner->runGitCommand($environment, ['diff', '--name-status', "origin/{$base}...HEAD"]);
        $this->assertSuccessful($diff, 'Git base comparison');

        return trim((string) $diff['output']) !== '';
    }

    private function assertReviewableDiff(PilotTask $task, SiteProvisioningService $provisioner, Environment $environment): void
    {
        if (! $this->branchDiffersFromBase($task, $provisioner, $environment)) {
            $base = $task->site?->git_default_branch ?: 'main';

            throw new PilotNeedsReviewException("The security update branch has no diff from {$base}. No pull request was created.");
        }
    }

    /** @return list<string> */
    private function updatePackages(string $package): array
    {
        // drupal/core-recommended pins drupal/core exactly, so core only moves when its
        // companions (recommended, scaffold, project-message, dev) update with it.
        return in_array($package, ['drupal/core', 'drupal/core-recommended'], true)
            ? ['drupal/core', 'drupal/core-*']
            : [$package];
    }

    /** @param array<string, mixed> $result */
    private function validation(PilotTask $task, string $type, array $result): void
    {
        $output = $result['output'] ?? '';
        PilotValidationResult::updateOrCreate(
            ['pilot_task_id' => $task->id, 'type' => $type, 'name' => null],
            ['status' => ($result['success'] ?? false) ? 'passed' : 'failed', 'output' => substr(is_scalar($output) ? (string) $output : '', 0, 10000), 'started_at' => now(), 'completed_at' => now()],
        );
    }

    /**
     * @param  \Illuminate\Support\Collection<int, SecurityFinding>  $findings
     * @return list<string> files the fix may change, for staging
     */
    private function applyJavaScriptFixes(PilotTask $task, \Illuminate\Support\Collection $findings, SiteProvisioningService $provisioner, Environment $environment): array
    {
        $dependencies = app()->make(DependencyCheckService::class, ['provisioner' => $provisioner]);
        $fixer = app()->make(JavaScriptSecurityFixer::class, ['provisioner' => $provisioner, 'dependencies' => $dependencies]);

        $fix = $fixer->fix($environment, $findings);
        $this->validation($task, 'javascript_update', $fix);
        $committable = $fix['committable'];
        $check = $fixer->verify($environment, $findings);
        $unresolved = $check['unresolved'];

        $pinned = ['pins' => [], 'committable' => [], 'success' => true, 'output' => ''];
        if ($unresolved->isNotEmpty()) {
            $pinned = $fixer->pin($environment, $unresolved, $check['report']);
            if ($pinned['pins'] !== []) {
                $this->validation($task, 'javascript_major_update', ['success' => $pinned['success'], 'output' => implode("\n", $pinned['pins']) . "\n\n" . $pinned['output']]);
                $committable = array_values(array_unique([...$committable, ...$pinned['committable']]));
                $check = $fixer->verify($environment, $findings);
                $unresolved = $check['unresolved'];
            }
        }

        $this->validation($task, 'javascript_audit_resolved', [
            'success' => $unresolved->isEmpty(),
            'output' => $unresolved->isEmpty()
                ? 'No advisory from this run is reported any more.'
                : 'Still reported: ' . $unresolved->map(fn (SecurityFinding $finding): string => "{$finding->package} {$finding->installed_version} ({$finding->shortTitle()})")->implode(', '),
        ]);

        foreach ($findings as $finding) {
            $versions = $check['versions'][$finding->package] ?? [];
            usort($versions, fn (string $a, string $b): int => version_compare($b, $a));
            if (! $unresolved->contains($finding) && $versions !== [] && $versions[0] !== $finding->installed_version) {
                $finding->update(['fixed_version' => $versions[0]]);
            }
        }

        if ($unresolved->isNotEmpty()) {
            $packages = $unresolved->pluck('package')->unique()->implode(', ');
            if ($pinned['pins'] !== []) {
                $detail = $pinned['success'] ? '' : ' The update command reported an error: ' . substr($pinned['output'], -1000);

                throw new PilotNeedsReviewException('Lifna raised the vulnerable packages to their first fixed releases (' . implode('; ', $pinned['pins']) . "), but {$packages} is still reported. Update it by hand and test the theme or module build.{$detail}");
            }
            $detail = $fix['success'] ? '' : ' The update command also reported an error: ' . substr($fix['output'], -1000);

            throw new PilotNeedsReviewException("npm and Yarn could not fix {$packages} within the version ranges in package.json, and no published release of it is outside the advisory ranges yet. Update it by hand or wait for a fixed release.{$detail}");
        }

        if ($pinned['pins'] !== []) {
            $build = $fixer->build($environment, array_values(array_filter($pinned['committable'], fn (string $file): bool => ! str_ends_with($file, 'package.json'))));
            if ($build['ran']) {
                $this->validation($task, 'javascript_build', $build);
                if (! $build['success']) {
                    throw new PilotNeedsReviewException('Lifna raised packages past the ranges their parents allow to fix the advisories (' . implode('; ', $pinned['pins']) . '), but the build script failed with them, so no pull request was created. Update the parent package by hand or adjust the build. Build output: ' . substr($build['output'], -1500));
                }
            }
            PilotValidationResult::updateOrCreate(
                ['pilot_task_id' => $task->id, 'type' => 'major_upgrade', 'name' => null],
                ['status' => 'needs_review', 'output' => implode("\n", $pinned['pins']), 'started_at' => now(), 'completed_at' => now()],
            );
            $task->events()->create([
                'site_id' => $task->site_id,
                'type' => 'major_upgrade',
                'status' => $task->state->value,
                'message' => 'No version within package.json ranges fixes these advisories, so Lifna raised the packages to their first fixed releases' . ($build['ran'] ? ' and the build script passed' : '; there is no build script to check them with') . ': ' . implode('; ', $pinned['pins']),
            ]);
        }

        return $committable;
    }

    private function recordUpdatedVersion(SecurityFinding $finding, SiteProvisioningService $provisioner, Environment $environment): void
    {
        $show = $provisioner->runBuildCommand($environment, 'composer show ' . escapeshellarg($finding->package) . ' --format=json --no-interaction');
        if (! ($show['success'] ?? false)) {
            return;
        }

        $showOutput = $show['output'] ?? '';
        $data = json_decode(is_scalar($showOutput) ? (string) $showOutput : '', true);
        $versions = is_array($data) && is_array($data['versions'] ?? null) ? $data['versions'] : [];
        $version = $versions[0] ?? null;
        if (is_string($version) && filled($version)) {
            $finding->update(['fixed_version' => $version]);
        }
    }

    /** @param array<string, mixed> $result */
    private function assertComposerAuditResolved(array $result, SecurityFinding $finding, SiteProvisioningService $provisioner, Environment $environment): void
    {
        $rawOutput = $result['output'] ?? '';
        $output = is_scalar($rawOutput) ? (string) $rawOutput : '';
        $data = json_decode($output, true);
        if (! ($result['success'] ?? false) || ! is_array($data)) {
            $errorOutput = is_string($result['error_output'] ?? null) ? $result['error_output'] : '';

            throw new RuntimeException('Composer audit did not return a report after the update: ' . substr(trim($errorOutput . "\n" . $output), 0, 2000));
        }

        if ($this->advisoryStillReported(app(AdvisoryExceptions::class)->forEnvironment($data, $provisioner, $environment), $finding)) {
            $blocked = $this->blockedUpdate(collect([$finding]), $provisioner, $environment);

            throw new PilotNeedsReviewException($blocked['reason'], $blocked['awaiting_release']);
        }
    }

    /** @param array<mixed> $report */
    private function advisoryStillReported(array $report, SecurityFinding $finding): bool
    {
        $advisories = is_array($report['advisories'] ?? null) && is_array($report['advisories'][$finding->package] ?? null)
            ? $report['advisories'][$finding->package]
            : [];
        foreach ($advisories as $key => $advisory) {
            if (is_array($advisory) && ($advisory['advisoryId'] ?? $advisory['advisory_id'] ?? (string) $key) === $finding->advisory_id) {
                return true;
            }
        }

        return false;
    }

    /**
     * When composer.json caps a vulnerable package below the only fixed major, raise the
     * constraint and update again. The PR is flagged and never auto-merged.
     *
     * @param  \Illuminate\Support\Collection<int, SecurityFinding>  $findings
     */
    private function applyMajorUpgrades(PilotTask $task, \Illuminate\Support\Collection $findings, SiteProvisioningService $provisioner, Environment $environment): void
    {
        $report = $this->auditReport($provisioner, $environment);
        if ($report === null) {
            // The Testing stage audits again and reports a missing report properly.
            return;
        }

        $upgrades = [];
        foreach ($findings->unique('package') as $finding) {
            if (! $this->advisoryStillReported($report, $finding)) {
                continue;
            }
            // Core majors need every contrib module to be compatible; leave those to a person.
            if (str_starts_with($finding->package, 'drupal/core')) {
                continue;
            }
            $versions = $this->installedAndLatest($finding->package, $provisioner, $environment);
            if ($versions === null) {
                continue;
            }
            if ($versions['latest_major'] <= $versions['installed_major']) {
                continue;
            }

            $major = $versions['latest_major'];
            $direct = $this->isRootRequirement($finding->package, $provisioner, $environment);
            $dependents = $this->dependentsOf($finding->package, $provisioner, $environment);
            if ($dependents !== []) {
                // A dependent such as drupal/smtp often has a newer release that already
                // allows the fixed major, which needs no composer.json change at all.
                $before = $this->installedVersions($dependents, $provisioner, $environment);
                $update = $provisioner->runComposerUpdate($environment, [$finding->package, ...$dependents]);
                $recheck = ($update['success'] ?? false) ? $this->auditReport($provisioner, $environment) : null;
                if ($recheck !== null && ! $this->advisoryStillReported($recheck, $finding)) {
                    $installed = $this->installedAndLatest($finding->package, $provisioner, $environment)['installed'] ?? "{$major}.x";
                    $after = $this->installedVersions($dependents, $provisioner, $environment);
                    $moved = collect($dependents)
                        ->filter(fn (string $dependent): bool => ($before[$dependent] ?? null) !== ($after[$dependent] ?? null))
                        ->map(fn (string $dependent): string => "{$dependent} " . ($before[$dependent] ?? '?') . ' → ' . ($after[$dependent] ?? '?'))
                        ->implode(', ');
                    $upgrades[] = "{$finding->package}: {$versions['installed']} → {$installed} (" . ($moved !== '' ? "by updating {$moved}; " : '') . 'composer.json unchanged)';

                    continue;
                }
            }

            $constraint = $provisioner->updateComposerConstraints($environment, [$finding->package => "^{$major}.0"]);
            $this->assertSuccessful($constraint, "Composer constraint change for {$finding->package}");
            $update = $provisioner->runComposerUpdate($environment, [$finding->package, ...$dependents]);
            if (! ($update['success'] ?? false)) {
                $whyNot = $provisioner->runBuildCommand($environment, 'composer why-not ' . escapeshellarg($finding->package) . ' ' . escapeshellarg("{$major}.0") . ' --no-interaction');
                $blockers = trim(is_scalar($whyNot['output'] ?? null) ? (string) $whyNot['output'] : '');
                $this->validation($task, 'major_upgrade', ['success' => false, 'output' => $blockers]);

                throw new PilotNeedsReviewException("{$finding->advisory_id} for {$finding->package} is only fixed in {$major}.x, and Lifna could not upgrade from {$versions['installed']} because other packages require the current major." . ($blockers !== '' ? "\n\n" . substr($blockers, 0, 2000) : ''));
            }

            $installed = $this->installedAndLatest($finding->package, $provisioner, $environment)['installed'] ?? "{$major}.x";
            $upgrades[] = "{$finding->package}: {$versions['installed']} → {$installed} (composer.json constraint " . ($direct ? 'changed' : 'added') . " as ^{$major}.0)";
        }

        if ($upgrades !== []) {
            PilotValidationResult::updateOrCreate(
                ['pilot_task_id' => $task->id, 'type' => 'major_upgrade', 'name' => null],
                ['status' => 'needs_review', 'output' => implode("\n", $upgrades), 'started_at' => now(), 'completed_at' => now()],
            );
            $task->events()->create([
                'site_id' => $task->site_id,
                'type' => 'major_upgrade',
                'status' => $task->state->value,
                'message' => 'Only a new major version fixes this advisory, so Lifna upgraded it: ' . implode('; ', $upgrades),
            ]);
        }
    }

    /**
     * Composer installs the newest release the site allows, which can sit on a branch that
     * never gets the fix (symfony/cache 8.0 under a core that pins Symfony 7.4) while an
     * older, still-maintained branch has it. Pin the update to each fixed branch in turn.
     *
     * @param  \Illuminate\Support\Collection<int, SecurityFinding>  $findings
     */
    private function applyFixedBranches(PilotTask $task, \Illuminate\Support\Collection $findings, SiteProvisioningService $provisioner, Environment $environment): void
    {
        $report = $this->auditReport($provisioner, $environment);
        if ($report === null) {
            return;
        }

        $moves = [];
        foreach ($findings->groupBy('package') as $package => $packageFindings) {
            $package = (string) $package;
            $stillReported = fn (array $audit): bool => $packageFindings->contains(fn (SecurityFinding $finding): bool => $this->advisoryStillReported($audit, $finding));
            if (str_starts_with($package, 'drupal/core')) {
                continue;
            }
            if (! $stillReported($report)) {
                continue;
            }
            $versions = $this->installedAndLatest($package, $provisioner, $environment);
            if ($versions === null) {
                continue;
            }
            foreach ($this->fixedBranches($report, $package, $versions['installed_major']) as $fixed) {
                $update = $provisioner->runComposerUpdate($environment, ["{$package}:~{$fixed}"]);
                $recheck = ($update['success'] ?? false) ? $this->auditReport($provisioner, $environment) : null;
                if ($recheck !== null && ! $stillReported($recheck)) {
                    $installed = $this->installedAndLatest($package, $provisioner, $environment)['installed'] ?? $fixed;
                    $moves[] = "{$package}: {$versions['installed']} → {$installed}";
                    break;
                }
            }
        }

        if ($moves !== []) {
            $task->events()->create([
                'site_id' => $task->site_id,
                'type' => 'fixed_branch',
                'status' => $task->state->value,
                'message' => 'The newest release this site allows has no fix, so Lifna moved to the nearest patched version: ' . implode('; ', $moves),
            ]);
        }
    }

    /**
     * The first patched release of each branch, newest first, read from the advisories' affected ranges.
     *
     * @param  array<mixed>  $report
     * @return list<string>
     */
    private function fixedBranches(array $report, string $package, int $installedMajor): array
    {
        $advisories = is_array($report['advisories'] ?? null) && is_array($report['advisories'][$package] ?? null) ? $report['advisories'][$package] : [];
        /** @var list<list<array{string, string}>> $ranges */
        $ranges = [];
        $candidates = [];
        foreach ($advisories as $advisory) {
            $affected = is_array($advisory) ? ($advisory['affectedVersions'] ?? $advisory['affected_versions'] ?? null) : null;
            if (! is_string($affected) || preg_match('/^[\s\d.v<>=,|]+$/', $affected) !== 1) {
                // A range this cannot read might cover any candidate, so offer none.
                return [];
            }
            foreach (explode('|', $affected) as $range) {
                preg_match_all('/(>=|<=|>|<|=)\s*v?(\d+(?:\.\d+)*)/', $range, $matches, PREG_SET_ORDER);
                $bounds = [];
                foreach ($matches as $match) {
                    $bounds[] = [$match[1], $match[2]];
                    if ($match[1] === '<' && substr_count($match[2], '.') === 2 && (int) strtok($match[2], '.') <= $installedMajor) {
                        $candidates[] = $match[2];
                    }
                }
                if ($bounds !== []) {
                    $ranges[] = $bounds;
                }
            }
        }

        $fixed = [];
        foreach (array_unique($candidates) as $version) {
            foreach ($ranges as $bounds) {
                $inside = true;
                foreach ($bounds as [$operator, $bound]) {
                    $inside = $inside && version_compare($version, $bound, $operator === '=' ? '==' : $operator);
                }
                if ($inside) {
                    continue 2;
                }
            }
            $fixed[] = $version;
        }
        usort($fixed, fn (string $a, string $b): int => version_compare($b, $a));

        return array_slice($fixed, 0, 3);
    }

    /**
     * Advisories can reach a site after its run was created, so the preview's own audit
     * picks up any other package that a normal update fixes and no other run handles.
     *
     * @param  \Illuminate\Support\Collection<int, SecurityFinding>  $findings
     * @return \Illuminate\Support\Collection<int, SecurityFinding>
     */
    private function includeOtherFixableAdvisories(PilotTask $task, \Illuminate\Support\Collection $findings, SiteProvisioningService $provisioner, Environment $environment): \Illuminate\Support\Collection
    {
        $report = $this->auditReport($provisioner, $environment);
        $auditId = $task->security_audit_id ?? $findings->first()?->security_audit_id;
        if ($report === null || $auditId === null) {
            return $findings;
        }

        $handled = $findings->pluck('package')->all();
        $extra = [];
        foreach (app(ComposerAuditParser::class)->parse($report) as $data) {
            if (in_array($data['package'], $handled, true)) {
                continue;
            }
            if (str_starts_with($data['package'], 'drupal/core')) {
                continue;
            }
            $finding = SecurityFinding::query()
                ->where('site_id', $task->site_id)
                ->where('package', $data['package'])
                ->where('advisory_id', $data['advisory_id'])
                ->latest('id')
                ->first() ?? SecurityFinding::create([
                    ...$data,
                    'site_id' => $task->site_id,
                    'security_audit_id' => $auditId,
                    'status' => 'actionable',
                    'detected_at' => now(),
                ]);
            if (! $this->handledByAnotherRun($task, $finding)) {
                $extra[$finding->id] = $finding;
            }
        }
        if ($extra === []) {
            return $findings;
        }

        $packages = collect($extra)->pluck('package')->unique()->values()->all();
        $update = $provisioner->runComposerUpdate($environment, collect(array_filter($packages, is_string(...)))->flatMap(fn (string $package): array => $this->updatePackages($package))->unique()->values()->all());
        $recheck = ($update['success'] ?? false) ? $this->auditReport($provisioner, $environment) : null;
        if ($recheck === null) {
            return $findings;
        }
        // Only keep what the update actually fixed; anything harder stays for its own run.
        $fixed = collect($extra)->reject(fn (SecurityFinding $finding): bool => $this->advisoryStillReported($recheck, $finding));
        if ($fixed->isEmpty()) {
            return $findings;
        }

        $legacy = $task->findings()->exists() ? [] : $findings->pluck('id')->all();
        $task->findings()->syncWithoutDetaching([...$legacy, ...$fixed->keys()->all()]);
        $task->events()->create([
            'site_id' => $task->site_id,
            'type' => 'advisories_included',
            'status' => $task->state->value,
            'message' => 'Lifna also fixed ' . $fixed->count() . ' ' . str('advisory')->plural($fixed->count()) . ' for ' . $fixed->pluck('package')->unique()->implode(', ') . ' that the preview audit found.',
        ]);

        return $task->refresh()->advisoryFindings();
    }

    /**
     * One package that cannot reach its fixed release must not hold back the others, so its
     * advisories move to a run of their own that says what is blocking them.
     *
     * @param  \Illuminate\Support\Collection<int, SecurityFinding>  $findings
     * @return \Illuminate\Support\Collection<int, SecurityFinding>
     */
    private function separateBlockedAdvisories(PilotTask $task, \Illuminate\Support\Collection $findings, SiteProvisioningService $provisioner, Environment $environment): \Illuminate\Support\Collection
    {
        $report = $this->auditReport($provisioner, $environment);
        if ($report === null) {
            // The Testing stage audits again and reports a missing report properly.
            return $findings;
        }
        $blocked = $findings->filter(fn (SecurityFinding $finding): bool => $this->advisoryStillReported($report, $finding));
        if ($blocked->isEmpty()) {
            return $findings;
        }

        // An earlier attempt may have recorded the version Composer stopped at, which is still vulnerable.
        SecurityFinding::query()->whereKey($blocked->pluck('id')->all())->update(['fixed_version' => null]);
        $blockers = $blocked->groupBy('package')
            ->map(fn (\Illuminate\Support\Collection $packageFindings): array => $this->blockedUpdate($packageFindings, $provisioner, $environment));
        $reason = $blockers->pluck('reason')->implode("\n\n");
        $awaitingRelease = $blockers->every(fn (array $blocker): bool => $blocker['awaiting_release']);
        if ($blocked->count() === $findings->count()) {
            throw new PilotNeedsReviewException($reason, $awaitingRelease);
        }

        $packages = $blocked->pluck('package')->unique()->implode(', ');
        $separate = DB::transaction(function () use ($task, $blocked, $packages, $reason, $awaitingRelease): PilotTask {
            // Audits take the same lock, so none can see these advisories without a run and start another.
            Site::whereKey($task->site_id)->lockForUpdate()->firstOrFail();
            $ids = $blocked->pluck('id')->all();
            $separate = PilotTask::create([
                'site_id' => $task->site_id,
                'type' => 'security_update',
                'security_audit_id' => $task->security_audit_id ?? $blocked->firstOrFail()->security_audit_id,
                'state' => PilotTaskState::EnvironmentBuilding,
            ]);
            $separate->findings()->sync($ids);
            $task->findings()->detach($ids);
            if (in_array($task->security_finding_id, $ids, true)) {
                $task->update(['security_finding_id' => null]);
            }
            $separate->transitionTo(PilotTaskState::EnvironmentBuilding, "Separated from run #{$task->id}, which carries on with the updates that worked.");
            $separate->transitionTo(PilotTaskState::NeedsReview, $reason, ['awaiting_release' => $awaitingRelease]);
            $task->events()->create([
                'site_id' => $task->site_id,
                'type' => 'advisories_separated',
                'status' => $task->state->value,
                'message' => "Lifna could not fix {$packages}, so it carried on with the other updates. Run #{$separate->id} says what is blocking {$packages}.",
            ]);

            return $separate;
        });

        $user = $task->site?->user;
        if ($user instanceof User) {
            $user->notify(new PilotSecurityNeedsReviewNotification($separate));
            $separate->update(['notified_at' => now()]);
        }

        return $task->refresh()->advisoryFindings();
    }

    private function handledByAnotherRun(PilotTask $task, SecurityFinding $finding): bool
    {
        return PilotTask::query()
            ->where('site_id', $task->site_id)
            ->whereKeyNot($task->id)
            ->where('type', 'security_update')
            ->whereNotIn('state', [PilotTaskState::Cancelled, PilotTaskState::Superseded, PilotTaskState::Resolved])
            ->where(fn ($query) => $query->where('security_finding_id', $finding->id)
                ->orWhereHas('findings', fn ($query) => $query->whereKey($finding->id)))
            ->exists();
    }

    /** @return array{installed: string, latest: string, latest_known: bool, installed_major: int, latest_major: int}|null */
    private function installedAndLatest(string $package, SiteProvisioningService $provisioner, Environment $environment): ?array
    {
        $show = $provisioner->runBuildCommand($environment, 'composer show ' . escapeshellarg($package) . ' --latest --format=json --no-interaction');
        $data = json_decode(is_scalar($show['output'] ?? null) ? (string) $show['output'] : '', true);
        $installed = is_array($data) && is_array($data['versions'] ?? null) && is_string($data['versions'][0] ?? null) ? ltrim($data['versions'][0], 'v') : null;
        $latest = is_array($data) && is_string($data['latest'] ?? null) ? ltrim($data['latest'], 'v') : null;
        if ($installed === null) {
            return null;
        }
        $installedMajor = strtok($installed, '.');
        $latestMajor = $latest !== null ? strtok($latest, '.') : false;
        if (! is_numeric($installedMajor)) {
            return null;
        }

        return [
            'installed' => $installed,
            'latest' => $latest ?? $installed,
            'latest_known' => $latest !== null,
            'installed_major' => (int) $installedMajor,
            'latest_major' => is_numeric($latestMajor) ? (int) $latestMajor : (int) $installedMajor,
        ];
    }

    private function isRootRequirement(string $package, SiteProvisioningService $provisioner, Environment $environment): bool
    {
        $json = $this->rootComposerJson($provisioner, $environment);

        return (is_array($json['require'] ?? null) && array_key_exists($package, $json['require']))
            || (is_array($json['require-dev'] ?? null) && array_key_exists($package, $json['require-dev']));
    }

    /** @return array<mixed> */
    private function rootComposerJson(SiteProvisioningService $provisioner, Environment $environment): array
    {
        $file = $provisioner->runBuildCommand($environment, 'cat composer.json');
        $json = json_decode(is_scalar($file['output'] ?? null) ? (string) $file['output'] : '', true);

        return is_array($json) ? $json : [];
    }

    /** @return list<string> */
    private function dependentsOf(string $package, SiteProvisioningService $provisioner, Environment $environment): array
    {
        $result = $provisioner->runBuildCommand($environment, 'composer depends ' . escapeshellarg($package) . ' --no-interaction');
        if (! ($result['success'] ?? false)) {
            return [];
        }
        $root = $this->rootComposerJson($provisioner, $environment)['name'] ?? null;
        preg_match_all('/^\s*([a-z0-9_.-]+\/[a-z0-9_.-]+)\s+\S+\s+requires\b/mi', is_scalar($result['output'] ?? null) ? (string) $result['output'] : '', $matches);

        return array_values(array_unique(array_filter(
            $matches[1],
            fn (string $name): bool => $name !== $root && $name !== $package && ! str_starts_with($name, 'drupal/core'),
        )));
    }

    /**
     * @param  list<string>  $packages
     * @return array<string, string>
     */
    private function installedVersions(array $packages, SiteProvisioningService $provisioner, Environment $environment): array
    {
        $versions = [];
        foreach ($packages as $package) {
            $installed = $this->installedAndLatest($package, $provisioner, $environment)['installed'] ?? null;
            if ($installed !== null) {
                $versions[$package] = $installed;
            }
        }

        return $versions;
    }

    /** @return array<mixed>|null */
    private function auditReport(SiteProvisioningService $provisioner, Environment $environment): ?array
    {
        $audit = $provisioner->runComposerAudit($environment);
        $report = json_decode(is_scalar($audit['output'] ?? null) ? (string) $audit['output'] : '', true);

        return ($audit['success'] ?? false) && is_array($report) ? app(AdvisoryExceptions::class)->forEnvironment($report, $provisioner, $environment) : null;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, SecurityFinding>  $findings  the advisories of one package
     * @return array{reason: string, awaiting_release: bool} awaiting_release when nobody can fix it until someone publishes a release
     */
    private function blockedUpdate(\Illuminate\Support\Collection $findings, SiteProvisioningService $provisioner, Environment $environment): array
    {
        $finding = $findings->firstOrFail();
        $package = $finding->package;
        $reason = 'Composer audit still reports ' . ($findings->count() === 1 ? $finding->advisory_id : $findings->count() . ' advisories') . " for {$package}";
        $versions = $this->installedAndLatest($package, $provisioner, $environment);
        if ($versions === null) {
            return ['reason' => "{$reason}. A version constraint may be blocking the fixed release.", 'awaiting_release' => false];
        }
        $reason .= " after updating to {$versions['installed']}.";

        $fixed = $this->fixedReleases($findings, $versions, $provisioner, $environment);
        if (($fixed === null || $fixed === []) && $versions['latest_major'] > $versions['installed_major']) {
            return ['reason' => $reason . (str_starts_with((string) $package, 'drupal/core')
                ? " The fix appears to need a major upgrade to Drupal {$versions['latest_major']}.x (latest is {$versions['latest']}), which Lifna does not do by itself. The upgrade guide in Help and support has the steps."
                : " This is the newest release composer.json allows, and the fix appears to need a major upgrade (latest is {$versions['latest']}). Upgrade {$package} to {$versions['latest_major']}.x by hand."), 'awaiting_release' => false];
        }
        if ($fixed === [] || ($fixed === null && $versions['latest_known'] && $versions['latest'] === $versions['installed'])) {
            return ['reason' => "{$reason} No fixed version has been released yet, so there is nothing to do for now. Rerun this once one is.", 'awaiting_release' => true];
        }

        $blocker = $this->constraintBlocking($package, $fixed[0] ?? "{$versions['installed_major']}.99999.0", $provisioner, $environment);
        if ($blocker === null) {
            return ['reason' => "{$reason} A version constraint may be blocking the fixed release.", 'awaiting_release' => false];
        }

        $reason .= ' ' . ($blocker['root'] ? 'composer.json' : "{$blocker['package']} {$blocker['version']}") . " only allows {$blocker['constraint']}" . ($fixed === null ? '.' : ", but the fix starts at {$fixed[0]}.");
        if ($blocker['root']) {
            return ['reason' => "{$reason} Change that constraint, then rerun this.", 'awaiting_release' => false];
        }
        $allowing = $fixed === null ? null : $this->releaseAllowing($blocker, $package, $fixed, $provisioner, $environment);
        if ($allowing === null) {
            return ['reason' => "{$reason} Once {$blocker['package']} has a release that allows the fix, update it, then rerun this.", 'awaiting_release' => false];
        }
        if ($allowing === '') {
            return ['reason' => "{$reason} No newer {$blocker['package']} release allows that yet, so there is nothing to do for now. Once one does, update it, then rerun this.", 'awaiting_release' => true];
        }

        return ['reason' => "{$reason} {$blocker['package']} {$allowing} allows it, so update to that, then rerun this.", 'awaiting_release' => false];
    }

    /**
     * Releases of the installed major that none of the advisories cover, oldest first. Null when that cannot be worked out.
     *
     * @param  \Illuminate\Support\Collection<int, SecurityFinding>  $findings
     * @param  array{installed: string, installed_major: int}  $versions
     * @return list<string>|null
     */
    private function fixedReleases(\Illuminate\Support\Collection $findings, array $versions, SiteProvisioningService $provisioner, Environment $environment): ?array
    {
        $affected = $findings->pluck('affected_versions');
        $newer = $this->newerReleases($findings->firstOrFail()->package, $versions['installed'], $provisioner, $environment);
        if ($newer === null || $affected->contains(fn (?string $range): bool => blank($range))) {
            return null;
        }

        try {
            return array_values(array_filter($newer, fn (string $version): bool => $affected->every(fn (?string $range): bool => ! Semver::satisfies($version, (string) $range))));
        } catch (\UnexpectedValueException) {
            return null;
        }
    }

    /**
     * Stable releases after the installed one in the same major, oldest first. Null when Composer could not list them.
     *
     * @return list<string>|null
     */
    private function newerReleases(string $package, string $installed, SiteProvisioningService $provisioner, Environment $environment): ?array
    {
        $show = $provisioner->runBuildCommand($environment, 'composer show ' . escapeshellarg($package) . ' --all --format=json --no-interaction');
        $data = json_decode(is_scalar($show['output'] ?? null) ? (string) $show['output'] : '', true);
        $versions = is_array($data) && is_array($data['versions'] ?? null) ? array_filter($data['versions'], is_string(...)) : [];
        $installed = ltrim($installed, 'v');
        $stable = array_filter(array_map(fn (string $version): string => ltrim($version, 'v'), $versions), fn (string $version): bool => preg_match('/^\d+(\.\d+)+$/', $version) === 1);
        // Without the installed release in it, this is not the full list.
        if (! in_array($installed, $stable, true)) {
            Log::warning('Could not list the releases of a blocked package', ['environment_id' => $environment->id, 'package' => $package, 'output' => substr(is_scalar($show['output'] ?? null) ? (string) $show['output'] : '', 0, 1000)]);

            return null;
        }
        $newer = array_filter($stable, fn (string $version): bool => version_compare($version, $installed, '>') && (int) $version === (int) $installed);

        return array_values(array_filter(Semver::sort($newer), is_string(...)));
    }

    /**
     * The release of the blocking package to update to, an empty string when none allows the fix, or null when unknown.
     *
     * @param  array{package: string, version: string, constraint: string, root: bool}  $blocker
     * @param  non-empty-list<string>  $fixed
     */
    private function releaseAllowing(array $blocker, string $package, array $fixed, SiteProvisioningService $provisioner, Environment $environment): ?string
    {
        $newer = $this->newerReleases($blocker['package'], $blocker['version'], $provisioner, $environment);
        if ($newer === null) {
            return null;
        }

        // Each release is another Composer call, so only look at the newest of this minor and of the major.
        $minor = implode('.', array_slice(explode('.', ltrim($blocker['version'], 'v')), 0, 2)) . '.';
        $sameMinor = array_filter($newer, fn (string $version): bool => str_starts_with($version, $minor));
        foreach (array_unique(array_filter([end($sameMinor), end($newer)])) as $version) {
            $show = $provisioner->runBuildCommand($environment, 'composer show ' . escapeshellarg($blocker['package']) . ' ' . escapeshellarg($version) . ' --all --format=json --no-interaction');
            $data = json_decode(is_scalar($show['output'] ?? null) ? (string) $show['output'] : '', true);
            if (! is_array($data) || ! isset($data['versions'])) {
                return null;
            }
            $constraint = is_array($data['requires'] ?? null) ? $data['requires'][$package] ?? '*' : '*';
            if (is_string($constraint) && Semver::satisfiedBy($fixed, $constraint) !== []) {
                return $version;
            }
        }

        return '';
    }

    /** @return array{package: string, version: string, constraint: string, root: bool}|null */
    private function constraintBlocking(string $package, string $version, SiteProvisioningService $provisioner, Environment $environment): ?array
    {
        // Prints only the entries about this package: log redaction breaks the JSON of a whole file that lists drupal/token.
        $php = '$lock = json_decode(file_get_contents("composer.lock"), true); $root = json_decode(file_get_contents("composer.json"), true); $found = []; '
            . 'foreach ([...($lock["packages"] ?? []), ...($lock["packages-dev"] ?? []), ["name" => "", "version" => "", "require" => ($root["require"] ?? []) + ($root["require-dev"] ?? [])]] as $item) { '
            . 'if (isset($item["require"][$argv[1]])) { $found[] = [$item["name"], $item["version"], $item["require"][$argv[1]]]; } } echo json_encode($found);';
        $result = $provisioner->runBuildCommand($environment, 'php -r ' . escapeshellarg($php) . ' -- ' . escapeshellarg($package));
        $output = is_scalar($result['output'] ?? null) ? (string) $result['output'] : '';
        $requirements = json_decode($output, true);

        $blockers = [];
        foreach (is_array($requirements) ? $requirements : [] as $requirement) {
            if (! is_array($requirement)) {
                continue;
            }
            if (count(array_filter($requirement, is_string(...))) !== 3) {
                continue;
            }
            [$name, $installed, $constraint] = array_values(array_filter($requirement, is_string(...)));
            try {
                if (! Semver::satisfies($version, $constraint)) {
                    $blockers[] = ['package' => $name, 'version' => $installed, 'constraint' => $constraint, 'root' => $name === ''];
                }
            } catch (\UnexpectedValueException) {
                // A branch alias or commit pin says nothing about releases.
            }
        }
        if ($blockers === []) {
            Log::warning('Could not name what blocks a security fix', ['environment_id' => $environment->id, 'package' => $package, 'version' => $version, 'output' => substr($output, 0, 1000)]);
        }

        // composer.json comes last, because changing it is no use while another package still holds the version back.
        return $blockers[0] ?? null;
    }

    /** @param list<array{name: string, status: string, conclusion: string|null, required: bool, url: string|null}> $checks */
    private function hasPendingChecks(array $checks): bool
    {
        foreach ($checks as $check) {
            if ($check['status'] !== 'completed') {
                return true;
            }
        }

        return false;
    }

    /** @param list<array{name: string, status: string, conclusion: string|null, required: bool, url: string|null}> $checks */
    private function hasFailedRequiredChecks(array $checks): bool
    {
        foreach ($checks as $check) {
            if ($check['required'] && $check['status'] === 'completed' && ! $this->checkPassed($check)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $result */
    private function assertSuccessful(array $result, string $step): void
    {
        if (! ($result['success'] ?? false)) {
            $output = $result['output'] ?? '';
            $this->assertPatchesApply(is_scalar($output) ? (string) $output : '');
            throw new RuntimeException("{$step} failed: " . substr(is_scalar($output) ? (string) $output : '', 0, 2000));
        }
    }

    /**
     * A composer-patches failure means the site no longer builds from its own composer
     * files (usually a patch URL whose content changed upstream). Retrying cannot fix it,
     * and Pilot must not drop a patch the site relies on.
     */
    private function assertPatchesApply(string $output): void
    {
        if (preg_match('/Cannot apply patch\s+(.+?)\s*\((https?:\/\/[^)]+)\)/s', $output, $match) !== 1) {
            return;
        }

        $url = (string) preg_replace('/\s+/', '', $match[2]);
        throw new PilotNeedsReviewException("Composer could not apply the patch \"{$match[1]}\" from {$url}, so the site does not build from its own composer files. Production would fail the same way on its next build. Pin the patch (for example, commit the .diff to the repository) or remove it, then rerun the update.");
    }
}
