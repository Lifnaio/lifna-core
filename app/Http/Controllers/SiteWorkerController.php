<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Jobs\RunScheduledWorkerJob;
use App\Models\Action;
use App\Models\Environment;
use App\Models\EnvironmentWorker;
use App\Models\EnvironmentWorkerRun;
use App\Models\Site;
use App\Services\EnvironmentWorkerService;
use App\Services\LifnaManagedCron;
use App\Services\SelectedEnvironment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** One worker or scheduled job, with its state, run history and logs. */
class SiteWorkerController extends Controller
{
    public function __construct(
        private readonly EnvironmentWorkerService $workers,
        private readonly LifnaManagedCron $cron,
    ) {}

    public function show(Request $request, string $slug, int $worker): View
    {
        [$site, $model, $env] = $this->resolve($slug, $worker);

        if ($model->isSchedule()) {
            $runs = $model->runs()->latest('started_at')->latest('id')->limit(EnvironmentWorkerRun::KEEP_PER_WORKER)->get();
            $selected = $runs->firstWhere('id', $request->integer('run')) ?? $runs->first();

            return view('sites.job-show', [
                'site' => $site,
                'env' => $env,
                'job' => $model,
                'runs' => $runs,
                'selected' => $selected,
                'state' => $this->workers->jobState($model, $runs->first()),
                'failuresThisWeek' => $runs->where('status', 'failed')->filter(fn (EnvironmentWorkerRun $run): bool => $run->started_at->greaterThan(now()->subWeek()))->count(),
            ]);
        }

        $statuses = $this->workers->statuses($env);

        return view('sites.worker-show', [
            'site' => $site,
            'env' => $env,
            'worker' => $model,
            'state' => $this->workers->workerState($model, $env, $statuses),
            'processStates' => $statuses[$model->id] ?? [],
            'logs' => $this->workers->logs($model),
            'changes' => Action::query()->where('environment_id', $env->id)->where('type', 'workers_change')
                ->where('message', 'like', '%"' . $model->name . '"%')
                ->latest('id')->limit(10)->get(),
        ]);
    }

    public function lifnaCron(Request $request, string $slug, SelectedEnvironment $selected): View
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('update', $site);
        $env = $selected->orProduction($site);
        abort_unless($env instanceof Environment, 404);

        $runs = Action::query()->where('environment_id', $env->id)->where('type', 'cron')->latest('id')->limit(EnvironmentWorkerRun::KEEP_PER_WORKER)->get();

        return view('sites.lifna-cron-show', [
            'site' => $site,
            'env' => $env,
            'covers' => $this->cron->covers($env),
            'replaced' => $this->cron->runsFor($env) && $this->cron->replacedByOwnJob($env),
            'next' => $this->cron->waiting($env) ? null : $this->cron->nextRunAt(),
            'runs' => $runs,
            'selected' => $runs->firstWhere('id', $request->integer('run')) ?? $runs->first(),
        ]);
    }

    public function run(Request $request, string $slug, string $envSlug, int $worker): RedirectResponse
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('update', $site);
        $env = Environment::query()->whereBelongsTo($site)->where('slug', $envSlug)->firstOrFail();
        $model = $env->workers()->where('type', 'schedule')->findOrFail($worker);
        if ($env->status !== 'active') {
            return back()->with('error', $env->label() . ' is not running, so the job cannot run now.');
        }
        $userId = $request->user()?->id;

        RunScheduledWorkerJob::dispatch($model, 'manual', $userId);

        return redirect()->route('sites.workers.show', [$site->slug, $model->id])
            ->with('success', "\"{$model->name}\" has started. Its output appears here when it finishes.")
            ->with('runStarted', true);
    }

    /** @return array{Site, EnvironmentWorker, Environment} */
    private function resolve(string $slug, int $worker): array
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('update', $site);
        $model = EnvironmentWorker::query()->whereKey($worker)
            ->whereIn('environment_id', Environment::query()->whereBelongsTo($site)->select('id'))
            ->firstOrFail();
        $env = $model->environment;
        abort_unless($env instanceof Environment, 404);
        app(SelectedEnvironment::class)->use($env);

        return [$site, $model, $env];
    }
}
