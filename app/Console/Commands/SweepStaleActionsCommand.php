<?php

namespace App\Console\Commands;

use App\Models\Action;
use App\Models\Backup;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\PilotTask;
use App\Models\ShellSession;
use App\Services\BackupService;
use App\Services\DeploymentService;
use App\Services\EnvironmentMoveService;
use App\Services\InterruptedCronRun;
use App\Services\OperationHeartbeat;
use App\Services\PilotSecurityService;
use App\Services\ShellSessionLifecycleService;
use Illuminate\Console\Command;

/**
 * Mark any pending/running Action that hasn't been updated in N minutes as failed,
 * and reset its environment if it got stuck in a working state. Use this to clear
 * up actions left behind by a killed queue worker.
 */
class SweepStaleActionsCommand extends Command
{
    protected $signature = 'lifna:sweep-stale-actions {--minutes=10 : Consider actions stale after this many minutes of inactivity}';

    protected $description = 'Mark stuck pending/running actions as failed and unblock their environments';

    public function handle(ShellSessionLifecycleService $shellSessions, DeploymentService $deployments, BackupService $backups, PilotSecurityService $pilot, EnvironmentMoveService $moves, InterruptedCronRun $cronRuns): int
    {
        $minutes = (int) $this->option('minutes');
        $expiredShells = $shellSessions->expireUnconnected();
        if ($expiredShells > 0) {
            $this->info("Expired {$expiredShells} unconnected shell session(s).");
        }

        $interrupted = Action::where('type', 'deploy')->where('status', 'running')
            ->where('heartbeat_at', '<', now()->subSeconds(OperationHeartbeat::STALE_AFTER_SECONDS))
            ->get();
        foreach ($interrupted as $action) {
            $resumed = $deployments->resumeInterrupted($action);
            if ($resumed !== false) {
                $this->line($resumed === true ? "  resumed interrupted deploy #{$action->id}" : "  deploy #{$action->id} is waiting for its Pod");

                continue;
            }
            $deployments->recordInterruption($action, 'The deploy was interrupted, most likely because Lifna itself was being updated.');
            $this->line("  closed interrupted deploy #{$action->id}");
        }

        $staleHeartbeat = now()->subSeconds(OperationHeartbeat::STALE_AFTER_SECONDS);
        foreach (Action::where('type', 'move')->where('status', 'running')->where('heartbeat_at', '<', $staleHeartbeat)->get() as $action) {
            // Taken only while the heartbeat is still stale, so a worker that beat a moment ago keeps its move.
            $claimed = Action::whereKey($action->id)->where('status', 'running')->where('heartbeat_at', '<', $staleHeartbeat)->update(['heartbeat_at' => null]);
            $env = $action->environment;
            if ($claimed === 1 && $env instanceof Environment) {
                $moves->recover($env, $action, 'The move was interrupted, most likely because the Lifna worker running it stopped.');
                $this->line("  recovered interrupted move #{$action->id}");
            }
        }

        foreach (Action::where('type', 'cron')->where('status', 'running')->where('heartbeat_at', '<', $staleHeartbeat)->get() as $action) {
            if ($cronRuns->settle($action)) {
                $this->line("  closed interrupted cron #{$action->id}");
            }
        }

        // A backup away from a Pod has no heartbeat, so it gets the longer wait.
        $abandoned = Backup::where('status', 'running')
            ->where(fn ($query) => $query->where('heartbeat_at', '<', $staleHeartbeat)
                ->orWhere(fn ($query) => $query->whereNull('heartbeat_at')->where('updated_at', '<', now()->subMinutes($minutes))))
            ->get();
        foreach ($abandoned as $backup) {
            $backups->recordInterruption($backup);
            $this->line("  closed interrupted backup #{$backup->id}");
        }

        foreach (PilotTask::where('heartbeat_at', '<', $staleHeartbeat)->get() as $task) {
            if ($pilot->resumeInterrupted($task)) {
                $this->line("  resumed security update run #{$task->id}");
            }
        }

        // Rows whose deploy was closed without them would say "Deploying" for good.
        Deployment::where('status', 'pending')
            ->where('started_at', '<', now()->subMinutes($minutes))
            ->whereNotIn('environment_id', Action::select('environment_id')->where('type', 'deploy')
                ->whereIn('status', ['pending', 'running'])->whereNotNull('environment_id'))
            ->get()
            ->each(function (Deployment $deployment): void {
                $deployment->update(['status' => 'cancelled', 'finished_at' => now()]);
                $deployment->appendLog('Closed: the deploy stopped before it finished.');
            });

        $stale = Action::whereIn('status', ['pending', 'running'])
            // Connected shells do not emit progress while the user works.
            ->whereNotIn('id', ShellSession::select('action_id')->whereNotNull('action_id'))
            ->where('updated_at', '<', now()->subMinutes($minutes))
            ->get();

        if ($stale->isEmpty()) {
            $this->info("No stale actions older than {$minutes}m.");

            return self::SUCCESS;
        }

        foreach ($stale as $action) {
            if ($action->type === 'deploy') {
                $deployments->recordInterruption($action, "The deploy reported nothing for {$minutes} minutes and was closed.");
                $this->line("  cleaned action #{$action->id} (deploy)");

                continue;
            }

            if ($action->type === 'cron') {
                if ($cronRuns->settle($action)) {
                    $this->line("  closed interrupted cron #{$action->id}");
                }

                continue;
            }

            // Its server may still be importing, so putting the backup back is left to a person.
            $backupId = isset($action->metadata['ddev_action']) ? ($action->metadata['backup_id'] ?? null) : null;
            $halfImported = is_int($backupId) ? "A push from DDEV was interrupted, so some of the data may be missing. Restore backup #{$backupId} from the Backups page, or push again." : null;
            $action->update([
                'status' => 'failed',
                'message' => $halfImported ?? "Auto-cleanup: no update in {$minutes}m (worker likely died).",
                'finished_at' => now(),
            ]);

            $env = $action->environment;
            if ($env && in_array($env->status, ['syncing', 'deploying', 'provisioning'], true)) {
                $neverCreated = $action->type === 'provision' && blank($env->server_path);
                $env->update($neverCreated
                    ? ['status' => 'failed', 'health_message' => 'Setting up this environment stopped before it finished.']
                    : ['status' => 'active', 'health_message' => $halfImported]);
            }
            $this->line("  cleaned action #{$action->id} ({$action->type}) on {$env?->slug}");
        }

        $this->info("Cleaned up {$stale->count()} stale action(s).");

        return self::SUCCESS;
    }
}
