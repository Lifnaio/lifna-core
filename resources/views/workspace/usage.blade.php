@php
    $money = fn(int $pence): string => '£' . number_format($pence / 100, 2);
    $workspaceName = $team?->name ?? 'your personal space';
    $siteCount = $summary['rows']->count();
    $serverPence = (int) $servers->sum('monthly_price_pence');
    $serverSites = $summary['rows']->where('plan', 'server');
    $serverNames = $serverSites->map(fn($row) => $row['site']->server?->name)->filter()->unique()->values();
    $costParts = [$money($summary['plan_pence']) . ' plans', $money($summary['addons_pence']) . ' add-ons'];
    if ($servers->isNotEmpty()) {
        $costParts[] = $money($serverPence) . ' ' . str('server')->plural($servers->count());
    }
    $costParts[] = $money($summary['overage_pence']) . ' overage';
    $siteParts = [$summary['trial_sites'] . ' on trial'];
    if ($serverSites->isNotEmpty()) {
        $siteParts[] = $serverSites->count() . ' on ' . ($serverNames->count() === 1 ? $serverNames->first() : 'dedicated servers');
    }
    $storage = $summary['storage_mb'] >= 1024 ? number_format($summary['storage_mb'] / 1024, 1) . ' GB' : number_format($summary['storage_mb'], 0) . ' MB';
@endphp
<x-app-layout title="Usage and billing">
    @include('workspace._billing_header', ['current' => 'usage'])

    <div class="mt-6 space-y-6">
        <x-lifna::stats data-spend-stats :items="[
            ['label' => 'Estimated this month', 'value' => $money($summary['total_pence'] + $serverPence), 'hint' => implode(' · ', $costParts)],
            ['label' => 'Live sites', 'value' => $summary['live_sites'] . ' of ' . $siteCount, 'hint' => implode(' · ', $siteParts)],
            ['label' => 'Visitors', 'value' => number_format($summary['unique_visitors']), 'hint' => 'unique, across all sites'],
            ['label' => 'Storage', 'value' => $storage, 'hint' => 'databases and files'],
        ]" />

        @include('workspace._spend_table', [
            'title' => 'By site',
            'headingId' => 'by-site-h',
            'subtitle' => 'Estimates use this month\'s usage so far. Your invoice is the final word.',
        ])
    </div>
</x-app-layout>
