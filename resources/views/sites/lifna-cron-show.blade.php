@php
    $listUrl = route('sites.settings', [$site->slug, 'tab' => 'workers', 'env' => $env->slug]);
    $status = ['success' => 'succeeded', 'failed' => 'failed', 'running' => 'running', 'pending' => 'running', 'cancelled' => 'cancelled'];
    $rows = $runs
        ->map(
            fn($run) => [
                'id' => $run->id,
                'started' => $run->started_at ?? $run->created_at,
                'trigger' => $run->user_id ? 'Run now' : 'On schedule',
                'duration' => $run->duration_seconds !== null ? $run->duration_seconds . ' s' : '—',
                'status' => $status[$run->status] ?? 'failed',
                'output' => $run->log,
            ],
        )
        ->all();
    $selectedRow = collect($rows)->firstWhere('id', $selected?->id) ?? ($rows[0] ?? null);
    $last = $rows[0] ?? null;
@endphp
<x-app-layout :title="'Drupal cron · ' . $site->name" :currentSite="$site">
    <x-page-header title="Drupal cron" :subtitle="'Run by Lifna on ' . $env->label()" :breadcrumbs="[
        ['label' => 'Sites', 'url' => route('sites.index')],
        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
        ['label' => 'Workers and jobs', 'url' => $listUrl],
        ['label' => 'Drupal cron'],
    ]">
        <x-slot:actions>
            <form method="POST" action="{{ route('environments.run-cron', [$site->slug, $env->slug]) }}">
                @csrf
                <x-lifna::button type="submit" size="sm" icon="lucide:play">Run now</x-lifna::button>
            </form>
            @if ($covers)
                <x-lifna::button variant="secondary" size="sm" icon="lucide:calendar-cog" :href="route('sites.jobs.create', [$site->slug, 'env' => $env->slug, 'preset' => 'cron'])">Use my own schedule</x-lifna::button>
            @endif
        </x-slot:actions>
    </x-page-header>

    <div class="space-y-8" data-lifna-cron-show>
        @if (!$covers)
            <x-lifna::alert tone="info" :live="false" title="Lifna is not running cron on {{ $env->label() }}">
                {{ $replaced ? 'One of your scheduled jobs runs drush cron, so Lifna stepped back. Runs from before are below.' : 'Lifna only runs cron for you on Production. Runs started with Run now are below.' }}
            </x-lifna::alert>
        @endif

        <x-lifna::stats :items="[
            ['label' => 'Status', 'mono' => false, 'value' => $covers ? 'On' : 'Off'],
            ['label' => 'Schedule', 'mono' => false, 'value' => 'Every 15 minutes', 'hint' => 'UTC'],
            [
                'label' => 'Next run',
                'value' => $covers && $next ? $next->format('H:i') : '—',
                'hint' => $covers ? ($next ? 'UTC' : 'When ' . $env->label() . ' is running') : null,
            ],
            [
                'label' => 'Last run',
                'mono' => false,
                'value' => $last ? ucfirst($last['status']) : 'Not yet',
                'hint' => $last ? $last['started']->format('j M, H:i') . ' UTC' : null,
            ],
        ]" />

        <section aria-labelledby="runs-h">
            <h2 id="runs-h" class="mb-3 text-sm font-semibold text-fg">What runs</h2>
            <x-lifna::log-viewer :log="\App\Services\LifnaManagedCron::COMMAND" source="{{ $env->label() }} · project root" :compact="true" maxHeight="max-h-40" />
        </section>

        @include('sites.partials.run-history', [
            'runs' => $rows,
            'selected' => $selectedRow,
            'selectedId' => $selectedRow['id'] ?? null,
            'runUrl' => fn($id) => route('sites.jobs.lifna-cron', [$site->slug, 'env' => $env->slug, 'run' => $id]),
            'logSource' => 'drupal-cron-' . $env->slug,
            'emptyText' => $covers && $next ? 'The first run is due at ' . $next->format('H:i') . ' UTC.' : 'Nothing has run here yet.',
        ])
    </div>
</x-app-layout>
