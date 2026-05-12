<x-app-layout title="All Sites (Admin)">
    <x-page-header title="All sites" subtitle="Every Drupal site hosted on Lifna." icon="lucide:globe">
        <x-slot:actions>
            <x-button :href="route('admin.users')" variant="ghost" size="sm">Users</x-button>
            <x-button :href="route('admin.agencies')" variant="ghost" size="sm">Agencies</x-button>
        </x-slot:actions>
    </x-page-header>

    <x-card padding="p-0">
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-100">
                <thead class="bg-slate-50">
                    <tr>
                        <th class="px-5 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Site</th>
                        <th class="px-5 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">User</th>
                        <th class="px-5 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Agency</th>
                        <th class="px-5 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Status</th>
                        <th class="px-5 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Billing</th>
                        <th class="px-5 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Envs</th>
                        <th class="px-5 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Created</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($sites as $site)
                        @php
                            $tone = match ($site->status) {
                                'active' => 'success',
                                'provisioning' => 'info',
                                'failed' => 'danger',
                                default => 'neutral',
                            };
                        @endphp
                        <tr class="hover:bg-slate-50">
                            <td class="px-5 py-2.5">
                                <p class="text-sm font-semibold text-slate-900">{{ $site->name }}</p>
                                <p class="text-xs text-slate-500 font-mono">{{ $site->slug }}</p>
                            </td>
                            <td class="px-5 py-2.5 text-sm text-slate-600">{{ $site->user->email ?? '—' }}</td>
                            <td class="px-5 py-2.5 text-sm text-slate-600">{{ $site->agency->name ?? '—' }}</td>
                            <td class="px-5 py-2.5"><x-badge :tone="$tone">{{ $site->status }}</x-badge></td>
                            <td class="px-5 py-2.5 text-sm text-slate-600">{{ $site->billing_status }}</td>
                            <td class="px-5 py-2.5 text-sm text-slate-600 font-mono">{{ $site->environments_count }}</td>
                            <td class="px-5 py-2.5 text-xs text-slate-500">{{ $site->created_at->format('d M Y') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-card>
    <div class="mt-4">{{ $sites->links() }}</div>
</x-app-layout>
