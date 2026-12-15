<x-app-layout :title="$site->name . ' — Usage'" :currentSite="$site">
    <x-page-header title="Usage" icon="lucide:bar-chart-3" :subtitle="'Plan limits, add-ons, visitors, storage growth, and deploy activity over the last ' . $days . ' days.'" :breadcrumbs="[['label' => $site->name, 'url' => route('sites.show', $site->slug)], ['label' => 'Usage']]">
        <x-slot:actions>
            <div class="flex items-center gap-1 bg-white border border-slate-200 rounded-lg p-0.5">
                @foreach ([7, 30, 60, 90] as $opt)
                    @php $active = $days === $opt; @endphp
                    <a href="{{ route('sites.usage', $site->slug) . '?days=' . $opt }}"
                        class="px-3 py-1 text-xs font-medium rounded-md transition-colors focus:outline-none focus:ring-2 focus:ring-purple-500/30 {{ $active ? 'bg-purple-100 text-purple-800' : 'text-slate-600 hover:text-slate-900' }}">
                        {{ $opt }}d
                    </a>
                @endforeach
            </div>
        </x-slot:actions>
    </x-page-header>

    @php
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
        $cacheHitTone = $cacheHitRatio === null ? 'neutral' : ($cacheHitRatio >= 80 ? 'success' : ($cacheHitRatio >= 50 ? 'warning' : 'danger'));
        $successTone =
            $stats['success_rate'] === null ? 'neutral' : ($stats['success_rate'] >= 95 ? 'success' : ($stats['success_rate'] >= 80 ? 'warning' : 'danger'));
        $toneRing = [
            'purple' => 'bg-purple-100 text-purple-700',
            'success' => 'bg-emerald-100 text-emerald-700',
            'warning' => 'bg-amber-100 text-amber-700',
            'danger' => 'bg-red-100 text-red-700',
            'info' => 'bg-blue-100 text-blue-700',
            'neutral' => 'bg-slate-100 text-slate-700',
        ];
        $statCards = [
            [
                'label' => $trafficNounTitle . ' this month',
                'value' => $site->currentUsage || $visitorSeries->isNotEmpty() ? number_format($stats['current_visits']) : '—',
                'sub' => $site->currentUsage || $visitorSeries->isNotEmpty() ? $trafficSourceLabel : 'not available yet',
                'icon' => 'lucide:users',
                'tone' => 'info',
            ],
            [
                'label' => $trafficNounTitle . ' in range',
                'value' => number_format($stats['period_visits']),
                'sub' => $peakVisitorDay
                    ? 'peak ' . number_format($peakVisitorDay['visits']) . ' ' . $trafficNoun . ' on ' . $peakVisitorDay['date']
                    : 'no traffic yet',
                'icon' => 'lucide:activity',
                'tone' => 'success',
            ],
            [
                'label' => 'Bandwidth',
                'value' => $bandwidthLabel,
                'sub' => 'current month',
                'icon' => 'lucide:gauge',
                'tone' => 'neutral',
            ],
            [
                'label' => 'Successful deploys',
                'value' => $stats['deploys_successful'],
                'sub' => 'last ' . $days . 'd',
                'icon' => 'lucide:rocket',
                'tone' => 'success',
            ],
            [
                'label' => 'Failed deploys',
                'value' => $stats['deploys_failed'],
                'sub' => $stats['deploys_failed'] === 0 ? 'all green' : 'needs attention',
                'icon' => 'lucide:x-circle',
                'tone' => $stats['deploys_failed'] > 0 ? 'danger' : 'success',
            ],
            [
                'label' => 'Deploy success rate',
                'value' => $stats['success_rate'] === null ? '—' : $stats['success_rate'] . '%',
                'sub' => $stats['deploys_successful'] + $stats['deploys_failed'] . ' total',
                'icon' => 'lucide:percent',
                'tone' => $successTone,
            ],
            ['label' => 'Avg deploy duration', 'value' => $avgDurLabel, 'sub' => 'successful only', 'icon' => 'lucide:timer', 'tone' => 'info'],
            [
                'label' => 'Current storage',
                'value' => $storageSeries->isNotEmpty() ? number_format($stats['current_storage_mb'], 1) . ' MB' : '—',
                'sub' => $storageSeries->isNotEmpty()
                    ? 'DB + files, of ' . number_format($storage['quota_mb'] / 1024, 1) . ' GB allowance'
                    : 'not available yet',
                'icon' => 'lucide:hard-drive',
                'tone' => 'purple',
            ],
        ];

        if ($site->hasBunnyCdn()) {
            array_splice($statCards, 0, 0, [
                [
                    'label' => 'Visitors this month',
                    'value' => $stats['current_unique_visitors'] === null ? '—' : number_format($stats['current_unique_visitors']),
                    'sub' =>
                        $stats['current_unique_visitors'] === null
                            ? 'counted daily from CDN logs, first count pending'
                            : ($stats['visitor_allowance'] > 0
                                ? number_format(($stats['current_unique_visitors'] / $stats['visitor_allowance']) * 100, 0) .
                                    '% of ' .
                                    number_format($stats['visitor_allowance']) .
                                    ' in plan'
                                : 'unique visitors'),
                    'icon' => 'lucide:user-round-check',
                    'tone' => 'info',
                ],
                [
                    'label' => 'Visitors in range',
                    'value' => $stats['period_unique_visitors'] === null ? '—' : number_format($stats['period_unique_visitors']),
                    'sub' => $peakUniqueVisitorDay
                        ? 'peak ' . number_format($peakUniqueVisitorDay['unique_visitors']) . ' visitors on ' . $peakUniqueVisitorDay['date']
                        : 'no visitor data yet',
                    'icon' => 'lucide:users-round',
                    'tone' => 'success',
                ],
            ]);

            array_splice($statCards, 5, 0, [
                [
                    'label' => 'Cache hit ratio',
                    'value' => $cacheHitRatioLabel,
                    'sub' => $cacheHitRatio === null ? 'waiting for Bunny stats' : 'latest snapshot',
                    'icon' => 'lucide:zap',
                    'tone' => $cacheHitTone,
                ],
            ]);
        }
    @endphp

    @include('sites._usage_plan_card')

    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3 mb-6">
        @foreach ($statCards as $stat)
            <div class="block bg-white rounded-xl border border-slate-200 shadow-sm p-4">
                @include('partials.stat-card-body', ['stat' => $stat, 'toneRing' => $toneRing])
            </div>
        @endforeach
    </div>

    @if ($cdnEstimate['enabled'])
        <x-card class="mb-6" title="CDN billing" subtitle="Bunny bandwidth allowance and current-month overage estimate.">
            <div class="grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-4">
                <div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3">
                    <p class="text-xs font-medium text-slate-500">Included bandwidth</p>
                    <p class="mt-1 font-semibold text-slate-900">{{ number_format($cdnEstimate['included_gb']) }} GB</p>
                </div>
                <div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3">
                    <p class="text-xs font-medium text-slate-500">Used this month</p>
                    <p class="mt-1 font-semibold text-slate-900">{{ $cdnBandwidthLabel }}</p>
                </div>
                <div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3">
                    <p class="text-xs font-medium text-slate-500">Billable overage</p>
                    <p class="mt-1 font-semibold text-slate-900">{{ number_format($cdnEstimate['billable_gb']) }} GB</p>
                    <p class="mt-1 text-xs text-slate-500">{{ $cdnEstimate['exempt'] ? 'billing exempt' : $cdnPriceLabel }}</p>
                </div>
                <div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3">
                    <p class="text-xs font-medium text-slate-500">Estimated charge</p>
                    <p class="mt-1 font-semibold text-slate-900">{{ $cdnOverageLabel }}</p>
                    <p class="mt-1 text-xs text-slate-500">current month</p>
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
                    ['label' => 'Total', 'value' => number_format($stats['period_visits'])],
                    ['label' => 'Peak', 'value' => $peakVisitorDay ? number_format($peakVisitorDay['visits']) : '0'],
                ],
                'empty' => $visitorSeries->count() < 2 ? $trendEmpty('lucide:activity', $trafficNoun) : null,
            ])
            @if ($site->hasBunnyCdn())
                <div class="grid grid-cols-1 md:grid-cols-2 divide-y md:divide-y-0 md:divide-x divide-slate-100">
                    @include('sites._usage_chart', [
                        'title' => 'Visitors',
                        'chartId' => 'lifna-unique-visitors-chart',
                        'series' => $visitorSeries,
                        'summary' => [
                            ['label' => 'Total', 'value' => $periodVisitors === null ? '—' : number_format($periodVisitors)],
                            ['label' => 'Peak', 'value' => $peakUniqueVisitorDay ? number_format($peakUniqueVisitorDay['unique_visitors']) : '—'],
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
                <span class="inline-flex items-center gap-1.5 rounded-full bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-700"><iconify-icon
                        icon="lucide:calendar" class="text-slate-400" aria-hidden="true"></iconify-icon>{{ number_format($stats['current_visits']) }}
                    {{ $trafficNoun }} this month</span>
                <span class="inline-flex items-center gap-1.5 rounded-full bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-700"><iconify-icon
                        icon="lucide:gauge" class="text-slate-400" aria-hidden="true"></iconify-icon>{{ $bandwidthLabel }} bandwidth this month</span>
                <span class="inline-flex items-center gap-1.5 rounded-full bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-700"><iconify-icon
                        icon="lucide:{{ $site->hasBunnyCdn() ? 'shield-check' : 'shield-off' }}" class="text-slate-400"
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
                <div class="grid grid-cols-1 md:grid-cols-2 divide-y md:divide-y-0 md:divide-x divide-slate-100">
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
                    <span class="inline-flex items-center gap-1.5 rounded-full bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-700"><iconify-icon
                            icon="lucide:hard-drive" class="text-slate-400" aria-hidden="true"></iconify-icon>{{ $mb($stats['current_storage_mb']) }} of
                        {{ number_format($storage['quota_mb'] / 1024, 1) }} GB
                        used</span>
                    <span class="inline-flex items-center gap-1.5 rounded-full bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-700"><iconify-icon
                            icon="lucide:package-plus" class="text-slate-400"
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
                    'legend' => [['label' => 'Successful', 'dot' => 'bg-emerald-500'], ['label' => 'Failed', 'dot' => 'bg-red-500']],
                    'empty' => $hasDeploys
                        ? null
                        : [
                            'icon' => 'lucide:rocket',
                            'title' => 'No deploys yet',
                            'description' => 'Push a commit or click Deploy now on an environment.',
                        ],
                ])
                @slot('facts')
                    <span class="inline-flex items-center gap-1.5 rounded-full bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-700"><iconify-icon
                            icon="lucide:check-circle-2" class="text-slate-400" aria-hidden="true"></iconify-icon>{{ $stats['deploys_successful'] }} successful</span>
                    <span class="inline-flex items-center gap-1.5 rounded-full bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-700"><iconify-icon
                            icon="lucide:x-circle" class="text-slate-400" aria-hidden="true"></iconify-icon>{{ $stats['deploys_failed'] }} failed</span>
                    <span class="inline-flex items-center gap-1.5 rounded-full bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-700"><iconify-icon
                            icon="lucide:percent" class="text-slate-400"
                            aria-hidden="true"></iconify-icon>{{ $stats['success_rate'] === null ? 'No deploys' : $stats['success_rate'] . '% success' }}</span>
                    <span class="inline-flex items-center gap-1.5 rounded-full bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-700"><iconify-icon
                            icon="lucide:timer" class="text-slate-400" aria-hidden="true"></iconify-icon>{{ $avgDurLabel }} average</span>
                @endslot
            @endcomponent
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.6/dist/chart.umd.min.js"></script>
    <script>
        (function() {
            const colours = {
                purple: '#6d28d9',
                blue: '#2563eb',
                fuchsia: '#c026d3',
                emerald: '#10b981',
                red: '#ef4444',
            };

            // Rounds the y-axis ceiling to 1/2/2.5/5 × 10ⁿ so the single top label stays readable.
            function niceMax(value) {
                if (!value || value <= 0) return 1;
                const power = Math.pow(10, Math.floor(Math.log10(value)));
                const step = [1, 2, 2.5, 5, 10].find((s) => value <= s * power);
                return step * power;
            }

            function compact(value, unit) {
                const text = value >= 1000 ? (value / 1000).toLocaleString(undefined, {
                    maximumFractionDigits: 2
                }) + 'k' : value.toLocaleString();
                return unit ? text + ' ' + unit : text;
            }

            function softFill(chart, colour) {
                const area = chart.chartArea;
                if (!area) return 'transparent';
                const gradient = chart.ctx.createLinearGradient(0, area.top, 0, area.bottom);
                gradient.addColorStop(0, colour + '33');
                gradient.addColorStop(1, colour + '00');
                return gradient;
            }

            function lineChart(id, lines, options = {}) {
                const canvas = document.getElementById(id);
                if (!canvas) return;
                const series = JSON.parse(canvas.dataset.series);
                const values = lines.flatMap((line) => series.map(line.value)).filter((v) => v !== null && v !== undefined);
                const max = options.max ?? niceMax(Math.max(0, ...values));
                const format = options.format ?? ((v) => compact(v));

                new Chart(canvas, {
                    type: 'line',
                    data: {
                        labels: series.map((s) => s.date),
                        datasets: lines.map((line) => ({
                            label: line.label,
                            data: series.map(line.value),
                            borderColor: line.colour,
                            borderWidth: 2,
                            pointRadius: 0,
                            pointHoverRadius: 4,
                            pointHoverBackgroundColor: '#ffffff',
                            pointHoverBorderWidth: 2,
                            tension: 0.35,
                            cubicInterpolationMode: 'monotone',
                            fill: lines.length === 1 ? 'origin' : false,
                            backgroundColor: (context) => softFill(context.chart, line.colour),
                            spanGaps: true,
                        })),
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        animation: false,
                        interaction: {
                            mode: 'index',
                            intersect: false
                        },
                        layout: {
                            padding: {
                                top: 4
                            }
                        },
                        plugins: {
                            legend: {
                                display: false
                            },
                            tooltip: {
                                backgroundColor: '#ffffff',
                                borderColor: '#e2e5ec',
                                borderWidth: 1,
                                titleColor: '#172033',
                                bodyColor: '#596579',
                                titleFont: {
                                    size: 11,
                                    weight: '600'
                                },
                                bodyFont: {
                                    size: 11
                                },
                                padding: 8,
                                boxWidth: 2,
                                boxHeight: 10,
                                usePointStyle: false,
                                callbacks: {
                                    label: (c) => ' ' + c.dataset.label + ': ' + format(c.parsed.y),
                                },
                            },
                        },
                        scales: {
                            y: {
                                min: 0,
                                max,
                                afterBuildTicks: (axis) => {
                                    const mid = max / 2;
                                    const values = Number.isInteger(mid) || max > 10 ? [0, mid, max] : [0, max];
                                    axis.ticks = values.map((value) => ({
                                        value
                                    }));
                                },
                                ticks: {
                                    color: '#94a3b8',
                                    font: {
                                        size: 10
                                    },
                                    padding: 6,
                                    callback: (v) => format(v),
                                },
                                grid: {
                                    color: '#eef0f4',
                                    drawTicks: false
                                },
                                border: {
                                    display: false,
                                    dash: [3, 3]
                                },
                            },
                            x: {
                                border: {
                                    display: false
                                },
                                ticks: {
                                    display: false,
                                    autoSkip: true,
                                    maxTicksLimit: 32
                                },
                                grid: {
                                    display: false
                                },
                            },
                        },
                    },
                });
            }

            function init() {
                // Chart.js comes from a CDN script that may still be loading.
                if (typeof Chart === 'undefined') return setTimeout(init, 50);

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
            }
            init();
        })();
    </script>
</x-app-layout>
