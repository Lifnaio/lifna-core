<?php

namespace App\Services;

use App\Enums\PilotTaskState;
use App\Jobs\PreparePilotSecurityUpdateJob;
use App\Jobs\SecurityUpdateCheckJob;
use App\Models\PilotEvent;
use App\Models\PilotTask;
use App\Models\SecurityAudit;
use App\Models\SecurityFinding;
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
                    $this->event($site, $coveringTask, 'advisories_already_covered', 'covered', $count . ' ' . Str::plural('advisory', $count) . " found by this audit {$this->verb($count)} already being handled by run #{$coveringTask->id}.", [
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

    public function queueAudit(Site $site, ?User $user): void
    {
        SecurityUpdateCheckJob::dispatch($site)->onQueue('security-updates');
        $this->event($site, null, 'audit_queued', 'queued', 'Composer security audit queued.', ['user_id' => $user?->id]);
    }

    private function verb(int $count): string
    {
        return $count === 1 ? 'is' : 'are';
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
