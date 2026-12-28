@php
    $env = $settingsEnv;
    $canEdit = auth()->user()?->can('update', $site) ?? false;
    $isEveryQueue = fn($worker) => trim((string) $worker->command) === \App\Models\EnvironmentWorker::DRUPAL_QUEUES_COMMAND;
    $describe = fn($worker) => $worker->type === 'queue' || $isEveryQueue($worker) ? 'Drupal queue worker' : 'Custom process';
    $runs = fn($worker) => $isEveryQueue($worker) ? 'Every Drupal queue' : $worker->commandLine();
    $lifnaCron = $workersTab['lifnaCron'];
    $workers = $workersTab['workers'];
    $jobs = $workersTab['jobs'];
    $workerStates = $workersTab['workerStates'];
    $jobStates = $workersTab['jobStates'];
    $failedJobs = $jobs->filter(fn($job) => ($jobStates[$job->id]['key'] ?? null) === 'failed');
    $stoppedWorkers = $workers->filter(fn($worker) => in_array($workerStates[$worker->id]['key'] ?? null, ['failed', 'restarting'], true));
    $lifnaCronFailed = $lifnaCron && $lifnaCron['last']?->status === 'failed';
    $cronMissing = $env->isProduction()
        ? 'Lifna does not run cron on this server, so add it here.'
        : 'Lifna only runs cron for you on Production. Add it here if ' . $env->label() . ' needs it.';
    $when = fn($job) => \App\Services\CronDescription::describe((string) $job->schedule) .
        ($job->scheduleTimezone() !== 'UTC' ? ' (' . $job->scheduleTimezone() . ')' : '');
    $problems = $stoppedWorkers
        ->map(
            fn($worker) => [
                'title' => $worker->name . ($workerStates[$worker->id]['key'] === 'restarting' ? ' keeps restarting' : ' has stopped'),
                'detail' => 'Its log shows the last thing it printed.',
                'url' => route('sites.workers.show', [$site->slug, $worker->id]) . '#logs-h',
                'action' => 'See log',
            ],
        )
        ->concat(
            $failedJobs->map(
                fn($job) => [
                    'title' => $job->name . ' failed at ' . $job->last_run_at?->format('H:i') . ' UTC on ' . $job->last_run_at?->format('j M'),
                    'detail' => 'Its output shows where it stopped.',
                    'url' => route('sites.workers.show', [$site->slug, $job->id]) . '#output-h',
                    'action' => 'See output',
                ],
            ),
        )
        ->when(
            $lifnaCronFailed,
            fn($list) => $list->push([
                'title' =>
                    'Drupal cron failed at ' . $lifnaCron['last']->created_at->format('H:i') . ' UTC on ' . $lifnaCron['last']->created_at->format('j M'),
                'detail' => 'Its output shows where it stopped.',
                'url' => route('sites.jobs.lifna-cron', [$site->slug, 'env' => $env->slug]) . '#output-h',
                'action' => 'See output',
            ]),
        )
        ->values();
@endphp
<x-partials.environment-picker :edits="true" :environments="$settingsEnvironments" :env="$env" :keep="['tab' => 'workers']" />

@if ($problems->isNotEmpty())
    <x-lifna::alert tone="danger" :live="false" class="mb-6" data-workers-attention :title="$problems->count() === 1 ? $problems[0]['title'] : $problems->count() . ' need attention'">
        @if ($problems->count() === 1)
            {{ $problems[0]['detail'] }}
            <x-slot:actions><x-lifna::button size="sm" variant="secondary" :href="$problems[0]['url']">{{ $problems[0]['action'] }}</x-lifna::button></x-slot:actions>
        @else
            <ul class="space-y-1">
                @foreach ($problems as $problem)
                    <li>{{ $problem['title'] }}. <x-lifna::link :href="$problem['url']">{{ $problem['action'] }}<span class="sr-only">:
                                {{ $problem['title'] }}</span></x-lifna::link></li>
                @endforeach
            </ul>
        @endif
    </x-lifna::alert>
@endif

<section aria-labelledby="workers-h" class="mb-10" data-workers-list>
    <div class="mb-3 flex flex-wrap items-end justify-between gap-2">
        <div>
            <h2 id="workers-h" class="text-sm font-semibold text-fg">Workers</h2>
            <p class="text-xs text-fg-muted">Processes that keep running beside the site, such as working through Drupal queues.</p>
        </div>
        @if ($canEdit && $workersTab['supportsWorkers'])
            <x-lifna::button size="sm" icon="lucide:plus" :href="route('sites.workers.create', [$site->slug, 'env' => $env->slug])" data-add-worker>Add worker</x-lifna::button>
        @endif
    </div>
    @unless ($workersTab['supportsWorkers'])
        <x-lifna::alert tone="info" :live="false" class="mb-3" data-workers-unsupported title="This server does not run workers yet">
            Scheduled jobs still run on {{ $env->label() }}. Drupal works through its queues on cron until workers are available here.
        </x-lifna::alert>
    @endunless
    @if ($workers->isEmpty())
        @if ($workersTab['supportsWorkers'])
            <x-lifna::card padding="p-0" data-workers-empty>
                <x-lifna::empty-state :level="3" icon="lucide:cog" title="No workers on {{ $env->label() }}"
                    description="Drupal works through its queues on cron. Add a worker when a queue needs to keep moving between cron runs.">
                    @if ($canEdit)
                        <x-slot:action>
                            <div class="flex flex-wrap justify-center gap-2">
                                <x-lifna::button size="sm" variant="secondary" :href="route('sites.workers.create', [$site->slug, 'env' => $env->slug, 'preset' => 'queue'])">Drupal queue worker</x-lifna::button>
                                <x-lifna::button size="sm" variant="ghost" :href="route('sites.workers.create', [$site->slug, 'env' => $env->slug, 'preset' => 'custom'])">Custom process</x-lifna::button>
                            </div>
                        </x-slot:action>
                    @endif
                </x-lifna::empty-state>
            </x-lifna::card>
        @endif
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
                @foreach ($workers as $worker)
                    @php $state = $workerStates[$worker->id]; @endphp
                    <tr class="max-sm:relative" data-worker-row="{{ $worker->id }}" data-state="{{ $state['key'] }}">
                        <td data-primary class="px-4 py-3">
                            <a href="{{ route('sites.workers.show', [$site->slug, $worker->id]) }}"
                                class="font-medium text-fg underline-offset-2 hover:underline focus-visible:underline">{{ $worker->name }}</a>
                            <span class="mt-0.5 block text-xs text-fg-muted">{{ $describe($worker) }}</span>
                        </td>
                        <td data-label="Runs" class="px-4 py-3"><code @class([
                            'break-all font-mono text-xs',
                            'text-fg-muted' => !$worker->enabled,
                        ])>{{ $runs($worker) }}</code></td>
                        <td data-label="Processes" class="px-4 py-3 font-mono text-xs tabular-nums">{{ $worker->processes }}</td>
                        <td data-label="Status" class="px-4 py-3"><x-lifna::badge :tone="$state['tone']">{{ $state['label'] }}</x-lifna::badge></td>
                        <td data-actions class="px-4 py-3 sm:text-right max-sm:absolute max-sm:right-2 max-sm:top-2 max-sm:!w-auto">
                            @if ($canEdit)
                                @include('sites.partials.worker-actions', ['worker' => $worker])
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-lifna::table>
        <p class="mt-2 text-xs text-fg-muted">{{ $workersTab['processesInUse'] }} of {{ $workersTab['processLimit'] }} processes in use on
            {{ $env->label() }}.</p>
    @endif
</section>

<section aria-labelledby="jobs-h" data-jobs-list>
    <div class="mb-3 flex flex-wrap items-end justify-between gap-2">
        <div>
            <h2 id="jobs-h" class="text-sm font-semibold text-fg">Scheduled jobs</h2>
            <p class="text-xs text-fg-muted">Commands that run at set times. Times are in UTC unless a job says otherwise.</p>
        </div>
        @if ($canEdit)
            <x-lifna::button size="sm" icon="lucide:plus" :href="route('sites.jobs.create', [$site->slug, 'env' => $env->slug])" data-add-job>Add scheduled job</x-lifna::button>
        @endif
    </div>
    @if ($jobs->isEmpty() && !$lifnaCron)
        <x-lifna::card padding="p-0" data-jobs-empty>
            <x-lifna::empty-state :level="3" icon="lucide:calendar-clock" title="Drupal cron is not running on {{ $env->label() }}" :description="$cronMissing">
                @if ($canEdit)
                    <x-slot:action>
                        <x-lifna::button size="sm" variant="secondary" :href="route('sites.jobs.create', [$site->slug, 'env' => $env->slug, 'preset' => 'cron'])">Add Drupal cron</x-lifna::button>
                    </x-slot:action>
                @endif
            </x-lifna::empty-state>
        </x-lifna::card>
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
                    <tr class="max-sm:relative" data-lifna-cron>
                        <td data-primary class="px-4 py-3">
                            <span class="flex flex-wrap items-center gap-2"><a href="{{ route('sites.jobs.lifna-cron', [$site->slug, 'env' => $env->slug]) }}"
                                    class="font-medium text-fg underline-offset-2 hover:underline focus-visible:underline">Drupal cron</a>
                                <x-lifna::badge>Run by Lifna</x-lifna::badge></span>
                            <code class="mt-0.5 block font-mono text-xs text-fg-muted">{{ \App\Services\LifnaManagedCron::COMMAND }}</code>
                            <span class="mt-0.5 block text-xs text-fg-muted">Lifna runs this on {{ $env->label() }}. It stops by itself if you add your own
                                Drupal cron job.</span>
                        </td>
                        <td data-label="When" class="px-4 py-3">Every 15 minutes</td>
                        <td data-label="Next run" class="whitespace-nowrap px-4 py-3 text-fg-muted">
                            {{ $lifnaCron['next'] ? $lifnaCron['next']->format('H:i') . ' UTC' : 'When ' . $env->label() . ' is running' }}</td>
                        <td data-label="Last run" class="whitespace-nowrap px-4 py-3">
                            @if (in_array($last?->status, ['running', 'pending'], true))
                                <span class="text-fg-muted">Running now</span>
                            @elseif ($last)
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
                                <x-lifna::dropdown id="job-lifna-cron" icon="lucide:ellipsis" ariaLabel="Actions for Drupal cron" align="right"
                                    size="sm" variant="ghost">
                                    <x-lifna::dropdown-item icon="lucide:play" data-submit-form="run-lifna-cron">Run now</x-lifna::dropdown-item>
                                    <x-lifna::dropdown-item :href="route('sites.jobs.lifna-cron', [$site->slug, 'env' => $env->slug])" icon="lucide:history">Run history</x-lifna::dropdown-item>
                                    <x-lifna::dropdown-item :href="route('sites.jobs.create', [$site->slug, 'env' => $env->slug, 'preset' => 'cron'])" icon="lucide:calendar-cog">Use my own schedule instead</x-lifna::dropdown-item>
                                </x-lifna::dropdown>
                            @endif
                        </td>
                    </tr>
                @endif
                @foreach ($jobs as $job)
                    @php
                        $state = $jobStates[$job->id];
                        $next = $job->enabled ? $job->nextRunAt() : null;
                    @endphp
                    <tr class="max-sm:relative" data-worker-row="{{ $job->id }}" data-state="{{ $state['key'] }}">
                        <td data-primary class="px-4 py-3">
                            <span class="flex flex-wrap items-center gap-2"><a href="{{ route('sites.workers.show', [$site->slug, $job->id]) }}"
                                    class="font-medium text-fg underline-offset-2 hover:underline focus-visible:underline">{{ $job->name }}</a>
                                @if (in_array($state['key'], ['paused', 'running'], true))
                                    <x-lifna::badge :tone="$state['tone']">{{ $state['key'] === 'paused' ? 'Paused' : 'Running now' }}</x-lifna::badge>
                                @endif
                            </span>
                            <code class="mt-0.5 block break-words font-mono text-xs text-fg-muted">{{ $job->commandLine() }}</code>
                        </td>
                        <td data-label="When" class="px-4 py-3">{{ $when($job) }}</td>
                        <td data-label="Next run" class="whitespace-nowrap px-4 py-3 text-fg-muted">
                            {{ $next ? $next->format('j M, H:i') . ' ' . ($job->scheduleTimezone() === 'UTC' ? 'UTC' : $next->format('T')) : '—' }}</td>
                        <td data-label="Last run" class="whitespace-nowrap px-4 py-3">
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
