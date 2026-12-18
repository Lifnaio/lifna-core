@php
    $fmt = fn(?int $ms) => \App\Services\PerformanceService::formatDuration($ms);
    $pct = fn(?float $rate) => $rate === null ? '–' : number_format($rate * 100, $rate > 0 && $rate < 0.001 ? 2 : 1) . '%';
    $trackErrors = config('lifna.error_tracking.enabled');
@endphp
<x-app-layout title="Radar — {{ $site->name }}" :currentSite="$site">
    <div class="max-w-5xl mx-auto space-y-6">
        <x-page-header title="Radar" subtitle="Errors, response times and logs for every environment of {{ $site->name }}." icon="lucide:radar"
            :breadcrumbs="[
                ['label' => 'Sites', 'url' => route('sites.index')],
                ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
                ['label' => 'Radar'],
            ]" />

        @if ($env === null)
            <x-card>
                <x-empty-state icon="lucide:radar" title="Nothing to watch yet"
                    description="Radar starts reporting as soon as this site has an environment serving pages." />
            </x-card>
        @else
            <section aria-labelledby="radar-environments">
                <h2 id="radar-environments" class="sr-only">Environments</h2>
                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3" data-radar-environments>
                    @foreach ($overview as $row)
                        @php($isSelected = $row['env']->id === $env->id)
                        <a href="{{ route('sites.radar', [$site->slug, 'env' => $row['env']->slug]) }}" data-radar-env="{{ $row['env']->slug }}"
                            @if ($isSelected) aria-current="true" @endif @class([
                                'block rounded-xl border bg-white px-4 py-3 shadow-sm transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-500',
                                'border-purple-400 ring-1 ring-purple-300' => $isSelected,
                                'border-slate-200 hover:border-purple-200' => !$isSelected,
                            ])>
                            <div class="flex items-center justify-between gap-2">
                                <span class="flex min-w-0 items-center gap-2">
                                    <iconify-icon icon="lucide:git-branch" class="shrink-0 text-slate-400"></iconify-icon>
                                    <span class="truncate font-semibold text-slate-900">{{ $row['env']->name }}</span>
                                </span>
                                @if ($trackErrors && $row['open_issues'] > 0)
                                    <x-badge tone="danger" icon="lucide:bug">{{ $row['open_issues'] }} open</x-badge>
                                @elseif ($trackErrors)
                                    <x-badge tone="success" icon="lucide:circle-check">Clear</x-badge>
                                @endif
                            </div>
                            <dl class="mt-3 grid grid-cols-3 gap-2 text-sm">
                                <div>
                                    <dt class="text-[11px] text-slate-500">p95</dt>
                                    <dd class="font-semibold tabular-nums text-slate-900">{{ $fmt($row['p95_ms']) }}</dd>
                                </div>
                                <div>
                                    <dt class="text-[11px] text-slate-500">5xx</dt>
                                    <dd class="font-semibold tabular-nums {{ ($row['error_rate'] ?? 0) > 0 ? 'text-red-600' : 'text-slate-900' }}">
                                        {{ $pct($row['error_rate']) }}</dd>
                                </div>
                                <div>
                                    <dt class="text-[11px] text-slate-500">Requests</dt>
                                    <dd class="font-semibold tabular-nums text-slate-900">{{ number_format($row['requests']) }}</dd>
                                </div>
                            </dl>
                            @if ($row['new_issues'] > 0)
                                <p class="mt-2 text-xs font-medium text-red-600">
                                    {{ trans_choice('{1} :count new issue in the last 24 hours|[2,*] :count new issues in the last 24 hours', $row['new_issues']) }}
                                </p>
                            @endif
                        </a>
                    @endforeach
                </div>
                <p class="mt-2 text-xs text-slate-500">Last 24 hours. Pick an environment to see its details below.</p>
            </section>

            @if ($trackErrors)
                <x-card title="Open issues on {{ $env->name }}" subtitle="Unhandled errors, grouped by cause. Most recently seen first." padding="p-0"
                    data-radar-issues>
                    <x-slot:actions>
                        <x-button variant="secondary" size="sm" icon="lucide:arrow-right" :href="route('environments.issues', [$site->slug, $env->slug])">All issues</x-button>
                    </x-slot:actions>
                    @if ($issues->isEmpty())
                        <x-empty-state icon="lucide:party-popper" title="No open issues"
                            description="Uncaught exceptions and PHP fatal errors on {{ $env->name }} will show up here." />
                    @else
                        <ul class="divide-y divide-slate-100">
                            @foreach ($issues as $issue)
                                <li>
                                    <a href="{{ route('environments.issues.show', [$site->slug, $env->slug, $issue->id]) }}"
                                        class="flex flex-col gap-2 px-5 py-3 hover:bg-slate-50 sm:flex-row sm:items-center sm:justify-between">
                                        <div class="min-w-0">
                                            <p class="truncate font-semibold text-slate-900">{{ $issue->type }}</p>
                                            <p class="truncate text-sm text-slate-600">{{ $issue->message }}</p>
                                        </div>
                                        <dl class="flex shrink-0 gap-6 text-sm">
                                            <div>
                                                <dt class="text-xs text-slate-500">Events</dt>
                                                <dd class="font-semibold text-slate-900">{{ number_format($issue->occurrences) }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs text-slate-500">Last seen</dt>
                                                <dd class="text-slate-900" title="{{ $issue->last_seen_at->toIso8601String() }}">
                                                    {{ $issue->last_seen_at->diffForHumans() }}</dd>
                                            </div>
                                        </dl>
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </x-card>
            @endif

            @if ($performance !== null)
                <x-card title="Performance on {{ $env->name }}" subtitle="95th percentile response time per hour, last 24 hours." data-radar-performance>
                    <x-slot:actions>
                        <x-button variant="secondary" size="sm" icon="lucide:arrow-right" :href="route('environments.performance', [$site->slug, $env->slug])">Details</x-button>
                    </x-slot:actions>
                    @if ($performance['requests'] === 0)
                        <x-empty-state icon="lucide:gauge" title="No requests recorded yet"
                            description="Timings appear about a minute after {{ $env->name }} serves its first pages." />
                    @else
                        <dl class="mb-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
                            @foreach ([['Median', $fmt($performance['p50_ms'])], ['95th percentile', $fmt($performance['p95_ms'])], ['Requests', number_format($performance['requests'])], ['Server errors', $pct($performance['error_rate'])]] as [$label, $value])
                                <div class="rounded-lg bg-slate-50 px-3 py-2">
                                    <dt class="text-xs text-slate-500">{{ $label }}</dt>
                                    <dd class="mt-0.5 text-lg font-semibold tabular-nums text-slate-950">{{ $value }}</dd>
                                </div>
                            @endforeach
                        </dl>
                        @include('environments.partials.performance-bars', ['series' => $performance['series'], 'height' => 'h-28'])
                        @if ($performance['slowest'] !== [])
                            <h3 class="mt-5 mb-2 text-xs font-medium uppercase tracking-wide text-slate-500">Slowest pages</h3>
                            <ul class="divide-y divide-slate-100 text-sm">
                                @foreach (array_slice($performance['slowest'], 0, 5) as $route)
                                    <li class="flex items-center justify-between gap-4 py-2">
                                        <span class="min-w-0 truncate">
                                            <span
                                                class="mr-1.5 rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[11px] text-slate-600">{{ $route['method'] }}</span>
                                            <span class="font-mono text-slate-900">{{ $route['path'] }}</span>
                                        </span>
                                        <span class="shrink-0 font-semibold tabular-nums text-slate-900">{{ $fmt($route['avg_ms']) }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    @endif
                </x-card>
            @endif

            <x-card title="Logs" subtitle="Drupal's own log of warnings, errors and notices on {{ $env->name }}.">
                <x-slot:actions>
                    <x-button variant="secondary" size="sm" icon="lucide:scroll-text" :href="route('environments.drupal-logs', [$site->slug, $env->slug])">Open logs</x-button>
                </x-slot:actions>
                <p class="text-sm text-slate-600">
                    Want logs and traces in your own tools?
                    <a href="{{ route('sites.settings', $site->slug) }}#logs" class="font-medium text-purple-700 hover:text-purple-900">Ship logs to
                        Logz.io</a>
                    or <a href="{{ route('sites.settings', $site->slug) }}#performance" class="font-medium text-purple-700 hover:text-purple-900">connect New
                        Relic</a>.
                </p>
            </x-card>
        @endif
    </div>
</x-app-layout>
