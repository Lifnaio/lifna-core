<?php

namespace App\Services;

use App\Enums\PilotTaskState;
use App\Jobs\DiscardPilotEnvironmentJob;
use App\Models\Environment;
use App\Models\PilotTask;
use App\Models\SecurityFinding;
use App\Models\Site;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class PilotReconciliationService
{
    public function __construct(private readonly GitHubService $github, private readonly PilotLockAuditor $auditor, private readonly PilotEnvironmentService $environments, private readonly ActionRecorder $recorder, private readonly JavaScriptAuditService $javascript, private readonly JavaScriptLockfileParser $lockfiles, private readonly PilotSecurityService $security) {}

    public function reconcile(Site $site): void
    {
        $tasks = $site->pilotTasks()->where('type', 'security_update')
            ->whereNotIn('state', [PilotTaskState::Cancelled->value, PilotTaskState::Resolved->value, PilotTaskState::Superseded->value])->get();
        if ($tasks->isEmpty()) {
            return;
        }
        $sha = $this->github->defaultBranchCommit($site);
        // Composer runs go first, so an npm registry outage never holds them up.
        $composerTasks = $tasks->reject(fn (PilotTask $task): bool => $task->fixesJavaScript());
        $javascriptTasks = $tasks->filter(fn (PilotTask $task): bool => $task->fixesJavaScript());
        $composerAdvisories = $composerTasks->isEmpty() ? [] : $this->auditor->audit($this->github->composerLockAtCommit($site, $sha));
        foreach ($composerTasks->concat($javascriptTasks) as $task) {
            $lock = Cache::lock('pilot-preparation:' . $task->id, 1860);
            if (! $lock->get()) {
                throw new RuntimeException('Security update run is busy; reconciliation will retry.');
            }
            try {
                $task->refresh();
                if (in_array($task->state, [PilotTaskState::Cancelled, PilotTaskState::Resolved, PilotTaskState::Superseded], true)) {
                    continue;
                }
                $findings = $task->advisoryFindings();
                if ($findings->isEmpty()) {
                    continue;
                }
                $remaining = $task->fixesJavaScript() ? $this->javascriptAdvisories($site, $sha, $findings) : $composerAdvisories;
                if ($remaining === null) {
                    continue;
                }
                foreach ($findings as $finding) {
                    foreach ($remaining as $advisory) {
                        if ($advisory['package'] === $finding->package && ($advisory['advisory_id'] === $finding->advisory_id || ($finding->cve && $advisory['cve'] === $finding->cve))) {
                            continue 3;
                        }
                    }
                }
                // Out-of-order webhook deliveries must never close a PR against an old revision.
                if ($this->github->defaultBranchCommit($site) !== $sha) {
                    throw new RuntimeException('Default branch changed during audit; reconciliation will retry.');
                }
                $this->resolve($task, $sha);
            } finally {
                $lock->release();
            }
            // Only reached when the task was resolved (every skip above `continue`s); dispatched after the lock is released because the discard job needs it.
            if ($task->environment_id !== null) {
                DiscardPilotEnvironmentJob::dispatch($task->id, 'Temporary security environment deleted now that the update is on the default branch.')->onQueue('provisioning');
            }
        }
    }

    /**
     * Null when a lockfile is missing or unreadable: that proves nothing about the fix, so the run stays open.
     *
     * @param  Collection<int, SecurityFinding>  $findings
     * @return list<array{package: string, advisory_id: string, cve: null}>|null
     */
    private function javascriptAdvisories(Site $site, string $sha, Collection $findings): ?array
    {
        $contents = [];
        foreach ($findings as $finding) {
            $paths = $finding->lockfilePaths();
            if ($paths === []) {
                return null;
            }
            foreach ($paths as $path) {
                $lockfile = $contents[$path] ?? $this->github->fileAtCommit($site, $path, $sha);
                if ($lockfile === null || $this->lockfiles->packages($path, $lockfile) === []) {
                    return null;
                }
                $contents[$path] = $lockfile;
            }
        }

        return array_map(
            fn (array $advisory): array => ['package' => $advisory['package'], 'advisory_id' => 'npm-' . $advisory['advisory_id'], 'cve' => null],
            $this->javascript->audit($contents)['advisories'],
        );
    }

    private function resolve(PilotTask $task, string $sha): void
    {
        $environment = $task->environment;
        if ($environment instanceof Environment && ($environment->type !== 'update' || $environment->site_id !== $task->site_id || $environment->branch !== $task->branch)) {
            throw new RuntimeException('Security update environment does not match the recorded task.');
        }
        $action = $this->recorder->start('restart', $task->site, $environment, null, 'Reconcile security update with the default branch');
        try {
            if ($environment instanceof Environment) {
                $environment->update(['deploy_mode' => 'manual']);
                $this->environments->pause($environment);
            }
            $this->github->closeSecurityPullRequest($task);
            $task->transitionTo($task->state === PilotTaskState::ReadyForReview ? PilotTaskState::Resolved : PilotTaskState::Superseded, 'All run advisories resolved on default branch commit ' . $sha . '.');
            $this->security->markAwaitingDeploy($task);
            $task->events()->create([
                'site_id' => $task->site_id,
                'type' => 'resolved_on_default_branch',
                'status' => 'complete',
                'message' => 'All run advisories resolved on default branch commit ' . $sha . '. PR closed and preview stopped; it is deleted next.',
            ]);
            $action->succeed('Security update resolved on the default branch.');
        } catch (\Throwable $exception) {
            $action->fail($exception->getMessage());
            throw $exception;
        }
    }
}
