<?php

namespace App\Http\Controllers\Api\Pilot;

use App\Models\Backup;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\McpGrant;
use App\Models\PilotTask;
use App\Models\SecurityFinding;
use App\Models\Site;
use App\Services\DrupalWatchdogLogParser;
use App\Services\LogRedactor;
use App\Services\PerformanceService;
use App\Services\PilotApi\PilotApiException;
use App\Services\PilotApi\PilotApiPresenter;
use App\Services\SiteProvisioningService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Read-only site data for Lifna Pilot (mcp:read). */
class SiteDataController extends PilotApiController
{
    private const int LOG_LIMIT = 20000;

    public function __construct(private readonly PilotApiPresenter $present) {}

    public function index(Request $request): JsonResponse
    {
        return $this->read($request, function () use ($request): array {
            $user = $this->user($request);
            $sites = $this->grant($request)->sitesQuery()->orderBy('slug')->get()
                ->filter(fn (Site $site): bool => Gate::forUser($user)->allows('view', $site));

            return ['sites' => $sites->map(fn (Site $site): array => $this->present->siteSummary($site))->values()->all()];
        });
    }

    public function show(Request $request, string $site): JsonResponse
    {
        return $this->read($request, function () use ($request, $site): array {
            $model = $this->site($request, $site);

            return ['site' => $this->present->site($model, Environment::where('site_id', $model->id)->orderBy('id')->get())];
        });
    }

    public function environment(Request $request, string $site, string $environment): JsonResponse
    {
        return $this->read($request, function () use ($request, $site, $environment): array {
            $env = $this->findEnvironment($this->site($request, $site), $environment);

            return ['environment' => $this->present->environment($env)];
        });
    }

    public function deployments(Request $request, string $site): JsonResponse
    {
        return $this->read($request, function () use ($request, $site): array {
            $model = $this->site($request, $site);
            $query = Deployment::where('site_id', $model->id)->with('environment')->latest('id');

            if ($request->filled('environment')) {
                $query->where('environment_id', $this->findEnvironment($model, (string) $request->query('environment'))->id);
            }

            $limit = max(1, min(50, $request->integer('limit', 10)));

            return ['deployments' => $query->limit($limit)->get()->map(fn (Deployment $d): array => $this->present->deployment($d))->values()->all()];
        });
    }

    public function deployment(Request $request, string $site, int $deployment): JsonResponse
    {
        return $this->read($request, function () use ($request, $site, $deployment): array {
            $model = $this->site($request, $site);
            $found = Deployment::where('site_id', $model->id)->with('environment')->find($deployment);
            if (! $found instanceof Deployment) {
                throw new PilotApiException('not_found', 'No deployment with that id on this site.', 404);
            }

            return ['deployment' => $this->present->deployment($found) + ['log' => $this->present->deploymentLog($found, self::LOG_LIMIT)]];
        });
    }

    public function backups(Request $request, string $site, string $environment): JsonResponse
    {
        return $this->read($request, function () use ($request, $site, $environment): array {
            $env = $this->findEnvironment($this->site($request, $site), $environment);

            return ['backups' => Backup::where('environment_id', $env->id)->latest('id')->limit(25)->get()
                ->map(fn (Backup $b): array => $this->present->backup($b))->values()->all()];
        });
    }

    public function drupalLogs(Request $request, string $site, string $environment, SiteProvisioningService $provisioner, DrupalWatchdogLogParser $watchdog, LogRedactor $redactor): JsonResponse
    {
        return $this->read($request, function () use ($request, $site, $environment, $provisioner, $watchdog, $redactor): array {
            // Same bar as the dashboard's log viewer, which needs manage access.
            $env = $this->findEnvironment($this->site($request, $site, 'update'), $environment);
            $count = max(1, min(100, $request->integer('count', 50)));

            if ($env->status !== 'active' || $provisioner->browserInstallPending($env)) {
                throw new PilotApiException('unavailable', 'Drupal logs can only be read from a running, installed environment.', 409);
            }

            $result = $provisioner->runDrushCommand($env, "watchdog:show --count={$count} --extended");
            if (! $result['success']) {
                throw new PilotApiException('unavailable', 'Lifna could not read the Drupal logs.', 502);
            }

            return ['groups' => $watchdog->grouped($redactor->redact((string) $result['output']))];
        });
    }

    public function performance(Request $request, string $site, string $environment, PerformanceService $performance, LogRedactor $redactor): JsonResponse
    {
        return $this->read($request, function () use ($request, $site, $environment, $performance, $redactor): array {
            if (! $performance->enabled()) {
                throw new PilotApiException('unavailable', 'Performance monitoring is off on this Lifna instance.', 404);
            }

            $env = $this->findEnvironment($this->site($request, $site), $environment);
            $hours = in_array($request->integer('hours', 24), [24, 72, 168], true) ? $request->integer('hours', 24) : 24;
            $summary = $performance->summary($env, $hours);

            return ['performance' => [
                'hours' => $hours,
                'requests' => $summary['requests'],
                'avg_ms' => $summary['avg_ms'],
                'p50_ms' => $summary['p50_ms'],
                'p95_ms' => $summary['p95_ms'],
                'max_ms' => $summary['max_ms'],
                'error_rate' => $summary['error_rate'],
                'max_memory_mb' => $summary['max_memory_mb'],
                'series' => array_map(fn (array $point): array => [
                    'hour' => $point['hour']->format(DATE_ATOM),
                    'requests' => $point['requests'],
                    'p95_ms' => $point['p95_ms'],
                ], $summary['series']),
                'slowest' => array_map(fn (array $route): array => ['path' => $redactor->redact($route['path'])] + $route, $summary['slowest']),
            ]];
        });
    }

    public function securityFindings(Request $request, string $site): JsonResponse
    {
        return $this->read($request, function () use ($request, $site): array {
            $model = $this->site($request, $site);

            return ['findings' => $model->securityFindings()->limit(100)->get()
                ->map(fn (SecurityFinding $f): array => $this->present->finding($f))->values()->all()];
        });
    }

    public function securityUpdateRuns(Request $request, string $site): JsonResponse
    {
        return $this->read($request, function () use ($request, $site): array {
            $model = $this->site($request, $site);
            $query = PilotTask::where('site_id', $model->id)->with(['site', 'finding', 'findings'])->latest('id');
            if ($request->filled('state')) {
                $query->where('state', (string) $request->query('state'));
            }

            return ['runs' => $query->limit(max(1, min(50, $request->integer('limit', 20))))->get()
                ->map(fn (PilotTask $task): array => $this->present->securityUpdateRun($task))->values()->all()];
        });
    }

    /**
     * @param  callable(): array<string, mixed>  $build
     */
    private function read(Request $request, callable $build): JsonResponse
    {
        try {
            $this->requireScope($request, McpGrant::SCOPE_READ);

            return response()->json($build());
        } catch (PilotApiException $e) {
            return $this->error($e);
        }
    }
}
