@php
    $fmt = fn(?int $ms) => \App\Services\PerformanceService::formatDuration($ms);
    $pct = fn(?float $rate) => $rate === null ? '–' : number_format($rate * 100, $rate > 0 && $rate < 0.001 ? 2 : 1) . '%';
    $compact = fn(int $n) => $n >= 10000 ? number_format($n / 1000, $n >= 100000 ? 0 : 1) . 'K' : number_format($n);
    $trackErrors = config('lifna.error_tracking.enabled');
    $deployTones = ['success' => 'success', 'failed' => 'danger', 'running' => 'info', 'queued' => 'neutral'];
    $series = $performance['series'] ?? [];
    $from = $series[0]['hour'] ?? now()->startOfHour();
    $tz = config('app.timezone');
@endphp
<x-app-layout title="Monitoring — {{ $site->name }}" :currentSite="$site">
    <div class="max-w-6xl mx-auto space-y-6">
        <x-page-header title="Monitoring" subtitle="How the site is performing, what is going wrong and the logs behind it." :breadcrumbs="[
            ['label' => 'Sites', 'url' => route('sites.index')],
            ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
            ['label' => 'Monitoring'],
        ]" />

        @if ($env === null)
            <x-card>
                <x-empty-state icon="lucide:radar" title="Nothing to watch yet"
                    description="Radar starts reporting as soon as this site has an environment serving pages." />
            </x-card>
        @else
            <div class="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between" data-radar-toolbar>
                <nav class="flex flex-wrap gap-2" aria-label="Environment">
                    @foreach ($overview as $row)
                        @php
                            $isSelected = $row['env']->id === $env->id;
                            $checkedAt = $row['env']->last_health_check_at;
                        @endphp
                        <a href="{{ route('sites.radar', [$site->slug, 'env' => $row['env']->slug, 'hours' => $hours]) }}"
                            data-radar-env="{{ $row['env']->slug }}" @if ($isSelected) aria-current="true" @endif @class([
                                'inline-flex items-center gap-2 rounded-lg border px-3 py-1.5 text-sm font-medium transition-colors',
                                'border-accent-line bg-accent-soft text-accent-fg' => $isSelected,
                                'border-line bg-surface text-fg-muted hover:border-accent-line' => !$isSelected,
                            ])>
                            <span @class([
                                'h-2 w-2 rounded-full',
                                'bg-success-solid' => $checkedAt && $row['env']->health_ok,
                                'bg-danger-solid' => $checkedAt && !$row['env']->health_ok,
                                'bg-slate-300' => !$checkedAt,
                            ])
                                title="{{ $checkedAt ? ($row['env']->health_ok ? 'Healthy' : 'Health check failing') : 'Not checked yet' }}"></span>
                            {{ $row['env']->name }}
                            @if ($trackErrors && $row['open_issues'] > 0)
                                <span class="rounded-full bg-danger-soft px-1.5 text-[11px] font-semibold text-danger-fg"
                                    title="{{ $row['open_issues'] }} open {{ \Illuminate\Support\Str::plural('issue', $row['open_issues']) }}">{{ $row['open_issues'] }}</span>
                            @endif
                        </a>
                    @endforeach
                </nav>
                <form method="GET" action="{{ route('sites.radar', $site->slug) }}" class="flex items-center gap-3" data-radar-range>
                    <input type="hidden" name="env" value="{{ $env->slug }}">
                    <span class="hidden items-center gap-1.5 text-xs text-fg-muted sm:inline-flex">
                        <iconify-icon icon="lucide:calendar"></iconify-icon>
                        {{ $from->timezone($tz)->format('j M, H:00') }} – {{ now()->timezone($tz)->format('j M, H:i') }}
                    </span>
                    <label class="sr-only" for="radar-hours">Time range</label>
                    <select id="radar-hours" name="hours"
                        class="rounded-lg border-line-control py-1.5 text-sm shadow-sm focus:border-accent focus:ring-accent">
                        @foreach ($ranges as $value => $label)
                            <option value="{{ $value }}" @selected($hours === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                    <noscript><x-button variant="secondary" size="sm">Apply</x-button></noscript>
                </form>
            </div>

            @if ($performance !== null)
                @php
                    $peakRequests = max(1, ...array_map(fn($p) => $p['requests'], $series));
                    $okTotal = $performance['requests'] - $performance['client_errors'] - $performance['server_errors'];
                    $fastShare = $performance['fast_share'];
                @endphp
                <div class="grid gap-6 lg:grid-cols-3">
                    <x-card class="lg:col-span-2" data-radar-requests>
                        <div class="flex flex-wrap items-start justify-between gap-4">
                            <div>
                                <p class="text-sm font-medium text-fg-muted">Requests</p>
                                <p class="mt-1 text-3xl font-semibold tabular-nums text-fg">{{ number_format($performance['requests']) }}</p>
                            </div>
                            <dl class="flex gap-5 text-sm">
                                @foreach ([['Successful', $okTotal, 'bg-accent'], ['4xx', $performance['client_errors'], 'bg-warning'], ['5xx', $performance['server_errors'], 'bg-danger-solid']] as [$label, $value, $dot])
                                    <div class="text-right">
                                        <dt class="flex items-center justify-end gap-1.5 text-xs text-fg-muted"><span
                                                class="h-2 w-2 rounded-sm {{ $dot }}"></span>{{ $label }}</dt>
                                        <dd class="font-semibold tabular-nums text-fg">{{ $compact(max(0, $value)) }}</dd>
                                    </div>
                                @endforeach
                            </dl>
                        </div>
                        @if ($performance['requests'] === 0)
                            <div class="mt-4">
                                <x-empty-state icon="lucide:activity" title="No requests recorded yet"
                                    description="Traffic appears about a minute after {{ $env->name }} serves its first pages." />
                            </div>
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
                                                    <div class="w-full flex-1 bg-accent transition-colors group-hover:bg-accent-solid-hover"></div>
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
                    </x-card>

                    <x-card data-radar-fast>
                        <p class="text-sm font-medium text-fg-muted">Fast responses</p>
                        <div class="relative mx-auto mt-4 h-44 w-44">
                            <svg viewBox="0 0 36 36" class="h-full w-full -rotate-90" aria-hidden="true">
                                <circle cx="18" cy="18" r="15.915" fill="none" class="stroke-fg-subtle" stroke-width="3" />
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
                                <span
                                    class="text-4xl font-semibold tabular-nums text-fg">{{ $fastShare === null ? '–' : round($fastShare * 100) . '%' }}</span>
                                <span class="text-xs text-fg-muted">under {{ \App\Services\PerformanceService::FAST_MS }} ms</span>
                            </div>
                        </div>
                        <dl class="mt-4 grid grid-cols-3 gap-2 border-t border-line pt-3 text-center text-sm">
                            <div>
                                <dt class="text-[11px] text-fg-muted">Median</dt>
                                <dd class="font-semibold tabular-nums text-fg">{{ $fmt($performance['p50_ms']) }}</dd>
                            </div>
                            <div>
                                <dt class="text-[11px] text-fg-muted">p95</dt>
                                <dd class="font-semibold tabular-nums text-fg">{{ $fmt($performance['p95_ms']) }}</dd>
                            </div>
                            <div>
                                <dt class="text-[11px] text-fg-muted">Memory</dt>
                                <dd class="font-semibold tabular-nums text-fg">{{ $performance['max_memory_mb'] ?? '–' }} MB</dd>
                            </div>
                        </dl>
                    </x-card>
                </div>

                <div class="grid gap-6 lg:grid-cols-3">
                    <x-card data-radar-response-time>
                        <div class="mb-4 flex items-start justify-between gap-3">
                            <div>
                                <p class="text-sm font-medium text-fg-muted">Response time</p>
                                <p class="mt-1 text-xl font-semibold tabular-nums text-fg">{{ $fmt($performance['p95_ms']) }} <span
                                        class="text-xs font-normal text-fg-muted">p95</span></p>
                            </div>
                            <div class="flex flex-col items-end gap-1 text-[11px] text-fg-muted">
                                <span class="flex items-center gap-1.5"><span class="h-0.5 w-3 bg-accent-solid"></span>p95</span>
                                <span class="flex items-center gap-1.5"><span class="h-0.5 w-3 bg-info"></span>Median</span>
                            </div>
                        </div>
                        @include('sites.partials.radar-line', [
                            'lines' => [
                                ['values' => array_column($series, 'p95_ms'), 'stroke' => 'stroke-accent', 'fill' => 'fill-accent'],
                                ['values' => array_column($series, 'p50_ms'), 'stroke' => 'stroke-info'],
                            ],
                            'format' => $fmt,
                            'label' => 'Median and 95th percentile response time per hour',
                        ])
                    </x-card>

                    <x-card data-radar-errors>
                        <div class="mb-4 flex items-start justify-between gap-3">
                            <div>
                                <p class="text-sm font-medium text-fg-muted">Errors</p>
                                <p class="mt-1 text-xl font-semibold tabular-nums text-fg">{{ number_format(array_sum($errorSeries)) }} <span
                                        class="text-xs font-normal text-fg-muted">exceptions</span></p>
                            </div>
                            <span class="text-[11px] text-fg-muted">5xx rate {{ $pct($performance['error_rate']) }}</span>
                        </div>
                        @include('sites.partials.radar-line', [
                            'lines' => [['values' => $errorSeries, 'stroke' => 'stroke-danger', 'fill' => 'fill-danger']],
                            'label' => 'Exceptions per hour',
                        ])
                    </x-card>

                    <x-card data-radar-health>
                        @php($checkedAt = $env->last_health_check_at)
                        <p class="text-sm font-medium text-fg-muted">Health</p>
                        <div class="mt-3 flex items-center gap-3">
                            <span @class([
                                'flex h-11 w-11 shrink-0 items-center justify-center rounded-full',
                                'bg-success-soft text-success-fg' => $checkedAt && $env->health_ok,
                                'bg-danger-soft text-danger-fg' => $checkedAt && !$env->health_ok,
                                'bg-subtle text-fg-muted' => !$checkedAt,
                            ])>
                                <iconify-icon icon="{{ !$checkedAt ? 'lucide:clock' : ($env->health_ok ? 'lucide:circle-check' : 'lucide:circle-alert') }}"
                                    class="text-xl"></iconify-icon>
                            </span>
                            <div class="min-w-0">
                                <p class="font-semibold text-fg">
                                    {{ !$checkedAt ? 'Not checked yet' : ($env->health_ok ? 'Healthy' : 'Health check failing') }}</p>
                                <p class="text-xs text-fg-muted">
                                    {{ $checkedAt ? 'Checked ' . $checkedAt->diffForHumans() : 'The first check runs within a few minutes.' }}</p>
                            </div>
                        </div>
                        @if ($checkedAt && !$env->health_ok && $env->health_message)
                            <p class="mt-3 rounded-lg bg-danger-soft px-3 py-2 text-xs text-danger-fg">{{ $env->health_message }}</p>
                        @endif
                        <dl class="mt-4 space-y-2 border-t border-line pt-3 text-sm">
                            <div class="flex justify-between gap-2">
                                <dt class="text-fg-muted">Last deploy</dt>
                                <dd class="text-fg">{{ $deployments->first()?->created_at->diffForHumans() ?? 'Never' }}</dd>
                            </div>
                            <div class="flex justify-between gap-2">
                                <dt class="text-fg-muted">Security updates</dt>
                                <dd><a href="{{ route('security-updates.index', $site->slug) }}"
                                        @class([
                                            'font-medium hover:underline',
                                            'text-warning-fg' => $securityUpdates > 0,
                                            'text-fg' => $securityUpdates === 0,
                                        ])>{{ $securityUpdates > 0 ? $securityUpdates . ' pending' : 'None pending' }}</a></dd>
                            </div>
                        </dl>
                    </x-card>
                </div>

                <div class="grid gap-6 lg:grid-cols-2">
                    @foreach ([['Busiest pages', 'Requests', $busiest, 'requests', 'busiest'], ['Slowest pages', 'Average', array_slice($performance['slowest'], 0, 5), 'avg_ms', 'slowest']] as [$title, $column, $rows, $key, $marker])
                        @php($max = max(1, ...array_column($rows, $key) ?: [1]))
                        <x-card :title="$title" padding="p-0" data-radar-pages="{{ $marker }}">
                            <x-slot:actions>
                                <x-button variant="ghost" size="sm" :href="route('environments.performance', [$site->slug, $env->slug, 'hours' => $hours])">Details</x-button>
                            </x-slot:actions>
                            @if ($rows === [])
                                <p class="px-6 pb-6 text-sm text-fg-muted">Not enough requests yet.</p>
                            @else
                                <div class="flex justify-between px-6 pb-1 text-xs text-fg-muted"><span>Page</span><span>{{ $column }}</span></div>
                                <ul class="px-3 pb-4">
                                    @foreach ($rows as $route)
                                        <li class="relative flex items-center justify-between gap-4 px-3 py-2 text-sm">
                                            <span
                                                class="absolute inset-y-0.5 left-0 rounded-md {{ $key === 'avg_ms' ? 'bg-warning-soft' : 'bg-accent-soft' }}"
                                                style="width: {{ max(4, (int) round(($route[$key] / $max) * 100)) }}%" aria-hidden="true"></span>
                                            <span class="relative min-w-0 truncate">
                                                <span class="mr-1.5 font-mono text-[11px] text-fg-muted">{{ $route['method'] }}</span>
                                                <span class="font-mono text-fg">{{ $route['path'] }}</span>
                                            </span>
                                            <span class="relative shrink-0 font-semibold tabular-nums text-fg">
                                                {{ $key === 'avg_ms' ? $fmt($route['avg_ms']) : number_format($route['requests']) }}</span>
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                        </x-card>
                    @endforeach
                </div>
            @endif

            <div class="grid gap-6 lg:grid-cols-3">
                <div class="lg:col-span-2">
                    @if ($trackErrors)
                        <x-card title="Open issues on {{ $env->name }}" subtitle="Unhandled errors, grouped by cause. Most recently seen first."
                            padding="p-0" data-radar-issues>
                            <x-slot:actions>
                                <x-button variant="secondary" size="sm" icon="lucide:arrow-right" :href="route('environments.issues', [$site->slug, $env->slug])">All
                                    issues</x-button>
                            </x-slot:actions>
                            @if ($issues->isEmpty())
                                <x-empty-state icon="lucide:party-popper" title="No open issues"
                                    description="Uncaught exceptions and PHP fatal errors on {{ $env->name }} will show up here." />
                            @else
                                <ul class="divide-y divide-line">
                                    @foreach ($issues as $issue)
                                        <li>
                                            <a href="{{ route('environments.issues.show', [$site->slug, $env->slug, $issue->id]) }}"
                                                class="flex flex-col gap-2 px-6 py-3 hover:bg-subtle sm:flex-row sm:items-center sm:justify-between">
                                                <div class="min-w-0">
                                                    <p class="flex items-center gap-2">
                                                        <span class="truncate font-semibold text-fg">{{ $issue->type }}</span>
                                                        @if ($issue->first_seen_at->gt(now()->subDay()))
                                                            <x-badge tone="danger">New</x-badge>
                                                        @endif
                                                    </p>
                                                    <p class="truncate text-sm text-fg-muted">{{ $issue->message }}</p>
                                                </div>
                                                <dl class="flex shrink-0 gap-6 text-sm">
                                                    <div>
                                                        <dt class="text-xs text-fg-muted">Events</dt>
                                                        <dd class="font-semibold text-fg">{{ number_format($issue->occurrences) }}</dd>
                                                    </div>
                                                    <div>
                                                        <dt class="text-xs text-fg-muted">Last seen</dt>
                                                        <dd class="text-fg" title="{{ $issue->last_seen_at->toIso8601String() }}">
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
                </div>

                <div class="space-y-6">
                    <x-card title="Recent deploys" padding="p-0" data-radar-deploys>
                        <x-slot:actions>
                            <x-button variant="ghost" size="sm" :href="route('deployments.index', $site->slug)">All</x-button>
                        </x-slot:actions>
                        @if ($deployments->isEmpty())
                            <p class="px-6 pb-6 text-sm text-fg-muted">No deploys to {{ $env->name }} yet.</p>
                        @else
                            <ul class="divide-y divide-line">
                                @foreach ($deployments as $deployment)
                                    <li>
                                        <a href="{{ route('deployments.show', [$site->slug, $deployment->id]) }}"
                                            class="flex items-start justify-between gap-3 px-6 py-3 hover:bg-subtle">
                                            <span class="min-w-0">
                                                <span class="block truncate text-sm text-fg">
                                                    {{ \Illuminate\Support\Str::limit($deployment->commit_message ?: 'Deploy #' . $deployment->id, 60) }}</span>
                                                <span class="block text-xs text-fg-muted">
                                                    @if ($deployment->commit_hash)
                                                        <span class="font-mono">{{ substr($deployment->commit_hash, 0, 7) }}</span> ·
                                                    @endif
                                                    {{ $deployment->created_at->diffForHumans() }}
                                                </span>
                                            </span>
                                            <x-badge :tone="$deployTones[$deployment->status] ?? 'neutral'">{{ ucfirst($deployment->status) }}</x-badge>
                                        </a>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </x-card>

                    <x-card title="Logs" subtitle="Drupal's own log of warnings, errors and notices.">
                        <x-button variant="secondary" size="sm" icon="lucide:scroll-text" :href="route('environments.drupal-logs', [$site->slug, $env->slug])">Open
                            {{ $env->name }} logs</x-button>
                        <p class="mt-3 text-xs text-fg-muted">
                            Want them in your own tools?
                            <a href="{{ route('sites.settings', $site->slug) }}#logs" class="font-medium text-accent-fg hover:text-accent-fg">Ship logs to
                                Logz.io</a>
                            or <a href="{{ route('sites.settings', $site->slug) }}#performance"
                                class="font-medium text-accent-fg hover:text-accent-fg">connect New Relic</a>.
                        </p>
                    </x-card>
                </div>
            </div>
        @endif
    </div>
    <script>
        document.querySelector('[data-radar-range] select')?.addEventListener('change', event => event.target.form.submit());
    </script>
</x-app-layout>
