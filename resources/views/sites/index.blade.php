<x-app-layout title="Sites">
    <div class="space-y-6">
        <div class="flex items-center justify-between">
            <h1 class="text-2xl font-bold text-gray-900">Sites</h1>
            <a href="{{ route('sites.create') }}"
               class="inline-flex items-center gap-2 px-4 py-2 bg-purple-600 text-white text-sm font-semibold rounded-lg hover:bg-purple-700 transition-colors">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
                New site
            </a>
        </div>

        @if($sites->isEmpty())
        <div class="text-center py-16 bg-white rounded-xl border border-gray-200 border-dashed">
            <p class="text-gray-500 text-sm mb-4">No sites yet.</p>
            <a href="{{ route('sites.create') }}" class="inline-flex items-center gap-2 px-5 py-2.5 bg-purple-600 text-white text-sm font-semibold rounded-lg hover:bg-purple-700">
                Create your first site
            </a>
        </div>
        @else
        <div class="bg-white rounded-xl border border-gray-200 overflow-hidden">
            <table class="min-w-full divide-y divide-gray-200">
                <thead class="bg-gray-50">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Site</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Status</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Billing</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Last deploy</th>
                        <th class="relative px-6 py-3"></th>
                    </tr>
                </thead>
                <tbody class="bg-white divide-y divide-gray-100">
                    @foreach($sites as $site)
                    <tr class="hover:bg-gray-50 transition-colors">
                        <td class="px-6 py-4">
                            <div>
                                <p class="text-sm font-semibold text-gray-900">{{ $site->name }}</p>
                                <p class="text-xs text-gray-500">{{ $site->slug }}.{{ config('lifna.domain') }}</p>
                            </div>
                        </td>
                        <td class="px-6 py-4">
                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium
                                {{ $site->status === 'active' ? 'bg-green-100 text-green-800' : '' }}
                                {{ $site->status === 'provisioning' ? 'bg-blue-100 text-blue-800' : '' }}
                                {{ $site->status === 'failed' ? 'bg-red-100 text-red-800' : '' }}
                                {{ $site->status === 'billing_required' ? 'bg-yellow-100 text-yellow-800' : '' }}
                                {{ !in_array($site->status, ['active','provisioning','failed','billing_required']) ? 'bg-gray-100 text-gray-800' : '' }}
                            ">{{ ucfirst(str_replace('_', ' ', $site->status)) }}</span>
                        </td>
                        <td class="px-6 py-4 text-sm text-gray-600">
                            {{ $site->billing_status === 'active' ? '£25/mo' : ($site->isInTrialPeriod() ? 'Free trial' : 'Free') }}
                        </td>
                        <td class="px-6 py-4 text-sm text-gray-500">
                            {{ $site->last_deploy_at ? $site->last_deploy_at->diffForHumans() : '—' }}
                        </td>
                        <td class="px-6 py-4 text-right">
                            <a href="{{ route('sites.show', $site->slug) }}" class="text-sm text-purple-600 hover:text-purple-800 font-medium">
                                Manage →
                            </a>
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        {{ $sites->links() }}
        @endif
    </div>
</x-app-layout>
