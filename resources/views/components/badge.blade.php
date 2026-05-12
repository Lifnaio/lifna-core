@props([
    'tone' => 'neutral', // neutral | success | warning | danger | info | purple
    'icon' => null,
    'pulse' => false,
])
@php
    $tones = [
        'neutral' => 'bg-slate-100 text-slate-700',
        'success' => 'bg-emerald-100 text-emerald-800',
        'warning' => 'bg-amber-100 text-amber-800',
        'danger' => 'bg-red-100 text-red-800',
        'info' => 'bg-cyan-100 text-cyan-800',
        'purple' => 'bg-purple-100 text-purple-800',
    ];
    $cls = $tones[$tone] ?? $tones['neutral'];
@endphp
<span {{ $attributes->merge(['class' => "inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-xs font-medium {$cls}"]) }}>
    @if ($pulse)
        <span class="relative flex h-1.5 w-1.5"><span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-current opacity-60"></span><span
                class="relative inline-flex rounded-full h-1.5 w-1.5 bg-current"></span></span>
    @endif
    @if ($icon)
        <iconify-icon icon="{{ $icon }}" class="text-sm"></iconify-icon>
    @endif
    {{ $slot }}
</span>
