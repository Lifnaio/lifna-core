<?php

namespace App\Console\Commands;

use App\Models\Environment;
use App\Models\PilotTask;
use App\Services\EnvironmentService;
use Illuminate\Console\Command;

class CleanupPilotEnvironmentsCommand extends Command
{
    protected $signature = 'lifna:cleanup-pilot-environments';

    protected $description = 'Remove expired temporary Pilot environments';

    public function handle(EnvironmentService $environments): int
    {
        $tasks = PilotTask::query()
            ->with('environment')
            ->whereNotNull('environment_id')
            ->whereDoesntHave('events', fn ($query) => $query->where('type', 'legacy_deactivated'))
            ->where('expires_at', '<=', now())
            ->get();

        foreach ($tasks as $task) {
            if ($task->environment instanceof Environment) {
                $environments->deleteEnvironment($task->environment);
            }
            $task->update(['environment_id' => null]);
            $task->events()->create([
                'site_id' => $task->site_id,
                'type' => 'environment_cleaned',
                'status' => 'complete',
                'message' => 'Expired Pilot test environment removed.',
            ]);
        }

        $this->info("Cleaned {$tasks->count()} Pilot environment(s).");

        return self::SUCCESS;
    }
}
