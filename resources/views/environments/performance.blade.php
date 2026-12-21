@php
    $fmt = fn(?int $ms) => \App\Services\PerformanceService::formatDuration($ms);
    $hasData = $summary['requests'] > 0;
    $errorRate = $summary['error_rate'];
@endphp
<x-app-layout :title="$env->name . ' — Performance'" :currentSite="$site">
    <div class="max-w-5xl mx-auto space-y-6">
        <x-page-header title="Performance — {{ $env->name }}" subtitle="How fast Drupal answers page requests on this environment." :breadcrumbs="[
            ['label' => 'Sites', 'url' => route('sites.index')],
            ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
            ['label' => $env->name, 'url' => route('environments.show', [$site->slug, $env->slug])],
            ['label' => 'Performance'],
        ]">
            <x-slot:actions>
                @if ($newRelic)
                    <x-button variant="secondary" icon="lucide:external-link" href="https://one.newrelic.com/nr1-core?filters=%28domain%20%3D%20%27APM%27%29"
                        target="_blank" rel="noopener">Open New Relic</x-button>
                @endif
            </x-slot:actions>
        </x-page-header>

        @include('environments.partials.tabs', ['current' => 'performance'])

        <nav class="flex flex-wrap gap-2" aria-label="Time range">
            @foreach ($ranges as $value => $label)
                <a href="{{ route('environments.performance', [$site->slug, $env->slug, 'hours' => $value]) }}" @class([
                    'px-3 py-1.5 rounded-lg text-sm font-medium border',
                    'bg-accent-solid text-accent-on border-accent' => $hours === $value,
                    'bg-surface text-fg-muted border-line hover:bg-subtle' => $hours !== $value,
                ])
                    @if ($hours === $value) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
        </nav>

        @if (!$hasData)
            <x-card>
                <x-empty-state icon="lucide:gauge" title="No requests recorded yet"
                    description="Timings appear about a minute after {{ $env->name }} serves its first pages. Environments started before performance tracking was turned on pick it up at their next restart or deploy." />
            </x-card>
        @else
            <dl class="grid grid-cols-2 gap-3 sm:grid-cols-5" data-performance-stats>
                @foreach ([['label' => 'Median', 'value' => $fmt($summary['p50_ms']), 'hint' => 'p50 response'], ['label' => '95th percentile', 'value' => $fmt($summary['p95_ms']), 'hint' => '1 in 20 is slower'], ['label' => 'Requests', 'value' => number_format($summary['requests']), 'hint' => 'served by PHP'], ['label' => 'Server errors', 'value' => number_format($errorRate * 100, $errorRate > 0 && $errorRate < 0.001 ? 2 : 1) . '%', 'hint' => '5xx responses'], ['label' => 'Peak memory', 'value' => $summary['max_memory_mb'] . ' MB', 'hint' => 'one request']] as $stat)
                    <div class="rounded-xl border border-line bg-surface px-4 py-3 shadow-sm">
                        <dt class="text-xs text-fg-muted">{{ $stat['label'] }}</dt>
                        <dd class="mt-1 text-xl font-semibold tabular-nums text-fg">{{ $stat['value'] }}</dd>
                        <dd class="text-[11px] text-fg-subtle">{{ $stat['hint'] }}</dd>
                    </div>
                @endforeach
            </dl>

            <x-card title="Response time" subtitle="95th percentile per hour. Hover a bar for the hour's numbers.">
                <x-slot:actions>
                    <div class="flex items-center gap-3 text-xs text-fg-muted">
                        <span class="inline-flex items-center gap-1.5"><span class="h-2 w-2 rounded-full bg-accent-soft-active"></span>Under 800 ms</span>
                        <span class="inline-flex items-center gap-1.5"><span class="h-2 w-2 rounded-full bg-accent"></span>800 ms to 2 s</span>
                        <span class="inline-flex items-center gap-1.5"><span class="h-2 w-2 rounded-full bg-accent-solid"></span>Over 2 s</span>
                    </div>
                </x-slot:actions>
                @include('environments.partials.performance-bars', ['series' => $summary['series'], 'height' => 'h-40'])
            </x-card>

            <x-card title="Slowest pages" subtitle="Average response time per page, IDs grouped together. Pages need 3 or more requests to be listed."
                padding="p-0">
                @if ($summary['slowest'] === [])
                    <p class="px-5 py-4 text-sm text-fg-muted">No page has had enough requests yet.</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="min-w-full text-sm">
                            <thead class="bg-subtle text-left text-xs text-fg-muted">
                                <tr>
                                    <th class="px-5 py-2 font-medium">Page</th>
                                    <th class="px-3 py-2 font-medium text-right">Average</th>
                                    <th class="px-3 py-2 font-medium text-right">Slowest</th>
                                    <th class="px-3 py-2 font-medium text-right">Requests</th>
                                    <th class="px-5 py-2 font-medium text-right">5xx</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-line">
                                @foreach ($summary['slowest'] as $route)
                                    <tr>
                                        <td class="max-w-md px-5 py-2.5">
                                            <span
                                                class="mr-1.5 rounded bg-subtle px-1.5 py-0.5 font-mono text-[11px] text-fg-muted">{{ $route['method'] }}</span>
                                            <span class="font-mono text-fg break-all">{{ $route['path'] }}</span>
                                        </td>
                                        <td @class([
                                            'px-3 py-2.5 text-right tabular-nums font-semibold',
                                            'text-accent-fg' => $route['avg_ms'] >= 2000,
                                            'text-accent-fg' => $route['avg_ms'] >= 800 && $route['avg_ms'] < 2000,
                                            'text-fg' => $route['avg_ms'] < 800,
                                        ])>{{ $fmt($route['avg_ms']) }}</td>
                                        <td class="px-3 py-2.5 text-right tabular-nums text-fg-muted">{{ $fmt($route['max_ms']) }}</td>
                                        <td class="px-3 py-2.5 text-right tabular-nums text-fg-muted">{{ number_format($route['requests']) }}</td>
                                        <td
                                            class="px-5 py-2.5 text-right tabular-nums {{ $route['server_errors'] > 0 ? 'text-danger-fg' : 'text-fg-subtle' }}">
                                            {{ number_format($route['server_errors']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-card>
        @endif

        <p class="text-xs text-fg-muted">
            Measured inside PHP from the start of each request to the end, so cached pages served by the CDN aren't counted. Data is kept for
            {{ config('lifna.performance.retention_days') }} days.
            @if (!$newRelic && \App\Enums\IntegrationProvider::NewRelic->isAvailable())
                For full request traces, <a href="{{ route('sites.settings', $site->slug) }}#performance"
                    class="font-medium text-accent-fg hover:text-accent-fg">connect
                    New Relic</a>.
            @endif
        </p>
    </div>
</x-app-layout>
