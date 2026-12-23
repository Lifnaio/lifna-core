@php
    $fmt = fn(?int $ms) => \App\Services\PerformanceService::formatDuration($ms);
    $pct = fn(?float $rate) => $rate === null ? '–' : number_format($rate * 100, $rate && $rate * 1000 < 1 ? 2 : 1) . '%';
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
            // Checks run every few minutes, so an old result is not evidence the site is up now. Demo data is simulated.
            $stale = $checkedAt && $checkedAt->lt(now()->subHour()) && !\App\Services\Demo\DemoMode::enabled();
            $envLabel = $labels->environmentLabel($env);
            $openIssues = collect($overview)->firstWhere('env.id', $env->id)['open_issues'] ?? 0;
            // Uptime checks run against production only, from outside the server.
            $showUptime = $uptimeEnabled && $env->isProduction();
            $view = match (true) {
                $view === 'uptime' => $showUptime ? 'uptime' : 'errors',
                $showUptime && !$trackErrors && $performance === null => 'uptime',
                default => $view,
            };
            $uptimeKnown = $availability !== null && $availability['availability'] !== null;
            $uptimeDowntime = $availability['downtime_seconds'] ?? 0;
            $uptimeUnknown = $availability['unknown_seconds'] ?? 0;
            $uptimeSince = $env->uptime_status_changed_at;
            $duration = fn(int $seconds): string => \Carbon\CarbonInterval::seconds($seconds)
                ->cascade()
                ->forHumans(['short' => true, 'parts' => 2]);
            $uptimeValue = match (true) {
                $uptimeStatus === 'down' => 'Down',
                $uptimeStatus === 'up' => 'Up',
                $env->uptime_checked_at === null => 'Not checked yet',
                default => 'Unknown',
            };
            $uptimeHint = match (true) {
                $uptimeStatus === 'down' => 'since ' . $uptimeSince?->timezone($tz)->format('j M, H:i'),
                $env->uptime_checked_at === null => 'checking starts within a minute',
                $uptimeStatus !== 'up' => 'last checked ' . $env->uptime_checked_at->diffForHumans(),
                $uptimeKnown => rtrim(rtrim(number_format($availability['availability'], 2), '0'), '.') . '% available, ' . $rangeLabel,
                default => 'checked ' . $env->uptime_checked_at->diffForHumans(),
            };
            $stats = [
                [
                    'label' => 'Health',
                    'value' => match (true) {
                        !$checkedAt => 'Not checked yet',
                        $stale => 'No recent check',
                        default => $env->health_ok ? 'Healthy' : 'Health check failing',
                    },
                    'hint' => $checkedAt ? 'checked ' . $checkedAt->diffForHumans() : 'the first check runs within a few minutes',
                ],
            ];
            if ($showUptime) {
                $stats[] = ['label' => 'Uptime', 'value' => $uptimeValue, 'hint' => $uptimeHint];
            }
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

        @if ($showUptime && $uptimeServerIssue && $uptimeStatus !== 'down')
            <x-lifna::alert tone="warning" title="The server has stopped checking in" :live="false" class="mb-6" data-radar-uptime-server>
                Your site is answering visitors, but its server {{ $uptimeServerIssue->name }} has stopped checking in with Lifna, so deploys, backups
                and other changes wait until it is back. This isn't counted as downtime.
            </x-lifna::alert>
        @endif

        @include('sites.partials.monitoring-tabs', [
            'view' => $view === 'uptime' ? 'uptime' : ($view === 'performance' || !$trackErrors ? 'performance' : $view),
            'showPerformance' => $performance !== null,
            'showUptime' => $showUptime,
        ])

        @if ($view === 'uptime')
            <section aria-labelledby="uptime-h" data-radar-uptime>
                <h2 id="uptime-h" class="sr-only">Uptime</h2>
                @php
                    $uptimeStats = [
                        [
                            'label' => 'Status',
                            'value' => $uptimeValue,
                            'hint' =>
                                $uptimeStatus === 'up' && $uptimeSince
                                    ? 'for ' . $uptimeSince->diffForHumans(now(), \Carbon\CarbonInterface::DIFF_ABSOLUTE)
                                    : $uptimeHint,
                        ],
                        [
                            'label' => 'Availability',
                            'value' => $uptimeKnown ? rtrim(rtrim(number_format($availability['availability'], 2), '0'), '.') . '%' : 'Unknown',
                            'hint' => $rangeLabel,
                        ],
                        [
                            'label' => 'Downtime',
                            'value' => $uptimeKnown ? ($uptimeDowntime === 0 ? 'None' : $duration($uptimeDowntime)) : '–',
                            'hint' => $rangeLabel,
                        ],
                        ['label' => 'Incidents', 'value' => (string) ($availability['incidents'] ?? '–'), 'hint' => $rangeLabel],
                    ];
                @endphp
                <x-lifna::stats class="mb-4" :items="$uptimeStats" data-radar-uptime-status />
                <p class="text-fg-muted">Checked every minute from outside the server. We email you if the site stops answering.</p>
                @if ($uptimeKnown && $uptimeUnknown > 0)
                    <p class="mt-2 text-fg-muted" data-radar-uptime-coverage>
                        Worked out over the {{ $duration($availability['monitored_seconds']) }} this site was checked. For the other
                        {{ $duration($uptimeUnknown) }} it wasn't, so its availability then is unknown.
                    </p>
                @endif

                <h3 class="mt-6 mb-3 font-semibold text-fg">Recent incidents</h3>
                @if ($uptimeIncidents->isEmpty())
                    <x-lifna::empty-state :level="4" icon="lucide:circle-check" title="No incidents"
                        description="The site has answered every check we counted." />
                @else
                    <x-lifna::table caption="Recent uptime incidents on {{ $envLabel }}, newest first" data-radar-incidents>
                        <thead>
                            <tr>
                                <th scope="col" class="px-4 py-3 text-left">What happened</th>
                                <th scope="col" class="px-4 py-3 text-left">Started</th>
                                <th scope="col" class="px-4 py-3 text-left">Lasted</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($uptimeIncidents as $incident)
                                <tr>
                                    <td data-label="What happened" class="px-4 py-3">
                                        @if ($incident->cause === 'server')
                                            <span class="font-medium text-fg" data-radar-incident-cause="server">Server outage:</span>
                                        @endif
                                        {{ $incident->reason }}
                                    </td>
                                    <td data-label="Started" class="whitespace-nowrap px-4 py-3 tabular-nums text-fg-muted">
                                        {{ $incident->started_at->timezone($tz)->format('j M, H:i') }}</td>
                                    <td data-label="Lasted" class="whitespace-nowrap px-4 py-3 tabular-nums text-fg-muted">
                                        @if ($incident->resolved_at)
                                            {{ $incident->started_at->diffForHumans($incident->resolved_at, \Carbon\CarbonInterface::DIFF_ABSOLUTE) }}
                                        @else
                                            <x-lifna::badge tone="danger">Ongoing</x-lifna::badge>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </x-lifna::table>
                @endif
                @if ($statusPageUrl)
                    <p class="mt-4 text-fg-muted">
                        Something wrong but your site is up? Check the <x-lifna::link :href="$statusPageUrl" target="_blank" rel="noopener">Lifna status
                            page</x-lifna::link>.
                    </p>
                @endif
            </section>
        @elseif (!$trackErrors && $performance === null)
            <x-lifna::empty-state :level="2" icon="lucide:activity" title="Error tracking and performance are off" data-radar-off
                description="This install has not switched them on, so there are no errors or response times to show. Health checks still run every few minutes{{ $canUpdate ? ', and Logs shows the Drupal log of this environment' : '' }}." />
        @elseif ($view === 'errors' && $trackErrors)
            <section aria-labelledby="errors-h" data-radar-issues>
                <div class="mb-3 flex flex-wrap items-baseline justify-between gap-2">
                    <h2 id="errors-h" class="text-sm font-semibold text-fg">Open errors on {{ $envLabel }}</h2>
                    @if ($canUpdate)
                        <x-lifna::link :href="route('environments.issues', [$site->slug, $env->slug])">All errors</x-lifna::link>
                    @endif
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
                                        @if ($canUpdate)
                                            <a href="{{ route('environments.issues.show', [$site->slug, $env->slug, $issue->id]) }}"
                                                class="font-medium text-fg hover:underline hover:underline-offset-4">{{ Str::limit($issue->message, 140) }}</a>
                                        @else
                                            <span class="font-medium text-fg">{{ Str::limit($issue->message, 140) }}</span>
                                        @endif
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
                $fastShare = $performance['fast_share'];
                $hourLabels = array_map(fn(array $point): string => $point['hour']->timezone($tz)->format($hours > 24 ? 'j M H:00' : 'D H:00'), $series);
                // Hours before the environment existed were never measured, which is not the same as no traffic.
                $counted = fn(array $values): array => array_map(
                    fn(array $point, int $value): ?int => $point['requests'] === 0 &&
                    $value === 0 &&
                    $env->created_at &&
                    $point['hour']->copy()->endOfHour()->lt($env->created_at)
                        ? null
                        : $value,
                    $series,
                    array_values($values),
                );
                $requestSeries = [
                    [
                        'label' => 'Successful',
                        'tone' => 'accent',
                        'values' => $counted(array_map(fn(array $p): int => max(0, $p['requests'] - $p['client_errors'] - $p['server_errors']), $series)),
                    ],
                    ['label' => '4xx', 'tone' => 'warning', 'values' => $counted(array_column($series, 'client_errors'))],
                    ['label' => '5xx', 'tone' => 'danger', 'values' => $counted(array_column($series, 'server_errors'))],
                ];
                $responseSeries = [
                    ['label' => 'p95', 'tone' => 'accent', 'values' => array_column($series, 'p95_ms')],
                    ['label' => 'Median', 'tone' => 'grey', 'values' => array_column($series, 'p50_ms')],
                ];
            @endphp
            <form method="GET" action="{{ route('sites.radar', $site->slug) }}" class="mb-4 flex flex-wrap items-end justify-between gap-3"
                data-radar-range>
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
                @if ($performance['requests'] === 0)
                    <x-lifna::card title="Requests" :level="2" class="lg:col-span-2" data-radar-requests>
                        <p class="text-fg-muted">No requests recorded yet. Traffic appears about a minute after {{ $envLabel }} serves its first pages.
                        </p>
                    </x-lifna::card>
                @else
                    <x-lifna::chart type="bar" title="Requests per hour" :level="2" class="lg:col-span-2" height="h-48" :axis="true"
                        :totals="true" missing="Not measured" :value="number_format($performance['requests'])" :labels="$hourLabels" :series="$requestSeries"
                        description="Successful requests, 4xx and 5xx responses for each hour." data-radar-requests />
                @endif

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

                <x-lifna::chart title="Response time per hour" :level="2" class="lg:col-span-2" height="h-32" :axis="true"
                    missing="No requests" :labels="$hourLabels" :series="$responseSeries" :format="fn($ms) => $fmt((int) $ms)"
                    description="Median and 95th percentile. Hours with no requests are left as gaps." data-radar-response-time />

                <x-lifna::chart type="bar" title="Errors per hour" :level="2" height="h-32" :axis="true" missing="Not measured"
                    :value="number_format(array_sum($errorSeries)) . ' ' . Str::plural('exception', array_sum($errorSeries))" :stats="[['label' => '5xx rate', 'value' => $pct($performance['error_rate'])]]" :labels="$hourLabels" :series="[['label' => 'Exceptions', 'tone' => 'danger', 'values' => $counted($errorSeries)]]" data-radar-errors />
            </div>

            <div class="mt-4 grid gap-4 lg:grid-cols-2">
                @foreach ([['Busiest pages', 'Requests', $busiest, 'requests', 'busiest'], ['Slowest pages', 'Average', array_slice($performance['slowest'], 0, 5), 'avg_ms', 'slowest']] as [$title, $column, $rows, $key, $marker])
                    @php($max = max(1, ...array_column($rows, $key) ?: [1]))
                    <x-lifna::card :title="$title" :level="2" data-radar-pages="{{ $marker }}">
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
