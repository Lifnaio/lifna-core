@php
    $statusTone = match ($ticket->status) {
        'open' => 'info',
        'resolved' => 'success',
        'in_progress' => 'warning',
        'waiting_user' => 'purple',
        default => 'neutral',
    };
@endphp
<x-app-layout :title="$ticket->reference">
    <x-page-header :title="$ticket->subject" icon="lucide:life-buoy" :breadcrumbs="[['label' => 'Support', 'url' => route('support.index')], ['label' => $ticket->reference]]">
        <x-slot:meta>
            <code class="font-mono text-fg-muted text-xs">{{ $ticket->reference }}</code>
            <span>· {{ ucfirst(str_replace('_', ' ', $ticket->type)) }}</span>
            <span>· {{ $ticket->created_at->format('d M Y H:i') }}</span>
            <x-badge :tone="$statusTone">{{ ucfirst(str_replace('_', ' ', $ticket->status)) }}</x-badge>
        </x-slot:meta>
    </x-page-header>

    <div class="max-w-3xl">
        @if ($ticket->site || $ticket->environment)
            <x-card padding="px-5 py-3" class="mb-5 bg-accent-soft border-accent-line">
                <div class="text-xs text-fg-muted flex flex-wrap gap-x-4 gap-y-1">
                    @if ($ticket->site)
                        <span>Site: <a href="{{ route('sites.show', $ticket->site->slug) }}"
                                class="font-medium text-accent-fg hover:underline">{{ $ticket->site->name }}</a></span>
                    @endif
                    @if ($ticket->environment)
                        <span>Env: <a href="{{ route('environments.show', [$ticket->site->slug, $ticket->environment->slug]) }}"
                                class="font-medium text-accent-fg hover:underline">{{ $ticket->environment->name }}</a></span>
                        <span>Branch: <code class="bg-surface px-1 rounded font-mono">{{ $ticket->environment->branch }}</code></span>
                        <span>URL: <a href="{{ $ticket->environment->url }}" target="_blank"
                                class="text-accent-fg hover:underline">{{ $ticket->environment->url }}</a></span>
                    @endif
                </div>
            </x-card>
        @endif

        <x-card>
            {{-- Original message --}}
            <div class="bg-subtle rounded-xl p-4 mb-5">
                <p class="text-xs font-medium text-fg-muted mb-1">{{ $ticket->user->name }} · {{ $ticket->created_at->diffForHumans() }}</p>
                <p class="text-sm text-fg whitespace-pre-line">{{ $ticket->message }}</p>
            </div>

            {{-- Replies --}}
            @foreach ($ticket->replies as $reply)
                <div class="flex gap-3 mb-4 {{ $reply->is_staff ? 'flex-row-reverse' : '' }}">
                    <div class="w-8 h-8 rounded-full {{ $reply->is_staff ? 'bg-accent-soft' : 'bg-subtle' }} flex items-center justify-center flex-shrink-0">
                        <span class="text-xs font-semibold {{ $reply->is_staff ? 'text-accent-fg' : 'text-fg-muted' }}">
                            {{ substr($reply->user->name, 0, 1) }}
                        </span>
                    </div>
                    <div class="flex-1 max-w-[80%] {{ $reply->is_staff ? 'text-right' : '' }}">
                        <p class="text-xs text-fg-muted mb-1">
                            <strong class="text-fg-muted">{{ $reply->is_staff ? 'Lifna Support' : $reply->user->name }}</strong>
                            · {{ $reply->created_at->diffForHumans() }}
                        </p>
                        <div class="inline-block rounded-xl px-4 py-3 {{ $reply->is_staff ? 'bg-accent-soft text-fg' : 'bg-subtle text-fg' }}">
                            <p class="text-sm whitespace-pre-line">{{ $reply->message }}</p>
                        </div>
                    </div>
                </div>
            @endforeach

            {{-- Reply form --}}
            @if ($ticket->isOpen())
                <form method="POST" action="{{ route('support.reply', $ticket->id) }}" class="mt-5 pt-5 border-t border-line">
                    @csrf
                    <textarea name="message" rows="4" required placeholder="Write your reply..."
                        class="block w-full rounded-lg border-line-control shadow-sm focus:border-accent focus:ring-accent text-sm mb-3"></textarea>
                    <div class="flex justify-end">
                        <x-button variant="primary" iconRight="lucide:send">Send reply</x-button>
                    </div>
                </form>
            @else
                <p class="mt-5 pt-5 border-t border-line text-sm text-fg-muted text-center">
                    This ticket is {{ str_replace('_', ' ', $ticket->status) }}. No further replies can be added.
                </p>
            @endif
        </x-card>
    </div>
</x-app-layout>
