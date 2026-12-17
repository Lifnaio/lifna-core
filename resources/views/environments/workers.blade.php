<x-app-layout :title="$site->name . ' · ' . $env->name . ' · Workers'" :currentSite="$site">
    @php
        $continuous = $workers->reject(fn($worker) => $worker->isSchedule());
        $schedules = $workers->filter(fn($worker) => $worker->isSchedule());
        $openNew = old('form_id') === 'new' || ($workers->isEmpty() && $canEdit);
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
                <x-usage-meter label="Processes" :used="$processesInUse" :quota="$processLimit" unit="" :decimals="0" class="w-full shrink-0 sm:w-56" />
            </div>

            @if ($continuous->isEmpty())
                <p class="mt-5 rounded-lg border border-dashed border-slate-200 px-4 py-6 text-center text-sm text-slate-500">No background workers yet.
                    Add a queue worker to process Drupal queues continuously instead of only during cron.</p>
            @else
                <ul class="mt-5 divide-y divide-slate-100 rounded-lg border border-slate-200">
                    @foreach ($continuous as $worker)
                        @include('environments.partials.worker-row', ['worker' => $worker, 'states' => $statuses[$worker->id] ?? []])
                    @endforeach
                </ul>
            @endif
        </x-card>

        <x-card>
            <div>
                <h2 class="text-base font-semibold text-slate-900">Scheduled jobs</h2>
                <p class="mt-1 max-w-3xl text-sm text-slate-500">Commands that run inside the {{ $env->name }} container on a cron schedule. A run that is
                    still going when the next one is due is not started twice.</p>
            </div>

            @if ($schedules->isEmpty())
                <p class="mt-5 rounded-lg border border-dashed border-slate-200 px-4 py-6 text-center text-sm text-slate-500">
                    No scheduled jobs yet.
                    @if ($env->isProduction())
                        Lifna runs <code class="rounded bg-slate-100 px-1 font-mono text-xs">drush cron</code> on {{ $env->name }} every 15 minutes until
                        you add a job that does.
                    @endif
                </p>
            @else
                <ul class="mt-5 divide-y divide-slate-100 rounded-lg border border-slate-200">
                    @foreach ($schedules as $worker)
                        @include('environments.partials.worker-row', ['worker' => $worker, 'states' => []])
                    @endforeach
                </ul>
            @endif
        </x-card>

        @if ($canEdit)
            <x-card>
                <details class="group" data-worker-new {{ $openNew ? 'open' : '' }}>
                    <summary class="flex cursor-pointer list-none items-center justify-between gap-3">
                        <span>
                            <span class="block text-base font-semibold text-slate-900">Add a worker or scheduled job</span>
                            <span class="mt-1 block text-sm text-slate-500">Choose what it does, then check the command preview before you add it.</span>
                        </span>
                        <span
                            class="inline-flex items-center gap-1.5 rounded-lg bg-purple-700 px-4 py-2 text-sm font-semibold text-white shadow-sm group-open:hidden">
                            <iconify-icon icon="lucide:plus" class="text-base"></iconify-icon> New
                        </span>
                        <iconify-icon icon="lucide:chevron-up" class="hidden text-lg text-slate-400 group-open:block"></iconify-icon>
                    </summary>
                    <div class="mt-5">
                        @include('environments.partials.worker-form', ['worker' => null])
                    </div>
                </details>
            </x-card>
        @endif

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

    @vite('resources/js/worker-form.js')
    @include('environments.partials.settings-close')
</x-app-layout>
