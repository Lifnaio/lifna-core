<x-app-layout :title="$site->name . ' — Usage'" :currentSite="$site">
    @php
        $usageCrumbs = [
            ['label' => 'Sites', 'url' => route('sites.index')],
            ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
            ['label' => 'Usage'],
        ];
        $usageSubtitle = 'What ' . $site->name . ' used over the last ' . $days . ' days, against what its plan includes.';
    @endphp
    <x-lifna::page-header title="Usage" :subtitle="$usageSubtitle" :breadcrumbs="$usageCrumbs" />
    <x-lifna::tabs label="Date range" class="mb-6" data-usage-range>
        @foreach ([7, 30, 60, 90] as $opt)
            <x-lifna::tab :href="route('sites.usage', $site->slug) . '?days=' . $opt" :active="$days === $opt">{{ $opt }} days</x-lifna::tab>
@endforeach
    </x-lifna::tabs>

    @php
        $mbLabel = fn(float $value): string => $value >= 1024 ? number_format($value / 1024, 1) . ' GB' : number_format($value, 1) . ' MB';
        $avgDur = $stats['avg_deploy_duration_seconds'];
        $avgDurLabel = $avgDur > 0 ? ($avgDur < 60 ? $avgDur . 's' : intdiv($avgDur, 60) . 'm ' . $avgDur % 60 . 's') : '—';
        $bandwidthMb = $stats['current_bandwidth_mb'];
        $bandwidthLabel = $bandwidthMb >= 1024 ? number_format($bandwidthMb / 1024, 1) . ' GB' : number_format($bandwidthMb, 1) . ' MB';
        $cdnEstimate = $cdnBillingEstimate;
        $cdnBandwidthLabel =
            $cdnEstimate['bandwidth_gb'] >= 1
                ? number_format($cdnEstimate['bandwidth_gb'], 2) . ' GB'
                : number_format($cdnEstimate['bandwidth_bytes'] / 1024 / 1024, 1) . ' MB';
        $cdnPriceLabel = '£' . number_format($cdnEstimate['price_pence_per_gb'] / 100, 2) . '/GB';
        $cdnOverageLabel = '£' . number_format($cdnEstimate['overage_pence'] / 100, 2);
        $peakVisitorDay = $stats['peak_visitor_day'] ?? null;
        $peakUniqueVisitorDay = $stats['peak_unique_visitor_day'] ?? null;
        $trafficNoun = $site->hasBunnyCdn() ? 'requests' : 'visits';
        $trafficNounTitle = $site->hasBunnyCdn() ? 'Requests' : 'Visits';
        $trafficSourceLabel = $site->hasBunnyCdn() ? 'from Bunny CDN' : 'tracked usage';
        $cacheHitRatio = $stats['latest_cache_hit_ratio'];
        $cacheHitRatioLabel = $cacheHitRatio === null ? '—' : number_format($cacheHitRatio, 1) . '%';
        $hasTraffic = $site->currentUsage || $visitorSeries->isNotEmpty();
        $requestsThisMonth = $hasTraffic ? number_format($stats['current_visits']) . ' ' . $trafficNoun . ' this month' : null;
        $firstStat = $site->hasBunnyCdn()
            ? [
                'label' => 'Visitors this month',
                'value' => $stats['current_unique_visitors'] === null ? '—' : number_format($stats['current_unique_visitors']),
                'hint' => collect([
                    $stats['current_unique_visitors'] === null
                        ? 'first daily count from CDN logs pending'
                        : ($stats['visitor_allowance'] > 0
                            ? number_format(($stats['current_unique_visitors'] / $stats['visitor_allowance']) * 100, 0) .
                                '% of ' .
                                number_format($stats['visitor_allowance']) .
                                ' in plan'
                            : 'unique visitors'),
                    $requestsThisMonth,
                ])
                    ->filter()
                    ->implode(' · '),
            ]
            : [
                'label' => $trafficNounTitle . ' this month',
                'value' => $hasTraffic ? number_format($stats['current_visits']) : '—',
                'hint' => $hasTraffic ? $trafficSourceLabel : 'not available yet',
            ];
    @endphp


    @php
        // One strip of the four figures people look for; the rest (range totals, peaks, cache ratio, deploy duration) sit with their charts below.
        $deployTotalAll = $stats['deploys_successful'] + $stats['deploys_failed'];
        $usageStats = [
            $firstStat,
            ['label' => 'Bandwidth', 'value' => $bandwidthLabel, 'hint' => 'this month'],
            [
                'label' => 'Storage',
                'value' => $storageSeries->isNotEmpty() ? $mbLabel($stats['current_storage_mb']) : '—',
                'hint' => 'of ' . number_format($storage['quota_mb'] / 1024, 1) . ' GB, database and files',
            ],
            [
                'label' => 'Deploys',
                'value' => (string) $deployTotalAll,
                'hint' =>
                    $deployTotalAll === 0
                        ? 'none in the last ' . $days . ' days'
                        : $stats['deploys_failed'] . ' failed · ' . $stats['success_rate'] . '% succeeded · ' . $avgDurLabel . ' average',
            ],
        ];
    @endphp
    <x-lifna::stats class="mb-6" :items="$usageStats" data-usage-stats />

    @include('sites._usage_plan_card')

    @if ($cdnEstimate['enabled'])
<x-card class="mb-6" title="CDN billing" subtitle="Bunny bandwidth allowance and current-month overage estimate.">
            <div class="grid gap-4 text-sm sm:grid-cols-2 lg:grid-cols-4">
                <div>
                    <p class="text-xs font-medium text-fg-muted">Included bandwidth</p>
                    <p class="mt-1 font-semibold text-fg">{{ number_format($cdnEstimate['included_gb']) }} GB</p>
                </div>
                <div>
                    <p class="text-xs font-medium text-fg-muted">Used this month</p>
                    <p class="mt-1 font-semibold text-fg">{{ $cdnBandwidthLabel }}</p>
                </div>
                <div>
                    <p class="text-xs font-medium text-fg-muted">Billable overage</p>
                    <p class="mt-1 font-semibold text-fg">{{ number_format($cdnEstimate['billable_gb']) }} GB</p>
                    <p class="mt-1 text-xs text-fg-muted">{{ $cdnEstimate['exempt'] ? 'billing exempt' : $cdnPriceLabel }}</p>
                </div>
                <div>
                    <p class="text-xs font-medium text-fg-muted">Estimated charge</p>
                    <p class="mt-1 font-semibold text-fg">{{ $cdnOverageLabel }}</p>
                    <p class="mt-1 text-xs text-fg-muted">current month</p>
                </div>
            </div>
        </x-card>
@endif

    @php
        $mb = fn(float $value): string => $value >= 1024 ? number_format($value / 1024, 1) . ' GB' : number_format($value, 1) . ' MB';
        $latestStorage = $storageSeries->last();
        $periodVisitors = $stats['period_unique_visitors'];
        $deployTotal = $stats['deploys_successful'] + $stats['deploys_failed'];
        $hasDeploys = collect($deploySeries)->sum(fn($d) => $d['success'] + $d['failed']) > 0;
        $trendEmpty = fn(string $icon, string $noun) => $visitorSeries->isEmpty()
            ? ['icon' => $icon, 'title' => 'No ' . $noun . ' data yet', 'description' => 'Data will appear after the next usage collection.']
            : ['icon' => $icon, 'title' => 'One snapshot recorded', 'description' => 'A trend will appear after another usage collection.'];
        $storageEmpty = $storageSeries->isEmpty()
            ? ['icon' => 'lucide:hard-drive', 'title' => 'No snapshots yet', 'description' => 'The first daily snapshot lands within an hour.']
            : ['icon' => 'lucide:hard-drive', 'title' => 'One snapshot recorded', 'description' => 'A trend will appear after another usage collection.'];
    @endphp

    <div class="space-y-5">
        @component('sites._usage_group', [
            'id' => 'usage-traffic',
            'name' => 'Traffic',
            'type' => $site->hasBunnyCdn() ? 'Edge requests, visitors and cache health from Bunny CDN.' : 'Daily visits from usage snapshots.',
            'tone' => 'info',
            'icon' => 'lucide:globe',
        ])
@include('sites._usage_chart', [
    'title' => $trafficNounTitle,
    'chartId' => 'lifna-visitors-chart',
    'series' => $visitorSeries,
    'height' => 'h-44',
    'summary' => [
        ['label' => 'In range', 'value' => number_format($stats['period_visits'])],
        ['label' => 'Peak day', 'value' => $peakVisitorDay ? number_format($peakVisitorDay['visits']) . ' on ' . $peakVisitorDay['date'] : 'none yet'],
    ],
    'empty' => $visitorSeries->count() < 2 ? $trendEmpty('lucide:activity', $trafficNoun) : null,
])
            @if ($site->hasBunnyCdn())
<div class="grid grid-cols-1 md:grid-cols-2 divide-y md:divide-y-0 md:divide-x divide-line">
                    @include('sites._usage_chart', [
                        'title' => 'Visitors',
                        'chartId' => 'lifna-unique-visitors-chart',
                        'series' => $visitorSeries,
                        'summary' => [
                            ['label' => 'In range', 'value' => $periodVisitors === null ? '—' : number_format($periodVisitors)],
                            [
                                'label' => 'Peak day',
                                'value' => $peakUniqueVisitorDay
                                    ? number_format($peakUniqueVisitorDay['unique_visitors']) . ' on ' . $peakUniqueVisitorDay['date']
                                    : '—',
                            ],
                        ],
                        'empty' =>
                            $visitorSeries->count() < 2 || $periodVisitors === null
                                ? [
                                    'icon' => 'lucide:users-round',
                                    'title' => 'No visitor counts yet',
                                    'description' => 'Visitors are counted daily from CDN logs.',
                                ]
                                : null,
                    ])
                    @include('sites._usage_chart', [
                        'title' => 'Cache hit ratio',
                        'chartId' => 'lifna-cache-hit-chart',
                        'series' => $cacheHitSeries,
                        'summary' => [['label' => 'Latest', 'value' => $cacheHitRatioLabel]],
                        'empty' =>
                            count($cacheHitSeries) < 2
                                ? [
                                    'icon' => 'lucide:zap',
                                    'title' => 'No cache ratio trend yet',
                                    'description' => 'Cache hit data will appear after the next Bunny snapshots.',
                                ]
                                : null,
                    ])
                </div>
@endif
            @slot('facts')
<span class="inline-flex items-center gap-1.5 rounded-full bg-subtle px-2.5 py-1 text-xs font-medium text-fg-muted"><iconify-icon icon="lucide:calendar"
                        class="text-fg-subtle" aria-hidden="true"></iconify-icon>{{ number_format($stats['current_visits']) }}
                    {{ $trafficNoun }} this month</span>
                <span class="inline-flex items-center gap-1.5 rounded-full bg-subtle px-2.5 py-1 text-xs font-medium text-fg-muted"><iconify-icon icon="lucide:gauge"
                        class="text-fg-subtle" aria-hidden="true"></iconify-icon>{{ $bandwidthLabel }} bandwidth this month</span>
                <span class="inline-flex items-center gap-1.5 rounded-full bg-subtle px-2.5 py-1 text-xs font-medium text-fg-muted"><iconify-icon
                        icon="lucide:{{ $site->hasBunnyCdn() ? 'shield-check' : 'shield-off' }}" class="text-fg-subtle"
                        aria-hidden="true"></iconify-icon>{{ $site->hasBunnyCdn() ? 'CDN on' : 'CDN off' }}</span>
@endslot
@endcomponent

<div class="grid grid-cols-1 xl:grid-cols-2 gap-5">
@component('sites._usage_group', [
    'id' => 'usage-storage',
    'name' => 'Storage',
    'type' => 'Database and files, daily snapshots.',
    'tone' => 'purple',
    'icon' => 'lucide:database',
])
<div class="grid grid-cols-1 md:grid-cols-2 divide-y md:divide-y-0 md:divide-x divide-line">
        @include('sites._usage_chart', [
            'title' => 'Database',
            'chartId' => 'lifna-storage-db-chart',
            'series' => $storageSeries,
            'summary' => [['label' => 'Current', 'value' => $latestStorage ? $mb($latestStorage['db_mb']) : '—']],
            'empty' => $storageSeries->count() < 2 ? $storageEmpty : null,
        ])
        @include('sites._usage_chart', [
            'title' => 'Files',
            'chartId' => 'lifna-storage-files-chart',
            'series' => $storageSeries,
            'summary' => [['label' => 'Current', 'value' => $latestStorage ? $mb($latestStorage['files_mb']) : '—']],
            'empty' => $storageSeries->count() < 2 ? $storageEmpty : null,
        ])
    </div>
    @slot('facts')
<span class="inline-flex items-center gap-1.5 rounded-full bg-subtle px-2.5 py-1 text-xs font-medium text-fg-muted"><iconify-icon
                            icon="lucide:hard-drive" class="text-fg-subtle" aria-hidden="true"></iconify-icon>{{ $mb($stats['current_storage_mb']) }} of
                        {{ number_format($storage['quota_mb'] / 1024, 1) }} GB
                        used</span>
                    <span class="inline-flex items-center gap-1.5 rounded-full bg-subtle px-2.5 py-1 text-xs font-medium text-fg-muted"><iconify-icon
                            icon="lucide:package-plus" class="text-fg-subtle"
                            aria-hidden="true"></iconify-icon>{{ $storage['addon_blocks'] === 0 ? 'No add-ons' : $storage['addon_blocks'] . ' × ' . number_format($storage['block_mb'] / 1024, 0) . ' GB add-on' . ($storage['addon_blocks'] === 1 ? '' : 's') }}</span>
@endslot
@endcomponent

@component('sites._usage_group', [
    'id' => 'usage-deploys',
    'name' => 'Deploys',
    'type' => 'Deploys across all environments.',
    'tone' => 'success',
    'icon' => 'lucide:rocket',
])
@include('sites._usage_chart', [
    'title' => 'Deploys per day',
    'chartId' => 'lifna-deploys-chart',
    'series' => $deploySeries,
    'legend' => [['label' => 'Successful', 'dot' => 'bg-success-solid'], ['label' => 'Failed', 'dot' => 'bg-danger-solid']],
    'empty' => $hasDeploys
        ? null
        : [
            'icon' => 'lucide:rocket',
            'title' => 'No deploys yet',
            'description' => 'Push a commit or click Deploy now on an environment.',
        ],
])
    @slot('facts')
<span class="inline-flex items-center gap-1.5 rounded-full bg-subtle px-2.5 py-1 text-xs font-medium text-fg-muted"><iconify-icon
                            icon="lucide:check-circle-2" class="text-fg-subtle" aria-hidden="true"></iconify-icon>{{ $stats['deploys_successful'] }} successful</span>
                    <span class="inline-flex items-center gap-1.5 rounded-full bg-subtle px-2.5 py-1 text-xs font-medium text-fg-muted"><iconify-icon
                            icon="lucide:x-circle" class="text-fg-subtle" aria-hidden="true"></iconify-icon>{{ $stats['deploys_failed'] }} failed</span>
                    <span class="inline-flex items-center gap-1.5 rounded-full bg-subtle px-2.5 py-1 text-xs font-medium text-fg-muted"><iconify-icon
                            icon="lucide:percent" class="text-fg-subtle"
                            aria-hidden="true"></iconify-icon>{{ $stats['success_rate'] === null ? 'No deploys' : $stats['success_rate'] . '% success' }}</span>
                    <span class="inline-flex items-center gap-1.5 rounded-full bg-subtle px-2.5 py-1 text-xs font-medium text-fg-muted"><iconify-icon
                            icon="lucide:timer" class="text-fg-subtle" aria-hidden="true"></iconify-icon>{{ $avgDurLabel }} average</span>
@endslot
@endcomponent
</div>
</div>

@include('partials.line-chart-script')
<script>
    (function() {
        const {
            colours,
            compact,
            lineChart
        } = window.lifnaCharts;

        window.lifnaCharts.ready(function() {
            lineChart('lifna-visitors-chart', [{
                label: document.getElementById('lifna-visitors-chart')?.dataset.label ?? 'Visits',
                colour: colours.purple,
                value: (s) => s.visits,
            }]);
            lineChart('lifna-unique-visitors-chart', [{
                label: 'Visitors',
                colour: colours.blue,
                value: (s) => s.unique_visitors,
            }]);
            lineChart('lifna-cache-hit-chart', [{
                label: 'Cache hit ratio',
                colour: colours.emerald,
                value: (s) => s.ratio,
            }], {
                max: 100,
                format: (v) => (Math.round(v * 10) / 10) + '%',
            });
            lineChart('lifna-storage-db-chart', [{
                label: 'Database',
                colour: colours.purple,
                value: (s) => s.db_mb,
            }], {
                format: (v) => compact(Math.round(v * 10) / 10, 'MB'),
            });
            lineChart('lifna-storage-files-chart', [{
                label: 'Files',
                colour: colours.fuchsia,
                value: (s) => s.files_mb,
            }], {
                format: (v) => compact(Math.round(v * 10) / 10, 'MB'),
            });
            lineChart('lifna-deploys-chart', [{
                label: 'Successful',
                colour: colours.emerald,
                value: (s) => s.success,
            }, {
                label: 'Failed',
                colour: colours.red,
                value: (s) => s.failed,
            }]);
        });
    })();
</script>
</x-app-layout>
