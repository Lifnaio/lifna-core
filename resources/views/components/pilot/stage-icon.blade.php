@props(['status'])
@php
    $styles = [
        'done' => ['icon' => 'lucide:circle-check', 'class' => 'text-emerald-600'],
        'current' => ['icon' => 'lucide:loader-circle', 'class' => 'text-purple-600 animate-spin'],
        'stopped' => ['icon' => 'lucide:circle-alert', 'class' => 'text-amber-600'],
        'pending' => ['icon' => 'lucide:circle', 'class' => 'text-slate-300'],
    ];
    $style = $styles[$status] ?? $styles['pending'];
@endphp
<iconify-icon {{ $attributes->merge(['class' => $style['class']]) }} icon="{{ $style['icon'] }}"></iconify-icon>
