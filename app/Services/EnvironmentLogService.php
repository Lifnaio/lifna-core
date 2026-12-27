<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ServerExecutionUnavailableException;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\EnvironmentWorker;
use Illuminate\Support\Collection;

/**
 * The log files an environment's Logs page offers, modelled on Upsun's per-app logs: Drupal's
 * watchdog, the web server's access and error logs (PHP errors land in the error log), the
 * environment's scheduled jobs and its deploys.
 */
class EnvironmentLogService
{
    public const array SOURCES = [
        'drupal' => ['label' => 'Drupal', 'icon' => 'lucide:droplet', 'description' => "Drupal's own log of warnings, errors and notices (watchdog)."],
        'access' => ['label' => 'Access', 'icon' => 'lucide:globe', 'description' => 'Every request the web server answered, newest last.'],
        'error' => ['label' => 'Error', 'icon' => 'lucide:triangle-alert', 'description' => 'Web server and PHP errors, warnings and fatals.'],
        'cron' => ['label' => 'Cron', 'icon' => 'lucide:clock', 'description' => "The last run of each of this environment's scheduled jobs."],
        'deploy' => ['label' => 'Deploy', 'icon' => 'lucide:rocket', 'description' => 'The log of the latest deploy to this environment.'],
    ];

    public const array FILES = [
        'access' => '/var/log/lifna/access.log',
        'error' => '/var/log/lifna/error.log',
    ];

    public const array LINE_CHOICES = [100, 500, 1000];

    public function __construct(private readonly SiteProvisioningService $provisioner) {}

    public function normaliseSource(mixed $source): string
    {
        return is_string($source) && array_key_exists($source, self::SOURCES) ? $source : 'drupal';
    }

    /** The cron and deploy logs are in Lifna's own database; the rest are read live from the environment's server. */
    public function readsFromServer(string $source): bool
    {
        return $source === 'drupal' || array_key_exists($source, self::FILES);
    }

    public function normaliseLines(mixed $lines): int
    {
        $lines = is_numeric($lines) ? (int) $lines : 0;

        return in_array($lines, self::LINE_CHOICES, true) ? $lines : self::LINE_CHOICES[0];
    }

    /**
     * Reads the last lines of the access or error log from inside the environment's container.
     *
     * @return array{state: 'ok'|'not_recording'|'failed', output: string}
     */
    public function serverLog(Environment $env, string $source, int $lines): array
    {
        $file = self::FILES[$source] ?? null;
        if ($file === null) {
            return ['state' => 'failed', 'output' => "{$source} is not a web server log."];
        }

        try {
            $run = $this->provisioner->runUsageCommand($env, ['tail', '-n', (string) $this->normaliseLines($lines), $file]);
        } catch (ServerExecutionUnavailableException $e) {
            return ['state' => 'failed', 'output' => $e->getMessage()];
        }

        $output = (string) $run['output'];
        if (! $run['success']) {
            // Containers started from a runner image older than these logs have no file to read.
            return str_contains($output, 'No such file')
                ? ['state' => 'not_recording', 'output' => '']
                : ['state' => 'failed', 'output' => LogRedactor::forWebServerLogs()->redact($output)];
        }

        return ['state' => 'ok', 'output' => LogRedactor::forWebServerLogs()->redact($output)];
    }

    /** @return Collection<int, EnvironmentWorker> */
    public function scheduleRuns(Environment $env): Collection
    {
        return $env->workers()
            ->where('type', 'schedule')
            ->orderByDesc('last_run_at')
            ->orderBy('name')
            ->get();
    }

    public function cronLog(Environment $env): string
    {
        return $this->scheduleRuns($env)
            ->filter(fn (EnvironmentWorker $worker): bool => $worker->last_run_at !== null)
            ->map(function (EnvironmentWorker $worker): string {
                $status = $worker->last_run_ok ? 'ok' : 'failed';
                $output = trim((string) $worker->last_run_output);

                return "[{$worker->last_run_at?->toDateTimeString()}] {$worker->name} ({$worker->schedule}): {$status}\n"
                    . ($output === '' ? '(no output)' : $output);
            })
            ->implode("\n\n");
    }

    /** @return Collection<int, Deployment> */
    public function recentDeployments(Environment $env, int $limit = 10): Collection
    {
        return Deployment::query()
            ->where('environment_id', $env->id)
            ->latest('id')
            ->limit($limit)
            ->get();
    }
}
