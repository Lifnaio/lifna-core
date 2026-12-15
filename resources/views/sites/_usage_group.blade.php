@php
    /**
     * @var string $name
     * @var string $type
     * @var string $icon
     * @var string $id
     */
@endphp
<section class="rounded-xl border border-slate-200 bg-slate-50" aria-labelledby="{{ $id }}-heading" data-usage-group="{{ $id }}">
    <header class="flex items-center gap-2 px-4 py-2.5">
        <iconify-icon icon="{{ $icon }}" class="text-base text-slate-400" aria-hidden="true"></iconify-icon>
        <h3 id="{{ $id }}-heading" class="text-sm font-semibold text-slate-900">{{ $name }}</h3>
        <span class="text-sm text-slate-500">{{ $type }}</span>
    </header>
    <div class="-mx-px rounded-xl border border-slate-200 bg-white shadow-sm shadow-slate-200/50 divide-y divide-slate-200 overflow-hidden">
        {{ $slot }}
    </div>
    @isset($footer)
        <footer class="flex flex-wrap items-center gap-x-5 gap-y-1 px-4 py-2.5 text-xs text-slate-600">
            {{ $footer }}
        </footer>
    @endisset
</section>
