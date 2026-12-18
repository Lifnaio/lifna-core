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
    $actionSteps = $action->steps ?? [];
    $isComplete = in_array($action->status, ['success', 'failed', 'cancelled'], true);
    // Full class names, not interpolated colours, so the Tailwind build can find them.
    $stateToneClasses = match ($action->status) {
        'success' => 'bg-emerald-100 text-emerald-700',
        'failed' => 'bg-red-100 text-red-700',
        'cancelled' => 'bg-slate-100 text-slate-700',
        default => 'bg-purple-100 text-purple-700',
    };
    $stateLabel = match ($action->status) {
        'pending' => 'Queued',
        'success' => 'Completed',
        'failed' => 'Failed',
        'cancelled' => 'Cancelled',
        default => $action->operation_state,
    };
    $queueNote = app(\App\Services\QueueBacklog::class)->note($action);
    $trigger = ($action->metadata ?? [])['trigger'] ?? null;
    $environmentName = $action->environment?->name ?? 'this environment';
    $headline =
        $action->type === 'provision'
            ? match ($action->status) {
                'success' => $site->name . ' is ready',
                'failed' => 'Setting up ' . $site->name . ' failed',
                'cancelled' => 'Setting up ' . $site->name . ' cancelled',
                'pending' => 'Setting up ' . $site->name . ' is queued',
                default => 'Setting up ' . $site->name,
            }
            : ($action->type === 'restart'
                ? match ($action->status) {
                    'success' => 'Restarted ' . $environmentName,
                    'failed' => 'Restarting ' . $environmentName . ' failed',
                    'cancelled' => 'Restarting ' . $environmentName . ' cancelled',
                    'pending' => 'Restarting ' . $environmentName . ' is queued',
                    default => 'Restarting ' . $environmentName,
                }
                : match ($action->status) {
                    'success' => 'Deployed to ' . $environmentName,
                    'failed' => 'Deployment to ' . $environmentName . ' failed',
                    'cancelled' => 'Deployment to ' . $environmentName . ' cancelled',
                    'pending' => 'Deployment to ' . $environmentName . ' queued',
                    default => $action->type === 'sync' ? 'Syncing ' . $environmentName : 'Deploying to ' . $environmentName,
                });
@endphp
<div data-live-action data-poll-url="{{ route('actions.json', [$site->slug, $action->id]) }}" data-action-id="{{ $action->id }}"
    class="rounded-xl border border-slate-200 bg-white p-5 shadow-md shadow-slate-200/70 sm:p-6" role="status" aria-live="polite" tabindex="-1">
    <div class="flex items-start justify-between gap-4">
        <div class="min-w-0">
            <div class="flex items-center gap-3">
                <div data-operation-icon class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full {{ $stateToneClasses }} sm:h-11 sm:w-11">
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
        @if ($action->isRunning())
            <form method="POST" action="{{ route('actions.cancel', [$site->slug, $action->id]) }}" class="shrink-0"
                onsubmit="return confirm('Cancel this action? Running operations will be stopped.')">
                @csrf
                <button type="submit" class="rounded-lg border border-red-300 px-3 py-1 text-xs font-medium text-red-600 hover:bg-red-50">Cancel</button>
            </form>
        @endif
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
    <p data-queue-note class="mt-1 text-sm text-slate-600 {{ $queueNote ? '' : 'hidden' }}">{{ $queueNote }}</p>
    <div class="relative mt-3 h-2 overflow-hidden rounded-full bg-purple-100" role="progressbar" aria-valuenow="{{ $progressPct }}" aria-valuemin="0"
        aria-valuemax="100">
        <div data-progress-bar class="h-full bg-purple-600 transition-all duration-700 ease-out" style="width: {{ $progressPct }}%"></div>
        {{-- Indeterminate shimmer overlay (revealed via JS when progress hasn't advanced for >3s) --}}
        <div data-shimmer class="absolute inset-0 opacity-0 transition-opacity duration-300 pointer-events-none"
            style="background: linear-gradient(90deg, transparent 0%, rgba(168,85,247,.6) 50%, transparent 100%); background-size: 30% 100%; background-repeat: no-repeat; animation: lifna-shimmer 1.6s linear infinite;">
        </div>
    </div>
    @if ($actionSteps)
        <ol data-operation-steps class="mt-5 space-y-0 border-t border-slate-200 pt-4" aria-label="Operation steps">
            @foreach ($actionSteps as $operationStep)
                @php
                    $stepStatus = $operationStep['status'] ?? 'pending';
                    $contentTone = match ($stepStatus) {
                        'success' => 'text-slate-900',
                        'failed' => 'text-red-800',
                        'warning' => 'text-amber-800',
                        'running' => 'rounded-md bg-purple-50 px-3 text-purple-950 font-semibold',
                        default => 'text-slate-600',
                    };
                    $iconTone = match ($stepStatus) {
                        'success' => 'border-emerald-500 bg-emerald-500 text-white',
                        'failed' => 'border-red-600 text-red-600',
                        'warning' => 'border-amber-600 text-amber-600',
                        'running' => 'border-purple-600 text-purple-700',
                        default => 'border-slate-300 text-slate-400',
                    };
                @endphp
                <li data-operation-step data-step-key="{{ $operationStep['key'] }}" class="grid grid-cols-[32px_minmax(0,1fr)] items-stretch gap-3">
                    <div class="flex flex-col items-center" aria-hidden="true">
                        <span data-step-icon
                            class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full border-2 {{ $stepStatus === 'success' ? '' : 'bg-white' }} {{ $iconTone }}">
                            @if ($stepStatus === 'success')
                                <iconify-icon icon="lucide:check" class="text-sm"></iconify-icon>
                            @elseif ($stepStatus === 'failed')
                                <iconify-icon icon="lucide:x" class="text-sm"></iconify-icon>
                            @elseif ($stepStatus === 'warning')
                                <iconify-icon icon="lucide:triangle-alert" class="text-sm"></iconify-icon>
                            @elseif ($stepStatus === 'running')
                                <iconify-icon icon="lucide:loader-2" class="text-sm animate-spin"></iconify-icon>
                            @else
                                <span class="h-1.5 w-1.5 rounded-full bg-current opacity-40"></span>
                            @endif
                        </span>
                        @if (!$loop->last)
                            <span class="w-px flex-1 bg-slate-200"></span>
                        @endif
                    </div>
                    <span data-step-content
                        class="min-h-7 min-w-0 break-words pb-3 text-sm font-medium leading-6 {{ $contentTone }}">{{ $operationStep['label'] }}</span>
                </li>
            @endforeach
        </ol>
    @endif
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
