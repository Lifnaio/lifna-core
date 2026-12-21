@php
    $env = $settingsEnv;
    $canEdit = auth()->user()?->can('update', $site) ?? false;
    $workerStatus = function ($worker) use ($env, $workersTab) {
        $states = $workersTab['statuses'][$worker->id] ?? [];
        $running = collect($states)->filter(fn($state) => $state === 'running')->count();

        return match (true) {
            !$worker->enabled => ['neutral', 'Paused'],
            $env->status !== 'active' => ['neutral', 'Starts with ' . $env->label()],
            $running === $worker->processes => ['success', 'Running'],
            $running > 0 => ['warning', "{$running} of {$worker->processes} running"],
            default => ['warning', 'Starting'],
        };
    };
    $describe = fn($worker) => $worker->type === 'queue' || trim((string) $worker->command) === \App\Models\EnvironmentWorker::DRUPAL_QUEUES_COMMAND
        ? 'Drupal queue worker'
        : 'Custom process';
    $runs = fn($worker) => trim((string) $worker->command) === \App\Models\EnvironmentWorker::DRUPAL_QUEUES_COMMAND
        ? 'Every Drupal queue'
        : $worker->commandLine();
    $lifnaCron = $workersTab['lifnaCron'];
    $cronMissing = $env->isProduction()
        ? 'Lifna does not run cron on this server, so add it here.'
        : 'Lifna only runs cron for you on Production. Add it here if ' . $env->label() . ' needs it.';
@endphp
<x-partials.environment-picker :environments="$settingsEnvironments" :env="$env" :keep="['tab' => 'workers']" />

<section aria-labelledby="workers-h" class="mb-8" data-workers-list>
    <div class="mb-3 flex flex-wrap items-end justify-between gap-2">
        <div>
            <h2 id="workers-h" class="text-sm font-semibold text-fg">Workers</h2>
            <p class="text-xs text-fg-muted">Processes that keep running beside the site, such as working through Drupal queues.</p>
        </div>
        @if ($canEdit)
            <x-lifna::button size="sm" icon="lucide:plus" :href="route('sites.workers.create', [$site->slug, 'env' => $env->slug])" data-add-worker>Add worker</x-lifna::button>
        @endif
    </div>
    @if ($workersTab['workers']->isEmpty())
        <x-lifna::empty-state :level="3" icon="lucide:cog" title="No workers on {{ $env->label() }}"
            description="Drupal works through its queues on cron. Add a worker if a queue needs to keep moving between cron runs."
            class="rounded-card border border-line bg-surface" />
    @else
        <x-lifna::table caption="Workers on {{ $env->label() }}">
            <thead class="border-b border-line text-left text-xs text-fg-muted">
                <tr>
                    <th scope="col" class="px-4 py-2.5 font-medium">Worker</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Runs</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Processes</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Status</th>
                    <th scope="col" class="px-4 py-2.5"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @foreach ($workersTab['workers'] as $worker)
                    @php [$tone, $label] = $workerStatus($worker); @endphp
                    <tr data-worker-row="{{ $worker->id }}">
                        <td data-primary class="px-4 py-3"><span class="font-medium text-fg">{{ $worker->name }}</span><span
                                class="mt-0.5 block text-xs text-fg-muted">{{ $describe($worker) }}</span></td>
                        <td data-label="Runs" class="px-4 py-3"><code class="break-all font-mono text-xs">{{ $runs($worker) }}</code></td>
                        <td data-label="Processes" class="px-4 py-3 font-mono text-xs">{{ $worker->processes }}</td>
                        <td data-label="Status" class="px-4 py-3"><x-lifna::badge :tone="$tone">{{ $label }}</x-lifna::badge></td>
                        <td data-actions class="px-4 py-3 sm:text-right max-sm:absolute max-sm:right-2 max-sm:top-2 max-sm:!w-auto">
                            @if ($canEdit)
                                @include('sites.partials.worker-actions', ['worker' => $worker])
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-lifna::table>
        <p class="mt-2 text-xs text-fg-muted">{{ $workersTab['processesInUse'] }} of {{ $workersTab['processLimit'] }} processes in use on {{ $env->label() }}.
        </p>
    @endif
</section>

<section aria-labelledby="jobs-h" data-jobs-list>
    <div class="mb-3 flex flex-wrap items-end justify-between gap-2">
        <div>
            <h2 id="jobs-h" class="text-sm font-semibold text-fg">Scheduled jobs</h2>
            <p class="text-xs text-fg-muted">Commands that run at set times. Times are in UTC.</p>
        </div>
        @if ($canEdit)
            <x-lifna::button size="sm" icon="lucide:plus" :href="route('sites.jobs.create', [$site->slug, 'env' => $env->slug])" data-add-job>Add scheduled job</x-lifna::button>
        @endif
    </div>
    @if ($workersTab['jobs']->isEmpty() && !$lifnaCron)
        <x-lifna::empty-state :level="3" icon="lucide:calendar-clock" title="Drupal cron is not running on {{ $env->label() }}" :description="$cronMissing"
            class="rounded-card border border-line bg-surface">
            @if ($canEdit)
                <x-slot:action>
                    <x-lifna::button size="sm" variant="secondary" :href="route('sites.jobs.create', [$site->slug, 'env' => $env->slug, 'preset' => 'cron'])">Add Drupal cron</x-lifna::button>
                </x-slot:action>
            @endif
        </x-lifna::empty-state>
    @else
        @if (!$lifnaCron && !$workersTab['ownCron'])
            <x-lifna::alert tone="info" title="Drupal cron is not running on {{ $env->label() }}" :live="false" class="mb-3" data-cron-missing>
                {{ $cronMissing }}
                @if ($canEdit)
                    <x-slot:actions><x-lifna::button size="sm" variant="secondary" :href="route('sites.jobs.create', [$site->slug, 'env' => $env->slug, 'preset' => 'cron'])">Add Drupal cron</x-lifna::button></x-slot:actions>
                @endif
            </x-lifna::alert>
        @endif
        <x-lifna::table caption="Scheduled jobs on {{ $env->label() }}">
            <thead class="border-b border-line text-left text-xs text-fg-muted">
                <tr>
                    <th scope="col" class="px-4 py-2.5 font-medium">Job</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">When</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Next run</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Last run</th>
                    <th scope="col" class="px-4 py-2.5"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @if ($lifnaCron)
                    @php $last = $lifnaCron['last']; @endphp
                    <tr data-lifna-cron>
                        <td data-primary class="px-4 py-3">
                            <span class="flex flex-wrap items-center gap-2 font-medium text-fg">Drupal cron <x-lifna::badge>Run by Lifna</x-lifna::badge></span>
                            <code class="mt-0.5 block font-mono text-xs text-fg-muted">{{ \App\Services\LifnaManagedCron::COMMAND }}</code>
                            <span class="mt-0.5 block text-xs text-fg-muted">Lifna runs this on {{ $env->label() }}. It stops by itself if you add your own
                                Drupal cron job.</span>
                        </td>
                        <td data-label="When" class="px-4 py-3">Every 15 minutes</td>
                        <td data-label="Next run" class="px-4 py-3 text-fg-muted">{{ $lifnaCron['next']->format('H:i') }} UTC</td>
                        <td data-label="Last run" class="px-4 py-3">
                            @if ($last)
                                <span class="flex items-center gap-1.5"><x-lifna::status-dot :tone="$last->status === 'failed' ? 'danger' : 'success'"
                                        :label="$last->status === 'failed' ? 'Failed' : 'Succeeded'" />{{ $last->created_at->format('j M, H:i') }}{{ $last->status === 'failed' ? ', failed' : '' }}</span>
                            @else
                                <span class="text-fg-muted">Not run yet</span>
                            @endif
                        </td>
                        <td data-actions class="px-4 py-3 sm:text-right max-sm:absolute max-sm:right-2 max-sm:top-2 max-sm:!w-auto">
                            @if ($canEdit)
                                <form method="POST" action="{{ route('environments.run-cron', [$site->slug, $env->slug]) }}" id="run-lifna-cron"
                                    class="hidden">@csrf</form>
                                <x-lifna::dropdown id="job-lifna-cron" icon="lucide:ellipsis" ariaLabel="Actions for Drupal cron" align="right" size="sm"
                                    variant="ghost">
                                    <x-lifna::dropdown-item icon="lucide:play" data-submit-form="run-lifna-cron">Run now</x-lifna::dropdown-item>
                                    <x-lifna::dropdown-item :href="route('sites.jobs.create', [$site->slug, 'env' => $env->slug, 'preset' => 'cron'])" icon="lucide:calendar-cog">Use my own schedule instead</x-lifna::dropdown-item>
                                </x-lifna::dropdown>
                            @endif
                        </td>
                    </tr>
                @endif
                @foreach ($workersTab['jobs'] as $job)
                    @php $next = $job->enabled ? $job->nextRunAt() : null; @endphp
                    <tr data-worker-row="{{ $job->id }}">
                        <td data-primary class="px-4 py-3"><span
                                class="flex flex-wrap items-center gap-2 font-medium text-fg">{{ $job->name }}@unless ($job->enabled)
                                <x-lifna::badge>Paused</x-lifna::badge>
                            @endunless
                        </span><code class="mt-0.5 block break-all font-mono text-xs text-fg-muted">{{ $job->commandLine() }}</code></td>
                    <td data-label="When" class="px-4 py-3">{{ \App\Services\CronDescription::describe((string) $job->schedule) }}</td>
                    <td data-label="Next run" class="px-4 py-3 text-fg-muted">{{ $next ? $next->format('j M, H:i') . ' UTC' : '—' }}</td>
                    <td data-label="Last run" class="px-4 py-3">
                        @if ($job->last_run_at)
                            <span class="flex items-center gap-1.5"><x-lifna::status-dot :tone="$job->last_run_ok ? 'success' : 'danger'"
                                    :label="$job->last_run_ok ? 'Succeeded' : 'Failed'" />{{ $job->last_run_at->format('j M, H:i') }}{{ $job->last_run_ok ? '' : ', failed' }}</span>
                        @else
                            <span class="text-fg-muted">Not run yet</span>
                        @endif
                    </td>
                    <td data-actions class="px-4 py-3 sm:text-right max-sm:absolute max-sm:right-2 max-sm:top-2 max-sm:!w-auto">
                        @if ($canEdit)
                            @include('sites.partials.worker-actions', ['worker' => $job])
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </x-lifna::table>
    @if ($workersTab['lifnaCronReplaced'])
        <p class="mt-2 text-xs text-fg-muted">Lifna's own Drupal cron is off on {{ $env->label() }} because one of these jobs runs drush cron.</p>
    @endif
@endif
</section>
