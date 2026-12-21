<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Environment;
use App\Models\EnvironmentWorker;
use App\Models\Site;
use App\Services\LifnaManagedCron;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The Add worker and Add scheduled job pages, kept apart because they ask different things. */
class SiteWorkerFormController extends Controller
{
    public function __construct(private readonly LifnaManagedCron $cron) {}

    public function createWorker(Request $request, string $slug): View
    {
        [$site, $env] = $this->resolve($request, $slug);

        return view('sites.worker-form', $this->workerData($site, $env, null));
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

        return $model->isSchedule()
            ? view('sites.job-form', $this->jobData($site, $env, $model, ''))
            : view('sites.worker-form', $this->workerData($site, $env, $model));
    }

    /** @return array<string, mixed> */
    private function workerData(Site $site, Environment $env, ?EnvironmentWorker $worker): array
    {
        $others = $env->workers()->where('enabled', true)->where('type', '!=', 'schedule')
            ->when($worker instanceof EnvironmentWorker, fn ($query) => $query->whereKeyNot($worker?->id))->sum('processes');

        return [
            'site' => $site,
            'env' => $env,
            'worker' => $worker,
            'processRoom' => max(1, EnvironmentWorker::MAX_PROCESSES_PER_ENVIRONMENT - (int) $others),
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
        ];
    }

    /** @return array{Site, Environment} */
    private function resolve(Request $request, string $slug): array
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('update', $site);
        $environments = Environment::query()->whereBelongsTo($site)->where('type', '!=', 'update')->get()
            ->sortBy(fn (Environment $env): array => [$env->isProduction() ? 0 : 1, $env->id]);
        $env = $environments->firstWhere('slug', $request->string('env')->toString()) ?? $environments->first();
        abort_unless($env instanceof Environment, 404);

        return [$site, $env];
    }
}
