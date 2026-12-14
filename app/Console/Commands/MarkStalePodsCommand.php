<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\PodEnrolmentService;
use Illuminate\Console\Command;

class MarkStalePodsCommand extends Command
{
    protected $signature = 'lifna:mark-stale-pods';

    protected $description = 'Mark Pods degraded or offline when their heartbeats stop';

    public function handle(PodEnrolmentService $enrolment): int
    {
        $result = $enrolment->markStale();
        $this->info("Marked {$result['degraded']} degraded and {$result['offline']} offline.");

        return self::SUCCESS;
    }
}
