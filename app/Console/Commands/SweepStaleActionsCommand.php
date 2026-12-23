<?php

namespace App\Console\Commands;

use App\Models\Action;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\ShellSession;
use App\Services\DeployHeartbeat;
use App\Services\DeploymentService;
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

    public function handle(ShellSessionLifecycleService $shellSessions, DeploymentService $deployments): int
    {
        $minutes = (int) $this->option('minutes');
        $expiredShells = $shellSessions->expireUnconnected();
        if ($expiredShells > 0) {
            $this->info("Expired {$expiredShells} unconnected shell session(s).");
        }

        $interrupted = Action::where('type', 'deploy')->where('status', 'running')
            ->where('heartbeat_at', '<', now()->subSeconds(DeployHeartbeat::STALE_AFTER_SECONDS))
            ->get();
        foreach ($interrupted as $action) {
            $deployments->recordInterruption($action, 'The deploy was interrupted, most likely because Lifna itself was being updated.');
            $this->line("  closed interrupted deploy #{$action->id}");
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

            $action->update([
                'status' => 'failed',
                'message' => "Auto-cleanup: no update in {$minutes}m (worker likely died).",
                'finished_at' => now(),
            ]);

            $env = $action->environment;
            if ($env && in_array($env->status, ['syncing', 'deploying', 'provisioning'], true)) {
                $env->update(['status' => 'active', 'health_message' => null]);
            }
            $this->line("  cleaned action #{$action->id} ({$action->type}) on {$env?->slug}");
        }

        $this->info("Cleaned up {$stale->count()} stale action(s).");

        return self::SUCCESS;
    }
}
