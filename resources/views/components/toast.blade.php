@props([
    'tone' => 'success', // success | error | warning | info
    'icon' => null, // override icon
    'autoDismissMs' => 5000, // 0 = no auto-dismiss
    'dismissible' => true,
])
@php
    $tones = [
        'success' => [
            'bg' => 'bg-emerald-50',
            'border' => 'border-emerald-200',
            'text' => 'text-emerald-800',
            'btn' => 'text-emerald-600 hover:text-emerald-900',
            'icon' => 'lucide:check-circle-2',
        ],
        'error' => [
            'bg' => 'bg-red-50',
            'border' => 'border-red-200',
            'text' => 'text-red-800',
            'btn' => 'text-red-600 hover:text-red-900',
            'icon' => 'lucide:x-circle',
        ],
        'warning' => [
            'bg' => 'bg-amber-50',
            'border' => 'border-amber-200',
            'text' => 'text-amber-800',
            'btn' => 'text-amber-600 hover:text-amber-900',
            'icon' => 'lucide:alert-triangle',
        ],
        'info' => [
            'bg' => 'bg-blue-50',
            'border' => 'border-blue-200',
            'text' => 'text-blue-800',
            'btn' => 'text-blue-600 hover:text-blue-900',
            'icon' => 'lucide:info',
        ],
    ];
    $t = $tones[$tone] ?? $tones['success'];
    $useIcon = $icon ?? $t['icon'];
    $role = $tone === 'error' ? 'alert' : 'status';
@endphp
<div data-toast data-auto-dismiss="{{ $autoDismissMs }}" role="{{ $role }}"
    {{ $attributes->merge(['class' => "flex items-start gap-3 p-4 {$t['bg']} border {$t['border']} rounded-xl {$t['text']} text-sm shadow-sm"]) }}>
    <iconify-icon icon="{{ $useIcon }}" class="text-lg flex-shrink-0 mt-0.5"></iconify-icon>
    <div class="flex-1 min-w-0">{{ $slot }}</div>
    @if ($dismissible)
        <button type="button" onclick="this.closest('[data-toast]').remove()" class="{{ $t['btn'] }} flex-shrink-0" aria-label="Dismiss">
            <iconify-icon icon="lucide:x"></iconify-icon>
        </button>
    @endif
</div>
