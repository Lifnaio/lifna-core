@props(['href', 'active' => false, 'icon' => null, 'label' => null])
<a href="{{ $href }}" @if ($active) aria-current="true" @endif @if ($label) title="{{ $label }}" @endif
    {{ $attributes->class([
        'inline-flex h-9 min-w-9 items-center justify-center gap-1.5 rounded-[5px] px-2 text-sm focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-accent sm:h-[26px] sm:min-w-[30px]',
        'bg-surface font-medium text-fg shadow-surface' => $active,
        'text-fg-muted hover:text-fg' => !$active,
    ]) }}>
    @if ($icon)
        <iconify-icon icon="{{ $icon }}" class="text-base" aria-hidden="true"></iconify-icon>
    @endif
    @if ($label)
        <span class="sr-only">{{ $label }}</span>
    @endif
    {{ $slot }}
</a>
