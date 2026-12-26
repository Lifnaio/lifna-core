<x-app-layout title="Dashboard">
    <x-page-header title="{{ $sites->isEmpty() ? 'Welcome' : 'Welcome back' }}, {{ explode(' ', auth()->user()->name)[0] }}"
        subtitle="Here's what's happening across your Drupal sites.">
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
        // It multiplies sites by the per-site price, which means nothing once workspaces pay for a plan.
        if (!config('lifna.plans.billing_enabled') && (auth()->user()->isAgency() || auth()->user()->isAdmin())) {
            $statCards[] = [
                'label' => 'Projected MRR',
                'value' => '£' . number_format($stats['projected_mrr_pence'] / 100, 0),
                'sub' => $stats['active_sites'] . ' × £' . number_format(config('lifna.base_price_pence') / 100, 0) . ' base',
                'icon' => 'lucide:trending-up',
                'tone' => 'purple',
            ];
        }
        $toneRing = [
            'purple' => 'bg-accent-soft text-accent-fg',
            'success' => 'bg-success-soft text-success-fg',
            'warning' => 'bg-warning-soft text-warning-fg',
            'danger' => 'bg-danger-soft text-danger-fg',
            'info' => 'bg-info-soft text-info-fg',
            'neutral' => 'bg-subtle text-fg-muted',
        ];
    @endphp
    <div class="grid grid-cols-2 lg:grid-cols-4 {{ count($statCards) === 5 ? 'xl:grid-cols-5' : '' }} gap-3 mb-6">
        @foreach ($statCards as $stat)
            @php
                $cardCls =
                    'block bg-surface rounded-card border border-line hover:border-line-control p-4 transition-colors focus:outline-none focus:ring-2 focus:ring-accent/30';
                $body = view()
                    ->make('partials.stat-card-body', ['stat' => $stat, 'toneRing' => $toneRing])
                    ->render();
            @endphp
            @if (!empty($stat['href']))
                <a href="{{ $stat['href'] }}" class="{{ $cardCls }} ">{!! $body !!}</a>
            @else
                <div class="{{ $cardCls }}">{!! $body !!}</div>
            @endif
        @endforeach
    </div>

    {{-- Pending update alert --}}
    @if ($pendingUpdates > 0)
        <x-card tone="warning" padding="px-6 py-4" class="mb-5">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
                <div class="flex items-center gap-3 flex-1">
                    <iconify-icon icon="lucide:shield-alert" class="text-warning-fg text-xl"></iconify-icon>
                    <p class="text-sm text-fg"><strong>{{ $pendingUpdates }}</strong> security update{{ $pendingUpdates === 1 ? ' is' : 's are' }}
                        awaiting your approval.</p>
                </div>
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
                    <p class="text-2xl font-bold text-fg tabular-nums">{{ $agencyData['total_sites'] }}</p>
                    <p class="text-xs text-fg-muted mt-0.5">Total sites</p>
                </div>
                <div>
                    <p class="text-2xl font-bold text-fg tabular-nums">{{ $agencyData['active_sites'] }}</p>
                    <p class="text-xs text-fg-muted mt-0.5">Active paying</p>
                </div>
                <div>
                    <p class="text-2xl font-bold text-accent-fg tabular-nums">£{{ number_format($agencyData['payout_balance'], 2) }}</p>
                    <p class="text-xs text-fg-muted mt-0.5">Payout balance</p>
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
            <h2 class="text-base font-semibold text-fg">Your sites</h2>
            <a href="{{ route('sites.index') }}"
                class="text-sm text-accent-fg hover:text-accent-fg font-medium focus:outline-none focus:ring-2 focus:ring-accent/30 rounded px-1">View all
                →</a>
        </div>
        <div class="grid grid-cols-1 items-start gap-4 lg:grid-cols-2 2xl:grid-cols-3">
            @foreach ($sites as $site)
                @include('sites._site_card', ['site' => $site])
            @endforeach
        </div>
    @endif
    <div class="mt-8 grid gap-4 xl:grid-cols-2">
        <x-card title="Recent activity" padding="p-0">
            @forelse ($recentActions as $action)
                <a href="{{ route('actions.show', [$action->site->slug, $action->id]) }}"
                    class="flex items-center justify-between gap-4 border-t border-line px-5 py-3 hover:bg-subtle focus-visible:outline focus-visible:outline-2 focus-visible:outline-accent">
                    <span class="min-w-0"><span class="block truncate text-sm font-medium text-fg">{{ $action->activity_title }}</span><span
                            class="block truncate text-xs text-fg-muted">{{ $action->site->name }}{{ $action->environment ? ' · ' . $action->environment->name : '' }}</span></span>
                    <span class="shrink-0 text-xs text-fg-muted">{{ $action->created_at->diffForHumans() }}</span>
                </a>
            @empty
                <p class="px-5 pb-5 text-sm text-fg-muted">Activity will appear here when you manage your sites.</p>
            @endforelse
        </x-card>
        <x-card title="Needs attention" padding="p-0">
            <a href="{{ route('dashboard.failed-deploys') }}"
                class="flex justify-between gap-4 border-t border-line px-5 py-3 text-sm hover:bg-subtle"><span>Failed deployments in the last 24
                    hours</span><span class="font-semibold tabular-nums">{{ $stats['failed_deploys_24h'] }}</span></a>
            <a href="{{ route('dashboard.security-updates') }}"
                class="flex justify-between gap-4 border-t border-line px-5 py-3 text-sm hover:bg-subtle"><span>Security updates awaiting
                    review</span><span class="font-semibold tabular-nums">{{ $pendingUpdates }}</span></a>
        </x-card>
    </div>
</x-app-layout>
