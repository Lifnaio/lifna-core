<x-app-layout title="Users (Admin)">
    <x-page-header title="Users" subtitle="All registered Lifna accounts." icon="lucide:users" />

    <x-card padding="p-0">
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-100">
                <thead class="bg-slate-50">
                    <tr>
                        <th class="px-5 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Name</th>
                        <th class="px-5 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Email</th>
                        <th class="px-5 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Type</th>
                        <th class="px-5 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Agency</th>
                        <th class="px-5 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Sites</th>
                        <th class="px-5 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Joined</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($users as $user)
                        <tr class="hover:bg-slate-50">
                            <td class="px-5 py-2.5 text-sm font-medium text-slate-900">{{ $user->name }}</td>
                            <td class="px-5 py-2.5 text-sm text-slate-600">{{ $user->email }}</td>
                            <td class="px-5 py-2.5"><x-badge :tone="$user->account_type === 'agency' ? 'purple' : 'neutral'">{{ ucfirst($user->account_type) }}</x-badge></td>
                            <td class="px-5 py-2.5 text-sm text-slate-600">{{ $user->ownedAgency->name ?? '—' }}</td>
                            <td class="px-5 py-2.5 text-sm text-slate-600 font-mono">{{ $user->sites_count }}</td>
                            <td class="px-5 py-2.5 text-xs text-slate-500">{{ $user->created_at->format('d M Y') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-card>
    <div class="mt-4">{{ $users->links() }}</div>
</x-app-layout>
