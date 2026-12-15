@php
    /**
     * @var string $name
     * @var string $type
     * @var string $icon
     * @var string $id
     * @var string $tone
     */
    $toneClass = match ($tone ?? 'purple') {
        'info' => 'bg-blue-100 text-blue-700',
        'success' => 'bg-emerald-100 text-emerald-700',
        default => 'bg-purple-100 text-purple-700',
    };
@endphp
<section class="bg-white rounded-xl border border-slate-200 shadow-sm shadow-slate-200/50 overflow-hidden" aria-labelledby="{{ $id }}-heading"
    data-usage-group="{{ $id }}">
    <header class="flex flex-wrap items-start justify-between gap-x-6 gap-y-3 px-5 pt-5 pb-4">
        <div class="flex items-center gap-3 min-w-0">
            <div class="w-9 h-9 rounded-lg flex items-center justify-center flex-shrink-0 {{ $toneClass }}" aria-hidden="true">
                <iconify-icon icon="{{ $icon }}" class="text-lg"></iconify-icon>
            </div>
            <div class="min-w-0">
                <h3 id="{{ $id }}-heading" class="text-base font-semibold text-slate-900">{{ $name }}</h3>
                <p class="text-sm text-slate-500">{{ $type }}</p>
            </div>
        </div>
        @isset($facts)
            <div class="flex flex-wrap items-center gap-2">
                {{ $facts }}
            </div>
        @endisset
    </header>
    <div class="border-t border-slate-100 divide-y divide-slate-100">
        {{ $slot }}
    </div>
</section>
