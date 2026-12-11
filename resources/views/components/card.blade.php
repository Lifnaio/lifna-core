@props([
    'title' => null,
    'subtitle' => null,
    'action' => null, // optional slot — but use named slots ($action) instead
    'padding' => 'p-6',
    'tone' => 'default', // default | accent | warning | danger | success
])
@php
    $border = match ($tone) {
        'accent' => 'border-purple-200 ring-4 ring-purple-50',
        'warning' => 'border-amber-200',
        'danger' => 'border-red-200',
        'success' => 'border-emerald-200',
        default => 'border-slate-200',
    };
@endphp
<div {{ $attributes->merge(['class' => "bg-white rounded-xl border {$border} shadow-sm shadow-slate-200/50 overflow-hidden"]) }}>
    @if ($title || $subtitle || isset($actions))
        <div class="flex items-start justify-between gap-4 px-5 pt-5 {{ $slot->isEmpty() ? 'pb-5' : 'pb-3' }}">
            <div class="min-w-0">
                @if ($title)
                    <h3 class="text-base font-semibold text-slate-900">{{ $title }}</h3>
                @endif
                @if ($subtitle)
                    <p class="text-sm text-slate-500 mt-0.5">{{ $subtitle }}</p>
                @endif
            </div>
            @isset($actions)
                <div class="flex items-center gap-2 flex-shrink-0">{{ $actions }}</div>
            @endisset
        </div>
    @endif
    @if (!$slot->isEmpty())
        <div class="{{ $padding }} {{ $title || $subtitle ? 'pt-2' : '' }}">{{ $slot }}</div>
    @endif
</div>
