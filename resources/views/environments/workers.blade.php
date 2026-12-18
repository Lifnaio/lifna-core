<x-app-layout :title="$site->name . ' · ' . $env->name . ' · Workers'" :currentSite="$site">
    @php
        $continuous = $workers->reject(fn($worker) => $worker->isSchedule());
        $schedules = $workers->filter(fn($worker) => $worker->isSchedule());
        $openNew = $canEdit && old('form_id') === 'new';
        $addButton =
            'inline-flex shrink-0 items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-sm font-semibold text-slate-700 shadow-sm hover:border-purple-300 hover:text-purple-800';
    @endphp

    <x-page-header title="Settings" icon="lucide:sliders-horizontal" :breadcrumbs="[
        ['label' => 'Sites', 'url' => route('sites.index')],
        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
        ['label' => $env->name, 'url' => route('environments.show', [$site->slug, $env->slug])],
        ['label' => 'Settings', 'url' => route('environments.settings', [$site->slug, $env->slug])],
        ['label' => 'Workers'],
    ]">
        <x-slot:meta><span>Queue workers, long-running processes and scheduled jobs for <span
                    class="font-medium text-slate-700">{{ $env->name }}</span>.</span></x-slot:meta>
    </x-page-header>

    @include('environments.partials.settings-open', ['current' => 'workers'])

    @if ($onPod)
        <x-alert tone="warning" class="mb-6">{{ $env->name }} runs on a Pod, which cannot run workers or scheduled jobs yet. You can set them up
            now and they start once Pods support them.</x-alert>
    @endif
    @unless ($canEdit)
        <x-alert tone="info" class="mb-6">Only the site owner and agency admins can change workers.</x-alert>
    @endunless

    <div class="space-y-6 pb-12">
        <x-card>
            <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h2 class="text-base font-semibold text-slate-900">Background workers</h2>
                    <p class="mt-1 max-w-3xl text-sm text-slate-500">Each process runs in its own container next to {{ $env->name }}, with the same code,
                        database and variables. Lifna restarts it whenever it stops and after every deploy.</p>
                </div>
                <div class="flex w-full shrink-0 items-center gap-3 sm:w-auto">
                    <x-usage-meter label="Processes" :used="$processesInUse" :quota="$processLimit" unit="" :decimals="0" class="w-full sm:w-56" />
                    @if ($canEdit && $continuous->isNotEmpty())
                        <button type="button" data-worker-new-open data-type="queue" class="{{ $addButton }}">
                            <iconify-icon icon="lucide:plus" class="text-base"></iconify-icon> Add
                        </button>
                    @endif
                </div>
            </div>

            @if ($continuous->isEmpty())
                <div
                    class="mt-5 flex flex-col items-center gap-3 rounded-lg border border-dashed border-slate-200 px-4 py-6 text-center text-sm text-slate-500">
                    <p>No background workers yet. A queue worker processes Drupal queues as items arrive instead of only during cron.</p>
                    @if ($canEdit)
                        <x-button type="button" size="sm" icon="lucide:plus" data-worker-new-open data-type="queue">Add a worker</x-button>
                    @endif
                </div>
            @else
                <ul class="mt-5 divide-y divide-slate-100 rounded-lg border border-slate-200">
                    @foreach ($continuous as $worker)
                        @include('environments.partials.worker-row', ['worker' => $worker, 'states' => $statuses[$worker->id] ?? []])
                    @endforeach
                </ul>
            @endif
        </x-card>

        <x-card>
            <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                <div>
                    <h2 class="text-base font-semibold text-slate-900">Scheduled jobs</h2>
                    <p class="mt-1 max-w-3xl text-sm text-slate-500">Commands that run inside the {{ $env->name }} container on a cron schedule. A run that
                        is
                        still going when the next one is due is not started twice.</p>
                </div>
                @if ($canEdit && $schedules->isNotEmpty())
                    <button type="button" data-worker-new-open data-type="schedule" class="{{ $addButton }} self-start">
                        <iconify-icon icon="lucide:plus" class="text-base"></iconify-icon> Add
                    </button>
                @endif
            </div>

            @if ($schedules->isEmpty())
                <div
                    class="mt-5 flex flex-col items-center gap-3 rounded-lg border border-dashed border-slate-200 px-4 py-6 text-center text-sm text-slate-500">
                    <p>
                        No scheduled jobs yet.
                        @if ($env->isProduction())
                            Lifna runs <code class="rounded bg-slate-100 px-1 font-mono text-xs">drush cron</code> on {{ $env->name }} every 15 minutes until
                            you add a job that does.
                        @endif
                    </p>
                    @if ($canEdit)
                        <x-button type="button" size="sm" icon="lucide:plus" data-worker-new-open data-type="schedule">Add a scheduled job</x-button>
                    @endif
                </div>
            @else
                <ul class="mt-5 divide-y divide-slate-100 rounded-lg border border-slate-200">
                    @foreach ($schedules as $worker)
                        @include('environments.partials.worker-row', ['worker' => $worker, 'states' => []])
                    @endforeach
                </ul>
            @endif
        </x-card>

        <x-card title="How workers run">
            <ul class="grid gap-3 text-sm text-slate-600 sm:grid-cols-2">
                <li class="flex gap-2"><iconify-icon icon="lucide:refresh-cw" class="mt-0.5 text-base text-slate-400"></iconify-icon>
                    <span>Most Drush commands finish when there is nothing left to do. A worker runs its command again after the restart delay, so it keeps
                        going for as long as the environment runs.</span>
                </li>
                <li class="flex gap-2"><iconify-icon icon="lucide:rocket" class="mt-0.5 text-base text-slate-400"></iconify-icon>
                    <span>Workers restart after each successful deploy so they pick up the new code, and stop while the environment is paused.</span>
                </li>
                <li class="flex gap-2"><iconify-icon icon="lucide:user" class="mt-0.5 text-base text-slate-400"></iconify-icon>
                    <span>Everything runs as <code class="rounded bg-slate-100 px-1 font-mono text-xs">www-data</code> from the project root, and only
                        reaches this site's own containers. Keep secrets in <a href="{{ route('environments.env-vars', [$site->slug, $env->slug]) }}"
                            class="font-medium text-purple-700 hover:text-purple-800">Variables</a>.</span>
                </li>
                <li class="flex gap-2"><iconify-icon icon="lucide:history" class="mt-0.5 text-base text-slate-400"></iconify-icon>
                    <span>Every change is recorded in the environment's activity. Scheduled jobs show the result of their last run here.</span>
                </li>
            </ul>
        </x-card>
    </div>

    @if ($canEdit)
        @include('environments.partials.worker-new-dialog')
    @endif

    @vite('resources/js/worker-form.js')
    @include('environments.partials.settings-close')
</x-app-layout>
