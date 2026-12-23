@props([
    'action', // App\Models\Action — the running action
    'site', // App\Models\Site for routing
    'stateLabel' => null, // override for the big uppercase label
    'log' => true, // false where the page already shows the full log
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
            'env_var_change' => 'Applying variables',
            default => $action->operation_state,
        };
    $elapsed = $action->started_at ? abs(now()->diffInSeconds($action->started_at)) : 0;
    $elapsedLabel = $elapsed < 60 ? $elapsed . 's' : intdiv($elapsed, 60) . 'm ' . $elapsed % 60 . 's';
    $progressPct = max(0, min(100, $action->progress ?? 0));
    $actionSteps = $action->steps ?? [];
    $isComplete = in_array($action->status, ['success', 'failed', 'cancelled'], true);
    // Full class names, not interpolated colours, so the Tailwind build can find them.
    $stateToneClasses = match ($action->status) {
        'success' => 'bg-success-soft text-success-fg',
        'failed' => 'bg-danger-soft text-danger-fg',
        'cancelled' => 'bg-subtle text-fg-muted',
        default => 'bg-accent-soft text-accent-fg',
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
    $environmentName = $action->type === 'deploy' && $action->environment?->isProduction() ? 'Production' : $action->environment->name ?? 'this environment';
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
    class="rounded-card border border-line bg-surface p-5 shadow-surface" role="status" aria-live="polite" tabindex="-1">
    <div class="flex items-start justify-between gap-4">
        <div class="min-w-0">
            <div class="flex items-center gap-3">
                <div data-operation-icon class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full {{ $stateToneClasses }}">
                    <iconify-icon icon="{{ $action->status === 'success' ? 'lucide:check' : ($action->status === 'failed' ? 'lucide:x' : 'lucide:loader-2') }}"
                        class="text-xl {{ $isComplete ? '' : 'animate-spin' }}"></iconify-icon>
                </div>
                <div>
                    <p data-operation-headline class="text-base font-semibold text-fg">{{ $headline }}</p>
                    <p class="mt-1 text-sm text-fg-muted">
                        <span class="tabular-nums">Elapsed <span data-elapsed>{{ $elapsedLabel }}</span></span>
                        @if (filled(($action->metadata ?? [])['branch'] ?? null))
                            · <code class="rounded bg-subtle px-2 py-0.5 font-mono text-fg-muted">{{ $action->metadata['branch'] }}</code>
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
                <p class="mt-2 truncate text-xs text-fg-muted sm:ml-14">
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
                data-confirm="Whatever is running now is stopped." data-confirm-title="Cancel this action?" data-confirm-label="Cancel action">
                @csrf
                <x-lifna::button type="submit" variant="secondary" size="sm">Cancel</x-lifna::button>
            </form>
        @endif
        @if ($action->status === 'success' && $action->environment?->server_path)
            <a href="{{ route('environments.open', [$site->slug, $action->environment->slug]) }}" target="_blank" rel="noopener"
                class="inline-flex shrink-0 items-center gap-1 text-xs font-medium text-success-fg hover:text-success-fg">
                Open site <iconify-icon icon="lucide:external-link" class="text-sm"></iconify-icon>
            </a>
        @endif
    </div>
    <div class="mt-5 flex items-center justify-between gap-4">
        <p data-step class="min-w-0 truncate text-sm font-semibold text-fg {{ $action->message ? '' : 'hidden' }}">
            <span data-step-text>{{ $action->message }}</span>
        </p>
        <span data-progress-pct class="shrink-0 text-sm font-semibold tabular-nums text-fg-muted">{{ $progressPct }}%</span>
    </div>
    <p data-queue-note class="mt-1 text-sm text-fg-muted {{ $queueNote ? '' : 'hidden' }}">{{ $queueNote }}</p>
    <div class="relative mt-3 h-1.5 overflow-hidden rounded-full bg-subtle-active" role="progressbar" aria-label="{{ $headline }}" data-progress
        aria-valuenow="{{ $progressPct }}" aria-valuemin="0" aria-valuemax="100">
        <div data-progress-bar class="h-full bg-accent-solid transition-all duration-700 ease-out" style="width: {{ $progressPct }}%"></div>
        {{-- Indeterminate shimmer overlay (revealed via JS when progress hasn't advanced for >3s) --}}
        <div data-shimmer class="absolute inset-0 opacity-0 transition-opacity duration-300 pointer-events-none"
            style="background: linear-gradient(90deg, transparent 0%, rgb(255 255 255 / .45) 50%, transparent 100%); background-size: 30% 100%; background-repeat: no-repeat; animation: lifna-shimmer 1.6s linear infinite;">
        </div>
    </div>
    @if ($actionSteps)
        <ol data-operation-steps class="mt-5 space-y-0 border-t border-line pt-4" aria-label="Operation steps">
            @foreach ($actionSteps as $operationStep)
                @php
                    $stepStatus = $operationStep['status'] ?? 'pending';
                    $contentTone = match ($stepStatus) {
                        'success' => 'text-fg',
                        'failed' => 'text-danger-fg',
                        'warning' => 'text-warning-fg',
                        'running' => 'text-fg font-semibold',
                        default => 'text-fg-muted',
                    };
                    $iconTone = match ($stepStatus) {
                        'success' => 'border-success bg-success-solid text-success-on',
                        'failed' => 'border-danger text-danger-fg',
                        'warning' => 'border-warning text-warning-fg',
                        'running' => 'border-accent text-accent-fg',
                        default => 'border-line-control text-fg-subtle',
                    };
                @endphp
                <li data-operation-step data-step-key="{{ $operationStep['key'] }}" class="grid grid-cols-[32px_minmax(0,1fr)] items-stretch gap-3">
                    <div class="flex flex-col items-center" aria-hidden="true">
                        <span data-step-icon
                            class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full border-2 {{ $stepStatus === 'success' ? '' : 'bg-surface' }} {{ $iconTone }}">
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
                            <span class="w-px flex-1 bg-subtle-active"></span>
                        @endif
                    </div>
                    <span data-step-content
                        class="min-h-7 min-w-0 break-words pb-3 text-sm font-medium leading-6 {{ $contentTone }}">{{ $operationStep['label'] }}</span>
                </li>
            @endforeach
        </ol>
    @endif
    @if ($log)
        <details class="mt-4 border-t border-line pt-4" data-operation-log>
            <summary class="cursor-pointer text-sm font-semibold text-fg-muted hover:text-fg focus:outline-none focus:ring-2 focus:ring-accent/30">Show
                live logs</summary>
            <div class="mt-2 flex items-center justify-end gap-3">
                <a href="{{ route('actions.show', [$site->slug, $action->id]) }}" class="text-xs font-medium text-fg-muted hover:text-fg">Open full log</a>
            </div>
            <x-lifna::log-viewer id="live-log-{{ $action->id }}" :log="(string) $action->log" :source="$action->type_label" :filename="'action-' . $action->id . '.log'" state="streaming"
                max-height="max-h-48" :expandable="false" highlight="none" class="mt-2" data-log-preview data-log-id="live-log-{{ $action->id }}" />
        </details>
    @endif
</div>
