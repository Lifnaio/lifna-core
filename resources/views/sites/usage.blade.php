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
        $trafficReportTitle = $site->hasBunnyCdn() ? 'CDN request report' : 'Visitor report';
        $trafficReportSubtitle = $site->hasBunnyCdn() ? 'Daily edge requests from Bunny snapshots.' : 'Daily visits from usage snapshots.';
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

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
        <x-card :title="$trafficReportTitle" :subtitle="$trafficReportSubtitle">
            @if ($visitorSeries->isEmpty())
                <x-empty-state icon="lucide:users" :title="'No ' . $trafficNoun . ' data yet'" description="Traffic data will appear after the next usage collection." />
            @elseif ($visitorSeries->count() < 2)
                <x-empty-state icon="lucide:users" title="One snapshot recorded" description="A trend will appear after another usage collection." />
            @else
                <div class="relative h-72">
                    <canvas id="lifna-visitors-chart" data-series='@json($visitorSeries)' data-label="{{ $trafficNounTitle }}"></canvas>
                </div>
            @endif
        </x-card>

        <x-card title="Storage growth" subtitle="Database + files in MB, daily snapshots.">
            @if ($storageSeries->isEmpty())
                <x-empty-state icon="lucide:line-chart" title="No snapshots yet"
                    description="The first daily snapshot lands within an hour. Storage trend will populate from there." />
            @elseif ($storageSeries->count() < 2)
                <x-empty-state icon="lucide:line-chart" title="One snapshot recorded" description="A trend will appear after another usage collection." />
            @else
                <div class="relative h-72">
                    <canvas id="lifna-storage-chart" data-series='@json($storageSeries)'></canvas>
                </div>
            @endif
        </x-card>

        @if ($site->hasBunnyCdn())
            <x-card title="Cache hit ratio" subtitle="Daily percentage of CDN requests served from cache.">
                @if (empty($cacheHitSeries))
                    <x-empty-state icon="lucide:zap" title="No cache ratio yet"
                        description="Cache hit data will appear after Bunny returns the next usage snapshot." />
                @else
                    <div class="relative h-72">
                        <canvas id="lifna-cache-hit-chart" data-series='@json($cacheHitSeries)'></canvas>
                    </div>
                @endif
            </x-card>
        @endif

        <x-card title="Deploy frequency" subtitle="Successful and failed deploys per day.">
            @php $totalDeploys = collect($deploySeries)->sum(fn ($d) => $d['success'] + $d['failed']); @endphp
            @if ($totalDeploys === 0)
                <x-empty-state icon="lucide:bar-chart-2" title="No deploys yet"
                    description="Push a commit or click Deploy now on an environment to populate this chart." />
            @else
                <div class="relative h-72">
                    <canvas id="lifna-deploys-chart" data-series='@json($deploySeries)'></canvas>
                </div>
            @endif
        </x-card>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.6/dist/chart.umd.min.js"></script>
    <script>
        (function() {
            // Wait for Chart.js to load (deferred CDN script).
            function init() {
                if (typeof Chart === 'undefined') return setTimeout(init, 50);

                const visitorsCanvas = document.getElementById('lifna-visitors-chart');
                if (visitorsCanvas) {
                    const series = JSON.parse(visitorsCanvas.dataset.series);
                    const label = visitorsCanvas.dataset.label || 'Visits';
                    const hasVisitors = series.some(s => s.unique_visitors !== null && s.unique_visitors !== undefined);
                    new Chart(visitorsCanvas, {
                        type: 'line',
                        data: {
                            labels: series.map(s => s.date),
                            datasets: [{
                                label,
                                data: series.map(s => s.visits),
                                borderColor: '#0F766E',
                                backgroundColor: 'rgba(15, 118, 110, 0.12)',
                                pointBackgroundColor: '#0F766E',
                                pointBorderColor: '#0F766E',
                                fill: true,
                                tension: 0.3,
                            }, ...(hasVisitors ? [{
                                label: 'Visitors',
                                data: series.map(s => s.unique_visitors),
                                borderColor: '#2563EB',
                                backgroundColor: 'rgba(37, 99, 235, 0.08)',
                                pointBackgroundColor: '#2563EB',
                                pointBorderColor: '#2563EB',
                                fill: false,
                                tension: 0.3,
                            }] : [])],
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            plugins: {
                                legend: {
                                    position: 'bottom',
                                    labels: {
                                        boxWidth: 10,
                                        boxHeight: 10,
                                        font: {
                                            size: 11
                                        }
                                    }
                                },
                                tooltip: {
                                    callbacks: {
                                        label: (c) => c.dataset.label + ': ' + c.parsed.y.toLocaleString()
                                    }
                                },
                            },
                            scales: {
                                y: {
                                    beginAtZero: true,
                                    ticks: {
                                        precision: 0,
                                        font: {
                                            size: 11
                                        }
                                    },
                                    grid: {
                                        color: 'rgba(148, 163, 184, 0.15)'
                                    },
                                },
                                x: {
                                    ticks: {
                                        font: {
                                            size: 10
                                        },
                                        maxRotation: 0,
                                        autoSkip: true,
                                        maxTicksLimit: 8
                                    },
                                    grid: {
                                        display: false
                                    },
                                },
                            },
                        },
                    });
                }

                const storageCanvas = document.getElementById('lifna-storage-chart');
                if (storageCanvas) {
                    const series = JSON.parse(storageCanvas.dataset.series);
                    new Chart(storageCanvas, {
                        type: 'line',
                        data: {
                            labels: series.map(s => s.date),
                            datasets: [{
                                    label: 'Database',
                                    data: series.map(s => s.db_mb),
                                    borderColor: '#6D28D9',
                                    backgroundColor: 'rgba(109, 40, 217, 0.15)',
                                    fill: true,
                                    tension: 0.25,
                                    stack: 'storage',
                                },
                                {
                                    label: 'Files',
                                    data: series.map(s => s.files_mb),
                                    borderColor: '#D8B4FE',
                                    backgroundColor: 'rgba(216, 180, 254, 0.35)',
                                    fill: true,
                                    tension: 0.25,
                                    stack: 'storage',
                                },
                            ],
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            interaction: {
                                mode: 'index',
                                intersect: false
                            },
                            plugins: {
                                legend: {
                                    position: 'bottom',
                                    labels: {
                                        boxWidth: 10,
                                        boxHeight: 10,
                                        font: {
                                            size: 11
                                        }
                                    }
                                },
                                tooltip: {
                                    callbacks: {
                                        label: (c) => c.dataset.label + ': ' + c.parsed.y.toFixed(1) + ' MB'
                                    }
                                },
                            },
                            scales: {
                                y: {
                                    stacked: true,
                                    beginAtZero: true,
                                    ticks: {
                                        callback: (v) => v + ' MB',
                                        font: {
                                            size: 11
                                        }
                                    },
                                    grid: {
                                        color: 'rgba(148, 163, 184, 0.15)'
                                    },
                                },
                                x: {
                                    ticks: {
                                        font: {
                                            size: 10
                                        },
                                        maxRotation: 0,
                                        autoSkip: true,
                                        maxTicksLimit: 8
                                    },
                                    grid: {
                                        display: false
                                    },
                                },
                            },
                        },
                    });
                }

                const cacheHitCanvas = document.getElementById('lifna-cache-hit-chart');
                if (cacheHitCanvas) {
                    const series = JSON.parse(cacheHitCanvas.dataset.series);
                    new Chart(cacheHitCanvas, {
                        type: 'line',
                        data: {
                            labels: series.map(s => s.date),
                            datasets: [{
                                label: 'Cache hit ratio',
                                data: series.map(s => s.ratio),
                                borderColor: '#6D28D9',
                                backgroundColor: 'rgba(109, 40, 217, 0.12)',
                                pointBackgroundColor: '#6D28D9',
                                pointBorderColor: '#6D28D9',
                                fill: true,
                                tension: 0.3,
                            }],
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            plugins: {
                                legend: {
                                    position: 'bottom',
                                    labels: {
                                        boxWidth: 10,
                                        boxHeight: 10,
                                        font: {
                                            size: 11
                                        }
                                    }
                                },
                                tooltip: {
                                    callbacks: {
                                        label: (c) => c.dataset.label + ': ' + c.parsed.y.toFixed(1) + '%'
                                    }
                                },
                            },
                            scales: {
                                y: {
                                    beginAtZero: true,
                                    suggestedMax: 100,
                                    ticks: {
                                        callback: (v) => v + '%',
                                        font: {
                                            size: 11
                                        }
                                    },
                                    grid: {
                                        color: 'rgba(148, 163, 184, 0.15)'
                                    },
                                },
                                x: {
                                    ticks: {
                                        font: {
                                            size: 10
                                        },
                                        maxRotation: 0,
                                        autoSkip: true,
                                        maxTicksLimit: 8
                                    },
                                    grid: {
                                        display: false
                                    },
                                },
                            },
                        },
                    });
                }

                const deployCanvas = document.getElementById('lifna-deploys-chart');
                if (deployCanvas) {
                    const series = JSON.parse(deployCanvas.dataset.series);
                    new Chart(deployCanvas, {
                        type: 'line',
                        data: {
                            labels: series.map(s => s.date),
                            datasets: [{
                                    label: 'Successful',
                                    data: series.map(s => s.success),
                                    borderColor: '#10B981',
                                    backgroundColor: 'rgba(16, 185, 129, 0.12)',
                                    pointBackgroundColor: '#10B981',
                                    pointBorderColor: '#10B981',
                                    fill: true,
                                    tension: 0.3,
                                },
                                {
                                    label: 'Failed',
                                    data: series.map(s => s.failed),
                                    borderColor: '#EF4444',
                                    backgroundColor: 'rgba(239, 68, 68, 0.12)',
                                    pointBackgroundColor: '#EF4444',
                                    pointBorderColor: '#EF4444',
                                    fill: true,
                                    tension: 0.3,
                                },
                            ],
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            plugins: {
                                legend: {
                                    position: 'bottom',
                                    labels: {
                                        boxWidth: 10,
                                        boxHeight: 10,
                                        font: {
                                            size: 11
                                        }
                                    }
                                },
                                tooltip: {
                                    callbacks: {
                                        label: (c) => c.dataset.label + ': ' + c.parsed.y
                                    }
                                },
                            },
                            scales: {
                                y: {
                                    beginAtZero: true,
                                    ticks: {
                                        precision: 0,
                                        font: {
                                            size: 11
                                        }
                                    },
                                    grid: {
                                        color: 'rgba(148, 163, 184, 0.15)'
                                    }
                                },
                                x: {
                                    ticks: {
                                        font: {
                                            size: 10
                                        },
                                        maxRotation: 0,
                                        autoSkip: true,
                                        maxTicksLimit: 8
                                    },
                                    grid: {
                                        display: false
                                    }
                                },
                            },
                        },
                    });
                }
            }
            init();
        })();
    </script>
</x-app-layout>
