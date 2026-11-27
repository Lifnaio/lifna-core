<x-app-layout title="Dashboard">
    <x-page-header title="Welcome back, {{ explode(' ', auth()->user()->name)[0] }}" subtitle="Here's what's happening across your Drupal sites.">
        <x-slot:actions>
            <x-button :href="route('sites.create')" icon="lucide:plus">New site</x-button>
        </x-slot:actions>
    </x-page-header>

    {{-- Stats grid --}}
    @php
        $statCards = [
            [
                'label' => 'Sites',
                'value' => $stats['total_sites'],
                'sub' => $stats['active_sites'] . ' active',
                'icon' => 'lucide:globe',
                'tone' => 'purple',
                'href' => route('sites.index'),
            ],
            [
                'label' => 'Failed deploys (24h)',
                'value' => $stats['failed_deploys_24h'],
                'sub' => $stats['failed_deploys_24h'] === 0 ? 'all green' : 'needs attention',
                'icon' => 'lucide:rocket',
                'tone' => $stats['failed_deploys_24h'] > 0 ? 'danger' : 'success',
                'href' => route('dashboard.failed-deploys'),
            ],
            [
                'label' => 'Security updates',
                'value' => $stats['pending_updates'],
                'sub' => $stats['pending_updates'] === 0 ? 'up to date' : 'awaiting approval',
                'icon' => 'lucide:shield-check',
                'tone' => $stats['pending_updates'] > 0 ? 'warning' : 'success',
                'href' => route('dashboard.security-updates'),
            ],
            [
                'label' => 'Open tickets',
                'value' => $stats['open_tickets'],
                'sub' => $stats['open_tickets'] === 0 ? 'no support open' : 'in progress',
                'icon' => 'lucide:life-buoy',
                'tone' => $stats['open_tickets'] > 0 ? 'info' : 'neutral',
                'href' => route('support.index'),
            ],
        ];
        if (auth()->user()->isAgency() || auth()->user()->isAdmin()) {
            $statCards[] = [
                'label' => 'Projected MRR',
                'value' => '£' . number_format($stats['projected_mrr_pence'] / 100, 0),
                'sub' => $stats['active_sites'] . ' × £' . number_format(config('lifna.base_price_pence') / 100, 0) . ' base',
                'icon' => 'lucide:trending-up',
                'tone' => 'purple',
            ];
        }
        $toneRing = [
            'purple' => 'bg-purple-100 text-purple-700',
            'success' => 'bg-emerald-100 text-emerald-700',
            'warning' => 'bg-amber-100 text-amber-700',
            'danger' => 'bg-red-100 text-red-700',
            'info' => 'bg-blue-100 text-blue-700',
            'neutral' => 'bg-slate-100 text-slate-700',
        ];
    @endphp
    <div class="grid grid-cols-2 lg:grid-cols-4 {{ count($statCards) === 5 ? 'xl:grid-cols-5' : '' }} gap-3 mb-6">
        @foreach ($statCards as $stat)
            @php
                $cardCls =
                    'block bg-white rounded-xl border border-slate-200 hover:border-slate-300 shadow-sm shadow-slate-200/50 p-4 transition-colors focus:outline-none focus:ring-2 focus:ring-purple-500/30';
                $body = view()
                    ->make('partials.stat-card-body', ['stat' => $stat, 'toneRing' => $toneRing])
                    ->render();
            @endphp
            @if (!empty($stat['href']))
                <a href="{{ $stat['href'] }}" class="{{ $cardCls }} hover:shadow">{!! $body !!}</a>
            @else
                <div class="{{ $cardCls }}">{!! $body !!}</div>
            @endif
        @endforeach
    </div>

    {{-- Pending update alert --}}
    @if ($pendingUpdates > 0)
        <x-card tone="warning" padding="px-6 py-4" class="mb-5">
            <div class="flex items-center gap-3">
                <iconify-icon icon="lucide:shield-alert" class="text-amber-700 text-xl"></iconify-icon>
                <p class="text-sm text-slate-900 flex-1">
                    <strong>{{ $pendingUpdates }}</strong> security update{{ $pendingUpdates === 1 ? ' is' : 's are' }} awaiting your approval.
                </p>
                <x-button :href="route('dashboard.security-updates')" variant="secondary" size="sm" iconRight="lucide:arrow-right">Review updates</x-button>
            </div>
        </x-card>
    @endif

    {{-- Agency overview --}}
    @if ($agencyData)
        <x-card class="mb-5">
            <x-slot:title>{{ $agencyData['agency']->name }}</x-slot:title>
            <x-slot:subtitle>Agency overview</x-slot:subtitle>
            <x-slot:actions>
                <x-button :href="route('agency.dashboard')" variant="ghost" size="sm" iconRight="lucide:arrow-right">View agency</x-button>
            </x-slot:actions>
            <div class="grid grid-cols-3 gap-4">
                <div>
                    <p class="text-2xl font-bold text-slate-900 tabular-nums">{{ $agencyData['total_sites'] }}</p>
                    <p class="text-xs text-slate-500 mt-0.5">Total sites</p>
                </div>
                <div>
                    <p class="text-2xl font-bold text-slate-900 tabular-nums">{{ $agencyData['active_sites'] }}</p>
                    <p class="text-xs text-slate-500 mt-0.5">Active paying</p>
                </div>
                <div>
                    <p class="text-2xl font-bold text-purple-700 tabular-nums">£{{ number_format($agencyData['payout_balance'], 2) }}</p>
                    <p class="text-xs text-slate-500 mt-0.5">Payout balance</p>
                </div>
            </div>
        </x-card>
    @endif

    {{-- Sites --}}
    @if ($sites->isEmpty())
        <x-card>
            <x-empty-state icon="lucide:globe" title="No sites yet"
                description="Create your first Drupal site in minutes — no infrastructure knowledge needed.">
                <x-slot:action>
                    <x-button :href="route('sites.create')" icon="lucide:plus">Create your first site</x-button>
                </x-slot:action>
            </x-empty-state>
        </x-card>
    @else
        <div class="flex items-center justify-between mb-3">
            <h2 class="text-base font-semibold text-slate-900">Your sites</h2>
            <a href="{{ route('sites.index') }}"
                class="text-sm text-purple-700 hover:text-purple-900 font-medium focus:outline-none focus:ring-2 focus:ring-purple-500/30 rounded px-1">View all
                →</a>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-4">
            @foreach ($sites as $site)
                @include('sites._site_card', ['site' => $site])
            @endforeach
        </div>
    @endif
</x-app-layout>
