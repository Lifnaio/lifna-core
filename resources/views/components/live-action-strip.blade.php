@props([
    'action', // App\Models\Action — the running action
    'site', // App\Models\Site for routing
    'log' => true, // false where the page already shows the full log
    'steps' => true, // false where the page shows the steps itself
])
@php
    if (!$action) {
        return;
    }
    $elapsed = $action->started_at ? abs(now()->diffInSeconds($action->started_at)) : 0;
    $elapsedLabel = $elapsed < 60 ? $elapsed . 's' : intdiv($elapsed, 60) . 'm ' . $elapsed % 60 . 's';
    $progressPct = max(0, min(100, $action->progress ?? 0));
    $isComplete = in_array($action->status, ['success', 'failed', 'cancelled'], true);
    [$tone, $stateLabel] = match ($action->status) {
        'pending' => ['neutral', 'Queued'],
        'success' => ['success', 'Completed'],
        'failed' => ['danger', 'Failed'],
        'cancelled' => ['neutral', 'Cancelled'],
        default => ['info', 'In progress'],
    };
    $queueNote = app(\App\Services\QueueBacklog::class)->note($action);
    $meta = $action->metadata ?? [];
    $trigger = $meta['trigger'] ?? null;
    $who = $action->user?->name;
    $startedBy = match (true) {
        $who !== null => 'Started by ' . $who,
        $trigger === 'auto' => 'Started by a push',
        filled($trigger) => ucfirst(str_replace('_', ' ', $trigger)),
        default => null,
    };
    $commitSubject = filled($meta['commit_message'] ?? null) ? str($meta['commit_message'])->before("\n")->limit(80) : null;
    $showSteps = $steps && filled($action->steps);
    $environmentName = $action->type === 'deploy' && $action->environment?->isProduction() ? 'Production' : $action->environment->name ?? 'this environment';
    // An environment added later is its own setup, not the site's.
    $setupName = $action->environment->name ?? $site->name;
    $headline =
        $action->type === 'provision'
            ? match ($action->status) {
                'success' => $setupName . ' is ready',
                'failed' => 'Setting up ' . $setupName . ' failed',
                'cancelled' => 'Setting up ' . $setupName . ' cancelled',
                'pending' => 'Setting up ' . $setupName . ' is queued',
                default => 'Setting up ' . $setupName,
            }
            : ($action->type === 'console_command'
                ? 'Running a command on ' . $environmentName
                : (in_array($action->type, ['restart', 'env_var_change'], true)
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
                    }));
@endphp
<x-lifna::card data-live-action data-poll-url="{{ route('actions.json', [$site->slug, $action->id]) }}" data-action-id="{{ $action->id }}" tabindex="-1">
    <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-3">
        <div class="min-w-0 flex-1">
            <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                <h2 data-operation-headline class="text-sm font-semibold text-fg">{{ $headline }}</h2>
                <x-lifna::badge :tone="$tone" :pulse="$tone === 'info'">{{ $stateLabel }}</x-lifna::badge>
            </div>
            <p class="mt-1 flex flex-wrap gap-x-3 gap-y-1 text-sm text-fg-muted">
                {{-- A page that shows the steps itself also names the commit, branch and person in its header. --}}
                @if ($steps)
                    @if (filled($meta['commit_hash'] ?? null))
                        <span class="min-w-0"><span class="font-mono text-xs">{{ substr($meta['commit_hash'], 0, 7) }}</span> {{ $commitSubject }}</span>
                    @elseif ($commitSubject)
                        <span class="min-w-0">{{ $commitSubject }}</span>
                    @endif
                    @if (filled($meta['branch'] ?? null))
                        <span>branch <span class="font-mono text-xs">{{ $meta['branch'] }}</span></span>
                    @endif
                    @if ($startedBy)
                        <span>{{ $startedBy }}</span>
                    @endif
                @endif
                <span class="tabular-nums"><span class="sr-only">Elapsed </span><span data-elapsed>{{ $elapsedLabel }}</span></span>
            </p>
        </div>
        @if ($action->isRunning())
            <form method="POST" action="{{ route('actions.cancel', [$site->slug, $action->id]) }}" class="shrink-0"
                data-confirm="Whatever is running now is stopped." data-confirm-title="Cancel this action?" data-confirm-label="Cancel action">
                @csrf
                <x-lifna::button type="submit" variant="secondary" size="sm">Cancel</x-lifna::button>
            </form>
        @endif
        @if ($action->status === 'success' && $action->environment?->server_path)
            <x-lifna::button variant="secondary" size="sm" icon="lucide:external-link" :href="route('environments.open', [$site->slug, $action->environment->slug])" target="_blank" rel="noopener">Open
                site</x-lifna::button>
        @endif
    </div>

    {{-- Only this part is announced: the timer and the log change too often to be read out. --}}
    <div class="mt-4" role="status">
        @if ($isComplete)
            @if ($action->message)
                <p class="text-sm {{ $action->status === 'failed' ? 'text-danger-fg' : 'text-fg-muted' }}">{{ $action->message }}</p>
            @endif
        @else
            <x-lifna::progress :label="$action->message ?: $stateLabel" :value="$progressPct" data-progress />
        @endif
        <p data-queue-note class="mt-2 text-sm text-fg-muted {{ $queueNote ? '' : 'hidden' }}">{{ $queueNote }}</p>
    </div>

    @if ($showSteps || $log)
        <div @class([
            'mt-5 grid gap-6 border-t border-line pt-5',
            'lg:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]' => $showSteps && $log,
        ])>
            @if ($showSteps)
                @include('components.partials.action-steps')
            @endif
            @if ($log)
                <div class="min-w-0" data-operation-log>
                    <x-lifna::log-viewer id="live-log-{{ $action->id }}" :log="(string) $action->log" :source="$action->type_label" :filename="'action-' . $action->id . '.log'" :state="$isComplete ? null : 'streaming'"
                        max-height="max-h-64" :expandable="false" highlight="none" data-log-preview data-log-id="live-log-{{ $action->id }}" />
                    <p class="mt-2 text-xs"><x-lifna::link :subtle="true" :href="route('actions.show', [$site->slug, $action->id])">Open full log</x-lifna::link></p>
                </div>
            @endif
        </div>
    @endif
</x-lifna::card>
