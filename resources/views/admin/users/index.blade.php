<x-app-layout title="Users (Admin)">
    <div class="space-y-6">
        <h1 class="text-2xl font-bold text-gray-900">Users</h1>
        <div class="bg-white rounded-xl border border-gray-200 overflow-hidden">
            <table class="min-w-full divide-y divide-gray-200">
                <thead class="bg-gray-50">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Name</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Email</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Type</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Agency</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Sites</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Joined</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach($users as $user)
                    <tr class="hover:bg-gray-50">
                        <td class="px-6 py-3 text-sm font-medium text-gray-900">{{ $user->name }}</td>
                        <td class="px-6 py-3 text-sm text-gray-600">{{ $user->email }}</td>
                        <td class="px-6 py-3 text-sm text-gray-600">{{ ucfirst($user->account_type) }}</td>
                        <td class="px-6 py-3 text-sm text-gray-600">{{ $user->ownedAgency->name ?? '—' }}</td>
                        <td class="px-6 py-3 text-sm text-gray-600">{{ $user->sites_count }}</td>
                        <td class="px-6 py-3 text-xs text-gray-500">{{ $user->created_at->format('d M Y') }}</td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        {{ $users->links() }}
    </div>
</x-app-layout>
