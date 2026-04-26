<x-app-layout title="Agency Dashboard">
    <div class="space-y-6">
        <div class="flex items-center justify-between">
            <div>
                <h1 class="text-2xl font-bold text-gray-900">{{ $agency->name }}</h1>
                <p class="text-sm text-gray-500 mt-0.5">Agency dashboard</p>
            </div>
            <a href="{{ route('sites.create') }}" class="inline-flex items-center gap-2 px-4 py-2 bg-purple-600 text-white text-sm font-semibold rounded-lg hover:bg-purple-700">
                + New client site
            </a>
        </div>

        {{-- Stats --}}
        <div class="grid grid-cols-2 sm:grid-cols-4 gap-4">
            @foreach([
                ['Total sites', $stats['total_sites']],
                ['Active paying', $stats['active_sites']],
                ['Team members', $stats['total_members']],
                ['Payout balance', '£' . number_format($stats['payout_balance'], 2)],
            ] as [$label, $value])
            <div class="bg-white rounded-xl border border-gray-200 p-4 text-center">
                <p class="text-2xl font-bold text-gray-900">{{ $value }}</p>
                <p class="text-xs text-gray-500 mt-0.5">{{ $label }}</p>
            </div>
            @endforeach
        </div>

        {{-- Discount status --}}
        @if($agency->discount_status === 'none' && $agency->isEligibleForDiscount())
        <div class="bg-purple-50 border border-purple-200 rounded-xl p-5">
            <h3 class="text-sm font-semibold text-purple-900 mb-1">You're eligible for a 10% volume discount!</h3>
            <p class="text-sm text-purple-700 mb-3">You have {{ $stats['active_sites'] }} active paying sites. Apply now to reduce your base costs by 10%.</p>
            <form method="POST" action="{{ route('agency.discount.apply') }}">
                @csrf
                <button type="submit" class="px-4 py-2 bg-purple-600 text-white text-sm font-semibold rounded-lg hover:bg-purple-700">
                    Apply for discount
                </button>
            </form>
        </div>
        @elseif($agency->discount_status === 'approved')
        <div class="bg-green-50 border border-green-200 rounded-xl p-4">
            <p class="text-sm text-green-800">✓ Volume discount approved: <strong>{{ $agency->discount_percent }}% off</strong> your base costs.</p>
        </div>
        @elseif($agency->discount_status === 'applied')
        <div class="bg-yellow-50 border border-yellow-200 rounded-xl p-4">
            <p class="text-sm text-yellow-800">Your discount application is under review.</p>
        </div>
        @endif

        {{-- Sites --}}
        <div class="bg-white rounded-xl border border-gray-200 p-6">
            <h2 class="text-base font-semibold text-gray-900 mb-4">Client sites</h2>
            @forelse($agency->sites as $site)
            <div class="flex items-center justify-between py-3 border-b border-gray-50 last:border-0">
                <div>
                    <p class="text-sm font-medium text-gray-900">{{ $site->name }}</p>
                    <p class="text-xs text-gray-500">{{ $site->slug }}.{{ config('lifna.domain') }}</p>
                </div>
                <div class="flex items-center gap-4">
                    @if($site->agency_markup)
                    <p class="text-xs text-gray-500">
                        Client: £{{ number_format(($site->agency_markup['price_pence'] ?? 2500)/100, 2) }}/mo
                        · Markup: £{{ number_format(($site->agency_markup['markup_pence'] ?? 0)/100, 2) }}/mo
                    </p>
                    @endif
                    <a href="{{ route('sites.show', $site->slug) }}" class="text-sm text-purple-600 hover:underline">Manage</a>
                </div>
            </div>
            @empty
            <p class="text-sm text-gray-500">No sites yet.</p>
            @endforelse
        </div>

        {{-- Recent payout ledger --}}
        <div class="bg-white rounded-xl border border-gray-200 p-6">
            <h2 class="text-base font-semibold text-gray-900 mb-4">Recent payout ledger</h2>
            @forelse($agency->payoutLedger->take(10) as $entry)
            <div class="flex items-center justify-between py-2 border-b border-gray-50 last:border-0 text-sm">
                <div>
                    <p class="text-gray-900">{{ $entry->description ?? ucfirst($entry->type) }}</p>
                    <p class="text-xs text-gray-400">{{ $entry->period }} · {{ $entry->created_at->format('d M Y') }}</p>
                </div>
                <span class="{{ $entry->amount > 0 ? 'text-green-700' : 'text-red-600' }} font-semibold">
                    {{ $entry->amount > 0 ? '+' : '' }}£{{ number_format(abs($entry->amount), 2) }}
                </span>
            </div>
            @empty
            <p class="text-sm text-gray-500">No ledger entries yet.</p>
            @endforelse
        </div>
    </div>
</x-app-layout>
