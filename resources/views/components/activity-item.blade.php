@props(['action'])
@php
    $tone = $action->tone;
    $border = match ($tone) {
        'success' => 'border-l-emerald-500',
        'failed'  => 'border-l-red-500',
        'running' => 'border-l-purple-600',
        'warning' => 'border-l-amber-500',
        default   => 'border-l-slate-200',
    };
    $bg = match ($tone) {
        'failed'  => 'bg-red-50/60',
        'running' => 'bg-purple-50/40',
        default   => 'bg-white',
    };
    $iconCls = match ($tone) {
        'success' => 'bg-emerald-100 text-emerald-600',
        'failed'  => 'bg-red-100 text-red-600',
        'running' => 'bg-purple-100 text-purple-700',
        'warning' => 'bg-amber-100 text-amber-700',
        default   => 'bg-slate-100 text-slate-500',
    };
    $titleCls = $tone === 'failed' ? 'text-red-900' : 'text-slate-900';
    $stepText = $tone === 'running' && $action->message ? $action->message : null;
    $bodyText = ! $stepText && $action->message && $action->message !== $action->activity_title ? $action->message : null;
@endphp
<div class="flex items-start gap-3 px-5 py-3.5 border-l-[3px] {{ $border }} {{ $bg }}">
    <div class="w-9 h-9 rounded-full {{ $iconCls }} flex items-center justify-center flex-shrink-0 mt-0.5" aria-hidden="true">
        <iconify-icon icon="{{ $action->status_icon }}" class="text-lg {{ $tone === 'running' ? 'animate-spin' : '' }}"></iconify-icon>
    </div>
    <div class="flex-1 min-w-0">
        <div class="flex items-center gap-2 flex-wrap">
            <p class="text-sm font-semibold {{ $titleCls }} truncate">{{ $action->activity_title }}</p>
            <x-badge tone="neutral">{{ $action->type_label }}</x-badge>
        </div>
        @if($stepText)
        <p class="text-xs text-purple-800 mt-1 font-medium flex items-center gap-1">
            <iconify-icon icon="lucide:chevron-right" class="text-xs"></iconify-icon>
            {{ $stepText }}
        </p>
        @elseif($bodyText)
        <p class="text-xs text-slate-600 mt-0.5 line-clamp-2">{{ $bodyText }}</p>
        @endif
        @if($tone === 'running')
        <div class="mt-2 h-1 bg-purple-100 rounded-full overflow-hidden" role="progressbar" aria-valuenow="{{ $action->progress ?? 5 }}" aria-valuemin="0" aria-valuemax="100">
            <div class="h-full bg-purple-600 transition-all duration-500" style="width: {{ max(5, $action->progress ?? 5) }}%"></div>
        </div>
        @endif
        <div class="mt-1.5 flex flex-wrap items-center gap-x-3 gap-y-0.5 text-xs text-slate-500">
            @if($action->environment)
                <span class="inline-flex items-center gap-1"><iconify-icon icon="lucide:git-branch" class="text-xs"></iconify-icon>{{ $action->environment->name }}</span>
            @endif
            @if($action->user)<span class="inline-flex items-center gap-1"><iconify-icon icon="lucide:user" class="text-xs"></iconify-icon>{{ $action->user->name }}</span>@endif
            @if($action->duration_seconds !== null)
                <span class="inline-flex items-center gap-1"><iconify-icon icon="lucide:timer" class="text-xs"></iconify-icon>{{ $action->duration_seconds < 60 ? $action->duration_seconds . 's' : intdiv($action->duration_seconds, 60) . 'm ' . ($action->duration_seconds % 60) . 's' }}</span>
            @endif
            <span title="{{ $action->created_at->toDayDateTimeString() }}">{{ $action->created_at->diffForHumans() }}</span>
        </div>
    </div>
    <div class="flex items-center gap-1 flex-shrink-0">
        <a href="{{ route('actions.show', [$action->site->slug, $action->id]) }}"
           class="text-xs font-medium {{ $tone === 'failed' ? 'text-red-700 hover:text-red-800 border border-red-200 hover:border-red-300 px-2.5 py-1 rounded-md focus:outline-none focus:ring-2 focus:ring-red-500/30' : 'text-slate-600 hover:text-slate-900 px-2.5 py-1 focus:outline-none focus:ring-2 focus:ring-purple-500/30 rounded-md' }}">
            View logs
        </a>
        @if($tone === 'failed' && in_array($action->type, ['deploy', 'sync', 'cache_clear', 'cron'], true))
        <form method="POST" action="{{ route('actions.retry', [$action->site->slug, $action->id]) }}">
            @csrf
            <button type="submit" class="inline-flex items-center gap-1 text-xs font-medium text-purple-700 hover:text-purple-900 px-2.5 py-1 rounded-md focus:outline-none focus:ring-2 focus:ring-purple-500/30">
                <iconify-icon icon="lucide:rotate-cw" class="text-xs"></iconify-icon> Retry
            </button>
        </form>
        @endif
    </div>
</div>
