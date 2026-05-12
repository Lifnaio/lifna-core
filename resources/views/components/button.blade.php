@props([
    'variant' => 'primary', // primary | secondary | ghost | danger | warning
    'size' => 'md', // sm | md | lg
    'icon' => null, // iconify name
    'iconRight' => null,
    'href' => null, // when set, renders as <a> not <button>
    'loading' => false,
    'type' => 'submit',
])
@php
    $base =
        'inline-flex items-center justify-center gap-1.5 font-semibold rounded-2xl transition-all disabled:opacity-50 disabled:cursor-not-allowed focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-700';
    $sizes = [
        'sm' => 'px-3 py-1.5 text-xs',
        'md' => 'px-4 py-2 text-sm',
        'lg' => 'px-5 py-2.5 text-sm',
    ];
    $variants = [
        'primary' => 'bg-purple-700 text-white hover:bg-purple-800 shadow-sm shadow-purple-900/15',
        'secondary' => 'bg-white text-slate-700 border border-slate-200 hover:bg-slate-50 shadow-sm',
        'ghost' => 'text-slate-600 hover:text-slate-900 hover:bg-slate-100',
        'danger' => 'bg-red-600 text-white hover:bg-red-700 shadow-sm',
        'warning' => 'bg-amber-600 text-white hover:bg-amber-700 shadow-sm',
    ];
    $classes = trim($base . ' ' . $sizes[$size] . ' ' . $variants[$variant]);
@endphp
@if ($href)
    <a href="{{ $href }}" {{ $attributes->merge(['class' => $classes]) }}>
        @if ($icon)
            <iconify-icon icon="{{ $icon }}" class="text-base"></iconify-icon>
        @endif
        {{ $slot }}
        @if ($iconRight)
            <iconify-icon icon="{{ $iconRight }}" class="text-base"></iconify-icon>
        @endif
    </a>
@else
    <button type="{{ $type }}" {{ $attributes->merge(['class' => $classes . ($loading ? ' relative' : '')]) }}
        @if ($loading) disabled @endif>
        @if ($loading)
            {{-- inline spinner; replace icon when loading so width doesn't jump --}}
            <iconify-icon icon="lucide:loader-2" class="text-base animate-spin"></iconify-icon>
        @elseif($icon)
            <iconify-icon icon="{{ $icon }}" class="text-base"></iconify-icon>
        @endif
        {{ $slot }}
        @if ($iconRight && !$loading)
            <iconify-icon icon="{{ $iconRight }}" class="text-base"></iconify-icon>
        @endif
    </button>
@endif
