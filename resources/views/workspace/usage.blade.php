@php
    $money = fn(int $pence): string => '£' . number_format($pence / 100, 2);
    $workspaceName = $team?->name ?? 'Personal';
    $siteCount = $summary['rows']->count();
    $toneRing = [
        'purple' => 'bg-purple-100 text-purple-700',
        'success' => 'bg-emerald-100 text-emerald-700',
        'info' => 'bg-blue-100 text-blue-700',
        'neutral' => 'bg-slate-100 text-slate-700',
    ];
    $statCards = [
        [
            'label' => 'Estimated spend this month',
            'value' => $money($summary['total_pence']),
            'sub' =>
                $money($summary['plan_pence']) .
                ' plans · ' .
                $money($summary['addons_pence']) .
                ' add-ons · ' .
                $money($summary['overage_pence']) .
                ' overage',
            'icon' => 'lucide:pound-sterling',
            'tone' => 'purple',
        ],
        [
            'label' => 'Sites',
            'value' => number_format($siteCount),
            'sub' => $summary['live_sites'] . ' live · ' . $summary['trial_sites'] . ' on trial',
            'icon' => 'lucide:globe',
            'tone' => 'success',
        ],
        [
            'label' => 'Visitors this month',
            'value' => number_format($summary['unique_visitors']),
            'sub' => 'unique visitors across all sites',
            'icon' => 'lucide:users-round',
            'tone' => 'info',
        ],
        [
            'label' => 'Storage',
            'value' =>
                $summary['storage_mb'] >= 1024 ? number_format($summary['storage_mb'] / 1024, 1) . ' GB' : number_format($summary['storage_mb'], 0) . ' MB',
            'sub' => 'databases and files',
            'icon' => 'lucide:hard-drive',
            'tone' => 'neutral',
        ],
    ];
@endphp
<x-app-layout title="Usage and spend">
    <x-page-header title="Usage and spend" icon="lucide:bar-chart-3"
        subtitle="What every site in {{ $workspaceName }} is using this month, and what it is likely to cost.">
        <x-slot:actions>
            <x-button :href="route('workspace.billing')" variant="secondary" icon="lucide:credit-card">Billing</x-button>
        </x-slot:actions>
    </x-page-header>

    <div class="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-4" data-spend-stats>
        @foreach ($statCards as $stat)
            <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                @include('partials.stat-card-body', ['stat' => $stat, 'toneRing' => $toneRing])
            </div>
        @endforeach
    </div>

    @include('workspace._spend_table', [
        'title' => 'Sites',
        'subtitle' => 'Estimates use this month\'s usage so far. Your invoice is the final word.',
    ])
</x-app-layout>
