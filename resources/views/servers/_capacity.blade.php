@if ($percent === null)
    <span class="whitespace-nowrap text-xs text-fg-muted">Not reported</span>
@else
    <span class="font-mono text-xs">{{ $percent . '%' }}</span>
@endif
@if ($of)
    <span class="mt-0.5 block whitespace-nowrap text-xs text-fg-muted">{{ ($percent === null ? '' : 'of ') . $of }}</span>
@endif
