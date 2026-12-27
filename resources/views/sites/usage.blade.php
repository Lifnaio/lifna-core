<x-app-layout :title="$site->name . ' — Usage'" :currentSite="$site">
    @php
        $days = $report['days'];
        $traffic = $report['traffic'];
        $storage = $report['storage'];
        $deploys = $report['deployments'];
        $server = $report['server'];
        // One unit rule for every size on the page: KB under a megabyte, MB under a gigabyte, then GB.
        $size = function (int|float|null $bytes): string {
            if ($bytes === null) {
                return '—';
            }
            $bytes = (float) $bytes;
            if ($bytes >= 1024 ** 3) {
                return number_format($bytes / 1024 ** 3, 1) . ' GB';
            }
            if ($bytes >= 1024 ** 2) {
                return number_format($bytes / 1024 ** 2, $bytes >= 100 * 1024 ** 2 ? 0 : 1) . ' MB';
            }

            return $bytes > 0 ? number_format($bytes / 1024, 0) . ' KB' : '0 MB';
        };
        $count = fn(?int $value): string => $value === null ? '—' : number_format($value);
        $rangeLabel = 'last ' . $days . ' days';
        $labels = array_map(fn(array $day): string => \Carbon\Carbon::parse($day['date'])->format('D j M'), $traffic['series']);
        $counted = $traffic['measured_days'] > 0;
        $coverage = $traffic['measured_days'] < $days ? 'counted on ' . $traffic['measured_days'] . ' of ' . $days . ' days' : null;
        $duration = function (?int $seconds): ?string {
            if ($seconds === null) {
                return null;
            }

            return $seconds < 60 ? $seconds . 's' : intdiv($seconds, 60) . 'm ' . $seconds % 60 . 's';
        };

        $usageStats = [
            [
                'label' => 'Visitors',
                'value' => $counted ? $count($traffic['visitors']) : 'Not counted',
                'hint' => $counted
                    ? collect([
                        $count($traffic['page_views']) . ' page views',
                        $coverage ?? $rangeLabel,
                        $traffic['month_visitors'] !== null ? $count($traffic['month_visitors']) . ' this month' : null,
                    ])
                        ->filter()
                        ->implode(' · ')
                    : 'no traffic counted yet',
            ],
            [
                'label' => 'Bandwidth',
                'value' => $size($traffic['bandwidth_bytes']),
                'hint' => $traffic['bandwidth_bytes'] === null ? 'not measured yet' : $rangeLabel,
            ],
            [
                'label' => 'Storage',
                'value' => $size($storage['total_bytes']),
                'hint' =>
                    $storage['total_bytes'] === null
                        ? 'not measured yet'
                        : 'database ' . $size($storage['db_bytes']) . ' · files ' . $size($storage['files_bytes']),
            ],
            [
                'label' => 'Deployments',
                'value' => number_format($deploys['total']),
                'hint' =>
                    $deploys['total'] === 0
                        ? 'none in the ' . $rangeLabel
                        : collect([$deploys['failed'] . ' failed', $deploys['success_rate'] === null ? null : $deploys['success_rate'] . '% succeeded'])
                            ->filter()
                            ->implode(' · '),
            ],
        ];
        $bandwidthStats = [['label' => 'Total', 'value' => $size($traffic['bandwidth_bytes'])]];
        if ($cdnEstimate && $cdnEstimate['enabled']) {
            $bandwidthStats[] = [
                'label' => 'CDN overage this month',
                'value' => $cdnEstimate['exempt'] ? 'not billed' : '£' . number_format($cdnEstimate['overage_pence'] / 100, 2),
            ];
        }
        $usageSubtitle = 'What ' . $site->name . ' used from ' . $report['from']->format('j M') . ' to ' . $report['to']->format('j M Y') . '.';
        $crumbs = [
            ['label' => 'Sites', 'url' => route('sites.index')],
            ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
            ['label' => 'Usage'],
        ];
    @endphp

    <x-lifna::page-header title="Usage" :subtitle="$usageSubtitle" :breadcrumbs="$crumbs" />
    <x-lifna::tabs label="Date range" class="mb-6" data-usage-range>
        @foreach (\App\Services\SiteUsageReport::RANGES as $opt)
            <x-lifna::tab :href="route('sites.usage', $site->slug) . '?days=' . $opt . ($serviceRange === '24h' ? '' : '&services=' . $serviceRange)" :active="$days === $opt">{{ $opt }} days</x-lifna::tab>
@endforeach
    </x-lifna::tabs>

    <div class="space-y-6">
        @if ($report['problem'])
<x-lifna::alert tone="warning" :live="false" :title="$report['problem']['title']" data-usage-problem="{{ $report['problem']['state'] }}">
                {{ $report['problem']['message'] }}
                </x-lifna::alert>
        @endif

        <x-lifna::stats :items="$usageStats" data-usage-stats />

        <div class="grid gap-4 lg:grid-cols-2">
            @if ($counted)
                <x-lifna::chart type="bar" title="Visitors per day" :level="2" height="h-32" missing="Not counted" :axis="true"
                    data-usage-chart="visitors" :labels="$labels" :series="[['label' => 'Visitors', 'values' => array_column($traffic['series'], 'visitors'), 'tone' => 'ink']]" :stats="array_values(
                        array_filter([
                            $traffic['peak']
                                ? [
                                    'label' => 'Peak',
                                    'value' =>
                                        number_format($traffic['peak']['visitors']) . ' · ' . \Carbon\Carbon::parse($traffic['peak']['date'])->format('j M'),
                                ]
                                : null,
                            $traffic['month_visitors'] !== null ? ['label' => 'This month', 'value' => number_format($traffic['month_visitors'])] : null,
                        ]),
                    )"
                    description="Unique visitors each day. Someone who comes back on another day counts again. Days with no count are left empty." />
                <x-lifna::chart type="bar" title="Bandwidth per day" :level="2" height="h-32" missing="Not measured" :axis="true"
                    data-usage-chart="bandwidth" :labels="$labels" :format="$size" :series="[['label' => 'Bandwidth', 'values' => array_column($traffic['series'], 'bandwidth_bytes'), 'tone' => 'ink']]" :stats="$bandwidthStats"
                    description="Data sent to visitors each day." />
            @else
                <section aria-labelledby="usage-traffic-h" class="rounded-card border border-line bg-surface p-4 lg:col-span-2" data-usage-traffic-empty>
                    <h2 id="usage-traffic-h" class="text-sm font-semibold text-fg">Traffic</h2>
                    <p class="mt-1 text-sm text-fg-muted">
                        {{ $site->productionEnvironment?->hasGoneLive() ? 'No traffic has been counted in the ' . $rangeLabel . '. ' . ($site->hasBunnyCdn() ? 'Counts come from Bunny CDN\'s logs.' : 'Counts come from the production web server\'s log.') : 'Traffic is counted once Production is live. Nothing has been released to Production yet.' }}
                    </p>
                </section>
            @endif

            @if ($storage['series'] !== [])
                <x-lifna::chart type="bar" title="Storage" :level="2" height="h-32" :axis="true" data-usage-chart="storage"
                    :format="$size" :totals="false" :labels="array_map(fn(array $day): string => \Carbon\Carbon::parse($day['date'])->format('D j M'), $storage['series'])" :series="[
                        ['label' => 'Database', 'values' => array_column($storage['series'], 'db_bytes'), 'tone' => 'ink'],
                        ['label' => 'Files', 'values' => array_column($storage['series'], 'files_bytes'), 'tone' => 'faint'],
                    ]" :stats="[['label' => 'Now', 'value' => $size($storage['total_bytes'])]]"
                    description="Database and files of every environment, measured once a day." />
            @else
                <section aria-labelledby="usage-storage-h" class="rounded-card border border-line bg-surface p-4" data-usage-storage-empty>
                    <h2 id="usage-storage-h" class="text-sm font-semibold text-fg">Storage</h2>
                    <p class="mt-1 text-sm text-fg-muted">Not measured in the {{ $rangeLabel }}. Lifna measures storage every hour once the site is running.
                    </p>
                </section>
            @endif

            <x-lifna::chart type="bar" title="Deployments per day" :level="2" height="h-32" :axis="true" empty="No finished deployments"
                data-usage-chart="deployments" :totals="true" :format="fn($v) => number_format((float) $v)" :labels="array_map(fn(array $day): string => \Carbon\Carbon::parse($day['date'])->format('D j M'), $deploys['series'])" :series="[
                    ['label' => 'Succeeded', 'values' => array_column($deploys['series'], 'success'), 'tone' => 'success'],
                    ['label' => 'Failed', 'values' => array_column($deploys['series'], 'failed'), 'tone' => 'danger'],
                ]" :stats="array_values(
                    array_filter([
                        $duration($deploys['average_seconds']) ? ['label' => 'Average', 'value' => $duration($deploys['average_seconds'])] : null,
                        $deploys['other'] > 0 ? ['label' => 'Waiting or replaced', 'value' => (string) $deploys['other']] : null,
                    ]),
                )"
                description="Every deployment attempt on every environment, including failed ones." />
        </div>

        @if ($cdnEstimate && $cdnEstimate['enabled'])
            <p class="text-xs text-fg-muted" data-usage-cdn>
                @php
                    $cdnNote =
                        'Bunny CDN includes ' .
                        number_format($cdnEstimate['included_gb']) .
                        ' GB a month. ' .
                        ($cdnEstimate['bandwidth_bytes'] > 0 || $site->currentUsage?->visits > 0
                            ? 'This month: ' .
                                $size($cdnEstimate['bandwidth_bytes']) .
                                ' used, ' .
                                number_format($cdnEstimate['billable_gb']) .
                                ' GB over at £' .
                                number_format($cdnEstimate['price_pence_per_gb'] / 100, 2) .
                                '/GB, billed automatically' .
                                ($cdnEstimate['exempt']
                                    ? ' (this site is exempt).'
                                    : ': £' . number_format($cdnEstimate['overage_pence'] / 100, 2) . ' so far.')
                            : 'Anything over is £' .
                                number_format($cdnEstimate['price_pence_per_gb'] / 100, 2) .
                                '/GB, billed automatically: this month\'s use has not been measured yet.');
                @endphp
                {{ $cdnNote }}
            </p>
        @endif

        @include('sites.partials.service-usage')

        <section aria-labelledby="usage-capacity-h" class="rounded-card border border-line bg-surface p-4" data-usage-capacity>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="min-w-0">
                    <h2 id="usage-capacity-h" class="text-sm font-semibold text-fg">Server capacity</h2>
                    <p class="mt-1 text-sm text-fg-muted">
                        @if ($capacityServer)
                            {{ $site->name }} runs on {{ $capacityServer->name }}. What the whole server uses, across every site on it, is on its page.
                        @elseif ($server || !$site->isDedicated())
                            {{ $site->name }} runs on one of Lifna’s own servers, and Lifna looks after its capacity.
                        @else
                            {{ $site->name }} is not on a server yet.
                        @endif
                    </p>
                </div>
                @if ($capacityServer)
                    <x-lifna::button variant="secondary" size="sm" :href="route('servers.show', $capacityServer)">View server capacity</x-lifna::button>
                @endif
            </div>
        </section>

        @if ($legacyAddons !== [])
            <section aria-labelledby="usage-addons-h" class="rounded-card border border-line bg-surface p-4" data-usage-legacy-addons>
                <h2 id="usage-addons-h" class="text-sm font-semibold text-fg">Add-ons from the earlier plan</h2>
                <p class="mt-1 text-sm text-fg-muted">These keep billing as before until you remove them. New add-ons are no longer sold.</p>
                <ul class="mt-3 divide-y divide-line">
                    @foreach ($legacyAddons as $addon => $legacy)
                        <li class="flex flex-wrap items-center justify-between gap-3 py-2" data-legacy-addon="{{ $addon }}">
                            <div class="min-w-0 text-sm">
                                <p class="text-fg">{{ $legacy['blocks'] }} × {{ $legacy['label'] }}</p>
                                <p class="text-xs text-fg-muted">£{{ number_format($legacy['price_pence'] / 100, 2) }} a month</p>
                                @if ($legacy['removal_blocked'])
                                    <p class="mt-1 text-xs text-fg-muted">{{ $legacy['removal_blocked'] }}</p>
                                @endif
                            </div>
                            @can('update', $site)
                                <form method="POST" action="{{ route('sites.addon-blocks.remove', [$site->slug, $addon]) }}">
                                    @csrf
                                    <x-lifna::button type="submit" variant="secondary" size="sm" :disabled="(bool) $legacy['removal_blocked']">Remove one</x-lifna::button>
                                </form>
                            @endcan
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        <p class="text-xs text-fg-muted" data-usage-definition>{{ $traffic['source'] }} Visitors are different people each day, added up, so someone who comes
            back on
            another day counts again. The workspace usage page shows the same count for this month. Days are in UTC. Services such as Valkey and search are in
            @can('update', $site)
                <x-lifna::link :href="route('sites.settings', [$site->slug, 'tab' => 'services'])">Settings</x-lifna::link>
            @else
                Settings, which people who can edit the site can open.
            @endcan
        </p>
        </div>
</x-app-layout>
