<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\PilotTaskState;
use App\Jobs\SecurityUpdateCheckJob;
use App\Models\Deployment;
use App\Models\PilotEvent;
use App\Models\PilotTask;
use App\Models\SecurityAudit;
use App\Models\SecurityFinding;
use App\Models\Site;
use Illuminate\Database\Eloquent\Collection;

class PilotSecurityStatus
{
    /**
     * Open runs by what they need, so a stopped run is never counted as one that is ready.
     *
     * @return array{ready: int, blocked: int, working: int}
     */
    public function counts(Site $site): array
    {
        $counts = ['ready' => 0, 'blocked' => 0, 'working' => 0];
        foreach ($site->openPilotTasks()->get(['id', 'site_id', 'state']) as $task) {
            $counts[match ($task->state) {
                PilotTaskState::ReadyForReview => 'ready',
                PilotTaskState::NeedsReview => 'blocked',
                default => 'working',
            }]++;
        }

        return $counts;
    }

    /**
     * @param  Collection<int, PilotTask>  $openTasks
     * @return array{key: string, tone: string, icon: string, title: string, detail: string, task: PilotTask|null}
     */
    public function summarise(Site $site, Collection $openTasks, ?SecurityAudit $latestAudit, bool $auditPending): array
    {
        $first = fn (PilotTaskState ...$states): ?PilotTask => $openTasks->first(fn (PilotTask $task): bool => in_array($task->state, $states, true));

        if (! $site->pilot_security_updates_enabled) {
            return $this->status('disabled', 'neutral', 'lucide:shield-off', 'Security updates are off', 'This site\'s dependencies are not being checked for security advisories. Turn on security updates to start nightly audits.');
        }

        if (($task = $first(PilotTaskState::NeedsReview)) instanceof PilotTask) {
            return $this->status('attention', 'danger', 'lucide:shield-alert', 'An update is blocked', "Lifna stopped run #{$task->id} ({$task->packageSummary()}) and needs someone to look at it.", $task);
        }

        if (($task = $first(PilotTaskState::ReadyForReview)) instanceof PilotTask) {
            return $this->status('review', 'purple', 'lucide:git-pull-request', 'Update ready for review', "Run #{$task->id} ({$task->packageSummary()}) passed validation. Review and merge it, then deploy production.", $task);
        }

        if ($task = $openTasks->first(fn (PilotTask $task): bool => $task->isInProgress())) {
            return $this->status('updating', 'info', 'lucide:loader-circle', 'Update in progress', "Lifna is preparing run #{$task->id} ({$task->packageSummary()}).", $task);
        }

        if ($auditPending) {
            return $this->status('auditing', 'info', 'lucide:scan-line', 'Scanning', 'Lifna is checking Composer dependencies against known advisories.');
        }

        if (! $latestAudit instanceof SecurityAudit) {
            return $this->status('unknown', 'neutral', 'lucide:shield-question', 'Not audited yet', 'Lifna hasn\'t checked this site\'s dependencies yet. The first nightly audit runs tonight, or run one now.');
        }

        if ($latestAudit->status === 'failed') {
            return $this->status('audit_failed', 'warning', 'lucide:circle-alert', 'Last audit failed', 'Lifna could not check dependencies. See the activity log for details.');
        }

        if ($latestAudit->status === 'findings_detected' && $site->securityFindings()->where('status', SecurityFinding::STATUS_AWAITING_DEPLOY)->exists()) {
            $branch = $site->git_default_branch ?: 'main';
            if ($this->deploying($site)) {
                return $this->status('deploying', 'info', 'lucide:rocket', 'Deployment in progress', 'Production is being deployed now. The next audit confirms the fixes reached it.');
            }

            return $this->status('awaiting_deploy', 'warning', 'lucide:rocket', 'Approved, waiting for deployment', "The fixes are on {$branch}, but production still runs the vulnerable versions. Deploy production to apply them.");
        }

        if ($latestAudit->status === 'findings_detected') {
            return $this->status('outstanding', 'warning', 'lucide:shield-alert', 'Updates available', 'The last audit found advisories with no open update run. The next audit starts one.');
        }

        return $this->status('secure', 'success', 'lucide:shield-check', 'No known vulnerabilities', 'The last audit found no Composer advisories.');
    }

    /** A release to Production is running, so fixes that are merged are on their way to it. */
    public function deploying(Site $site): bool
    {
        return Deployment::query()
            ->whereIn('environment_id', $site->environments()->where('type', 'production')->select('id'))
            ->whereIn('status', ['pending', 'running'])->exists();
    }

    /**
     * An audit counts as pending from the moment it is queued until it completes or fails,
     * bounded by the job's uniqueness window so a dropped job doesn't spin forever.
     */
    public function auditPending(Site $site): bool
    {
        $latest = PilotEvent::query()
            ->where('site_id', $site->id)
            ->whereIn('type', ['audit_queued', 'audit_completed', 'audit_failed'])
            ->latest('id')
            ->first();

        return $latest?->type === 'audit_queued'
            && $latest->created_at?->gt(now()->subSeconds((new SecurityUpdateCheckJob($site))->uniqueFor));
    }

    /** @return array{key: string, tone: string, icon: string, title: string, detail: string, task: PilotTask|null} */
    private function status(string $key, string $tone, string $icon, string $title, string $detail, ?PilotTask $task = null): array
    {
        return ['key' => $key, 'tone' => $tone, 'icon' => $icon, 'title' => $title, 'detail' => $detail, 'task' => $task];
    }
}
