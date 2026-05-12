@props([
    'align' => 'between', // between | start | end
    'wrap' => true,
])
@php
    $justify = match ($align) {
        'start' => 'justify-start',
        'end' => 'justify-end',
        default => 'justify-between',
    };
    $wrapCls = $wrap ? 'flex-wrap' : '';
@endphp
{{--
    Slots:
      - $primary    : single primary CTA (purple solid). Renders large, on the right of its row.
      - $secondary  : 1-2 secondary actions (outline). Render alongside primary.
      - $tertiary   : remaining low-priority actions. Render on a second row as a smaller button group.
                      If no $tertiary slot is provided, only the main row is shown.
--}}
<div {{ $attributes->merge(['class' => 'space-y-3']) }}>
    @if (isset($primary) || isset($secondary))
        <div class="flex {{ $wrapCls }} items-center {{ $justify }} gap-2">
            @isset($secondary)
                <div class="flex {{ $wrapCls }} items-center gap-2">{{ $secondary }}</div>
            @endisset
            @isset($primary)
                <div class="flex items-center gap-2 ml-auto">{{ $primary }}</div>
            @endisset
        </div>
    @endif

    @isset($tertiary)
        <div class="flex {{ $wrapCls }} items-center gap-2 pt-3 border-t border-slate-100">
            <span class="text-[11px] uppercase tracking-wider text-slate-400 font-semibold mr-1">More</span>
            {{ $tertiary }}
        </div>
    @endisset

    @if (!isset($primary) && !isset($secondary) && !isset($tertiary))
        {{-- Fallback: render whatever was passed in the default slot as a single row --}}
        <div class="flex {{ $wrapCls }} items-center {{ $justify }} gap-2">{{ $slot }}</div>
    @endif
</div>
