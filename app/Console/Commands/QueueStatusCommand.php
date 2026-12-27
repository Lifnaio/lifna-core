<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\PodJob;
use App\Services\QueueBacklog;
use Illuminate\Console\Command;

class QueueStatusCommand extends Command
{
    protected $signature = 'lifna:queue-status';

    protected $description = 'Show which jobs are taken and waiting, and what each Pod is running (read-only)';

    public function handle(QueueBacklog $backlog): int
    {
        $jobs = $backlog->jobs();
        if ($jobs === null) {
            $this->error('This queue connection cannot be listed. Only redis and database queues can.');

            return self::FAILURE;
        }

        $taken = array_filter($jobs, fn (array $job): bool => $job['state'] === 'taken');
        $this->info('Taken by a worker: ' . count($taken));
        if ($taken !== []) {
            $this->table(['Queue', 'Job', 'About', 'Attempts', 'Taken (UTC)', 'For'], array_map(fn (array $job): array => [
                $job['queue'],
                $job['job'],
                $job['subject'],
                $job['attempts'],
                gmdate('H:i:s', (int) $job['taken_at']),
                QueueBacklog::duration(now()->getTimestamp() - (int) $job['taken_at']),
            ], $taken));
            $this->line('A job taken before the last Lifna deploy or worker restart was cut off. It stays listed until it is handed out again, but holds up no worker.');
        }

        $waiting = array_filter($jobs, fn (array $job): bool => $job['state'] === 'waiting');
        $this->newLine();
        $this->info('Waiting: ' . count($waiting));
        if ($waiting !== []) {
            $this->table(['Queue', 'Job', 'About', 'Attempts'], array_map(fn (array $job): array => [
                $job['queue'],
                $job['job'],
                $job['subject'],
                $job['attempts'],
            ], $waiting));
        }

        $delayed = array_filter($jobs, fn (array $job): bool => $job['state'] === 'delayed');
        $this->newLine();
        $this->info('Set to run again later: ' . count($delayed));
        if ($delayed !== []) {
            $this->table(['Queue', 'Job', 'About', 'Attempts', 'Runs in'], array_map(fn (array $job): array => [
                $job['queue'],
                $job['job'],
                $job['subject'],
                $job['attempts'],
                QueueBacklog::duration((int) $job['due_at'] - now()->getTimestamp()),
            ], $delayed));
        }

        $podJobs = $backlog->podJobs();
        $this->newLine();
        $this->info('On Pods, which each run one job at a time: ' . $podJobs->count());
        if ($podJobs->isNotEmpty()) {
            $this->table(['Pod', 'Job', 'Environment', 'Status', 'Age', 'Time limit'], $podJobs->map(fn (PodJob $job): array => [
                $job->server?->slug,
                $job->operation,
                QueueBacklog::environmentLabel($job->environment),
                $job->status,
                QueueBacklog::duration((int) abs(now()->diffInSeconds($job->created_at))),
                QueueBacklog::duration($job->timeout_seconds),
            ])->all());
        }

        return self::SUCCESS;
    }
}
