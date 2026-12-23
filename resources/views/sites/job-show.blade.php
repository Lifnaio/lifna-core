@php
    $listUrl = route('sites.settings', [$site->slug, 'tab' => 'workers', 'env' => $env->slug]);
    $next = $job->enabled ? $job->nextRunAt() : null;
    $zone = $job->scheduleTimezone();
    $rows = $runs
        ->map(
            fn($run) => [
                'id' => $run->id,
                'started' => $run->started_at,
                'trigger' => $run->trigger === 'manual' ? 'Run now' . ($run->user ? ' by ' . $run->user->name : '') : 'On schedule',
                'duration' => $run->durationLabel(),
                'status' => $run->status,
                'output' => $run->output,
            ],
        )
        ->all();
    // Runs from before history was kept still have the last output on the job itself.
    if ($rows === [] && $job->last_run_at) {
        $rows[] = [
            'id' => 0,
            'started' => $job->last_run_at,
            'trigger' => 'On schedule',
            'duration' => '—',
            'status' => $job->last_run_ok ? 'succeeded' : 'failed',
            'output' => $job->last_run_output,
        ];
    }
    $selectedRow = collect($rows)->firstWhere('id', $selected?->id) ?? ($rows[0] ?? null);
@endphp
<x-app-layout :title="$job->name . ' · ' . $site->name" :currentSite="$site">
    <x-page-header :title="$job->name" :subtitle="'Scheduled job on ' . $env->label()" :breadcrumbs="[
        ['label' => 'Sites', 'url' => route('sites.index')],
        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
        ['label' => 'Workers and jobs', 'url' => $listUrl],
        ['label' => $job->name],
    ]">
        <x-slot:actions>
            @if ($env->status === 'active')
                <form method="POST" action="{{ route('environments.workers.run', [$site->slug, $env->slug, $job->id]) }}">
                    @csrf
                    <x-lifna::button type="submit" size="sm" icon="lucide:play" data-run-now>Run now</x-lifna::button>
                </form>
            @endif
            <x-lifna::button variant="secondary" size="sm" icon="lucide:pencil" :href="route('sites.workers.edit', [$site->slug, $job->id])">Edit</x-lifna::button>
            @include('sites.partials.worker-actions', ['worker' => $job, 'inHeader' => true])
        </x-slot:actions>
    </x-page-header>

    <div class="space-y-8" data-job-show data-state="{{ $state['key'] }}">
        @if ($state['key'] === 'failed')
            <x-lifna::alert tone="danger" :live="false" title="The last run failed at {{ $job->last_run_at?->format('j M, H:i') }} UTC">
                The first error is marked in the output below. Run it again once it is fixed.
                <x-slot:actions><x-lifna::button size="sm" variant="secondary" href="#output-h">See where it stopped</x-lifna::button></x-slot:actions>
            </x-lifna::alert>
        @elseif ($state['key'] === 'paused')
            <x-lifna::alert tone="info" :live="false" title="Paused">It will not run on its schedule until you resume it. Run now still
                works.</x-lifna::alert>
        @endif

        <x-lifna::stats :items="[
            ['label' => 'Status', 'mono' => false, 'value' => $state['label']],
            ['label' => 'Schedule', 'mono' => false, 'value' => \App\Services\CronDescription::describe((string) $job->schedule), 'hint' => $zone],
            ['label' => 'Next run', 'mono' => $next !== null, 'value' => $next ? $next->format('j M, H:i') : 'Paused', 'hint' => $next ? $zone : null],
            ['label' => 'Failed this week', 'value' => (string) $failuresThisWeek, 'hint' => 'last 7 days'],
        ]" />

        <section aria-labelledby="runs-h">
            <h2 id="runs-h" class="mb-3 text-sm font-semibold text-fg">What runs</h2>
            <x-lifna::log-viewer :log="$job->commandLine()" source="{{ $env->label() }} · project root" :compact="true" maxHeight="max-h-40" />
            <p class="mt-2 font-mono text-xs text-fg-muted">{{ $job->schedule }}{{ $zone !== 'UTC' ? ' · ' . $zone : ' · UTC' }}</p>
        </section>

        @include('sites.partials.run-history', [
            'runs' => $rows,
            'selected' => $selectedRow,
            'selectedId' => $selectedRow['id'] ?? null,
            'runUrl' => fn($id) => route('sites.workers.show', [$site->slug, $job->id, 'run' => $id]),
            'logSource' => \Illuminate\Support\Str::slug($job->name),
            'emptyText' => $job->enabled
                ? 'The first run is due ' . ($next ? $next->format('j M, H:i') . ' ' . $zone : 'soon') . '. Run now starts one straight away.'
                : 'Paused, so nothing has run.',
        ])
    </div>
    @if ($state['key'] === 'running' || session('runStarted'))
        <x-poll-guard />
        <script>
            window.lifnaWhenAwake(() => location.reload(), 4000);
        </script>
    @endif
</x-app-layout>
