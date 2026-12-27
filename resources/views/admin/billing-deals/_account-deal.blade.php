@if ($deal)
    <div class="min-w-0">
        <x-badge :tone="$deal->isFree() ? 'success' : 'purple'">{{ $deal->label() }}</x-badge>
        <span class="mt-0.5 block text-xs text-fg-muted">{{ $deal->durationLabel() }}</span>
    </div>
@else
    <span class="text-fg-muted">None</span>
@endif
