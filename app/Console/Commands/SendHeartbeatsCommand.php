<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\PingHeartbeatJob;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

class SendHeartbeatsCommand extends Command
{
    protected $signature = 'lifna:send-heartbeats';

    protected $description = 'Tell Better Stack the scheduler and queue workers are alive, so it alerts when either stops';

    public function handle(): int
    {
        $scheduler = config('lifna.uptime.scheduler_heartbeat_url');
        if (filled($scheduler)) {
            try {
                Http::timeout(10)->get((string) $scheduler);
            } catch (Throwable $e) {
                $this->warn('Scheduler heartbeat failed: ' . $e->getMessage());
            }
        }

        $queue = config('lifna.uptime.queue_heartbeat_url');
        if (filled($queue)) {
            // Sent from a job rather than here, so the ping only arrives if a worker actually picks work up.
            PingHeartbeatJob::dispatch((string) $queue);
        }

        return self::SUCCESS;
    }
}
