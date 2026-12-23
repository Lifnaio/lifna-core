@props(['server'])
{{-- Whether Lifna can reach the server, and separately whether it needs a restart: an online server that needs one still runs and takes sites. --}}
@php($ordered = $server->isAwaitingApproval())
<span {{ $attributes->class('inline-flex flex-wrap items-center gap-1.5') }} data-server-state>
    <x-lifna::badge :tone="$ordered ? 'info' : $server->statusTone()">{{ $ordered ? 'Order received' : $server->statusLabel() }}</x-lifna::badge>
    @if ($server->needsRestart())
        <x-lifna::badge tone="warning">Restart needed</x-lifna::badge>
    @endif
</span>
