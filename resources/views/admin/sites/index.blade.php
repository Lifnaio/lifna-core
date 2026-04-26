<x-app-layout title="All Sites (Admin)">
    <div class="space-y-6">
        <div class="flex items-center justify-between">
            <h1 class="text-2xl font-bold text-gray-900">All Sites</h1>
            <div class="flex gap-2">
                <a href="{{ route('admin.users') }}" class="text-sm text-purple-600 hover:underline">Users</a>
                <a href="{{ route('admin.agencies') }}" class="text-sm text-purple-600 hover:underline">Agencies</a>
            </div>
        </div>
        <div class="bg-white rounded-xl border border-gray-200 overflow-hidden">
            <table class="min-w-full divide-y divide-gray-200">
                <thead class="bg-gray-50">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Site</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">User</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Agency</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Status</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Billing</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Envs</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Created</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach($sites as $site)
                    <tr class="hover:bg-gray-50">
                        <td class="px-6 py-3">
                            <p class="text-sm font-semibold text-gray-900">{{ $site->name }}</p>
                            <p class="text-xs text-gray-500">{{ $site->slug }}</p>
                        </td>
                        <td class="px-6 py-3 text-sm text-gray-600">{{ $site->user->email ?? '—' }}</td>
                        <td class="px-6 py-3 text-sm text-gray-600">{{ $site->agency->name ?? '—' }}</td>
                        <td class="px-6 py-3">
                            <span class="text-xs px-2 py-0.5 rounded-full font-medium
                                {{ $site->status === 'active' ? 'bg-green-100 text-green-800' : 'bg-gray-100 text-gray-700' }}">
                                {{ $site->status }}
                            </span>
                        </td>
                        <td class="px-6 py-3 text-sm text-gray-600">{{ $site->billing_status }}</td>
                        <td class="px-6 py-3 text-sm text-gray-600">{{ $site->environments_count }}</td>
                        <td class="px-6 py-3 text-xs text-gray-500">{{ $site->created_at->format('d M Y') }}</td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        {{ $sites->links() }}
    </div>
</x-app-layout>
