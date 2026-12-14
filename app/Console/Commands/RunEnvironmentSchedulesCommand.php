<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\EnvironmentWorkerService;
use Illuminate\Console\Command;

class RunEnvironmentSchedulesCommand extends Command
{
    protected $signature = 'lifna:run-environment-schedules';

    protected $description = 'Queue the scheduled jobs customers set up on their environments that are due this minute';

    public function handle(EnvironmentWorkerService $workers): int
    {
        $count = $workers->dispatchDueSchedules();
        $this->info("Queued {$count} scheduled job(s).");

        return self::SUCCESS;
    }
}
