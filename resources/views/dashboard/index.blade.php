<x-app-layout title="Dashboard">
    <div class="space-y-6">
        {{-- Header --}}
        <div class="flex items-center justify-between">
            <div>
                <h1 class="text-2xl font-bold text-gray-900">Dashboard</h1>
                <p class="text-sm text-gray-500 mt-0.5">Welcome back, {{ auth()->user()->name }}</p>
            </div>
            <a href="{{ route('sites.create') }}"
               class="inline-flex items-center gap-2 px-4 py-2 bg-purple-600 text-white text-sm font-semibold rounded-lg hover:bg-purple-700 transition-colors">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
                New site
            </a>
        </div>

        {{-- Pending update alerts --}}
        @if($pendingUpdates > 0)
        <div class="flex items-center gap-3 p-4 bg-yellow-50 border border-yellow-200 rounded-xl text-sm text-yellow-800">
            <svg class="w-5 h-5 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd"/></svg>
            <span><strong>{{ $pendingUpdates }}</strong> site(s) have security updates awaiting your approval.</span>
        </div>
        @endif

        {{-- Agency overview --}}
        @if($agencyData)
        <div class="bg-purple-50 border border-purple-200 rounded-xl p-6">
            <h2 class="text-sm font-semibold text-purple-900 mb-4">Agency: {{ $agencyData['agency']->name }}</h2>
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-4">
                <div class="text-center">
                    <p class="text-2xl font-bold text-purple-900">{{ $agencyData['total_sites'] }}</p>
                    <p class="text-xs text-purple-600 mt-0.5">Total sites</p>
                </div>
                <div class="text-center">
                    <p class="text-2xl font-bold text-purple-900">{{ $agencyData['active_sites'] }}</p>
                    <p class="text-xs text-purple-600 mt-0.5">Active paying</p>
                </div>
                <div class="text-center">
                    <p class="text-2xl font-bold text-purple-900">£{{ number_format($agencyData['payout_balance'], 2) }}</p>
                    <p class="text-xs text-purple-600 mt-0.5">Payout balance</p>
                </div>
                <div class="text-center">
                    <a href="{{ route('agency.dashboard') }}" class="inline-flex items-center text-sm text-purple-700 font-medium hover:text-purple-900">
                        View agency →
                    </a>
                </div>
            </div>
        </div>
        @endif

        {{-- Sites --}}
        @if($sites->isEmpty())
        <div class="text-center py-16 bg-white rounded-xl border border-gray-200 border-dashed">
            <div class="w-16 h-16 bg-purple-100 rounded-2xl flex items-center justify-center mx-auto mb-4">
                <svg class="w-8 h-8 text-purple-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 12a9 9 0 01-9 9m9-9a9 9 0 00-9-9m9 9H3m9 9a9 9 0 01-9-9m9 9c1.657 0 3-4.03 3-9s-1.343-9-3-9m0 18c-1.657 0-3-4.03-3-9s1.343-9 3-9"/></svg>
            </div>
            <h3 class="text-lg font-semibold text-gray-900 mb-2">No sites yet</h3>
            <p class="text-gray-500 text-sm mb-6">Create your first Drupal site in minutes — no infrastructure knowledge needed.</p>
            <a href="{{ route('sites.create') }}"
               class="inline-flex items-center gap-2 px-5 py-2.5 bg-purple-600 text-white text-sm font-semibold rounded-lg hover:bg-purple-700 transition-colors">
                Create your first site
            </a>
        </div>
        @else
        <div>
            <h2 class="text-lg font-semibold text-gray-900 mb-4">Your sites</h2>
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
                @foreach($sites as $site)
                <a href="{{ route('sites.show', $site->slug) }}"
                   class="block bg-white rounded-xl border border-gray-200 p-5 hover:border-purple-300 hover:shadow-sm transition-all">
                    <div class="flex items-start justify-between mb-3">
                        <div>
                            <h3 class="font-semibold text-gray-900 text-sm">{{ $site->name }}</h3>
                            <p class="text-xs text-gray-500 mt-0.5">{{ $site->slug }}.{{ config('lifna.domain') }}</p>
                        </div>
                        <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium
                            {{ $site->status === 'active' ? 'bg-green-100 text-green-800' : '' }}
                            {{ $site->status === 'provisioning' ? 'bg-blue-100 text-blue-800' : '' }}
                            {{ $site->status === 'failed' ? 'bg-red-100 text-red-800' : '' }}
                            {{ $site->status === 'billing_required' ? 'bg-yellow-100 text-yellow-800' : '' }}
                            {{ $site->status === 'deleting' ? 'bg-gray-100 text-gray-800' : '' }}
                        ">{{ ucfirst(str_replace('_', ' ', $site->status)) }}</span>
                    </div>

                    @if($site->currentUsage && $site->currentUsage->over_limit)
                    <div class="mb-3 text-xs text-red-600 font-medium">⚠ Over usage limit</div>
                    @elseif($site->currentUsage && $site->currentUsage->hasAnyWarning())
                    <div class="mb-3 text-xs text-yellow-600 font-medium">⚠ Approaching usage limit</div>
                    @endif

                    <div class="flex items-center justify-between text-xs text-gray-400">
                        <span>{{ $site->environments_count ?? 0 }} env{{ ($site->environments_count ?? 0) !== 1 ? 's' : '' }}</span>
                        <span>{{ $site->billing_status === 'active' ? '£25/mo' : ($site->isInTrialPeriod() ? 'Free trial' : 'Free') }}</span>
                    </div>
                </a>
                @endforeach
            </div>
        </div>
        @endif
    </div>
</x-app-layout>
