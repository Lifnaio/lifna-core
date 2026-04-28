<x-app-layout title="Admin Dashboard">
    <x-page-header title="Admin dashboard" subtitle="Platform-wide stats and operational shortcuts." icon="lucide:shield" />

    @php $cards = [
        ['Total users',  $stats['total_users'],     'lucide:users'],
        ['Total sites',  $stats['total_sites'],     'lucide:globe'],
        ['Active sites', $stats['active_sites'],    'lucide:badge-check'],
        ['Agencies',     $stats['total_agencies'],  'lucide:building-2'],
        ['Open tickets', $stats['open_tickets'],    'lucide:life-buoy'],
        ['Deploys (24h)',$stats['recent_deploys'],  'lucide:rocket'],
    ]; @endphp
    <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3 mb-5">
        @foreach($cards as [$label, $value, $icon])
        <div class="bg-white rounded-2xl border border-slate-200 shadow-sm p-4">
            <iconify-icon icon="{{ $icon }}" class="text-purple-700 text-lg"></iconify-icon>
            <p class="text-2xl font-bold text-slate-900 mt-2">{{ $value }}</p>
            <p class="text-xs text-slate-500 mt-0.5">{{ $label }}</p>
        </div>
        @endforeach
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-5 mb-5">
        <x-card title="Recent sites" padding="p-0">
            <x-slot:actions><a href="{{ route('admin.sites') }}" class="text-xs text-purple-700 hover:text-purple-900 font-medium">View all →</a></x-slot:actions>
            @if($recentSites->isEmpty())
            <x-empty-state icon="lucide:globe" title="No sites yet" />
            @else
            <ul class="divide-y divide-slate-100">
                @foreach($recentSites as $site)
                <li class="flex items-center justify-between px-5 py-2.5 text-sm">
                    <div class="min-w-0">
                        <p class="font-medium text-slate-900 truncate">{{ $site->name }}</p>
                        <p class="text-xs text-slate-500 truncate">{{ $site->user->email ?? '—' }}</p>
                    </div>
                    <x-badge :tone="$site->billing_status === 'active' ? 'success' : 'neutral'">{{ $site->billing_status }}</x-badge>
                </li>
                @endforeach
            </ul>
            @endif
        </x-card>

        <x-card title="Open tickets" padding="p-0">
            <x-slot:actions><a href="{{ route('admin.support.index') }}" class="text-xs text-purple-700 hover:text-purple-900 font-medium">View all →</a></x-slot:actions>
            @if($openTickets->isEmpty())
            <x-empty-state icon="lucide:life-buoy" title="No open tickets" />
            @else
            <ul class="divide-y divide-slate-100">
                @foreach($openTickets as $ticket)
                <a href="{{ route('admin.support.show', $ticket->id) }}" class="flex items-center justify-between px-5 py-2.5 text-sm hover:bg-slate-50">
                    <div class="min-w-0 flex-1">
                        <p class="font-medium text-slate-900 truncate">{{ $ticket->subject }}</p>
                        <p class="text-xs text-slate-500 truncate">{{ $ticket->user->email ?? '—' }} · {{ $ticket->reference }}</p>
                    </div>
                    <x-badge tone="info">{{ $ticket->status }}</x-badge>
                </a>
                @endforeach
            </ul>
            @endif
        </x-card>
    </div>

    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
        @foreach([
            [route('admin.sites'),                  'lucide:globe',          'All sites',           'Manage all hosted sites'],
            [route('admin.users'),                  'lucide:users',          'Users',               'View and manage users'],
            [route('admin.discount-applications'),  'lucide:percent',        'Discount applications', 'Review agency discount requests'],
        ] as [$href, $icon, $title, $desc])
        <a href="{{ $href }}" class="group bg-white rounded-2xl border border-slate-200 hover:border-purple-300 hover:shadow-md shadow-sm transition-all p-5">
            <iconify-icon icon="{{ $icon }}" class="text-purple-700 text-xl"></iconify-icon>
            <h3 class="font-semibold text-slate-900 text-sm mt-3 group-hover:text-purple-800">{{ $title }}</h3>
            <p class="text-xs text-slate-500 mt-1">{{ $desc }}</p>
        </a>
        @endforeach
    </div>
</x-app-layout>
