@props(['status'])
@php
    $styles = [
        'done' => ['icon' => 'lucide:circle-check', 'class' => 'text-success-fg'],
        'current' => ['icon' => 'lucide:loader-circle', 'class' => 'text-accent-fg animate-spin'],
        'stopped' => ['icon' => 'lucide:circle-alert', 'class' => 'text-warning-fg'],
        'pending' => ['icon' => 'lucide:circle', 'class' => 'text-slate-300'],
    ];
    $style = $styles[$status] ?? $styles['pending'];
@endphp
<iconify-icon {{ $attributes->merge(['class' => $style['class']]) }} icon="{{ $style['icon'] }}"></iconify-icon>
