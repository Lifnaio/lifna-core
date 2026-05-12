<x-app-layout :title="$action->type_label">
    @if ($action->isRunning())
        <meta http-equiv="refresh" content="2">
    @endif

    <div class="max-w-4xl mx-auto space-y-6">
        <a href="{{ $action->environment ? route('environments.show', [$site->slug, $action->environment->slug]) : route('sites.show', $site->slug) }}"
            class="inline-flex items-center gap-1 text-sm text-gray-500 hover:text-gray-900">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
            </svg>
            Back to {{ $action->environment->name ?? $site->name }}
        </a>

        <div class="flex items-center gap-3 text-sm text-gray-500">
            <a href="{{ route('sites.show', $site->slug) }}" class="hover:text-gray-900">{{ $site->name }}</a>
            @if ($action->environment)
                <span>›</span>
                <a href="{{ route('environments.show', [$site->slug, $action->environment->slug]) }}"
                    class="hover:text-gray-900">{{ $action->environment->name }}</a>
            @endif
            <span>›</span>
            <span>{{ $action->type_label }} #{{ $action->id }}</span>
        </div>

        <div class="flex items-start justify-between">
            <div>
                <h1 class="text-2xl font-bold text-gray-900">{{ $action->type_label }}</h1>
                <p class="text-sm text-gray-500 mt-1">{{ $action->message }}</p>
                <p class="text-xs text-gray-400 mt-1">
                    Started {{ $action->started_at?->diffForHumans() ?? '—' }}
                    @if ($action->user)
                        by {{ $action->user->name }}
                    @endif
                    @if ($action->duration_seconds)
                        · took {{ $action->duration_seconds }}s
                    @endif
                </p>
            </div>
            <div class="flex items-center gap-3">
                <span
                    class="inline-flex items-center px-3 py-1 rounded-full text-xs font-semibold
                    {{ $action->status === 'success' ? 'bg-green-100 text-green-800' : '' }}
                    {{ $action->status === 'failed' ? 'bg-red-100 text-red-800' : '' }}
                    {{ $action->status === 'cancelled' ? 'bg-gray-200 text-gray-700' : '' }}
                    {{ in_array($action->status, ['pending', 'running']) ? 'bg-blue-100 text-blue-800' : '' }}
                ">{{ ucfirst($action->status) }}</span>
                @if ($action->isRunning())
                    <form method="POST" action="{{ route('actions.cancel', [$site->slug, $action->id]) }}"
                        onsubmit="return confirm('Cancel this action? Running operations will be stopped.')">
                        @csrf
                        <button type="submit" class="px-3 py-1 text-xs text-red-600 border border-red-300 rounded-lg hover:bg-red-50 font-medium">
                            Cancel action
                        </button>
                    </form>
                @elseif($action->status === 'failed' && in_array($action->type, ['deploy', 'sync', 'cache_clear', 'cron', 'provision']))
                    <form method="POST" action="{{ route('actions.retry', [$site->slug, $action->id]) }}">
                        @csrf
                        <button type="submit" class="px-3 py-1 text-xs text-purple-600 border border-purple-300 rounded-lg hover:bg-purple-50 font-medium">
                            Retry action
                        </button>
                    </form>
                @endif
            </div>
        </div>

        @if ($action->isRunning() && $action->progress > 0)
            <div class="bg-blue-50 border border-blue-200 rounded-xl p-5">
                <div class="flex items-baseline justify-between mb-2">
                    <p class="text-sm font-medium text-blue-900">In progress…</p>
                    <span class="text-xs font-semibold text-blue-700 tabular-nums">{{ $action->progress }}%</span>
                </div>
                <div class="h-2 w-full bg-blue-100 rounded-full overflow-hidden">
                    <div class="h-2 bg-blue-600 rounded-full transition-all duration-500 ease-out" style="width: {{ $action->progress }}%"></div>
                </div>
            </div>
        @endif

        <div class="bg-white rounded-xl border border-gray-200 p-5">
            <h2 class="text-base font-semibold text-gray-900 mb-3">Log</h2>
            @if ($action->log)
                <pre class="bg-gray-950 text-gray-100 text-xs p-4 rounded-lg overflow-x-auto max-h-[600px] whitespace-pre-wrap">{{ $action->log }}</pre>
            @else
                <p class="text-sm text-gray-500 italic">No log output.</p>
            @endif
        </div>
    </div>
</x-app-layout>
