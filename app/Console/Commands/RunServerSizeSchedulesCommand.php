<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Infrastructure\ServerSizeScheduleService;
use Illuminate\Console\Command;

class RunServerSizeSchedulesCommand extends Command
{
    protected $signature = 'lifna:run-server-size-schedules';

    protected $description = 'Take servers up to a bigger size for the busy spells customers planned, and back down after';

    public function handle(ServerSizeScheduleService $schedules): int
    {
        $schedules->run();

        return self::SUCCESS;
    }
}
