@php
    $money = fn(int $pence): string => '£' . number_format($pence / 100, 2);
    $workspaceName = $team?->name ?? 'your personal space';
    $siteCount = $summary['rows']->count();
    $serverPence = (int) $servers->sum('monthly_price_pence');
    $serverSites = $summary['rows']->where('plan', 'server');
    $serverNames = $serverSites->map(fn($row) => $row['site']->server?->name)->filter()->unique()->values();
    $costParts = $summary['per_site_plans'] > 0 || $summary['plan_pence'] > 0 ? [$money($summary['plan_pence']) . ' per-site plans'] : [];
    if ($summary['addons_pence'] > 0) {
        $costParts[] = $money($summary['addons_pence']) . ' add-ons';
    }
    if ($servers->isNotEmpty()) {
        $costParts[] = $money($serverPence) . ' ' . str('server')->plural($servers->count());
    }
    if ($summary['overage_pence'] > 0) {
        $costParts[] = $money($summary['overage_pence']) . ' CDN overage';
    }
    $siteParts = [];
    if ($serverSites->isNotEmpty()) {
        $siteParts[] = $serverSites->count() . ' on ' . ($serverNames->count() === 1 ? $serverNames->first() : 'your servers');
    }
    if ($summary['per_site_plans'] > 0) {
        $siteParts[] = $summary['per_site_plans'] . ' on the earlier per-site plan';
    }
    // Same days and the same daily counts as "This month" on each site's own usage page.
    $monthRange = now()->day === 1 ? now()->format('j M') : '1 to ' . now()->format('j M');
    $goneLive = $summary['rows']->where('gone_live', true)->count();
    $storage = $summary['storage_mb'] >= 1024 ? number_format($summary['storage_mb'] / 1024, 1) . ' GB' : number_format($summary['storage_mb'], 0) . ' MB';
@endphp
<x-app-layout title="Usage and billing">
    @if ($workspacePlan)
        @include('workspace._plan_tabs', ['current' => 'usage', 'workspaceName' => $workspaceName])
    @else
        @include('workspace._billing_header', ['current' => 'usage'])
    @endif

    <div class="mt-6 space-y-6">
        @if ($needsPlan)
            <x-lifna::alert tone="info" title="Choose a plan" data-choose-plan>Your sites keep running as they are. You need a plan to add another server.
                <x-slot:actions><x-lifna::button size="sm" :href="route('workspace.subscription')">See the plans</x-lifna::button></x-slot:actions>
            </x-lifna::alert>
        @endif
        <x-lifna::stats data-spend-stats :items="[
            [
                'label' => 'Estimated this month',
                'value' => $money($summary['total_pence'] + $serverPence),
                'hint' => $costParts === [] ? 'nothing billed by Lifna' : implode(' · ', $costParts),
            ],
            ['label' => 'Live sites', 'value' => $goneLive . ' of ' . $siteCount, 'hint' => implode(' · ', $siteParts)],
            [
                'label' => 'Visitors this month',
                'value' => $summary['unique_visitors'] === null ? 'Not counted' : number_format($summary['unique_visitors']),
                'hint' => $monthRange . ' · ' . $summary['counted_sites'] . ' of ' . $siteCount . ' ' . str('site')->plural($siteCount) . ' counted',
            ],
            ['label' => 'Storage now', 'value' => $storage, 'hint' => 'databases and files'],
        ]" />

        @include('workspace._spend_table', [
            'title' => 'By site',
            'headingId' => 'by-site-h',
            'subtitle' => 'This month so far, ' . $monthRange . '. Costs are estimates; your invoice is the final word.',
        ])

        <x-lifna::card :level="2" title="What these figures mean" data-usage-definitions>
            <dl class="grid gap-x-8 gap-y-4 text-sm md:grid-cols-3">
                <div>
                    <dt class="font-medium text-fg">Visitors</dt>
                    <dd class="mt-1 text-fg-muted">Different people on Production each day, added up over the month. Someone who comes back on another day counts
                        again. A site's own Usage page adds up the same days and calls it This month.</dd>
                </div>
                <div>
                    <dt class="font-medium text-fg">Not counted</dt>
                    <dd class="mt-1 text-fg-muted">Counting starts once Production is live, and arrives once a day. No count is not the same as no visitors, so
                        it is never shown as 0.</dd>
                </div>
                <div>
                    <dt class="font-medium text-fg">Storage</dt>
                    <dd class="mt-1 text-fg-muted">The database and files of every environment at the latest daily measurement, not a total for the month.</dd>
                </div>
            </dl>
        </x-lifna::card>
    </div>
</x-app-layout>
