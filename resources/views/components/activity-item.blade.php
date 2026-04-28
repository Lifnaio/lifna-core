@props(['action'])
@php
    $tone = $action->tone;
    $border = match ($tone) {
        'success' => 'border-l-emerald-500',
        'failed'  => 'border-l-red-500',
        'running' => 'border-l-purple-700',
        'warning' => 'border-l-amber-500',
        default   => 'border-l-slate-300',
    };
    $bg = match ($tone) {
        'failed'  => 'bg-red-50/40',
        default   => 'bg-white',
    };
    $iconCls = match ($tone) {
        'success' => 'bg-emerald-100 text-emerald-600',
        'failed'  => 'bg-red-100 text-red-600',
        'running' => 'bg-purple-100 text-purple-700',
        'warning' => 'bg-amber-100 text-amber-700',
        default   => 'bg-slate-100 text-slate-500',
    };
    $iconClass = $action->status_icon . ($tone === 'running' ? ' animate-spin' : '');
@endphp
<div class="flex items-start gap-3 px-5 py-3 border-l-4 {{ $border }} {{ $bg }}">
    <div class="w-8 h-8 rounded-full {{ $iconCls }} flex items-center justify-center flex-shrink-0 mt-0.5">
        <iconify-icon icon="{{ $action->status_icon }}" class="text-base {{ $tone === 'running' ? 'animate-spin' : '' }}"></iconify-icon>
    </div>
    <div class="flex-1 min-w-0">
        <div class="flex items-baseline gap-2 flex-wrap">
            <p class="text-sm font-semibold text-slate-900 truncate">{{ $action->activity_title }}</p>
            <span class="text-[10px] uppercase tracking-wide text-slate-400 font-medium">{{ $action->type_label }}</span>
        </div>
        @if($action->message && $action->message !== $action->activity_title)
        <p class="text-xs text-slate-600 mt-0.5 line-clamp-2">{{ $action->message }}</p>
        @endif
        @if($tone === 'running')
        <div class="mt-2 h-1 bg-slate-100 rounded-full overflow-hidden">
            <div class="h-full bg-purple-700 transition-all" style="width: {{ max(5, $action->progress ?? 5) }}%"></div>
        </div>
        @endif
        <div class="mt-1.5 flex flex-wrap items-center gap-x-3 gap-y-0.5 text-xs text-slate-500">
            @if($action->environment)<span><iconify-icon icon="lucide:git-branch" class="text-xs align-text-bottom"></iconify-icon> {{ $action->environment->name }}</span>@endif
            @if($action->user)<span>{{ $action->user->name }}</span>@endif
            @if($action->duration_seconds !== null)<span>{{ $action->duration_seconds < 60 ? $action->duration_seconds . 's' : intdiv($action->duration_seconds, 60) . 'm ' . ($action->duration_seconds % 60) . 's' }}</span>@endif
            <span>{{ $action->created_at->diffForHumans() }}</span>
        </div>
    </div>
    <div class="flex items-center gap-1 flex-shrink-0">
        <a href="{{ route('actions.show', [$action->site->slug, $action->id]) }}"
           class="text-xs font-medium {{ $tone === 'failed' ? 'text-red-700 hover:text-red-800 border border-red-200 px-2.5 py-1 rounded-md' : 'text-slate-600 hover:text-slate-900 px-2.5 py-1' }}">
            View logs
        </a>
        @if($tone === 'failed' && in_array($action->type, ['deploy', 'sync', 'cache_clear', 'cron'], true))
        <form method="POST" action="{{ route('actions.retry', [$action->site->slug, $action->id]) }}">
            @csrf
            <button type="submit" class="text-xs font-medium text-purple-700 hover:text-purple-900 px-2.5 py-1">Retry</button>
        </form>
        @endif
    </div>
</div>
