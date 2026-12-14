<?php

namespace App\Console\Commands;

use App\Models\PilotTask;
use App\Services\LegacyPilotCleanupService;
use Illuminate\Console\Command;

class DeactivateLegacyPilotCommand extends Command
{
    protected $signature = 'lifna:deactivate-legacy-pilot';

    protected $description = 'Deactivate legacy per-advisory previews and close their unmerged PRs, preserving branches and data';

    public function handle(LegacyPilotCleanupService $cleanup): int
    {
        $failed = 0;
        $tasks = PilotTask::where('type', 'security_update')->whereNull('security_audit_id')
            ->whereDoesntHave('events', fn ($query) => $query->where('type', 'legacy_deactivated'))->get();
        foreach ($tasks as $task) {
            try {
                $cleanup->deactivate($task);
                $this->info("Deactivated update run {$task->id}.");
            } catch (\Throwable $exception) {
                $failed++;
                $this->error("Update run {$task->id}: {$exception->getMessage()}");
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
