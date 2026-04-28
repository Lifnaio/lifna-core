<x-app-layout title="Dashboard">
    <x-page-header title="Welcome back, {{ explode(' ', auth()->user()->name)[0] }}"
                   subtitle="Here's what's happening across your Drupal sites.">
        <x-slot:actions>
            <x-button :href="route('sites.create')" icon="lucide:plus">New site</x-button>
        </x-slot:actions>
    </x-page-header>

    {{-- Pending update alert --}}
    @if($pendingUpdates > 0)
    <x-card tone="warning" padding="px-6 py-4" class="mb-5">
        <div class="flex items-center gap-3">
            <iconify-icon icon="lucide:shield-alert" class="text-amber-700 text-xl"></iconify-icon>
            <p class="text-sm text-slate-900 flex-1">
                <strong>{{ $pendingUpdates }}</strong> site{{ $pendingUpdates === 1 ? '' : 's' }} have security updates awaiting your approval.
            </p>
        </div>
    </x-card>
    @endif

    {{-- Agency overview --}}
    @if($agencyData)
    <x-card class="mb-5">
        <x-slot:title>{{ $agencyData['agency']->name }}</x-slot:title>
        <x-slot:subtitle>Agency overview</x-slot:subtitle>
        <x-slot:actions>
            <x-button :href="route('agency.dashboard')" variant="ghost" size="sm" iconRight="lucide:arrow-right">View agency</x-button>
        </x-slot:actions>
        <div class="grid grid-cols-3 gap-4">
            <div>
                <p class="text-2xl font-bold text-slate-900">{{ $agencyData['total_sites'] }}</p>
                <p class="text-xs text-slate-500 mt-0.5">Total sites</p>
            </div>
            <div>
                <p class="text-2xl font-bold text-slate-900">{{ $agencyData['active_sites'] }}</p>
                <p class="text-xs text-slate-500 mt-0.5">Active paying</p>
            </div>
            <div>
                <p class="text-2xl font-bold text-purple-700">£{{ number_format($agencyData['payout_balance'], 2) }}</p>
                <p class="text-xs text-slate-500 mt-0.5">Payout balance</p>
            </div>
        </div>
    </x-card>
    @endif

    {{-- Sites --}}
    @if($sites->isEmpty())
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
        <a href="{{ route('sites.index') }}" class="text-sm text-purple-700 hover:text-purple-900 font-medium">View all →</a>
    </div>
    <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-4">
        @foreach($sites as $site)
        @php
            $statusTone = match ($site->status) {
                'active' => 'success',
                'provisioning' => 'info',
                'failed' => 'danger',
                'billing_required' => 'warning',
                default => 'neutral',
            };
        @endphp
        <a href="{{ route('sites.show', $site->slug) }}"
           class="group bg-white rounded-2xl border border-slate-200 hover:border-purple-300 hover:shadow-md shadow-sm transition-all p-5 block">
            <div class="flex items-start justify-between gap-3 mb-3">
                <div class="min-w-0">
                    <h3 class="font-semibold text-slate-900 text-sm truncate group-hover:text-purple-800">{{ $site->name }}</h3>
                    <p class="text-xs text-slate-500 mt-0.5 truncate font-mono">{{ $site->slug }}.{{ config('lifna.domain') }}</p>
                </div>
                <x-badge :tone="$statusTone" :pulse="$site->status === 'provisioning'">{{ ucfirst(str_replace('_', ' ', $site->status)) }}</x-badge>
            </div>

            @if($site->currentUsage && $site->currentUsage->over_limit)
            <div class="mb-3 text-xs text-red-700 font-medium flex items-center gap-1.5">
                <iconify-icon icon="lucide:alert-triangle"></iconify-icon> Over usage limit
            </div>
            @elseif($site->currentUsage && $site->currentUsage->hasAnyWarning())
            <div class="mb-3 text-xs text-amber-700 font-medium flex items-center gap-1.5">
                <iconify-icon icon="lucide:alert-circle"></iconify-icon> Approaching limit
            </div>
            @endif

            <div class="flex items-center justify-between text-xs text-slate-500">
                <span>{{ $site->environments_count ?? 0 }} env{{ ($site->environments_count ?? 0) === 1 ? '' : 's' }}</span>
                <span>{{ $site->billing_status === 'active' ? '£25/mo' : ($site->isInTrialPeriod() ? 'Free trial' : 'Free') }}</span>
            </div>
        </a>
        @endforeach
    </div>
    @endif
</x-app-layout>
