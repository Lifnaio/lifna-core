@php
    /**
     * @var string $name
     * @var string $type
     * @var string $id
     */
@endphp
<section class="overflow-hidden rounded-card border border-line bg-surface shadow-surface" aria-labelledby="{{ $id }}-heading"
    data-usage-group="{{ $id }}">
    <header class="flex flex-wrap items-start justify-between gap-x-6 gap-y-3 px-4 pb-3 pt-4">
        <div class="min-w-0">
            <h2 id="{{ $id }}-heading" class="text-sm font-semibold text-fg">{{ $name }}</h2>
            <p class="mt-0.5 text-sm text-fg-muted">{{ $type }}</p>
        </div>
        @isset($facts)
            <div class="flex flex-wrap items-center gap-2">
                {{ $facts }}
            </div>
        @endisset
    </header>
    <div class="border-t border-line divide-y divide-line">
        {{ $slot }}
    </div>
</section>
