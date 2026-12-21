@php
    $fmt = fn(?int $ms) => \App\Services\PerformanceService::formatDuration($ms);
    $pct = fn(?float $rate) => $rate === null ? '–' : number_format($rate * 100, $rate && $rate * 1000 < 1 ? 2 : 1) . '%';
    $compact = fn(int $n) => \Illuminate\Support\Number::abbreviate($n, maxPrecision: 1);
    $trackErrors = config('lifna.error_tracking.enabled');
    $series = $performance['series'] ?? [];
    $from = $series[0]['hour'] ?? now()->startOfHour();
    $tz = config('app.timezone');
    $labels = app(\App\Services\SiteOverview::class);
    $rangeLabel = strtolower($ranges[$hours] ?? $hours . ' hours');
    $canUpdate = auth()->user()?->can('update', $site) ?? false;
@endphp
<x-app-layout title="Monitoring — {{ $site->name }}" :currentSite="$site">
    <x-page-header title="Monitoring" subtitle="How the site is performing, what is going wrong and the logs behind it." :breadcrumbs="[
        ['label' => 'Sites', 'url' => route('sites.index')],
        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
        ['label' => 'Monitoring'],
    ]" />

    @if ($env === null)
        <x-lifna::empty-state :level="2" icon="lucide:activity" title="Nothing to show yet"
            description="Monitoring starts when the site has an environment serving pages. Checks then run every few minutes." />
    @else
        @php
            $checkedAt = $env->last_health_check_at;
            $envLabel = $labels->environmentLabel($env);
            $openIssues = collect($overview)->firstWhere('env.id', $env->id)['open_issues'] ?? 0;
            $stats = [
                [
                    'label' => 'Health',
                    'value' => !$checkedAt ? 'Not checked yet' : ($env->health_ok ? 'Healthy' : 'Health check failing'),
                    'hint' => $checkedAt ? 'checked ' . $checkedAt->diffForHumans() : 'the first check runs within a few minutes',
                ],
            ];
            if ($performance !== null) {
                $stats[] = ['label' => 'Median response', 'value' => $fmt($performance['p50_ms']), 'hint' => $rangeLabel];
                $stats[] = ['label' => 'p95 response', 'value' => $fmt($performance['p95_ms']), 'hint' => $rangeLabel];
                $stats[] = [
                    'label' => 'Requests',
                    'value' => number_format($performance['requests']),
                    'hint' =>
                        $performance['server_errors'] === 0
                            ? 'no server errors'
                            : number_format($performance['server_errors']) . ' server ' . Str::plural('error', $performance['server_errors']),
                ];
            } elseif ($trackErrors) {
                $stats[] = ['label' => 'Open errors', 'value' => (string) $openIssues, 'hint' => 'grouped by cause'];
            }
        @endphp

        @include('components.partials.environment-picker', [
            'environments' => collect($overview)->pluck('env'),
            'env' => $env,
            'keep' => array_filter(['view' => $view === 'errors' ? null : $view, 'hours' => $hours === 24 ? null : $hours]),
        ])

        <x-lifna::stats class="mb-6" :items="$stats" data-radar-stats />

        @if ($checkedAt && !$env->health_ok && $env->health_message)
            <x-lifna::alert tone="danger" title="Health check failing" :live="false" class="mb-6">{{ $env->health_message }}</x-lifna::alert>
        @endif

        <x-lifna::tabs label="Monitoring views" class="mb-5">
            @if ($trackErrors)
                <x-lifna::tab :href="route('sites.radar', array_filter([$site->slug, 'env' => $env->slug]))" :active="$view === 'errors'" :count="$openIssues ?: null" :countLabel="$openIssues . ' open ' . Str::plural('error', $openIssues)">Errors</x-lifna::tab>
            @endif
            @if ($performance !== null)
                <x-lifna::tab :href="route('sites.radar', [$site->slug, 'env' => $env->slug, 'view' => 'performance', 'hours' => $hours])" :active="$view === 'performance' || !$trackErrors">Performance</x-lifna::tab>
            @endif
            @if ($canUpdate)
                <x-lifna::tab :href="route('environments.drupal-logs', [$site->slug, $env->slug])">Logs</x-lifna::tab>
            @endif
        </x-lifna::tabs>

        @if ($view === 'errors' && $trackErrors)
            <section aria-labelledby="errors-h" data-radar-issues>
                <div class="mb-3 flex flex-wrap items-baseline justify-between gap-2">
                    <h2 id="errors-h" class="text-sm font-semibold text-fg">Open errors on {{ $envLabel }}</h2>
                    <x-lifna::link :href="route('environments.issues', [$site->slug, $env->slug])">All errors</x-lifna::link>
                </div>
                @if ($issues->isEmpty())
                    <x-lifna::empty-state :level="3" icon="lucide:circle-check" title="No open errors"
                        description="Uncaught exceptions and PHP fatal errors on {{ $envLabel }} show up here."
                        class="rounded-card border border-line bg-surface" />
                @else
                    <x-lifna::table caption="Open errors on {{ $envLabel }}, most recently seen first">
                        <thead class="border-b border-line text-left text-xs text-fg-muted">
                            <tr>
                                <th scope="col" class="px-4 py-2.5 font-medium">Error</th>
                                <th scope="col" class="px-4 py-2.5 font-medium">Seen</th>
                                <th scope="col" class="px-4 py-2.5 font-medium">Times</th>
                                <th scope="col" class="px-4 py-2.5 font-medium">First seen</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            @foreach ($issues as $issue)
                                <tr>
                                    <td data-primary class="px-4 py-3">
                                        <a href="{{ route('environments.issues.show', [$site->slug, $env->slug, $issue->id]) }}"
                                            class="font-medium text-fg hover:underline hover:underline-offset-4">{{ Str::limit($issue->message, 140) }}</a>
                                        <span class="mt-0.5 block break-all font-mono text-xs text-fg-muted">{{ $issue->type }}@if ($issue->file)
                                                · {{ $issue->file }}@if ($issue->line)
                                                    :{{ $issue->line }}
                                                @endif
                                            @endif
                                        </span>
                                    </td>
                                    <td data-label="Seen" class="whitespace-nowrap px-4 py-3 text-fg-muted"
                                        title="{{ $issue->last_seen_at->toIso8601String() }}">{{ $issue->last_seen_at->diffForHumans() }}</td>
                                    <td data-label="Times" class="px-4 py-3 font-mono text-xs">{{ number_format($issue->occurrences) }}</td>
                                    <td data-label="First seen" class="px-4 py-3 text-fg-muted">
                                        <span>{{ $issue->first_seen_at->diffForHumans() }}
                                            @if ($issue->first_seen_at->gt(now()->subDay()))
                                                <x-lifna::badge tone="warning">New</x-lifna::badge>
                                            @endif
                                        </span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </x-lifna::table>
                @endif
            </section>

            <section aria-labelledby="deploys-h" class="mt-8" data-radar-deploys>
                <div class="mb-3 flex flex-wrap items-baseline justify-between gap-2">
                    <h2 id="deploys-h" class="text-sm font-semibold text-fg">Recent deploys to {{ $envLabel }}</h2>
                    <x-lifna::link :href="route('deployments.index', [$site->slug, 'env' => $env->slug])">All deploys</x-lifna::link>
                </div>
                @if ($deployments->isEmpty())
                    <p class="rounded-card border border-line bg-surface p-4 text-fg-muted">No deploys to {{ $envLabel }} yet.</p>
                @else
                    <x-lifna::table
                        caption="Recent deploys to {{ $envLabel }}, newest first. An error that first appeared just after a deploy probably came with it.">
                        <thead class="border-b border-line text-left text-xs text-fg-muted">
                            <tr>
                                <th scope="col" class="px-4 py-2.5 font-medium">Change</th>
                                <th scope="col" class="px-4 py-2.5 font-medium">Status</th>
                                <th scope="col" class="px-4 py-2.5 font-medium">When</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            @foreach ($deployments as $deployment)
                                @php
                                    [$tone, $word] = [
                                        'success' => ['success', 'Succeeded'],
                                        'failed' => ['danger', 'Failed'],
                                        'running' => ['running', 'Deploying'],
                                        'queued' => ['neutral', 'Waiting'],
                                    ][$deployment->status] ?? ['neutral', ucfirst($deployment->status)];
                                @endphp
                                <tr>
                                    <td data-primary class="px-4 py-3">
                                        <a href="{{ route('deployments.show', [$site->slug, $deployment->id]) }}"
                                            class="font-medium text-fg hover:underline hover:underline-offset-4">{{ Str::limit($deployment->commit_message ?: 'Deploy #' . $deployment->id, 80) }}</a>
                                        @if ($deployment->commit_hash)
                                            <span class="mt-0.5 block font-mono text-xs text-fg-muted">{{ substr($deployment->commit_hash, 0, 7) }}</span>
                                        @endif
                                    </td>
                                    <td data-label="Status" class="px-4 py-3"><span class="flex items-center gap-1.5 text-fg-muted"><x-lifna::status-dot
                                                :tone="$tone" :label="$word" />{{ $word }}</span></td>
                                    <td data-label="When" class="px-4 py-3 text-fg-muted">{{ $deployment->created_at->diffForHumans() }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </x-lifna::table>
                @endif
            </section>
            <p class="mt-3 text-xs text-fg-muted">Errors and performance are kept for 30 days.</p>
        @elseif ($performance !== null)
            @php
                $peakRequests = max(1, ...array_map(fn($p) => $p['requests'], $series));
                $okTotal = $performance['requests'] - $performance['client_errors'] - $performance['server_errors'];
                $fastShare = $performance['fast_share'];
            @endphp
            <form method="GET" action="{{ route('sites.radar', $site->slug) }}" class="mb-4 flex flex-wrap items-end justify-between gap-3" data-radar-range>
                <input type="hidden" name="env" value="{{ $env->slug }}">
                <input type="hidden" name="view" value="performance">
                <p class="text-fg-muted">{{ $from->timezone($tz)->format('j M, H:00') }} to {{ now()->timezone($tz)->format('j M, H:i') }}</p>
                <div class="flex items-end gap-2">
                    <div>
                        <x-lifna::label for="radar-hours">Time range</x-lifna::label>
                        <x-lifna::select id="radar-hours" name="hours" data-auto-submit>
                            @foreach ($ranges as $value => $label)
                                <option value="{{ $value }}" @selected($hours === $value)>{{ $label }}</option>
                            @endforeach
                        </x-lifna::select>
                    </div>
                    <x-lifna::button variant="secondary" type="submit" data-auto-submit-fallback>Show</x-lifna::button>
                </div>
            </form>
            @include('components.partials.auto-submit')

            <div class="grid gap-4 lg:grid-cols-3">
                <x-lifna::card title="Requests" :level="2" class="lg:col-span-2" data-radar-requests>
                    <div class="flex flex-wrap items-end justify-between gap-4">
                        <p class="text-2xl font-semibold tabular-nums text-fg">{{ number_format($performance['requests']) }}</p>
                        <dl class="flex gap-5">
                            @foreach ([['Successful', $okTotal, 'bg-accent'], ['4xx', $performance['client_errors'], 'bg-warning'], ['5xx', $performance['server_errors'], 'bg-danger-solid']] as [$label, $value, $dot])
                                <div class="text-right">
                                    <dt class="flex items-center justify-end gap-1.5 text-xs text-fg-muted"><span
                                            class="h-2 w-2 rounded-sm {{ $dot }}" aria-hidden="true"></span>{{ $label }}</dt>
                                    <dd class="font-medium tabular-nums text-fg">{{ $compact(max(0, $value)) }}</dd>
                                </div>
                            @endforeach
                        </dl>
                    </div>
                    @if ($performance['requests'] === 0)
                        <p class="mt-4 text-fg-muted">No requests recorded yet. Traffic appears about a minute after {{ $envLabel }} serves its first
                            pages.</p>
                    @else
                        <div class="relative mt-5 h-40">
                            <div class="pointer-events-none absolute inset-0 flex flex-col justify-between" aria-hidden="true">
                                <div class="border-t border-dashed border-line"></div>
                                <div class="border-t border-dashed border-line"></div>
                                <div class="border-t border-line"></div>
                            </div>
                            <div class="relative flex h-full items-end gap-px" role="img"
                                aria-label="Requests per hour, peaking at {{ number_format($peakRequests) }}">
                                @foreach ($series as $point)
                                    @php
                                        $total = $point['requests'];
                                        $barHeight = $total > 0 ? max(3, (int) round(($total / $peakRequests) * 100)) : 0;
                                        $errorsShare = $total > 0 ? ($point['server_errors'] / $total) * 100 : 0;
                                        $clientShare = $total > 0 ? ($point['client_errors'] / $total) * 100 : 0;
                                    @endphp
                                    <div class="group flex h-full flex-1 items-end justify-center"
                                        title="{{ $point['hour']->timezone($tz)->format('D j M, H:00') }} · {{ number_format($total) }} requests · {{ $point['client_errors'] }} 4xx · {{ $point['server_errors'] }} 5xx">
                                        @if ($total > 0)
                                            <div class="flex w-full max-w-[14px] flex-col overflow-hidden rounded-t-[3px]"
                                                style="height: {{ $barHeight }}%">
                                                @if ($point['server_errors'] > 0)
                                                    <div class="w-full bg-danger-solid" style="height: {{ max(4, $errorsShare) }}%"></div>
                                                @endif
                                                @if ($point['client_errors'] > 0)
                                                    <div class="w-full bg-warning" style="height: {{ max(4, $clientShare) }}%"></div>
                                                @endif
                                                <div class="w-full flex-1 bg-accent"></div>
                                            </div>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        </div>
                        <div class="mt-1.5 flex justify-between text-[11px] tabular-nums text-fg-subtle">
                            <span>{{ $from->timezone($tz)->format($hours > 24 ? 'D j M' : 'H:00') }}</span>
                            <span>Now</span>
                        </div>
                    @endif
                </x-lifna::card>

                <x-lifna::card title="Fast responses" :level="2" data-radar-fast>
                    <div class="relative mx-auto mt-2 h-36 w-36">
                        <svg viewBox="0 0 36 36" class="h-full w-full -rotate-90" aria-hidden="true">
                            <circle cx="18" cy="18" r="15.915" fill="none" class="stroke-line" stroke-width="3" />
                            @if ($fastShare !== null)
                                <circle cx="18" cy="18" r="15.915" fill="none" stroke-width="3" stroke-linecap="round"
                                    stroke-dasharray="{{ round($fastShare * 100, 1) }} 100" @class([
                                        'stroke-success' => $fastShare >= 0.8,
                                        'stroke-warning' => $fastShare >= 0.5 && $fastShare < 0.8,
                                        'stroke-danger' => $fastShare < 0.5,
                                    ]) />
                            @endif
                        </svg>
                        <div class="absolute inset-0 flex flex-col items-center justify-center">
                            <span class="text-3xl font-semibold tabular-nums text-fg">{{ $fastShare === null ? '–' : round($fastShare * 100) . '%' }}</span>
                            <span class="text-xs text-fg-muted">under {{ \App\Services\PerformanceService::FAST_MS }} ms</span>
                        </div>
                    </div>
                    <dl class="mt-4 grid grid-cols-3 gap-2 border-t border-line pt-3 text-center">
                        @foreach ([['Median', $fmt($performance['p50_ms'])], ['p95', $fmt($performance['p95_ms'])], ['Memory', ($performance['max_memory_mb'] ?? '–') . ' MB']] as [$label, $value])
                            <div>
                                <dt class="text-xs text-fg-muted">{{ $label }}</dt>
                                <dd class="font-medium tabular-nums text-fg">{{ $value }}</dd>
                            </div>
                        @endforeach
                    </dl>
                </x-lifna::card>

                <x-lifna::card title="Response time" :level="2" class="lg:col-span-2" data-radar-response-time>
                    <div class="mb-3 flex items-center justify-end gap-4 text-xs text-fg-muted">
                        <span class="flex items-center gap-1.5"><span class="h-0.5 w-3 bg-accent-solid" aria-hidden="true"></span>p95</span>
                        <span class="flex items-center gap-1.5"><span class="h-0.5 w-3 bg-info" aria-hidden="true"></span>Median</span>
                    </div>
                    @include('sites.partials.radar-line', [
                        'lines' => [
                            ['values' => array_column($series, 'p95_ms'), 'stroke' => 'stroke-accent', 'fill' => 'fill-accent/15'],
                            ['values' => array_column($series, 'p50_ms'), 'stroke' => 'stroke-info'],
                        ],
                        'format' => $fmt,
                        'label' => 'Median and 95th percentile response time per hour',
                    ])
                </x-lifna::card>

                <x-lifna::card title="Errors" :level="2" data-radar-errors>
                    <div class="mb-3 flex items-baseline justify-between gap-3">
                        <p class="tabular-nums text-fg"><span class="text-xl font-semibold">{{ number_format(array_sum($errorSeries)) }}</span> <span
                                class="text-xs text-fg-muted">exceptions</span></p>
                        <span class="text-xs text-fg-muted">5xx rate {{ $pct($performance['error_rate']) }}</span>
                    </div>
                    @include('sites.partials.radar-line', [
                        'lines' => [['values' => $errorSeries, 'stroke' => 'stroke-danger', 'fill' => 'fill-danger/15']],
                        'label' => 'Exceptions per hour',
                    ])
                </x-lifna::card>
            </div>

            <div class="mt-4 grid gap-4 lg:grid-cols-2">
                @foreach ([['Busiest pages', 'Requests', $busiest, 'requests', 'busiest'], ['Slowest pages', 'Average', array_slice($performance['slowest'], 0, 5), 'avg_ms', 'slowest']] as [$title, $column, $rows, $key, $marker])
                    @php($max = max(1, ...array_column($rows, $key) ?: [1]))
                    <x-lifna::card :title="$title" :level="2" data-radar-pages="{{ $marker }}">
                        <x-slot:actions>
                            <x-lifna::link :href="route('environments.performance', [$site->slug, $env->slug, 'hours' => $hours])">Details</x-lifna::link>
                        </x-slot:actions>
                        @if ($rows === [])
                            <p class="text-fg-muted">Not enough requests yet.</p>
                        @else
                            <div class="flex justify-between pb-1 text-xs text-fg-muted"><span>Page</span><span>{{ $column }}</span></div>
                            <ul class="-mx-2">
                                @foreach ($rows as $route)
                                    <li class="relative flex items-center justify-between gap-4 px-2 py-1.5">
                                        <span class="absolute inset-y-0.5 left-0 rounded-control bg-subtle"
                                            style="width: {{ max(4, (int) round(($route[$key] / $max) * 100)) }}%" aria-hidden="true"></span>
                                        <span class="relative min-w-0 truncate">
                                            <span class="mr-1.5 font-mono text-[11px] text-fg-muted">{{ $route['method'] }}</span>
                                            <span class="font-mono text-xs text-fg">{{ $route['path'] }}</span>
                                        </span>
                                        <span
                                            class="relative shrink-0 font-medium tabular-nums text-fg">{{ $key === 'avg_ms' ? $fmt($route['avg_ms']) : number_format($route['requests']) }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </x-lifna::card>
                @endforeach
            </div>
        @endif

        @if ($canUpdate)
            <p class="mt-6 text-fg-muted">
                <x-lifna::link :href="route('sites.settings', $site->slug) . '#logs'">Ship logs to Logz.io</x-lifna::link>
                @if (\App\Enums\IntegrationProvider::NewRelic->isAvailable())
                    or <x-lifna::link :href="route('sites.settings', $site->slug) . '#performance'">connect New Relic</x-lifna::link>
                @endif
                to see all of this in your own tools.
            </p>
        @endif
    @endif
</x-app-layout>
