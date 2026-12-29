<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Action;
use App\Models\Environment;
use App\Models\EnvironmentWorker;
use App\Models\PilotTask;
use App\Models\PodJob;
use App\Models\Site;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\RedisQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

class QueueBacklog
{
    // Where each queued action's job goes. An action missing here is told about every job its worker has.
    private const array ACTION_QUEUES = [
        'provision' => 'provisioning',
        'restart' => 'provisioning',
        'env_var_change' => 'provisioning',
        'move' => 'provisioning',
        'console_command' => 'provisioning',
        'deploy' => 'deployments',
    ];

    /** Why a queued action has not started yet, or null when nothing is ahead of it or the queue can't be read. */
    public function note(Action $action): ?string
    {
        if ($action->status !== 'pending') {
            return null;
        }
        $counts = $this->counts($action->type);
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

    /**
     * Jobs its worker is running, and jobs it would take before one for this action.
     *
     * @return array{running: int, waiting: int}|null
     */
    public function counts(?string $actionType = null): ?array
    {
        $names = $this->workerQueues();
        // A worker empties its queues in the order they are listed, so later ones are never ahead.
        $position = array_search(self::ACTION_QUEUES[$actionType ?? ''] ?? null, $names, true);
        $ahead = $position === false ? $names : array_slice($names, 0, $position + 1);

        try {
            $running = 0;
            $waiting = 0;
            foreach ($names as $name) {
                $size = $this->sizeOf($name);
                if ($size === null) {
                    return null;
                }
                $running += $size['running'];
                $waiting += in_array($name, $ahead, true) ? $size['waiting'] : 0;
            }

            return ['running' => $running, 'waiting' => $waiting];
        } catch (\Throwable $e) {
            Log::warning('[QUEUE] Could not read the queue backlog', ['error' => $e->getMessage()]);
        }

        return null;
    }

    public const array QUEUES = ['provisioning', 'deployments', 'usage', 'deletions', 'default', 'backups', 'builds', 'security-updates'];

    /**
     * Every job taken by a worker, waiting, or set aside to run again later. Only reads.
     *
     * @return list<array{uuid: string, queue: string, job: string, subject: string, attempts: int, state: 'taken'|'waiting'|'delayed', taken_at: int|null, due_at: int|null}>|null null when this queue driver can't be read
     */
    public function jobs(): ?array
    {
        $entries = $this->entries();
        if ($entries === null) {
            return null;
        }

        return array_map(function (array $entry): array {
            $described = $this->describe($entry['payload']);

            return [
                'uuid' => $this->uuidOf($entry['payload']),
                'queue' => $entry['queue'],
                ...$described,
                'attempts' => $entry['attempts'] ?? $described['attempts'],
                'state' => $entry['state'],
                'taken_at' => $entry['state'] === 'taken' ? $entry['at'] : null,
                'due_at' => $entry['state'] === 'delayed' ? $entry['at'] : null,
            ];
        }, $entries);
    }

    /** @return array{queue: string, payload: string, state: 'taken'|'waiting'|'delayed', at: int|null, attempts: int|null, row: int|null}|null */
    public function find(string $uuid): ?array
    {
        foreach ($uuid === '' ? [] : $this->entries() ?? [] as $entry) {
            if ($this->uuidOf($entry['payload']) === $uuid) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * Takes one job off the queue. False when it moved on in the meantime, such as a worker taking it.
     *
     * @param  array{queue: string, payload: string, state: 'taken'|'waiting'|'delayed', at: int|null, attempts: int|null, row: int|null}  $entry
     */
    public function remove(array $entry): bool
    {
        $queue = Queue::connection();
        if ($queue instanceof RedisQueue) {
            $key = $queue->getQueue($entry['queue']);
            $redis = $queue->getConnection();
            $removed = match ($entry['state']) {
                'waiting' => $redis->command('eval', ["return redis.call('lrem', KEYS[1], 1, ARGV[1])", [$key, $entry['payload']], 1]),
                'delayed' => $redis->command('zrem', ["{$key}:delayed", $entry['payload']]),
                'taken' => $redis->command('zrem', ["{$key}:reserved", $entry['payload']]),
            };

            return is_numeric($removed) && (int) $removed > 0;
        }

        $jobs = $this->databaseJobs($entry['queue'])->where('id', $entry['row']);

        return ($entry['state'] === 'taken' ? $jobs->whereNotNull('reserved_at') : $jobs->whereNull('reserved_at'))->delete() > 0;
    }

    /** @return list<array{queue: string, payload: string, state: 'taken'|'waiting'|'delayed', at: int|null, attempts: int|null, row: int|null}>|null */
    private function entries(): ?array
    {
        $entries = [];
        $queue = Queue::connection();
        if ($queue instanceof RedisQueue) {
            $redis = $queue->getConnection();
            $retryAfter = config()->integer('queue.connections.redis.retry_after');
            foreach (self::QUEUES as $name) {
                $key = $queue->getQueue($name);
                // Reserved jobs are scored with the time they are handed out again if their worker never finishes them.
                foreach (['taken' => ['reserved', $retryAfter], 'delayed' => ['delayed', 0]] as $state => [$suffix, $offset]) {
                    $scored = $redis->command('zrange', ["{$key}:{$suffix}", 0, -1, true]);
                    foreach (is_array($scored) ? $scored : [] as $payload => $score) {
                        $entries[] = ['queue' => $name, 'payload' => (string) $payload, 'state' => $state, 'at' => (is_numeric($score) ? (int) $score : 0) - $offset, 'attempts' => null, 'row' => null];
                    }
                }
                $waiting = $redis->command('lrange', [$key, 0, -1]);
                foreach (is_array($waiting) ? $waiting : [] as $payload) {
                    $entries[] = ['queue' => $name, 'payload' => is_string($payload) ? $payload : '', 'state' => 'waiting', 'at' => null, 'attempts' => null, 'row' => null];
                }
            }

            return $entries;
        }
        if ($queue instanceof DatabaseQueue) {
            $now = now()->getTimestamp();
            foreach (self::QUEUES as $name) {
                foreach ($this->databaseJobs($name)->orderBy('id')->get() as $row) {
                    $takenAt = is_numeric($row->reserved_at) ? (int) $row->reserved_at : null;
                    $dueAt = (int) $row->available_at;
                    $state = $takenAt !== null ? 'taken' : ($dueAt > $now ? 'delayed' : 'waiting');
                    $entries[] = ['queue' => $name, 'payload' => (string) $row->payload, 'state' => $state, 'at' => $takenAt ?? $dueAt, 'attempts' => (int) $row->attempts, 'row' => (int) $row->id];
                }
            }

            return $entries;
        }

        return null;
    }

    private function uuidOf(string $payload): string
    {
        $uuid = data_get(json_decode($payload, true), 'uuid');

        return is_string($uuid) ? $uuid : '';
    }

    /** @return Collection<int, PodJob> */
    public function podJobs(): Collection
    {
        return PodJob::with(['server', 'environment.site'])->whereIn('status', ['queued', ...PodJob::ACTIVE])->orderBy('server_id')->orderBy('id')->get();
    }

    /** "RestartEnvironmentJob" as "Restart environment". */
    public static function jobLabel(string $class): string
    {
        return Str::ucfirst(Str::lower(Str::headline(Str::beforeLast($class, 'Job') ?: $class)));
    }

    public static function environmentLabel(?Environment $env): string
    {
        $site = $env?->site;

        return $env instanceof Environment ? ($site instanceof Site ? $site->slug : 'deleted site') . '/' . $env->slug : '';
    }

    public static function duration(int $seconds): string
    {
        $seconds = max(0, $seconds);

        return $seconds < 60 ? "{$seconds}s" : intdiv($seconds, 60) . 'm ' . $seconds % 60 . 's';
    }

    /** @return list<string> */
    private function workerQueues(): array
    {
        return array_values(array_filter(array_map(trim(...), explode(',', config()->string('lifna.worker_queues')))));
    }

    /** @return array{running: int, waiting: int}|null */
    private function sizeOf(string $name): ?array
    {
        $queue = Queue::connection();
        if ($queue instanceof RedisQueue) {
            $key = $queue->getQueue($name);
            $reserved = $queue->getConnection()->command('zcard', ["{$key}:reserved"]);
            $queued = $queue->getConnection()->command('llen', [$key]);

            return ['running' => is_numeric($reserved) ? (int) $reserved : 0, 'waiting' => is_numeric($queued) ? (int) $queued : 0];
        }
        if ($queue instanceof DatabaseQueue) {
            return [
                'running' => $this->databaseJobs($name)->whereNotNull('reserved_at')->count(),
                'waiting' => $this->databaseJobs($name)->whereNull('reserved_at')->where('available_at', '<=', now()->getTimestamp())->count(),
            ];
        }

        return null;
    }

    private function databaseJobs(string $name): Builder
    {
        $connection = config('queue.connections.database.connection');
        $table = config('queue.connections.database.table', 'jobs');

        return DB::connection(is_string($connection) ? $connection : null)->table(is_string($table) ? $table : 'jobs')->where('queue', $name);
    }

    /** @return array{job: string, subject: string, attempts: int} */
    private function describe(string $payload): array
    {
        $decoded = json_decode($payload, true);
        $name = data_get($decoded, 'displayName');
        $command = data_get($decoded, 'data.command');
        $attempts = data_get($decoded, 'attempts');

        return [
            'job' => is_string($name) ? class_basename($name) : 'Unknown job',
            'subject' => is_string($command) ? $this->subjectOf($command) : '',
            'attempts' => is_int($attempts) ? $attempts : 0,
        ];
    }

    /** Which site or environment a job is about. Reads the ids only: unserialising would load every model, and jobs can hold secrets. */
    private function subjectOf(string $command): string
    {
        $id = function (string $model, string $property) use ($command): ?int {
            $matched = preg_match('/"App\\\\Models\\\\' . $model . '";s:2:"id";i:(\d+);/', $command, $m) === 1
                || preg_match('/' . $property . '";i:(\d+);/', $command, $m) === 1;

            return $matched ? (int) $m[1] : null;
        };

        $worker = $id('EnvironmentWorker', 'workerId');
        $env = Environment::withTrashed()->with('site')->find($id('Environment', 'environmentId') ?? EnvironmentWorker::find($worker)?->environment_id);
        // Security update jobs carry only the run they belong to.
        $task = $env instanceof Environment ? null : PilotTask::with('environment.site')->find($id('PilotTask', 'taskId'));
        $env ??= $task?->environment;
        if ($env instanceof Environment) {
            return self::environmentLabel($env);
        }
        $site = Site::withTrashed()->find($id('Site', 'siteId') ?? $task?->site_id);

        return $site instanceof Site ? $site->slug : '';
    }
}
