<x-app-layout title="Support">
    <x-page-header title="Support" subtitle="Tickets you've raised with the Lifna team." icon="lucide:life-buoy">
        <x-slot:actions>
            <x-button :href="route('support.create')" icon="lucide:plus">New ticket</x-button>
        </x-slot:actions>
    </x-page-header>

    @if ($tickets->isEmpty())
        <x-card>
            <x-empty-state icon="lucide:life-buoy" title="No tickets yet"
                description="Open a ticket if you need help with billing, deployments, or anything else.">
                <x-slot:action>
                    <x-button :href="route('support.create')" icon="lucide:plus">Open a ticket</x-button>
                </x-slot:action>
            </x-empty-state>
        </x-card>
    @else
        <x-card padding="p-0">
            <div class="divide-y divide-slate-100">
                @foreach ($tickets as $ticket)
                    @php
                        $tone = match ($ticket->status) {
                            'open' => 'info',
                            'resolved' => 'success',
                            'closed' => 'neutral',
                            'in_progress' => 'warning',
                            'waiting_user' => 'purple',
                            default => 'neutral',
                        };
                    @endphp
                    <a href="{{ route('support.show', $ticket->id) }}" class="flex items-center gap-4 px-5 py-3 hover:bg-slate-50">
                        <code class="text-xs font-mono text-slate-500 w-24">{{ $ticket->reference }}</code>
                        <div class="flex-1 min-w-0">
                            <p class="text-sm font-semibold text-slate-900 truncate">{{ $ticket->subject }}</p>
                            <p class="text-xs text-slate-500 mt-0.5">{{ $ticket->created_at->diffForHumans() }}</p>
                        </div>
                        <x-badge :tone="$tone">{{ ucfirst(str_replace('_', ' ', $ticket->status)) }}</x-badge>
                        <iconify-icon icon="lucide:chevron-right" class="text-slate-400"></iconify-icon>
                    </a>
                @endforeach
            </div>
        </x-card>
        <div class="mt-4">{{ $tickets->links() }}</div>
    @endif
</x-app-layout>
