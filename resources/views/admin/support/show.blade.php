@php
    $statusTone = match ($ticket->status) {
        'open' => 'info',
        'resolved' => 'success',
        'in_progress' => 'warning',
        'waiting_user' => 'purple',
        default => 'neutral',
    };
@endphp
<x-app-layout :title="'Ticket: ' . $ticket->reference">
    <x-page-header :title="$ticket->subject" icon="lucide:life-buoy" :breadcrumbs="[['label' => 'Admin support', 'url' => route('admin.support.index')], ['label' => $ticket->reference]]">
        <x-slot:meta>
            <code class="font-mono text-slate-500 text-xs">{{ $ticket->reference }}</code>
            <span>· {{ $ticket->user->email ?? '—' }}</span>
            <span>· {{ $ticket->created_at->format('d M Y') }}</span>
            <x-badge :tone="$statusTone">{{ ucfirst(str_replace('_', ' ', $ticket->status)) }}</x-badge>
        </x-slot:meta>
    </x-page-header>

    <div class="max-w-3xl">
        <x-card>
            <div class="bg-slate-50 rounded-xl p-4 mb-5">
                <p class="text-xs font-medium text-slate-500 mb-1">{{ $ticket->user->name }} · {{ $ticket->created_at->diffForHumans() }}</p>
                <p class="text-sm text-slate-800 whitespace-pre-line">{{ $ticket->message }}</p>
            </div>

            @foreach ($ticket->replies as $reply)
                <div class="flex gap-3 mb-4 {{ $reply->is_staff ? 'flex-row-reverse' : '' }}">
                    <div class="w-8 h-8 rounded-full {{ $reply->is_staff ? 'bg-purple-100' : 'bg-slate-100' }} flex items-center justify-center flex-shrink-0">
                        <span
                            class="text-xs font-semibold {{ $reply->is_staff ? 'text-purple-800' : 'text-slate-700' }}">{{ substr($reply->user->name, 0, 1) }}</span>
                    </div>
                    <div class="flex-1 max-w-[80%] {{ $reply->is_staff ? 'text-right' : '' }}">
                        <p class="text-xs text-slate-500 mb-1">
                            <strong class="text-slate-700">{{ $reply->is_staff ? 'Support (Staff)' : $reply->user->name }}</strong>
                            · {{ $reply->created_at->diffForHumans() }}
                        </p>
                        <div class="inline-block rounded-2xl px-4 py-3 {{ $reply->is_staff ? 'bg-purple-50 text-slate-900' : 'bg-slate-100 text-slate-800' }}">
                            <p class="text-sm whitespace-pre-line">{{ $reply->message }}</p>
                        </div>
                    </div>
                </div>
            @endforeach

            <form method="POST" action="{{ route('admin.support.reply', $ticket->id) }}" class="mt-5 pt-5 border-t border-slate-100 space-y-3">
                @csrf
                <textarea name="message" rows="4" required placeholder="Admin reply..."
                    class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm"></textarea>
                <div class="flex items-center justify-between gap-3">
                    <select name="status" class="rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                        @foreach (['open' => 'Open', 'in_progress' => 'In progress', 'waiting_user' => 'Waiting user', 'resolved' => 'Resolved', 'closed' => 'Closed'] as $val => $label)
                            <option value="{{ $val }}" {{ $ticket->status === $val ? 'selected' : '' }}>{{ $label }}</option>
                        @endforeach
                    </select>
                    <x-button variant="primary" iconRight="lucide:send">Send reply</x-button>
                </div>
            </form>
        </x-card>
    </div>
</x-app-layout>
