<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Action;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\RedisQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

class QueueBacklog
{
    /** Why a queued action has not started yet, or null when nothing is ahead of it or the queue can't be read. */
    public function note(Action $action): ?string
    {
        if ($action->status !== 'pending') {
            return null;
        }
        $counts = $this->counts();
        if ($counts === null) {
            return null;
        }
        // The action's own job is one of the waiting ones.
        $waiting = max(0, $counts['waiting'] - 1);
        $parts = array_filter([
            $counts['running'] > 0 ? $counts['running'] . ' ' . ($counts['running'] === 1 ? 'job is' : 'jobs are') . ' running' : null,
            $waiting > 0 ? $waiting . ' ' . ($waiting === 1 ? 'is' : 'are') . ' queued ahead' : null,
        ]);
        if ($parts === []) {
            return null;
        }

        return 'Waiting for a free worker: ' . implode(' and ', $parts) . '. This starts by itself when its turn comes.';
    }

    /** @return array{running: int, waiting: int}|null */
    public function counts(): ?array
    {
        $names = array_values(array_filter(array_map(trim(...), explode(',', config()->string('lifna.worker_queues')))));
        try {
            $queue = Queue::connection();
            if ($queue instanceof RedisQueue) {
                $redis = $queue->getConnection();
                $running = 0;
                $waiting = 0;
                foreach ($names as $name) {
                    $key = $queue->getQueue($name);
                    $reserved = $redis->command('zcard', ["{$key}:reserved"]);
                    $queued = $redis->command('llen', [$key]);
                    $running += is_numeric($reserved) ? (int) $reserved : 0;
                    $waiting += is_numeric($queued) ? (int) $queued : 0;
                }

                return ['running' => $running, 'waiting' => $waiting];
            }
            if ($queue instanceof DatabaseQueue) {
                $connection = config('queue.connections.database.connection');
                $table = config('queue.connections.database.table', 'jobs');
                $jobs = fn () => DB::connection(is_string($connection) ? $connection : null)->table(is_string($table) ? $table : 'jobs')->whereIn('queue', $names);

                return [
                    'running' => $jobs()->whereNotNull('reserved_at')->count(),
                    'waiting' => $jobs()->whereNull('reserved_at')->where('available_at', '<=', now()->getTimestamp())->count(),
                ];
            }
        } catch (\Throwable $e) {
            Log::warning('[QUEUE] Could not read the queue backlog', ['error' => $e->getMessage()]);
        }

        return null;
    }
}
