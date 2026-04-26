<x-app-layout title="Admin Dashboard">
    <div class="space-y-6">
        <h1 class="text-2xl font-bold text-gray-900">Admin Dashboard</h1>

        <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-4">
            @php $cards = [
                ['label'=>'Total users','value'=>$stats['total_users'],'color'=>'bg-blue-50 text-blue-800'],
                ['label'=>'Total sites','value'=>$stats['total_sites'],'color'=>'bg-purple-50 text-purple-800'],
                ['label'=>'Active sites','value'=>$stats['active_sites'],'color'=>'bg-green-50 text-green-800'],
                ['label'=>'Agencies','value'=>$stats['total_agencies'],'color'=>'bg-yellow-50 text-yellow-800'],
                ['label'=>'Open tickets','value'=>$stats['open_tickets'],'color'=>'bg-red-50 text-red-800'],
                ['label'=>'Deploys (24h)','value'=>$stats['recent_deploys'],'color'=>'bg-gray-50 text-gray-800'],
            ]; @endphp
            @foreach($cards as $card)
            <div class="bg-white rounded-xl border border-gray-200 p-4 text-center">
                <p class="text-2xl font-bold text-gray-900">{{ $card['value'] }}</p>
                <p class="text-xs text-gray-500 mt-1">{{ $card['label'] }}</p>
            </div>
            @endforeach
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
            <div class="bg-white rounded-xl border border-gray-200 p-6">
                <div class="flex items-center justify-between mb-4">
                    <h2 class="text-base font-semibold text-gray-900">Recent sites</h2>
                    <a href="{{ route('admin.sites') }}" class="text-sm text-purple-600 hover:underline">View all</a>
                </div>
                @foreach($recentSites as $site)
                <div class="flex items-center justify-between py-2 border-b border-gray-50 last:border-0 text-sm">
                    <div>
                        <p class="font-medium text-gray-900">{{ $site->name }}</p>
                        <p class="text-xs text-gray-500">{{ $site->user->email ?? '—' }}</p>
                    </div>
                    <span class="text-xs {{ $site->billing_status === 'active' ? 'text-green-600' : 'text-gray-400' }}">
                        {{ $site->billing_status }}
                    </span>
                </div>
                @endforeach
            </div>

            <div class="bg-white rounded-xl border border-gray-200 p-6">
                <div class="flex items-center justify-between mb-4">
                    <h2 class="text-base font-semibold text-gray-900">Open tickets</h2>
                    <a href="{{ route('admin.support.index') }}" class="text-sm text-purple-600 hover:underline">View all</a>
                </div>
                @foreach($openTickets as $ticket)
                <a href="{{ route('admin.support.show', $ticket->id) }}" class="flex items-center justify-between py-2 border-b border-gray-50 last:border-0 text-sm hover:bg-gray-50 rounded -mx-2 px-2">
                    <div>
                        <p class="font-medium text-gray-900">{{ $ticket->subject }}</p>
                        <p class="text-xs text-gray-500">{{ $ticket->user->email ?? '—' }} · {{ $ticket->reference }}</p>
                    </div>
                    <span class="text-xs bg-blue-100 text-blue-800 px-2 py-0.5 rounded-full">{{ $ticket->status }}</span>
                </a>
                @endforeach
            </div>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
            <a href="{{ route('admin.sites') }}" class="block p-5 bg-white rounded-xl border border-gray-200 hover:border-purple-300 transition-colors">
                <h3 class="font-semibold text-gray-900 text-sm mb-1">All sites</h3>
                <p class="text-xs text-gray-500">Manage all hosted sites</p>
            </a>
            <a href="{{ route('admin.users') }}" class="block p-5 bg-white rounded-xl border border-gray-200 hover:border-purple-300 transition-colors">
                <h3 class="font-semibold text-gray-900 text-sm mb-1">Users</h3>
                <p class="text-xs text-gray-500">View and manage users</p>
            </a>
            <a href="{{ route('admin.discount-applications') }}" class="block p-5 bg-white rounded-xl border border-gray-200 hover:border-purple-300 transition-colors">
                <h3 class="font-semibold text-gray-900 text-sm mb-1">Discount applications</h3>
                <p class="text-xs text-gray-500">Review agency discount requests</p>
            </a>
        </div>
    </div>
</x-app-layout>
