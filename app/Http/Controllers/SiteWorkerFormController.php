<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Environment;
use App\Models\EnvironmentWorker;
use App\Models\Site;
use App\Services\CronDescription;
use App\Services\LifnaManagedCron;
use App\Services\SelectedEnvironment;
use Cron\CronExpression;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The Add worker and Add scheduled job pages, kept apart because they ask different things. */
class SiteWorkerFormController extends Controller
{
    public function __construct(private readonly LifnaManagedCron $cron) {}

    public function createWorker(Request $request, string $slug): View
    {
        [$site, $env] = $this->resolve($request, $slug);

        return view('sites.worker-form', $this->workerData($site, $env, null) + ['preset' => $request->string('preset')->toString()]);
    }

    public function createJob(Request $request, string $slug): View
    {
        [$site, $env] = $this->resolve($request, $slug);

        return view('sites.job-form', $this->jobData($site, $env, null, $request->string('preset')->toString()));
    }

    public function edit(Request $request, string $slug, int $worker): View
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('update', $site);
        $model = EnvironmentWorker::query()->whereKey($worker)
            ->whereIn('environment_id', Environment::query()->whereBelongsTo($site)->select('id'))
            ->firstOrFail();
        $env = $model->environment;
        abort_unless($env instanceof Environment, 404);
        app(SelectedEnvironment::class)->use($env);

        return $model->isSchedule()
            ? view('sites.job-form', $this->jobData($site, $env, $model, ''))
            : view('sites.worker-form', $this->workerData($site, $env, $model) + ['preset' => '']);
    }

    /** The schedule box asks this as it changes, so the next runs show before anything is saved. */
    public function nextRuns(Request $request, string $slug): JsonResponse
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('update', $site);
        $expression = trim((string) preg_replace('/\s+/', ' ', $request->string('schedule')->toString()));
        $timezone = $request->string('timezone')->toString();
        $timezone = in_array($timezone, \DateTimeZone::listIdentifiers(), true) ? $timezone : 'UTC';
        if (! CronExpression::isValidExpression($expression)) {
            return response()->json(['valid' => false, 'description' => null, 'runs' => []]);
        }

        return response()->json([
            'valid' => true,
            'description' => CronDescription::describe($expression),
            'runs' => CronDescription::nextRuns($expression, 3, $timezone),
            'timezone' => $timezone,
        ]);
    }

    /** @return array<string, mixed> */
    private function workerData(Site $site, Environment $env, ?EnvironmentWorker $worker): array
    {
        return [
            'site' => $site,
            'env' => $env,
            'worker' => $worker,
            'processRoom' => $this->processRoom($env, $worker),
            'choices' => $this->environmentChoices($site),
        ];
    }

    /** @return array<string, mixed> */
    private function jobData(Site $site, Environment $env, ?EnvironmentWorker $job, string $preset): array
    {
        return [
            'site' => $site,
            'env' => $env,
            'job' => $job,
            'preset' => $preset,
            'lifnaCronCovers' => $this->cron->covers($env),
            'choices' => $this->environmentChoices($site),
        ];
    }

    private function processRoom(Environment $env, ?EnvironmentWorker $worker = null): int
    {
        $others = $env->workers()->where('enabled', true)->where('type', '!=', 'schedule')
            ->when($worker instanceof EnvironmentWorker, fn ($query) => $query->whereKeyNot($worker?->id))->sum('processes');

        return max(1, EnvironmentWorker::MAX_PROCESSES_PER_ENVIRONMENT - (int) $others);
    }

    /**
     * What changes on the form when another environment is picked, so nothing already typed is lost.
     *
     * @return list<array{slug: string, label: string, action: string, room: int, cron: bool}>
     */
    private function environmentChoices(Site $site): array
    {
        return array_values($this->environments($site)->map(fn (Environment $env): array => [
            'slug' => $env->slug,
            'label' => $env->label(),
            'action' => route('environments.workers.store', [$site->slug, $env->slug]),
            'room' => $this->processRoom($env),
            'cron' => $this->cron->covers($env),
        ])->all());
    }

    /** @return Collection<int, Environment> */
    private function environments(Site $site): Collection
    {
        return Environment::query()->whereBelongsTo($site)->where('type', '!=', 'update')->get()
            ->sortBy(fn (Environment $env): array => [$env->isProduction() ? 0 : 1, $env->id])->values();
    }

    /** @return array{Site, Environment} */
    private function resolve(Request $request, string $slug): array
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('update', $site);
        $environments = $this->environments($site);
        $retyped = $request->old('env');
        $env = is_string($retyped) ? $environments->firstWhere('slug', $retyped) : app(SelectedEnvironment::class)->orProduction($site);
        abort_unless($env instanceof Environment, 404);

        return [$site, $env];
    }
}
