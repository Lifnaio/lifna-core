<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\PodJobService;
use Illuminate\Console\Command;

class SweepPodJobsCommand extends Command
{
    protected $signature = 'lifna:sweep-pod-jobs';

    protected $description = 'Retry or fail Pod jobs whose lease ran out, and fail jobs nobody picked up';

    public function handle(PodJobService $jobs): int
    {
        $r = $jobs->sweep();
        $this->info("Requeued {$r['requeued']}, lost {$r['lost']}, expired {$r['expired']}.");

        return self::SUCCESS;
    }
}
