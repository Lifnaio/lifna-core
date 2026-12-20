<x-app-layout title="Support Tickets (Admin)">
    <x-page-header title="Support tickets" subtitle="All customer tickets across the platform." icon="lucide:life-buoy" />

    <x-card padding="p-0">
        <div class="relative overflow-x-auto" tabindex="0" role="region" aria-label="Scrollable table">
            <table class="min-w-full divide-y divide-line">
                <thead class="bg-subtle">
                    <tr>
                        <th class="px-5 py-2 text-left text-xs font-semibold text-fg-muted uppercase tracking-wider">Ref</th>
                        <th class="px-5 py-2 text-left text-xs font-semibold text-fg-muted uppercase tracking-wider">User</th>
                        <th class="px-5 py-2 text-left text-xs font-semibold text-fg-muted uppercase tracking-wider">Subject</th>
                        <th class="px-5 py-2 text-left text-xs font-semibold text-fg-muted uppercase tracking-wider">Type</th>
                        <th class="px-5 py-2 text-left text-xs font-semibold text-fg-muted uppercase tracking-wider">Status</th>
                        <th class="px-5 py-2 text-left text-xs font-semibold text-fg-muted uppercase tracking-wider">Priority</th>
                        <th class="px-5 py-2 text-left text-xs font-semibold text-fg-muted uppercase tracking-wider">Created</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    @foreach ($tickets as $ticket)
                        @php
                            $tone = match ($ticket->status) {
                                'open' => 'info',
                                'resolved' => 'success',
                                'in_progress' => 'warning',
                                'waiting_user' => 'purple',
                                default => 'neutral',
                            };
                        @endphp
                        <tr class="hover:bg-subtle">
                            <td class="px-5 py-2.5 text-xs font-mono text-fg-muted">{{ $ticket->reference }}</td>
                            <td class="px-5 py-2.5 text-sm text-fg-muted">{{ $ticket->user->email ?? '—' }}</td>
                            <td class="px-5 py-2.5 text-sm font-medium text-fg">{{ Str::limit($ticket->subject, 40) }}</td>
                            <td class="px-5 py-2.5 text-xs text-fg-muted">{{ str_replace('_', ' ', $ticket->type) }}</td>
                            <td class="px-5 py-2.5"><x-badge :tone="$tone">{{ $ticket->status }}</x-badge></td>
                            <td class="px-5 py-2.5 text-xs text-fg-muted">{{ $ticket->priority }}</td>
                            <td class="px-5 py-2.5 text-xs text-fg-muted">{{ $ticket->created_at->format('d M') }}</td>
                            <td class="px-5 py-2.5"><a href="{{ route('admin.support.show', $ticket->id) }}"
                                    class="text-sm text-accent-fg hover:text-accent-fg font-medium">View</a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-card>
    <div class="mt-4">{{ $tickets->links() }}</div>
</x-app-layout>
