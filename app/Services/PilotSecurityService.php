<?php

namespace App\Services;

use App\Enums\PilotTaskState;
use App\Jobs\DiscardPilotEnvironmentJob;
use App\Jobs\PreparePilotSecurityUpdateJob;
use App\Jobs\SecurityUpdateCheckJob;
use App\Models\Environment;
use App\Models\PilotEvent;
use App\Models\PilotTask;
use App\Models\SecurityAudit;
use App\Models\SecurityFinding;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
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

                    $coveringTask = PilotTask::query()
                        ->where('site_id', $site->id)
                        ->where('type', 'security_update')
                        ->whereNotIn('state', [PilotTaskState::Cancelled, PilotTaskState::Superseded, PilotTaskState::Resolved])
                        ->where(function ($query) use ($finding): void {
                            $query->where('security_finding_id', $finding->id)
                                ->orWhereHas('findings', fn ($query) => $query->whereKey($finding->id));
                        })->latest('id')->first();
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

                if ($uncovered !== [] && $this->hostedOnPod($site)) {
                    $summary[] = count($uncovered) . ' to update by hand';
                    $packages = collect($uncovered)->pluck('package')->unique()->implode(', ');
                    $this->event($site, null, 'pilot_unavailable_on_pod', 'needs_review', "Pilot can't prepare updates for sites on Pods yet. Update {$packages} on a branch and deploy it.", [
                        'advisories' => collect($uncovered)->pluck('advisory_id')->values()->all(),
                    ]);
                    $uncovered = [];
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

    public function queueAudit(Site $site, ?User $user): void
    {
        SecurityUpdateCheckJob::dispatch($site)->onQueue('security-updates');
        $this->event($site, null, 'audit_queued', 'queued', 'Composer security audit queued.', ['user_id' => $user?->id]);
    }

    public function cancel(PilotTask $task, User $user): void
    {
        DB::transaction(function () use ($task, $user): void {
            $task = PilotTask::whereKey($task->id)->lockForUpdate()->firstOrFail();
            abort_unless($task->canBeCancelled(), 409, 'This Pilot run has already finished.');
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
            abort_unless($task->canBeRerun(), 409, 'Only failed, stopped or cancelled Pilot runs can be rerun.');
            abort_if($this->hostedOnPod($site), 409, "Pilot can't prepare updates for sites on Pods yet.");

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

    // A run copies production data into a test environment, and Pods can't do that yet.
    private function hostedOnPod(Site $site): bool
    {
        $production = $site->productionEnvironment;
        $server = $production instanceof Environment ? $production->server : null;

        return $server instanceof Server && ! $server->isLocal();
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
