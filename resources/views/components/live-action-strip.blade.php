@props([
    'action', // App\Models\Action — the running action
    'site', // App\Models\Site for routing
    'stateLabel' => null, // override for the big uppercase label
])
@php
    if (!$action) {
        return;
    }
    $stateLabel =
        $stateLabel ??
        match ($action->type) {
            'deploy' => 'Deploying',
            'sync' => 'Syncing',
            'backup' => 'Backing up',
            'restore' => 'Restoring',
            'cron' => 'Running cron',
            'cache_clear' => 'Clearing cache',
            'sanitize' => 'Sanitising database',
            'provision' => 'Provisioning',
            'restart' => 'Restarting',
            'env_var_change' => 'Applying env vars',
            default => $action->operation_state,
        };
    $elapsed = $action->started_at ? abs(now()->diffInSeconds($action->started_at)) : 0;
    $elapsedLabel = $elapsed < 60 ? $elapsed . 's' : intdiv($elapsed, 60) . 'm ' . $elapsed % 60 . 's';
    $progressPct = max(0, min(100, $action->progress ?? 0));
    $isComplete = in_array($action->status, ['success', 'failed', 'cancelled'], true);
    $stateTone = match ($action->status) {
        'success' => 'emerald',
        'failed' => 'red',
        'cancelled' => 'slate',
        default => 'purple',
    };
    $stateLabel = match ($action->status) {
        'pending' => 'Queued',
        'success' => 'Completed',
        'failed' => 'Failed',
        'cancelled' => 'Cancelled',
        default => $action->operation_state,
    };
    $trigger = ($action->metadata ?? [])['trigger'] ?? null;
    $environmentName = $action->environment?->name ?? 'this environment';
    $headline = match ($action->status) {
        'success' => 'Deployed to ' . $environmentName,
        'failed' => 'Deployment to ' . $environmentName . ' failed',
        'cancelled' => 'Deployment to ' . $environmentName . ' cancelled',
        'pending' => 'Deployment to ' . $environmentName . ' queued',
        default => 'Deploying to ' . $environmentName,
    };
@endphp
<div data-live-action data-poll-url="{{ route('actions.json', [$site->slug, $action->id]) }}" data-action-id="{{ $action->id }}"
    class="rounded-xl border border-slate-200 bg-white p-5 shadow-md shadow-slate-200/70 sm:p-6" role="status" aria-live="polite" tabindex="-1">
    <div class="flex items-start justify-between gap-4">
        <div class="min-w-0">
            <div class="flex items-center gap-3">
                <div data-operation-icon
                    class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-{{ $stateTone }}-100 text-{{ $stateTone }}-700 sm:h-11 sm:w-11">
                    <iconify-icon icon="{{ $action->status === 'success' ? 'lucide:check' : ($action->status === 'failed' ? 'lucide:x' : 'lucide:loader-2') }}"
                        class="text-xl {{ $isComplete ? '' : 'animate-spin' }}"></iconify-icon>
                </div>
                <div>
                    <p data-operation-headline class="text-lg font-semibold tracking-tight text-slate-950">{{ $headline }}</p>
                    <p class="mt-1 text-sm text-slate-600">
                        <span class="tabular-nums">Elapsed <span data-elapsed>{{ $elapsedLabel }}</span></span>
                        @if (filled(($action->metadata ?? [])['branch'] ?? null))
                            · <code class="rounded bg-slate-100 px-2 py-0.5 font-mono text-slate-700">{{ $action->metadata['branch'] }}</code>
                        @endif
                        @if (filled($trigger))
                            · {{ ucfirst(str_replace('_', ' ', $trigger)) }}
                        @endif
                        @if ($action->user)
                            · {{ $action->user->name }}
                        @endif
                    </p>
                </div>
            </div>
            @if (filled($action->metadata['commit_hash'] ?? null) || filled($action->metadata['commit_message'] ?? null))
                <p class="mt-2 truncate text-xs text-slate-500 sm:ml-14">
                    @if (filled($action->metadata['commit_hash'] ?? null))
                        <code>{{ str($action->metadata['commit_hash'])->limit(8, '') }}</code>
                    @endif
                    @if (filled($action->metadata['commit_message'] ?? null))
                        · {{ $action->metadata['commit_message'] }}
                    @endif
                </p>
            @endif
        </div>
        @if ($action->status === 'success' && $action->environment?->server_path)
            <a href="{{ route('environments.open', [$site->slug, $action->environment->slug]) }}" target="_blank" rel="noopener"
                class="inline-flex shrink-0 items-center gap-1 text-xs font-medium text-emerald-700 hover:text-emerald-900">
                Open site <iconify-icon icon="lucide:external-link" class="text-sm"></iconify-icon>
            </a>
        @endif
    </div>
    <div class="mt-5 flex items-center justify-between gap-4">
        <p data-step class="min-w-0 truncate text-sm font-semibold text-slate-900 {{ $action->message ? '' : 'hidden' }}">
            <span data-step-text>{{ $action->message }}</span>
        </p>
        <span data-progress-pct class="shrink-0 text-sm font-semibold tabular-nums text-slate-700">{{ $progressPct }}%</span>
    </div>
    <div class="relative mt-3 h-2 overflow-hidden rounded-full bg-purple-100" role="progressbar" aria-valuenow="{{ $progressPct }}" aria-valuemin="0"
        aria-valuemax="100">
        <div data-progress-bar class="h-full bg-purple-600 transition-all duration-700 ease-out" style="width: {{ $progressPct }}%"></div>
        {{-- Indeterminate shimmer overlay (revealed via JS when progress hasn't advanced for >3s) --}}
        <div data-shimmer class="absolute inset-0 opacity-0 transition-opacity duration-300 pointer-events-none"
            style="background: linear-gradient(90deg, transparent 0%, rgba(168,85,247,.6) 50%, transparent 100%); background-size: 30% 100%; background-repeat: no-repeat; animation: lifna-shimmer 1.6s linear infinite;">
        </div>
    </div>
    <details class="mt-4 border-t border-slate-200 pt-4" data-operation-log>
        <summary class="cursor-pointer text-sm font-semibold text-slate-700 hover:text-slate-950 focus:outline-none focus:ring-2 focus:ring-purple-500/30">Show
            live logs</summary>
        <div class="mt-2 flex items-center justify-end gap-3">
            <a href="{{ route('actions.show', [$site->slug, $action->id]) }}" class="text-xs font-medium text-slate-600 hover:text-slate-900">Open full log</a>
            <button type="button" data-copy-log class="text-xs font-medium text-slate-600 hover:text-slate-900">Copy logs</button>
        </div>
        <pre data-log-preview class="mt-2 max-h-48 overflow-auto rounded-lg bg-slate-950 p-3 text-[11px] leading-5 text-slate-100 whitespace-pre-wrap">{{ $action->log }}</pre>
    </details>
</div>
