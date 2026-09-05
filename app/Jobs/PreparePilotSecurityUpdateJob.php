<?php

namespace App\Jobs;

use App\Enums\PilotTaskState;
use App\Models\Environment;
use App\Models\PilotTask;
use App\Models\PilotValidationResult;
use App\Models\SecurityFinding;
use App\Models\Site;
use App\Models\User;
use App\Notifications\PilotSecurityNeedsReviewNotification;
use App\Notifications\PilotSecurityReadyNotification;
use App\Services\Repositories\RepositoryProvider;
use App\Services\Repositories\RepositoryProviderFactory;
use App\Services\SiteProvisioningService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class PreparePilotSecurityUpdateJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 1800;

    public function __construct(public readonly int $taskId) {}

    public function uniqueId(): string
    {
        return "pilot-security-task:{$this->taskId}";
    }

    public function handle(RepositoryProviderFactory $providers, SiteProvisioningService $provisioner): void
    {
        $task = PilotTask::query()->with(['site.productionEnvironment', 'finding', 'environment'])->findOrFail($this->taskId);
        $site = $task->site;
        $finding = $task->finding;
        $branch = $task->branch;
        if (! $site instanceof Site || ! $finding instanceof SecurityFinding || ! is_string($branch) || blank($branch)) {
            throw new RuntimeException('Pilot security task is missing its site, finding or branch.');
        }

        if (! $site->pilot_security_updates_enabled || in_array($task->state, [PilotTaskState::ReadyForReview, PilotTaskState::Resolved, PilotTaskState::Cancelled], true)) {
            return;
        }

        try {
            $provider = $providers->for($site);
            $task->update(['provider' => $provider->name(), 'repository' => $site->git_remote_url ?: $site->git_repo_path]);
            if (in_array($task->state, [PilotTaskState::Detected, PilotTaskState::Failed], true)) {
                $task->transitionTo(PilotTaskState::Planning, 'Pilot selected a targeted Composer update.');
            }
            if ($task->state === PilotTaskState::Planning) {
                $provider->createBranch($site, $branch, $site->git_default_branch ?: 'main');
                $task->transitionTo(PilotTaskState::BranchCreated, 'Pilot security branch created.', ['branch' => $branch]);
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
                    'php_version' => $site->php_version,
                    'source_environment_id' => $sourceEnvironment instanceof Environment ? $sourceEnvironment->id : null,
                ]);
                if (! $environment instanceof Environment) {
                    throw new RuntimeException('Pilot security environment could not be recorded.');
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
                $update = $provisioner->runComposerUpdate($environment, $this->updatePackages($finding->package));
                $this->validation($task, 'composer_update', $update);
                $this->assertSuccessful($update, 'Targeted Composer update');
                $this->recordUpdatedVersion($finding, $provisioner, $environment);
                $provisioner->runGitCommand($environment, ['config', 'user.name', 'Lifna Pilot']);
                $provisioner->runGitCommand($environment, ['config', 'user.email', 'pilot@lifna.io']);
                $provisioner->runGitCommand($environment, ['add', 'composer.json', 'composer.lock']);
                $commit = $provisioner->runGitCommand($environment, ['commit', '-m', "Pilot | Security update for {$finding->package} ({$finding->advisory_id})"]);
                if (! $commit['success'] && ! str_contains((string) $commit['output'], 'nothing to commit')) {
                    $this->assertSuccessful($commit, 'Git commit');
                }
                $this->assertSuccessful($provisioner->runGitCommand($environment, ['push', 'origin', $branch]), 'Git push');
                $sha = $provisioner->runGitCommand($environment, ['rev-parse', 'HEAD']);
                $task->update(['commit_sha' => $sha['success'] ? trim((string) $sha['output']) : null]);
                $task->transitionTo(PilotTaskState::Testing, 'Pilot validation started.');
            }

            if ($task->state === PilotTaskState::Testing) {
                foreach ([
                    'composer_validate' => 'composer validate --no-check-publish --no-interaction',
                    'drupal_bootstrap' => 'vendor/bin/drush status --fields=bootstrap --format=json',
                    'database_updates' => 'vendor/bin/drush updatedb:status --format=json',
                ] as $type => $command) {
                    $result = $provisioner->runBuildCommand($environment, $command);
                    $this->validation($task, $type, $result);
                    $this->assertSuccessful($result, str($type)->headline());
                }
                $audit = $provisioner->runBuildCommand($environment, 'composer audit --format=json --no-interaction');
                $this->validation($task, 'composer_audit_resolved', $audit);
                $this->assertComposerAuditResolved($audit, $finding->package, $finding->advisory_id);
                $health = $provisioner->runHealthCheck($environment);
                $healthResult = ['success' => $health['success'], 'output' => $health['message'], 'exit_code' => $health['success'] ? 0 : 1];
                $this->validation($task, 'smoke_test', $healthResult);
                $this->assertSuccessful($healthResult, 'Smoke test');

                $checks = $provider->checks($task->refresh());
                foreach ($checks as $check) {
                    PilotValidationResult::updateOrCreate(
                        ['pilot_task_id' => $task->id, 'type' => 'repository_ci', 'name' => $check['name']],
                        ['status' => $check['status'] === 'completed' ? ($check['conclusion'] === 'success' ? 'passed' : 'failed') : 'pending', 'required' => $check['required'], 'reference_url' => $check['url']],
                    );
                }
                if ($this->hasPendingChecks($checks)) {
                    $task->update(['ci_status' => 'pending']);
                    $task->transitionTo(PilotTaskState::CiPending, 'Required repository CI is pending.');

                    return;
                }
                if ($this->hasFailedRequiredChecks($checks)) {
                    throw new RuntimeException('Required repository CI failed.');
                }
                $task->update(['ci_status' => $checks === [] ? 'not_configured' : 'passed']);
                $this->ready($task, $provider);
            }

            if ($task->state === PilotTaskState::CiPending) {
                $checks = $provider->checks($task);
                if ($checks === [] || $this->hasPendingChecks($checks)) {
                    $this->release(60);

                    return;
                }
                if ($this->hasFailedRequiredChecks($checks)) {
                    throw new RuntimeException('Required repository CI failed.');
                }
                $task->update(['ci_status' => 'passed']);
                $this->ready($task, $provider);
            }
        } catch (\Throwable $exception) {
            $task->refresh();
            $attempts = min(PilotTask::MAX_REPAIR_ATTEMPTS, $task->repair_attempts + 1);
            $task->update(['repair_attempts' => $attempts]);
            $state = $attempts >= PilotTask::MAX_REPAIR_ATTEMPTS ? PilotTaskState::NeedsReview : PilotTaskState::Failed;
            $task->transitionTo($state, $exception->getMessage(), ['repair_attempts' => $attempts]);
            Log::error('Pilot security preparation failed', ['task_id' => $task->id, 'state' => $state->value, 'error' => $exception->getMessage()]);
            $user = $site->user;
            if ($state === PilotTaskState::NeedsReview && ! $task->notified_at && $user instanceof User) {
                $user->notify(new PilotSecurityNeedsReviewNotification($task));
                $task->update(['notified_at' => now()]);
            }
            if ($state === PilotTaskState::Failed) {
                throw $exception;
            }
        }
    }

    private function ready(PilotTask $task, RepositoryProvider $provider): void
    {
        $review = $provider->openReview($task);
        if ($review) {
            $task->update(['pull_request_number' => $review['number'], 'pull_request_url' => $review['url']]);
        }
        $task->transitionTo(PilotTaskState::ReadyForReview, 'Security update passed validation and is ready for review.');
        $site = $task->site;
        $user = $site instanceof Site ? $site->user : null;
        if (! $task->notified_at && $user instanceof User) {
            $user->notify(new PilotSecurityReadyNotification($task));
            $task->update(['notified_at' => now()]);
        }
    }

    /** @return list<string> */
    private function updatePackages(string $package): array
    {
        return $package === 'drupal/core-recommended'
            ? [$package, 'drupal/core-composer-scaffold', 'drupal/core-project-message']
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
    private function assertComposerAuditResolved(array $result, string $package, string $advisoryId): void
    {
        $rawOutput = $result['output'] ?? '';
        $output = is_scalar($rawOutput) ? (string) $rawOutput : '';
        $data = json_decode($output, true);
        if (! is_array($data)) {
            $this->assertSuccessful($result, 'Composer audit');

            return;
        }

        $packageAdvisories = is_array($data['advisories'] ?? null) && is_array($data['advisories'][$package] ?? null)
            ? $data['advisories'][$package]
            : [];
        $stillAffected = false;
        foreach ($packageAdvisories as $key => $advisory) {
            if (is_array($advisory) && ($advisory['advisoryId'] ?? $advisory['advisory_id'] ?? (string) $key) === $advisoryId) {
                $stillAffected = true;
                break;
            }
        }

        if ($stillAffected) {
            throw new RuntimeException("Composer audit still reports {$advisoryId} for {$package}.");
        }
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
            if ($check['required'] && $check['conclusion'] !== 'success') {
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
            throw new RuntimeException("{$step} failed: " . substr(is_scalar($output) ? (string) $output : '', 0, 2000));
        }
    }
}
