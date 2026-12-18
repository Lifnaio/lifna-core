@php
    $fmt = fn(?int $ms) => \App\Services\PerformanceService::formatDuration($ms);
    $pct = fn(?float $rate) => $rate === null ? '–' : number_format($rate * 100, $rate > 0 && $rate < 0.001 ? 2 : 1) . '%';
    $trackErrors = config('lifna.error_tracking.enabled');
    $deployTones = ['success' => 'success', 'failed' => 'danger', 'running' => 'info', 'queued' => 'neutral'];
@endphp
<x-app-layout title="Radar — {{ $site->name }}" :currentSite="$site">
    <div class="max-w-6xl mx-auto space-y-6">
        <x-page-header title="Radar" subtitle="Errors, response times, health and logs for every environment of {{ $site->name }}." icon="lucide:radar"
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
            <section aria-labelledby="radar-summary">
                <h2 id="radar-summary" class="sr-only">Site summary</h2>
                <dl class="grid grid-cols-2 gap-3 lg:grid-cols-5" data-radar-summary>
                    <div class="rounded-xl border border-slate-200 bg-white px-4 py-3 shadow-sm">
                        <dt class="flex items-center gap-1.5 text-xs text-slate-500"><iconify-icon icon="lucide:heart-pulse"></iconify-icon>Health</dt>
                        @if ($summary['checked'] === 0)
                            <dd class="mt-1 text-xl font-semibold text-slate-400">Not checked</dd>
                            <dd class="text-[11px] text-slate-400">waiting for the first check</dd>
                        @elseif ($summary['healthy'] === $summary['checked'])
                            <dd class="mt-1 text-xl font-semibold text-emerald-700">All healthy</dd>
                            <dd class="text-[11px] text-slate-400">{{ $summary['checked'] }} of {{ $summary['checked'] }}
                                {{ \Illuminate\Support\Str::plural('environment', $summary['checked']) }} up</dd>
                        @else
                            <dd class="mt-1 text-xl font-semibold text-red-600">{{ $summary['checked'] - $summary['healthy'] }} down</dd>
                            <dd class="text-[11px] text-slate-400">{{ $summary['healthy'] }} of {{ $summary['checked'] }} up</dd>
                        @endif
                    </div>
                    @if ($trackErrors)
                        <div class="rounded-xl border border-slate-200 bg-white px-4 py-3 shadow-sm">
                            <dt class="flex items-center gap-1.5 text-xs text-slate-500"><iconify-icon icon="lucide:bug"></iconify-icon>Open issues</dt>
                            <dd @class([
                                'mt-1 text-xl font-semibold tabular-nums',
                                'text-red-600' => $summary['open_issues'] > 0,
                                'text-slate-950' => $summary['open_issues'] === 0,
                            ])>{{ number_format($summary['open_issues']) }}</dd>
                            <dd class="text-[11px] text-slate-400">{{ $summary['new_issues'] }} new in the last 24 hours</dd>
                        </div>
                    @endif
                    <div class="rounded-xl border border-slate-200 bg-white px-4 py-3 shadow-sm">
                        <dt class="flex items-center gap-1.5 text-xs text-slate-500"><iconify-icon icon="lucide:activity"></iconify-icon>Requests</dt>
                        <dd class="mt-1 text-xl font-semibold tabular-nums text-slate-950">{{ number_format($summary['requests']) }}</dd>
                        <dd class="text-[11px] text-slate-400">all environments, 24 hours</dd>
                    </div>
                    <div class="rounded-xl border border-slate-200 bg-white px-4 py-3 shadow-sm">
                        <dt class="flex items-center gap-1.5 text-xs text-slate-500"><iconify-icon icon="lucide:gauge"></iconify-icon>Production p95</dt>
                        <dd class="mt-1 text-xl font-semibold tabular-nums text-slate-950">{{ $fmt($summary['production_p95_ms']) }}</dd>
                        <dd class="text-[11px] text-slate-400">1 in 20 requests is slower</dd>
                    </div>
                    <a href="{{ route('security-updates.index', $site->slug) }}"
                        class="rounded-xl border border-slate-200 bg-white px-4 py-3 shadow-sm transition-colors hover:border-purple-200">
                        <dt class="flex items-center gap-1.5 text-xs text-slate-500"><iconify-icon icon="lucide:shield-check"></iconify-icon>Security updates
                        </dt>
                        <dd @class([
                            'mt-1 text-xl font-semibold tabular-nums',
                            'text-amber-600' => $summary['security_updates'] > 0,
                            'text-slate-950' => $summary['security_updates'] === 0,
                        ])>{{ $summary['security_updates'] }}</dd>
                        <dd class="text-[11px] text-slate-400">{{ $summary['security_updates'] > 0 ? 'waiting for review' : 'nothing pending' }}</dd>
                    </a>
                </dl>
            </section>

            <section aria-labelledby="radar-environments">
                <h2 id="radar-environments" class="mb-2 text-xs font-medium uppercase tracking-wide text-slate-500">Environments</h2>
                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3" data-radar-environments>
                    @foreach ($overview as $row)
                        @php
                            $isSelected = $row['env']->id === $env->id;
                            $peak = max(array_map(fn($ms) => (int) $ms, $row['series']) ?: [0]);
                            $checkedAt = $row['env']->last_health_check_at;
                        @endphp
                        <a href="{{ route('sites.radar', [$site->slug, 'env' => $row['env']->slug]) }}" data-radar-env="{{ $row['env']->slug }}"
                            @if ($isSelected) aria-current="true" @endif @class([
                                'block rounded-xl border bg-white px-4 py-3 shadow-sm transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-500',
                                'border-purple-400 ring-1 ring-purple-300' => $isSelected,
                                'border-slate-200 hover:border-purple-200' => !$isSelected,
                            ])>
                            <div class="flex items-center justify-between gap-2">
                                <span class="flex min-w-0 items-center gap-2">
                                    <span @class([
                                        'h-2 w-2 shrink-0 rounded-full',
                                        'bg-emerald-500' => $checkedAt && $row['env']->health_ok,
                                        'bg-red-500' => $checkedAt && !$row['env']->health_ok,
                                        'bg-slate-300' => !$checkedAt,
                                    ])
                                        title="{{ $checkedAt ? ($row['env']->health_ok ? 'Healthy' : 'Health check failing') : 'Not checked yet' }}"></span>
                                    <span class="truncate font-semibold text-slate-900">{{ $row['env']->name }}</span>
                                </span>
                                @if ($trackErrors && $row['open_issues'] > 0)
                                    <x-badge tone="danger" icon="lucide:bug">{{ $row['open_issues'] }} open</x-badge>
                                @elseif ($trackErrors)
                                    <x-badge tone="success" icon="lucide:circle-check">Clear</x-badge>
                                @endif
                            </div>
                            <div class="mt-3 flex h-8 items-end gap-[2px]" aria-hidden="true" data-radar-sparkline>
                                @foreach ($row['series'] as $ms)
                                    <span @class([
                                        'flex-1 rounded-t-sm',
                                        'bg-purple-500' => $ms !== null && $ms >= 2000,
                                        'bg-purple-300' => $ms !== null && $ms >= 800 && $ms < 2000,
                                        'bg-purple-200' => $ms !== null && $ms < 800,
                                        'bg-slate-100' => $ms === null,
                                    ])
                                        style="height: {{ $ms !== null && $peak > 0 ? max(8, (int) round(($ms / $peak) * 100)) : 8 }}%"></span>
                                @endforeach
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
                            <div class="mt-3 flex items-center justify-between gap-2 border-t border-slate-100 pt-2 text-xs text-slate-500">
                                @if ($row['new_issues'] > 0)
                                    <span class="font-medium text-red-600">
                                        {{ trans_choice('{1} :count new issue today|[2,*] :count new issues today', $row['new_issues']) }}
                                    </span>
                                @else
                                    <span>No new issues today</span>
                                @endif
                                <span class="flex items-center gap-1">
                                    <iconify-icon icon="lucide:rocket"></iconify-icon>
                                    {{ $row['last_deploy'] ? $row['last_deploy']->created_at->diffForHumans(short: true) : 'Never deployed' }}
                                </span>
                            </div>
                        </a>
                    @endforeach
                </div>
                <p class="mt-2 text-xs text-slate-500">Last 24 hours. Bars show the 95th percentile response time per hour. Pick an environment to see its
                    details below.</p>
            </section>

            <div class="grid gap-6 lg:grid-cols-3">
                <div class="space-y-6 lg:col-span-2">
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
                                <ul class="divide-y divide-slate-100">
                                    @foreach ($issues as $issue)
                                        <li>
                                            <a href="{{ route('environments.issues.show', [$site->slug, $env->slug, $issue->id]) }}"
                                                class="flex flex-col gap-2 px-5 py-3 hover:bg-slate-50 sm:flex-row sm:items-center sm:justify-between">
                                                <div class="min-w-0">
                                                    <p class="flex items-center gap-2">
                                                        <span class="truncate font-semibold text-slate-900">{{ $issue->type }}</span>
                                                        @if ($issue->first_seen_at->gt(now()->subDay()))
                                                            <x-badge tone="danger">New</x-badge>
                                                        @endif
                                                    </p>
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
                        <x-card title="Performance on {{ $env->name }}" subtitle="95th percentile response time per hour, last 24 hours."
                            data-radar-performance>
                            <x-slot:actions>
                                <x-button variant="secondary" size="sm" icon="lucide:arrow-right" :href="route('environments.performance', [$site->slug, $env->slug])">Details</x-button>
                            </x-slot:actions>
                            @if ($performance['requests'] === 0)
                                <x-empty-state icon="lucide:gauge" title="No requests recorded yet"
                                    description="Timings appear about a minute after {{ $env->name }} serves its first pages." />
                            @else
                                <dl class="mb-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
                                    @foreach ([['Median', $fmt($performance['p50_ms'])], ['95th percentile', $fmt($performance['p95_ms'])], ['Peak memory', ($performance['max_memory_mb'] ?? '–') . ' MB'], ['Server errors', $pct($performance['error_rate'])]] as [$label, $value])
                                        <div class="rounded-lg bg-slate-50 px-3 py-2">
                                            <dt class="text-xs text-slate-500">{{ $label }}</dt>
                                            <dd class="mt-0.5 text-lg font-semibold tabular-nums text-slate-950">{{ $value }}</dd>
                                        </div>
                                    @endforeach
                                </dl>
                                @include('environments.partials.performance-bars', [
                                    'series' => $performance['series'],
                                    'height' => 'h-32',
                                ])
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
                                                <span class="flex shrink-0 items-center gap-4 tabular-nums">
                                                    <span class="text-xs text-slate-400">{{ number_format($route['requests']) }} req</span>
                                                    <span class="font-semibold text-slate-900">{{ $fmt($route['avg_ms']) }}</span>
                                                </span>
                                            </li>
                                        @endforeach
                                    </ul>
                                @endif
                            @endif
                        </x-card>
                    @endif
                </div>

                <div class="space-y-6">
                    <x-card title="Health" subtitle="Lifna checks that Drupal answers on {{ $env->name }}." data-radar-health>
                        @php($checkedAt = $env->last_health_check_at)
                        <div class="flex items-center gap-3">
                            <span @class([
                                'flex h-10 w-10 shrink-0 items-center justify-center rounded-full',
                                'bg-emerald-100 text-emerald-700' => $checkedAt && $env->health_ok,
                                'bg-red-100 text-red-700' => $checkedAt && !$env->health_ok,
                                'bg-slate-100 text-slate-500' => !$checkedAt,
                            ])>
                                <iconify-icon icon="{{ !$checkedAt ? 'lucide:clock' : ($env->health_ok ? 'lucide:circle-check' : 'lucide:circle-alert') }}"
                                    class="text-xl"></iconify-icon>
                            </span>
                            <div class="min-w-0">
                                <p class="font-semibold text-slate-900">
                                    {{ !$checkedAt ? 'Not checked yet' : ($env->health_ok ? 'Healthy' : 'Health check failing') }}</p>
                                <p class="text-xs text-slate-500">
                                    {{ $checkedAt ? 'Checked ' . $checkedAt->diffForHumans() : 'The first check runs within a few minutes.' }}</p>
                            </div>
                        </div>
                        @if ($checkedAt && !$env->health_ok && $env->health_message)
                            <p class="mt-3 rounded-lg bg-red-50 px-3 py-2 text-xs text-red-700">{{ $env->health_message }}</p>
                        @endif
                    </x-card>

                    <x-card title="Recent deploys" padding="p-0" data-radar-deploys>
                        <x-slot:actions>
                            <x-button variant="ghost" size="sm" :href="route('deployments.index', $site->slug)">All</x-button>
                        </x-slot:actions>
                        @if ($deployments->isEmpty())
                            <p class="px-5 pb-5 text-sm text-slate-500">No deploys to {{ $env->name }} yet.</p>
                        @else
                            <ul class="divide-y divide-slate-100">
                                @foreach ($deployments as $deployment)
                                    <li>
                                        <a href="{{ route('deployments.show', [$site->slug, $deployment->id]) }}"
                                            class="flex items-start justify-between gap-3 px-5 py-3 hover:bg-slate-50">
                                            <span class="min-w-0">
                                                <span class="block truncate text-sm text-slate-900">
                                                    {{ \Illuminate\Support\Str::limit($deployment->commit_message ?: 'Deploy #' . $deployment->id, 60) }}</span>
                                                <span class="block text-xs text-slate-500">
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
                        <p class="mt-3 text-xs text-slate-500">
                            Want them in your own tools?
                            <a href="{{ route('sites.settings', $site->slug) }}#logs" class="font-medium text-purple-700 hover:text-purple-900">Ship logs to
                                Logz.io</a>
                            or <a href="{{ route('sites.settings', $site->slug) }}#performance"
                                class="font-medium text-purple-700 hover:text-purple-900">connect New Relic</a>.
                        </p>
                    </x-card>
                </div>
            </div>
        @endif
    </div>
</x-app-layout>
