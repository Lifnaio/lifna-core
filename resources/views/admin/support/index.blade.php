<x-app-layout title="Support queue">
    <x-page-header title="Support queue" subtitle="Conversations with customers. Waiting for Lifna shows the oldest first." />

    <x-lifna::tabs label="Queue filters" :select="true" class="mb-6" data-support-queues>
        @foreach (['lifna' => 'Waiting for Lifna', 'customer' => 'Waiting for customer', 'closed' => 'Closed', 'all' => 'All'] as $key => $label)
            <x-lifna::tab :href="route('admin.support.index', ['queue' => $key])" :active="$queue === $key">
                {{ $label }}
                @if ($key !== 'all' && $key !== 'closed')
                    <span class="ml-1 font-mono text-xs">{{ $counts[$key] }}</span>
                @endif
            </x-lifna::tab>
        @endforeach
    </x-lifna::tabs>

    @if ($tickets->isEmpty())
        <x-card>
            <x-empty-state icon="lucide:inbox" title="Nothing here" :description="$queue === 'lifna' ? 'No conversation is waiting for Lifna.' : 'No conversations in this list.'" />
        </x-card>
    @else
        <x-lifna::table caption="Support conversations" data-admin-tickets>
            <thead class="border-b border-line text-left text-xs text-fg-muted">
                <tr>
                    <th scope="col" class="px-4 py-2.5 font-medium">Subject</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">From</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Type</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Status</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Priority</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Opened</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @foreach ($tickets as $ticket)
                    @php
                        [$statusLabel, $statusTone] = $ticket->queueStatus();
                        $priorityTone = match ($ticket->priority) {
                            'urgent' => 'danger',
                            'high' => 'warning',
                            default => 'neutral',
                        };
                        $refLine = $ticket->reference . ($ticket->site ? ' · ' . $ticket->site->name : '');
                    @endphp
                    <tr class="relative hover:bg-subtle">
                        <td data-primary class="px-4 py-3">
                            <a href="{{ route('admin.support.show', $ticket->id) }}"
                                class="font-medium text-fg after:absolute after:inset-0">{{ $ticket->subject }}</a>
                            <span class="mt-0.5 block font-mono text-xs text-fg-muted">{{ $refLine }}</span>
                        </td>
                        <td data-label="From" class="px-4 py-3 text-fg-muted">{{ $ticket->user->email ?? 'Deleted account' }}</td>
                        <td data-label="Type" class="px-4 py-3">{{ $ticket->typeLabel() }}</td>
                        <td data-label="Status" class="px-4 py-3"><x-badge :tone="$statusTone">{{ $statusLabel }}</x-badge></td>
                        <td data-label="Priority" class="px-4 py-3"><x-badge :tone="$priorityTone">{{ ucfirst((string) $ticket->priority) }}</x-badge></td>
                        <td data-label="Opened" class="px-4 py-3 text-fg-muted">{{ $ticket->created_at->diffForHumans() }}</td>
                    </tr>
                @endforeach
            </tbody>
        </x-lifna::table>
        <div class="mt-4">{{ $tickets->links() }}</div>
    @endif
</x-app-layout>
