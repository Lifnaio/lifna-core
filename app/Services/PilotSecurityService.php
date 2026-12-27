<?php

namespace App\Services;

use App\Enums\PilotTaskState;
use App\Jobs\DiscardPilotEnvironmentJob;
use App\Jobs\PreparePilotSecurityUpdateJob;
use App\Jobs\ReconcilePilotUpdatesJob;
use App\Jobs\SecurityUpdateCheckJob;
use App\Models\Environment;
use App\Models\PilotEvent;
use App\Models\PilotTask;
use App\Models\PodJob;
use App\Models\SecurityAudit;
use App\Models\SecurityFinding;
use App\Models\Site;
use App\Models\User;
use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class PilotSecurityService
{
    public function __construct(private readonly ComposerAuditParser $parser) {}

    /**
     * @param  array<string, mixed>|string  $result
     * @param  list<array{package: string, advisory_id: string, cve: string|null}>|null  $defaultBranchAdvisories  null when the default branch could not be audited
     */
    public function recordAudit(Site $site, ?string $commitSha, string|array $result, ?array $defaultBranchAdvisories = null): SecurityAudit
    {
        $audit = $site->securityAudits()->create([
            'commit_sha' => $commitSha,
            'status' => 'running',
            'started_at' => now(),
        ]);
        $this->event($site, null, 'audit_started', 'running', 'Composer security audit started.', ['commit_sha' => $commitSha]);

        try {
            $findings = $this->parser->parse($result);
            $summary = [];
            DB::transaction(function () use ($audit, $site, $findings, $result, $defaultBranchAdvisories, &$summary): void {
                Site::whereKey($site->id)->lockForUpdate()->firstOrFail();
                $covered = [];
                $uncovered = [];
                $awaitingDeploy = [];
                $reported = [];
                foreach ($findings as $data) {
                    $finding = SecurityFinding::firstOrCreate([
                        'site_id' => $site->id,
                        'package' => $data['package'],
                        'advisory_id' => $data['advisory_id'],
                        'installed_version' => $data['installed_version'] ?? '',
                    ], [
                        ...$data,
                        'security_audit_id' => $audit->id,
                        'status' => 'actionable',
                        'detected_at' => now(),
                    ]);
                    assert($finding instanceof SecurityFinding);
                    $reported[] = $finding->id;

                    $coveringTask = $this->coveringTask($site, $finding);
                    if ($coveringTask instanceof PilotTask) {
                        $covered[$coveringTask->id] ??= ['task' => $coveringTask, 'findings' => []];
                        $covered[$coveringTask->id]['findings'][] = $finding;

                        continue;
                    }
                    if ($defaultBranchAdvisories !== null && ! $this->advisoryPresent($finding, $defaultBranchAdvisories)) {
                        $awaitingDeploy[] = $finding;

                        continue;
                    }
                    $uncovered[$finding->id] = $finding;
                }

                $this->syncFindingStatuses($site, SecurityFinding::ECOSYSTEM_COMPOSER, $reported, array_map(fn (SecurityFinding $finding): int => $finding->id, $awaitingDeploy));

                foreach ($covered as ['task' => $coveringTask, 'findings' => $coveredFindings]) {
                    $count = count($coveredFindings);
                    $summary[] = $count . ' already in run #' . $coveringTask->id;
                    $this->event($site, $coveringTask, 'advisories_already_covered', 'covered', 'A new audit found ' . $count . ' ' . Str::plural('advisory', $count) . ' that this run already covers.', [
                        'advisories' => collect($coveredFindings)->pluck('advisory_id')->values()->all(),
                    ]);
                }

                if ($awaitingDeploy !== []) {
                    $summary[] = count($awaitingDeploy) . ' fixed on the default branch awaiting deploy';
                    $packages = collect($awaitingDeploy)->pluck('package')->unique()->implode(', ');
                    $this->event($site, null, 'fixed_on_default_branch', 'awaiting_deploy', "Security fix for {$packages} is already on the default branch. Deploy production to apply it.", [
                        'advisories' => collect($awaitingDeploy)->pluck('advisory_id')->values()->all(),
                    ]);
                }

                if ($uncovered !== []) {
                    $task = PilotTask::create([
                        'site_id' => $site->id,
                        'type' => 'security_update',
                        'security_audit_id' => $audit->id,
                        'state' => PilotTaskState::Detected,
                        'branch' => 'pilot/security/run-' . $audit->id,
                    ]);
                    $task->findings()->sync(array_keys($uncovered));
                    $summary[] = count($uncovered) . ' in new run #' . $task->id;
                    foreach ($uncovered as $finding) {
                        $this->event($site, $task, 'advisory_detected', 'detected', "Security advisory detected for {$finding->package}.");
                    }
                    PreparePilotSecurityUpdateJob::dispatch($task->id)->onQueue('security-updates')->afterCommit();
                }

                $audit->update([
                    'status' => $findings === [] ? 'secure' : 'findings_detected',
                    'result' => is_array($result) ? $result : json_decode($result, true),
                    'completed_at' => now(),
                ]);
            });
            assert($audit instanceof SecurityAudit);
            $message = $findings === []
                ? 'Composer security audit completed: no known vulnerabilities.'
                : 'Composer security audit completed: ' . count($findings) . ' ' . Str::plural('advisory', count($findings)) . ' (' . implode(', ', $summary) . ').';
            $this->event($site, null, 'audit_completed', $audit->status, $message, ['findings' => count($findings)]);
            Log::info('Pilot security audit completed', ['site_id' => $site->id, 'audit_id' => $audit->id, 'findings' => count($findings)]);
        } catch (\Throwable $exception) {
            $audit->update(['status' => 'failed', 'failure' => $exception->getMessage(), 'completed_at' => now()]);
            $this->event($site, null, 'audit_failed', 'failed', 'Composer security audit failed.', ['reason' => $exception->getMessage()]);
            Log::error('Pilot security audit failed', ['site_id' => $site->id, 'audit_id' => $audit->id, 'error' => $exception->getMessage()]);
        }

        $audit = $audit->refresh();
        assert($audit instanceof SecurityAudit);

        return $audit;
    }

    /**
     * JavaScript advisories get their own runs, separate from Composer ones, because the fix
     * (npm audit fix, yarn up) and what it changes (lockfiles under themes and modules) differ.
     *
     * @param  list<array{package: string, version: string, advisory_id: string, title: string, severity: string, vulnerable_versions: string, url: string|null, lockfiles: list<string>}>  $advisories
     */
    public function recordJavaScriptFindings(Site $site, SecurityAudit $audit, array $advisories): ?PilotTask
    {
        return DB::transaction(function () use ($site, $audit, $advisories): ?PilotTask {
            Site::whereKey($site->id)->lockForUpdate()->firstOrFail();
            $uncovered = [];
            $reported = [];
            foreach ($advisories as $advisory) {
                $finding = SecurityFinding::firstOrCreate([
                    'site_id' => $site->id,
                    'package' => $advisory['package'],
                    'advisory_id' => 'npm-' . $advisory['advisory_id'],
                    'installed_version' => $advisory['version'],
                ], [
                    'ecosystem' => SecurityFinding::ECOSYSTEM_NPM,
                    'security_audit_id' => $audit->id,
                    'title' => $advisory['title'],
                    'severity' => $advisory['severity'],
                    'affected_versions' => $advisory['vulnerable_versions'],
                    'advisory_url' => $advisory['url'],
                    'status' => 'actionable',
                    'detected_at' => now(),
                ]);
                assert($finding instanceof SecurityFinding);
                $finding->update(['lockfiles' => $advisory['lockfiles']]);
                $reported[] = $finding->id;
                if (! $this->coveringTask($site, $finding) instanceof PilotTask) {
                    $uncovered[$finding->id] = $finding;
                }
            }
            $this->syncFindingStatuses($site, SecurityFinding::ECOSYSTEM_NPM, $reported);
            if ($uncovered === []) {
                return null;
            }

            $task = PilotTask::create([
                'site_id' => $site->id,
                'type' => 'security_update',
                'security_audit_id' => $audit->id,
                'state' => PilotTaskState::Detected,
                'branch' => 'pilot/security/javascript-run-' . $audit->id,
            ]);
            $task->findings()->sync(array_keys($uncovered));
            foreach ($uncovered as $finding) {
                $this->event($site, $task, 'advisory_detected', 'detected', "JavaScript security advisory detected for {$finding->package}.");
            }
            PreparePilotSecurityUpdateJob::dispatch($task->id)->onQueue('security-updates')->afterCommit();

            return $task;
        });
    }

    /**
     * Closes findings recorded before Lifna knew the advisory does not affect this site, then lets
     * reconciliation close any run that was only waiting on them.
     *
     * @param  array<string, mixed>  $reported
     * @param  array<mixed>  $actual
     */
    public function dismissFalsePositives(Site $site, array $reported, array $actual): void
    {
        $key = fn (array $advisory): string => $advisory['package'] . '|' . $advisory['advisory_id'];
        $remaining = array_map($key, $this->parser->parse($actual));
        $dismissed = [];
        foreach ($this->parser->parse($reported) as $advisory) {
            if (in_array($key($advisory), $remaining, true)) {
                continue;
            }
            $closed = $site->securityFindings()->where('package', $advisory['package'])->where('advisory_id', $advisory['advisory_id'])
                ->open()->update(['status' => SecurityFinding::STATUS_RESOLVED]);
            if ($closed > 0) {
                $dismissed[] = $advisory;
            }
        }
        if ($dismissed === []) {
            return;
        }

        foreach ($dismissed as $advisory) {
            $this->event($site, null, 'advisory_not_affected', 'resolved', ($advisory['cve'] ?? $advisory['advisory_id']) . " does not affect the version of {$advisory['package']} on this site, so Lifna closed it.", ['advisory' => $advisory['advisory_id']]);
        }
        if ($site->git_provider === 'github') {
            ReconcilePilotUpdatesJob::dispatch($site->id)->onQueue('security-updates');
        }
    }

    /**
     * Makes the stored findings match what production's audit just reported: anything it no longer
     * reports is resolved, and a finding that came back (after a rollback, say) is open again.
     *
     * @param  array<int, int>  $reported
     * @param  array<int, int>  $awaitingDeploy
     */
    private function syncFindingStatuses(Site $site, string $ecosystem, array $reported, array $awaitingDeploy = []): void
    {
        $findings = fn () => SecurityFinding::query()->where('site_id', $site->id)->where('ecosystem', $ecosystem);

        $findings()->open()->whereKeyNot($reported)->update(['status' => SecurityFinding::STATUS_RESOLVED]);
        $findings()->whereKey(array_diff($reported, $awaitingDeploy))->update(['status' => SecurityFinding::STATUS_ACTIONABLE]);
        $findings()->whereKey($awaitingDeploy)->update(['status' => SecurityFinding::STATUS_AWAITING_DEPLOY]);
    }

    /** The run's fix reached the default branch, so all that is left for its findings is a production deploy. */
    public function markAwaitingDeploy(PilotTask $task): void
    {
        SecurityFinding::query()
            ->whereKey($task->advisoryFindings()->modelKeys())
            ->where('status', SecurityFinding::STATUS_ACTIONABLE)
            ->update(['status' => SecurityFinding::STATUS_AWAITING_DEPLOY]);
    }

    /** Without this, whatever a deploy just fixed stays listed until the nightly audit. */
    public function auditAfterDeploy(Site $site, Environment $environment): void
    {
        if ($environment->type !== 'production' || ! $site->pilot_security_updates_enabled) {
            return;
        }
        // The audit also re-reads the Drupal version, so the end-of-life warning goes once the upgrade is live.
        if ($site->securityFindings()->open()->exists() || app(EndOfLifeService::class)->endedDrupalMajor($site->refresh()) !== null) {
            $this->queueAudit($site, null);
        }
    }

    public function coveringTask(Site $site, SecurityFinding $finding): ?PilotTask
    {
        $task = PilotTask::query()
            ->where('site_id', $site->id)
            ->where('type', 'security_update')
            ->whereNotIn('state', [PilotTaskState::Cancelled, PilotTaskState::Superseded, PilotTaskState::Resolved])
            ->where(function ($query) use ($finding): void {
                $query->where('security_finding_id', $finding->id)
                    ->orWhereHas('findings', fn ($query) => $query->whereKey($finding->id));
            })->latest('id')->first();

        return $task instanceof PilotTask ? $task : null;
    }

    public function queueAudit(Site $site, ?User $user): void
    {
        SecurityUpdateCheckJob::dispatch($site)->onQueue('security-updates');
        $this->event($site, null, 'audit_queued', 'queued', 'Composer security audit queued.', ['user_id' => $user?->id]);
    }

    public function cancel(PilotTask $task, User $user): void
    {
        DB::transaction(function () use ($task, $user): void {
            $task = PilotTask::whereKey($task->id)->lockForUpdate()->firstOrFail();
            abort_unless($task->canBeCancelled(), 409, 'This security update run has already finished.');
            $task->transitionTo(PilotTaskState::Cancelled, "Run cancelled by {$user->name}.", ['user_id' => $user->id]);
        });

        $this->discardEnvironment($task->refresh(), "Temporary security environment deleted after {$user->name} cancelled the run.");
    }

    /** Replaces a stuck run with a fresh one (new branch and preview) for the same advisories. */
    public function rerun(PilotTask $task, User $user): PilotTask
    {
        $replacement = DB::transaction(function () use ($task, $user): PilotTask {
            $site = Site::whereKey($task->site_id)->lockForUpdate()->firstOrFail();
            $task = PilotTask::with(['finding', 'findings'])->whereKey($task->id)->lockForUpdate()->firstOrFail();
            abort_unless($task->canBeRerun(), 409, 'Only failed, stopped or cancelled security update runs can be rerun.');

            $findingIds = $task->advisoryFindings()->modelKeys();
            $coveredElsewhere = PilotTask::query()
                ->where('site_id', $task->site_id)
                ->whereKeyNot($task->id)
                ->whereNotIn('state', [PilotTaskState::Cancelled, PilotTaskState::Superseded, PilotTaskState::Resolved])
                ->where(fn ($query) => $query->whereIn('security_finding_id', $findingIds)
                    ->orWhereHas('findings', fn ($query) => $query->whereKey($findingIds)))
                ->first();
            abort_if($coveredElsewhere instanceof PilotTask, 409, 'These advisories are already being handled by run #' . $coveredElsewhere?->id . '.');

            $replacement = PilotTask::create([
                'site_id' => $task->site_id,
                'type' => 'security_update',
                'security_audit_id' => $task->security_audit_id,
                'state' => PilotTaskState::Detected,
                'branch' => 'pilot/security/rerun-' . $task->id . '-' . now()->format('YmdHis'),
            ]);
            $replacement->findings()->sync($findingIds);

            if ($task->state !== PilotTaskState::Cancelled) {
                $task->transitionTo(PilotTaskState::Superseded, "Replaced by run #{$replacement->id}, rerun by {$user->name}.", ['user_id' => $user->id, 'replacement_id' => $replacement->id]);
            }
            $this->event($site, $replacement, 'task_rerun', 'detected', "Run #{$replacement->id} started by {$user->name} to retry run #{$task->id}.", ['user_id' => $user->id, 'previous_task_id' => $task->id]);
            PreparePilotSecurityUpdateJob::dispatch($replacement->id)->onQueue('security-updates')->afterCommit();

            return $replacement;
        });

        $this->discardEnvironment($task->refresh(), "Temporary security environment deleted; run #{$replacement->id} builds a fresh one.");

        return $replacement;
    }

    /**
     * Carries on a run whose worker is gone. The run records each stage, so the job picks up from the
     * last one. Returns false while the Pod is still busy with the run's last step.
     */
    public function resumeInterrupted(PilotTask $task): bool
    {
        if ($task->environment_id !== null) {
            $jobs = PodJob::where('environment_id', $task->environment_id);
            if ((clone $jobs)->whereIn('status', PodJob::ACTIVE)->exists()) {
                return false;
            }
            $jobs->where('status', 'queued')->get()->each(fn (PodJob $job) => app(PodJobService::class)->cancel($job));
        }

        // Only one clean-up may claim the run, and not if its worker turned out to be alive.
        $claimed = PilotTask::whereKey($task->id)->where('heartbeat_at', $task->getRawOriginal('heartbeat_at'))->update(['heartbeat_at' => null]);
        if ($claimed !== 1 || ! $task->state->isWorking()) {
            return false;
        }
        $site = Site::find($task->site_id);
        if (! $site instanceof Site) {
            return false;
        }

        // The dead worker still holds both locks; without this the run would wait about half an hour.
        $job = new PreparePilotSecurityUpdateJob($task->id);
        Cache::lock(PreparePilotSecurityUpdateJob::lockName($task->id))->forceRelease();
        Cache::lock(UniqueLock::getKey($job))->forceRelease();
        $this->event($site, $task, 'task_resumed', $task->state->value, 'The run was interrupted, most likely because Lifna itself was being updated, and is carrying on.');
        dispatch($job)->onQueue('security-updates');

        return true;
    }

    private function discardEnvironment(PilotTask $task, string $message): void
    {
        if ($task->environment_id === null) {
            return;
        }
        DiscardPilotEnvironmentJob::dispatch($task->id, $message)->onQueue('provisioning');
    }

    /** @param list<array{package: string, advisory_id: string, cve: string|null}> $advisories */
    private function advisoryPresent(SecurityFinding $finding, array $advisories): bool
    {
        foreach ($advisories as $advisory) {
            if ($advisory['package'] === $finding->package && ($advisory['advisory_id'] === $finding->advisory_id || ($finding->cve && $advisory['cve'] === $finding->cve))) {
                return true;
            }
        }

        return false;
    }

    public static function branchName(string $package, string $advisory): string
    {
        return 'pilot/security/' . Str::slug(str_replace('/', '-', $package) . '-' . $advisory);
    }

    public function recordFailure(Site $site, ?string $commitSha, string $failure): SecurityAudit
    {
        $audit = $site->securityAudits()->create([
            'commit_sha' => $commitSha,
            'status' => 'failed',
            'failure' => $failure,
            'started_at' => now(),
            'completed_at' => now(),
        ]);
        $this->event($site, null, 'audit_failed', 'failed', 'Composer security audit failed.', ['reason' => $failure]);
        assert($audit instanceof SecurityAudit);

        return $audit;
    }

    /** @param array<string, mixed> $metadata */
    private function event(Site $site, ?PilotTask $task, string $type, ?string $status, string $message, array $metadata = []): void
    {
        PilotEvent::create([
            'site_id' => $site->id,
            'pilot_task_id' => $task?->id,
            'type' => $type,
            'status' => $status,
            'message' => $message,
            'metadata' => $metadata,
        ]);
    }
}
