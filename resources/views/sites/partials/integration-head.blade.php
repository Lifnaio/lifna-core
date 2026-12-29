<span class="flex min-w-0 flex-1 basis-64 items-start gap-3">
    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-control border border-line bg-surface">
        @if ($logo ?? null)
            <x-lifna::brand-logo :brand="$logo" size="lg" />
        @else
            <iconify-icon icon="{{ $icon }}" class="text-lg text-fg-muted" aria-hidden="true"></iconify-icon>
        @endif
    </span>
    <span class="min-w-0">
        <span class="flex flex-wrap items-center gap-x-2 gap-y-1">
            <span class="font-medium text-fg">{{ $name }}</span>
            <x-lifna::badge :tone="$status[0]">{{ $status[1] }}</x-lifna::badge>
        </span>
        <span class="mt-0.5 block text-fg-muted">{{ $description }}</span>
        @if ($detail ?? null)
            <span class="mt-1 block text-xs text-fg-muted [overflow-wrap:anywhere]" data-integration-detail>{{ $detail }}</span>
        @endif
    </span>
</span>
