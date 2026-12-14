<?php

namespace App\Console\Commands;

use App\Enums\PilotTaskState;
use App\Models\Environment;
use App\Models\PilotTask;
use App\Services\EnvironmentService;
use App\Services\PilotEnvironmentService;
use Illuminate\Console\Command;

class CleanupPilotEnvironmentsCommand extends Command
{
    protected $signature = 'lifna:cleanup-pilot-environments {--dry-run : List what would be deleted without deleting it}';

    protected $description = 'Remove temporary security update environments that expired, belong to merged, cancelled or replaced runs, or no run owns';

    public function handle(PilotEnvironmentService $pilot, EnvironmentService $environments): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $tasks = PilotTask::query()
            ->with('environment')
            ->whereNotNull('environment_id')
            ->whereDoesntHave('events', fn ($query) => $query->where('type', 'legacy_deactivated'))
            ->where(fn ($query) => $query->where('expires_at', '<=', now())
                ->orWhereIn('state', [PilotTaskState::Cancelled->value, PilotTaskState::Superseded->value, PilotTaskState::Resolved->value]))
            ->get();

        $cleaned = 0;
        foreach ($tasks as $task) {
            $reason = match ($task->state) {
                PilotTaskState::Cancelled => 'Temporary security environment deleted because the run was cancelled.',
                PilotTaskState::Superseded => 'Temporary security environment deleted because a rerun replaced this run.',
                PilotTaskState::Resolved => 'Temporary security environment deleted now that the update is merged.',
                default => 'Expired security update environment removed.',
            };
            if ($dryRun) {
                $this->line("Run #{$task->id}: would delete {$task->environment?->slug} ({$reason})");

                continue;
            }
            if (! $task->environment instanceof Environment) {
                $task->update(['environment_id' => null]);

                continue;
            }
            try {
                if ($pilot->discard($task, $reason)) {
                    $cleaned++;
                } else {
                    $this->warn("Run #{$task->id} is still being prepared; skipped.");
                }
            } catch (\Throwable $exception) {
                $this->error("Run #{$task->id}: {$exception->getMessage()}");
            }
        }

        // Day-old cutoff so a preview whose run is being recorded right now is never caught.
        $orphans = Environment::query()
            ->where('type', 'update')
            ->where('created_at', '<=', now()->subDay())
            ->whereNotIn('id', PilotTask::query()->whereNotNull('environment_id')->select('environment_id'))
            ->get();
        foreach ($orphans as $orphan) {
            if ($dryRun) {
                $this->line("Orphaned security update environment {$orphan->slug} (site {$orphan->site_id}): would delete");

                continue;
            }
            $environments->deleteEnvironment($orphan);
            $cleaned++;
        }

        $this->info($dryRun
            ? 'Dry run: ' . ($tasks->count() + $orphans->count()) . ' security update environment(s) would be deleted.'
            : "Cleaned {$cleaned} security update environment(s).");

        return self::SUCCESS;
    }
}
