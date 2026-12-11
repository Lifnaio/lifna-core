@props(['action', 'size' => 'h-9 w-9 text-lg'])
@php
    $iconCls = match ($action->icon_tone) {
        'blue' => 'bg-blue-100 text-blue-700 ring-1 ring-blue-200',
        'cyan' => 'bg-cyan-100 text-cyan-700 ring-1 ring-cyan-200',
        'emerald', 'success' => 'bg-emerald-100 text-emerald-700 ring-1 ring-emerald-200',
        'failed' => 'bg-red-100 text-red-600 ring-1 ring-red-200',
        'running' => 'bg-purple-100 text-purple-700 ring-1 ring-purple-200',
        'warning', 'amber' => 'bg-amber-100 text-amber-700 ring-1 ring-amber-200',
        'orange' => 'bg-orange-100 text-orange-700 ring-1 ring-orange-200',
        'purple' => 'bg-purple-100 text-purple-700 ring-1 ring-purple-200',
        'slate' => 'bg-slate-100 text-slate-700 ring-1 ring-slate-200',
        'violet' => 'bg-violet-100 text-violet-700 ring-1 ring-violet-200',
        default => 'bg-slate-100 text-slate-500',
    };
@endphp
<div {{ $attributes->merge(['class' => "flex flex-shrink-0 items-center justify-center rounded-full {$size} {$iconCls}"]) }} aria-hidden="true">
    <iconify-icon icon="{{ $action->activity_icon }}" class="{{ $action->tone === 'running' ? 'animate-spin' : '' }}"></iconify-icon>
</div>
