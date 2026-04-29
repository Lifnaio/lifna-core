@props([
    'tone' => 'neutral',  // neutral | success | warning | danger | running | info | purple
    'size' => 'md',       // sm | md | lg
    'pulse' => null,      // null = auto (true for running), or override with bool
])
@php
    $tones = [
        'neutral' => 'bg-slate-400',
        'success' => 'bg-emerald-500',
        'warning' => 'bg-amber-500',
        'danger'  => 'bg-red-500',
        'running' => 'bg-purple-600',
        'info'    => 'bg-blue-500',
        'purple'  => 'bg-purple-600',
    ];
    $sizes = [
        'sm' => 'h-1.5 w-1.5',
        'md' => 'h-2 w-2',
        'lg' => 'h-2.5 w-2.5',
    ];
    $cls = $tones[$tone] ?? $tones['neutral'];
    $sz  = $sizes[$size] ?? $sizes['md'];
    $shouldPulse = $pulse ?? in_array($tone, ['running', 'warning'], true);
@endphp
<span {{ $attributes->merge(['class' => 'relative inline-flex flex-shrink-0 ' . $sz]) }} role="status" aria-label="{{ $tone }}">
    @if($shouldPulse)
        <span class="absolute inline-flex h-full w-full rounded-full {{ $cls }} opacity-60 animate-ping"></span>
    @endif
    <span class="relative inline-flex rounded-full {{ $sz }} {{ $cls }}"></span>
</span>
