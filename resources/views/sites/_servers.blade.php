@php
    // A customer never sees the name of a server Lifna shares between accounts.
    $named = $site->hostingServers()->filter(fn(\App\Models\Server $server): bool => ($showAll ?? false) || $server->isCustomerOwned())->pluck('name');
@endphp
<div class="min-w-0" data-site-servers>
    @if ($named->isEmpty())
        <span class="text-xs text-fg-muted">{{ $site->hostingServers()->isEmpty() ? 'No server yet' : 'Lifna-managed' }}</span>
    @else
        <span class="font-mono text-xs text-fg">{{ $named->first() }}</span>
        @if ($named->count() > 1)
            <span class="mt-0.5 block text-xs text-fg-muted">Also on {{ $named->slice(1)->join(', ', ' and ') }}</span>
        @endif
    @endif
</div>
