@props(['action', 'size' => 'h-9 w-9 text-lg'])
@php
    $iconCls = match ($action->icon_tone) {
        'blue' => 'bg-info-soft text-info-fg ring-1 ring-info-line',
        'cyan' => 'bg-cyan-100 text-cyan-700 ring-1 ring-cyan-200',
        'emerald', 'success' => 'bg-success-soft text-success-fg ring-1 ring-success-line',
        'failed' => 'bg-danger-soft text-danger-fg ring-1 ring-danger-line',
        'running' => 'bg-accent-soft text-accent-fg ring-1 ring-accent-line',
        'warning', 'amber' => 'bg-warning-soft text-warning-fg ring-1 ring-warning-line',
        'orange' => 'bg-warning-soft text-warning-fg ring-1 ring-warning-line',
        'purple' => 'bg-accent-soft text-accent-fg ring-1 ring-accent-line',
        'slate' => 'bg-subtle text-fg-muted ring-1 ring-line',
        'violet' => 'bg-accent-soft text-accent-fg ring-1 ring-accent-line',
        default => 'bg-subtle text-fg-muted',
    };
@endphp
<div {{ $attributes->merge(['class' => "flex flex-shrink-0 items-center justify-center rounded-full {$size} {$iconCls}"]) }} aria-hidden="true">
    <iconify-icon icon="{{ $action->activity_icon }}" class="{{ $action->tone === 'running' ? 'animate-spin' : '' }}"></iconify-icon>
</div>
