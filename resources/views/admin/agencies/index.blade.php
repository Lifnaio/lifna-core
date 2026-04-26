<x-app-layout title="Agencies (Admin)">
    <div class="space-y-6">
        <h1 class="text-2xl font-bold text-gray-900">Agencies</h1>
        <div class="bg-white rounded-xl border border-gray-200 overflow-hidden">
            <table class="min-w-full divide-y divide-gray-200">
                <thead class="bg-gray-50">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Agency</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Owner</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Sites</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Discount</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Balance</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Created</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach($agencies as $agency)
                    <tr class="hover:bg-gray-50">
                        <td class="px-6 py-3">
                            <p class="text-sm font-semibold text-gray-900">{{ $agency->name }}</p>
                            <p class="text-xs text-gray-500">{{ $agency->slug }}</p>
                        </td>
                        <td class="px-6 py-3 text-sm text-gray-600">{{ $agency->owner->email ?? '—' }}</td>
                        <td class="px-6 py-3 text-sm text-gray-600">{{ $agency->sites_count }}</td>
                        <td class="px-6 py-3 text-sm text-gray-600">{{ $agency->discount_status }} {{ $agency->discount_percent > 0 ? '(' . $agency->discount_percent . '%)' : '' }}</td>
                        <td class="px-6 py-3 text-sm text-gray-600">£{{ number_format($agency->payout_balance, 2) }}</td>
                        <td class="px-6 py-3 text-xs text-gray-500">{{ $agency->created_at->format('d M Y') }}</td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        {{ $agencies->links() }}
    </div>
</x-app-layout>
