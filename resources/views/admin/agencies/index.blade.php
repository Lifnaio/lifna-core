<x-app-layout title="Agencies (Admin)">
    <x-page-header title="Agencies" subtitle="Agency accounts managing client sites." />
    @include('admin.partials.tabs', ['group' => 'accounts'])

    <x-card padding="p-0">
        <div class="relative overflow-x-auto" tabindex="0" role="region" aria-label="Scrollable table">
            <table class="min-w-full divide-y divide-line">
                <thead class="bg-subtle">
                    <tr>
                        <th class="px-5 py-2 text-left text-xs font-semibold text-fg-muted uppercase tracking-wider">Agency</th>
                        <th class="px-5 py-2 text-left text-xs font-semibold text-fg-muted uppercase tracking-wider">Owner</th>
                        <th class="px-5 py-2 text-left text-xs font-semibold text-fg-muted uppercase tracking-wider">Sites</th>
                        <th class="px-5 py-2 text-left text-xs font-semibold text-fg-muted uppercase tracking-wider">Discount</th>
                        <th class="px-5 py-2 text-left text-xs font-semibold text-fg-muted uppercase tracking-wider">Balance</th>
                        <th class="px-5 py-2 text-left text-xs font-semibold text-fg-muted uppercase tracking-wider">Created</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    @foreach ($agencies as $agency)
                        @php
                            $discTone = match ($agency->discount_status) {
                                'approved' => 'success',
                                'applied' => 'warning',
                                default => 'neutral',
                            };
                        @endphp
                        <tr class="hover:bg-subtle">
                            <td class="px-5 py-2.5">
                                <p class="text-sm font-semibold text-fg">{{ $agency->name }}</p>
                                <p class="text-xs text-fg-muted font-mono">{{ $agency->slug }}</p>
                            </td>
                            <td class="px-5 py-2.5 text-sm text-fg-muted">{{ $agency->owner->email ?? '—' }}</td>
                            <td class="px-5 py-2.5 text-sm text-fg-muted font-mono">{{ $agency->sites_count }}</td>
                            <td class="px-5 py-2.5">
                                <x-badge
                                    :tone="$discTone">{{ $agency->discount_status }}{{ $agency->discount_percent > 0 ? ' · ' . $agency->discount_percent . '%' : '' }}</x-badge>
                            </td>
                            <td class="px-5 py-2.5 text-sm font-medium text-fg">£{{ number_format($agency->payout_balance, 2) }}</td>
                            <td class="px-5 py-2.5 text-xs text-fg-muted">{{ $agency->created_at->format('d M Y') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-card>
    <div class="mt-4">{{ $agencies->links() }}</div>
</x-app-layout>
