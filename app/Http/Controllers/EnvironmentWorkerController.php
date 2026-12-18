<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Environment;
use App\Models\EnvironmentWorker;
use App\Models\Site;
use App\Services\EnvironmentWorkerService;
use Closure;
use Cron\CronExpression;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class EnvironmentWorkerController extends Controller
{
    public function __construct(private readonly EnvironmentWorkerService $workers) {}

    public function index(Request $request, string $slug, string $envSlug): View
    {
        [$site, $env] = $this->resolve($slug, $envSlug);
        $workers = $env->workers()->get();

        return view('environments.workers', [
            'site' => $site,
            'env' => $env,
            'workers' => $workers,
            'statuses' => $workers->contains(fn (EnvironmentWorker $worker): bool => $worker->isContinuous()) ? $this->workers->statuses($env) : [],
            'canEdit' => $request->user()?->can('update', $site) ?? false,
            'onPod' => $env->server !== null && ! $env->server->isLocal(),
            'processLimit' => EnvironmentWorker::MAX_PROCESSES_PER_ENVIRONMENT,
            'drupalDefaults' => collect(EnvironmentWorker::drupalDefaults())
                ->map(fn (array $default, string $key): array => $default + ['added' => EnvironmentWorker::hasDrupalDefault($key, $workers)])
                ->all(),
            'processesInUse' => array_sum($workers->filter(fn (EnvironmentWorker $worker): bool => $worker->enabled && $worker->isContinuous())->map(fn (EnvironmentWorker $worker): int => $worker->processes)->all()),
        ]);
    }

    public function store(Request $request, string $slug, string $envSlug): RedirectResponse
    {
        [$site, $env] = $this->resolve($slug, $envSlug);
        $this->authorize('update', $site);
        if ($env->workers()->count() >= EnvironmentWorker::MAX_PER_ENVIRONMENT) {
            return back()->with('error', 'An environment can have at most ' . EnvironmentWorker::MAX_PER_ENVIRONMENT . ' workers and scheduled jobs.');
        }

        $worker = $this->workers->save($env, $request->user(), $this->validated($request, $env));

        return redirect()->route('environments.workers', [$site->slug, $env->slug])
            ->with('success', $this->savedMessage($worker, $env, 'added'));
    }

    public function update(Request $request, string $slug, string $envSlug, int $worker): RedirectResponse
    {
        [$site, $env] = $this->resolve($slug, $envSlug);
        $this->authorize('update', $site);
        $model = $env->workers()->findOrFail($worker);

        $this->workers->save($env, $request->user(), $this->validated($request, $env, $model), $model);

        return redirect()->route('environments.workers', [$site->slug, $env->slug])
            ->with('success', $this->savedMessage($model, $env, 'saved'));
    }

    public function destroy(Request $request, string $slug, string $envSlug, int $worker): RedirectResponse
    {
        [$site, $env] = $this->resolve($slug, $envSlug);
        $this->authorize('update', $site);
        $model = $env->workers()->findOrFail($worker);

        $this->workers->delete($env, $request->user(), $model);

        return redirect()->route('environments.workers', [$site->slug, $env->slug])
            ->with('success', "Removed \"{$model->name}\".");
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, Environment $env, ?EnvironmentWorker $current = null): array
    {
        $type = $request->string('type')->toString();
        $printable = function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
                $fail('Use a single line of printable text.');
            }
        };

        $otherProcesses = (int) $env->workers()
            ->where('enabled', true)
            ->where('type', '!=', 'schedule')
            ->when($current instanceof EnvironmentWorker, fn ($query) => $query->whereKeyNot($current?->id))
            ->sum('processes');
        $processRoom = max(1, EnvironmentWorker::MAX_PROCESSES_PER_ENVIRONMENT - $otherProcesses);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'type' => ['required', Rule::in(EnvironmentWorker::TYPES)],
            'queues' => [Rule::requiredIf($type === 'queue'), 'nullable', 'string', 'max:500', 'regex:/^[A-Za-z0-9_.:\-\s,]*$/'],
            'command' => [Rule::requiredIf($type !== 'queue'), 'nullable', 'string', 'max:1000', $printable],
            'schedule' => [Rule::requiredIf($type === 'schedule'), 'nullable', 'string', 'max:100', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && ! CronExpression::isValidExpression(trim($value))) {
                    $fail('Use a cron expression with five fields, such as */15 * * * *.');
                }
            }],
            'time_limit' => ['nullable', 'integer', 'min:0', 'max:3600'],
            'sleep' => ['nullable', 'integer', 'min:0', 'max:3600'],
            'processes' => ['nullable', 'integer', 'min:1', 'max:' . $processRoom],
            'enabled' => ['nullable', 'boolean'],
        ], [
            'queues.regex' => 'Queue names can use letters, numbers, dots, colons, dashes and underscores.',
            'processes.max' => 'This environment can run ' . EnvironmentWorker::MAX_PROCESSES_PER_ENVIRONMENT . ' worker processes in total, so this worker can use at most :max.',
        ]);
        $data['enabled'] = $request->boolean('enabled');

        return $data;
    }

    private function savedMessage(EnvironmentWorker $worker, Environment $env, string $verb): string
    {
        if ($worker->isSchedule()) {
            $next = $worker->nextRunAt();

            return "Scheduled job {$verb}." . ($worker->enabled && $next ? ' Next run ' . $next->format('j M, H:i') . ' UTC.' : '');
        }

        return ucfirst($worker->typeLabel()) . " {$verb}." . ($env->status === 'active' ? ' Workers on ' . $env->name . ' are restarting with the change.' : ' It starts when ' . $env->name . ' is running.');
    }

    /** @return array{Site, Environment} */
    private function resolve(string $slug, string $envSlug): array
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('view', $site);
        $env = Environment::query()->whereBelongsTo($site)->where('slug', $envSlug)->firstOrFail();

        return [$site, $env];
    }
}
