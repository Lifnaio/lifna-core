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

class EnvironmentWorkerController extends Controller
{
    public function __construct(private readonly EnvironmentWorkerService $workers) {}

    /** Workers and scheduled jobs live in the site's Settings now, with this environment picked. */
    public function index(string $slug, string $envSlug): RedirectResponse
    {
        [$site, $env] = $this->resolve($slug, $envSlug);

        return redirect()->route('sites.settings', [$site->slug, 'tab' => 'workers', 'env' => $env->slug]);
    }

    public function store(Request $request, string $slug, string $envSlug): RedirectResponse
    {
        [$site, $env] = $this->resolve($slug, $envSlug);
        $this->authorize('update', $site);
        if ($env->workers()->count() >= EnvironmentWorker::MAX_PER_ENVIRONMENT) {
            return back()->with('error', 'An environment can have at most ' . EnvironmentWorker::MAX_PER_ENVIRONMENT . ' workers and scheduled jobs.');
        }

        $worker = $this->workers->save($env, $request->user(), $this->validated($request, $env));

        return redirect()->route('sites.settings', [$site->slug, 'tab' => 'workers', 'env' => $env->slug])
            ->with('success', $this->savedMessage($worker, $env, 'added'));
    }

    public function update(Request $request, string $slug, string $envSlug, int $worker): RedirectResponse
    {
        [$site, $env] = $this->resolve($slug, $envSlug);
        $this->authorize('update', $site);
        $model = $env->workers()->findOrFail($worker);

        $this->workers->save($env, $request->user(), $this->validated($request, $env, $model), $model);

        return redirect()->route('sites.settings', [$site->slug, 'tab' => 'workers', 'env' => $env->slug])
            ->with('success', $this->savedMessage($model, $env, 'saved'));
    }

    public function destroy(Request $request, string $slug, string $envSlug, int $worker): RedirectResponse
    {
        [$site, $env] = $this->resolve($slug, $envSlug);
        $this->authorize('update', $site);
        $model = $env->workers()->findOrFail($worker);

        $this->workers->delete($env, $request->user(), $model);

        return redirect()->route('sites.settings', [$site->slug, 'tab' => 'workers', 'env' => $env->slug])
            ->with('success', "Removed \"{$model->name}\".");
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, Environment $env, ?EnvironmentWorker $current = null): array
    {
        // The Add worker form offers "every Drupal queue", which is a custom process running Lifna's queue command.
        if ($request->input('type') === 'queue' && $request->input('queue_scope') === 'all') {
            $request->merge(['type' => 'custom', 'command' => EnvironmentWorker::DRUPAL_QUEUES_COMMAND, 'queues' => null]);
        }
        // The schedule picker's last option hands over to the cron expression box.
        if ($request->input('schedule') === 'custom') {
            $request->merge(['schedule' => $request->input('schedule_custom')]);
        }
        $type = $request->string('type')->toString();
        $printable = function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
                $fail('Use a single line of printable text.');
            }
        };

        $duplicateCron = function (string $attribute, mixed $value, Closure $fail) use ($request, $env, $current, $type): void {
            $job = new EnvironmentWorker(['type' => $type, 'command' => is_string($value) ? $value : '']);
            if (! $request->boolean('enabled') || ! $job->isSchedule() || ! $job->runsDrupalCron()) {
                return;
            }
            $other = $env->workers()->where('type', 'schedule')->where('enabled', true)
                ->when($current instanceof EnvironmentWorker, fn ($query) => $query->whereKeyNot($current?->id))
                ->get()->first(fn (EnvironmentWorker $worker): bool => $worker->runsDrupalCron());
            if ($other instanceof EnvironmentWorker) {
                $fail("\"{$other->name}\" already runs Drupal cron here. Edit, pause or remove it first, so cron does not run twice.");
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
            'command' => [Rule::requiredIf($type !== 'queue'), 'nullable', 'string', 'max:1000', $printable, $duplicateCron],
            'schedule' => [Rule::requiredIf($type === 'schedule'), 'nullable', 'string', 'max:100', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && ! CronExpression::isValidExpression(trim($value))) {
                    $fail('Use a cron expression with five fields, such as */15 * * * *.');
                }
            }],
            'timezone' => ['nullable', 'string', 'timezone:all'],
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

            return "Scheduled job {$verb}." . ($worker->enabled && $next ? ' Next run ' . $next->format('j M, H:i') . ' ' . $worker->scheduleTimezone() . '.' : '');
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
