<?php

declare(strict_types=1);

namespace App\Models;

use Cron\CronExpression;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A background process for one environment. Queue and custom workers run continuously in
 * their own containers beside the environment's; schedules are run by Lifna's scheduler
 * inside the environment's container at the times their cron expression names.
 *
 * @property int $id
 * @property int $environment_id
 * @property string $name
 * @property string $type
 * @property list<string>|null $queues
 * @property string|null $command
 * @property string|null $schedule
 * @property string|null $timezone
 * @property int $time_limit
 * @property int $sleep
 * @property int $processes
 * @property bool $enabled
 * @property \Illuminate\Support\Carbon|null $last_run_at
 * @property bool|null $last_run_ok
 * @property string|null $last_run_output
 */
class EnvironmentWorker extends Model
{
    /** @use HasFactory<\Database\Factories\EnvironmentWorkerFactory> */
    use HasFactory;

    public const array TYPES = ['queue', 'custom', 'schedule'];

    public const int MAX_PROCESSES_PER_ENVIRONMENT = 10;

    public const int MAX_PER_ENVIRONMENT = 20;

    // queue:list only names queues that have a worker plugin, so every queue it lists can be run.
    public const string DRUPAL_QUEUES_COMMAND = 'drush queue:list --field=queue | xargs -r -n1 drush queue:run --time-limit=60';

    /**
     * What a Drupal site needs in the background, offered as one-click additions.
     *
     * @return array<string, array{name: string, type: string, command: string, schedule: string|null, sleep: int, hint: string}>
     */
    public static function drupalDefaults(): array
    {
        return [
            'cron' => [
                'name' => 'Drupal cron',
                'type' => 'schedule',
                'command' => 'drush cron',
                'schedule' => '*/15 * * * *',
                'sleep' => 10,
                'hint' => 'Runs drush cron every 15 minutes, for cleanup, search indexing, feeds and anything else modules do on cron.',
            ],
            'queues' => [
                'name' => 'Drupal queues',
                'type' => 'custom',
                'command' => self::DRUPAL_QUEUES_COMMAND,
                'schedule' => null,
                'sleep' => 30,
                'hint' => 'Works through every Drupal queue as items arrive, instead of waiting for the next cron run. Uses 1 process.',
            ],
        ];
    }

    /** @param  iterable<self>  $workers */
    public static function hasDrupalDefault(string $key, iterable $workers): bool
    {
        foreach ($workers as $worker) {
            $present = match ($key) {
                'cron' => $worker->isSchedule() && $worker->runsDrupalCron(),
                'queues' => $worker->isContinuous() && ($worker->type === 'queue' || trim((string) $worker->command) === self::DRUPAL_QUEUES_COMMAND),
                default => false,
            };
            if ($present) {
                return true;
            }
        }

        return false;
    }

    protected $fillable = [
        'environment_id', 'name', 'type', 'queues', 'command', 'schedule', 'timezone',
        'time_limit', 'sleep', 'processes', 'enabled',
        'last_run_at', 'last_run_ok', 'last_run_output',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'queues' => 'array',
            'time_limit' => 'integer',
            'sleep' => 'integer',
            'processes' => 'integer',
            'enabled' => 'boolean',
            'last_run_at' => 'datetime',
            'last_run_ok' => 'boolean',
        ];
    }

    /** @return BelongsTo<Environment, $this> */
    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }

    /** @return HasMany<EnvironmentWorkerRun, $this> */
    public function runs(): HasMany
    {
        return $this->hasMany(EnvironmentWorkerRun::class);
    }

    /** The time zone the schedule is read in. */
    public function scheduleTimezone(): string
    {
        return filled($this->timezone) && in_array($this->timezone, \DateTimeZone::listIdentifiers(), true) ? (string) $this->timezone : 'UTC';
    }

    public function isSchedule(): bool
    {
        return $this->type === 'schedule';
    }

    public function isContinuous(): bool
    {
        return ! $this->isSchedule();
    }

    /** What one run executes. A continuous worker runs it again `sleep` seconds after it exits. */
    public function commandLine(): string
    {
        if ($this->type !== 'queue') {
            return trim((string) $this->command);
        }

        $timeLimit = $this->time_limit > 0 ? " --time-limit={$this->time_limit}" : '';

        return collect($this->queues ?? [])
            ->map(fn (string $queue): string => "drush queue:run {$queue}{$timeLimit}")
            ->join(' && ');
    }

    public function isDue(?\DateTimeInterface $at = null): bool
    {
        return $this->isSchedule() && filled($this->schedule) && (new CronExpression((string) $this->schedule))->isDue($at ?? now(), $this->scheduleTimezone());
    }

    public function nextRunAt(): ?\DateTimeInterface
    {
        if (! $this->isSchedule() || blank($this->schedule) || ! CronExpression::isValidExpression((string) $this->schedule)) {
            return null;
        }

        return (new CronExpression((string) $this->schedule))->getNextRunDate(now(), 0, false, $this->scheduleTimezone());
    }

    /**
     * The next few runs, in the schedule's own time zone.
     *
     * @return list<\DateTimeInterface>
     */
    public function nextRuns(int $count = 3): array
    {
        if (! $this->isSchedule() || blank($this->schedule) || ! CronExpression::isValidExpression((string) $this->schedule)) {
            return [];
        }
        $cron = new CronExpression((string) $this->schedule);
        $runs = [];
        for ($i = 0; $i < $count; $i++) {
            $runs[] = $cron->getNextRunDate(now(), $i, false, $this->scheduleTimezone());
        }

        return $runs;
    }

    public function runsDrupalCron(): bool
    {
        return preg_match('/(?:^|[\s;&|\/])drush\s+(?:core:)?cron(?![\w:-])/', (string) $this->command) === 1;
    }

    public function typeLabel(): string
    {
        return match ($this->type) {
            'queue' => 'Queue worker',
            'schedule' => 'Scheduled job',
            default => 'Custom process',
        };
    }
}
