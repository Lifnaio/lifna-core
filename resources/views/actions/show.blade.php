@php
    $statusTone = match ($action->status) {
        'success' => 'success',
        'failed' => 'danger',
        'cancelled' => 'neutral',
        default => 'info',
    };
    $crumbs = array_values(
        array_filter([
            ['label' => 'Sites', 'url' => route('sites.index')],
            ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
            $action->environment
                ? ['label' => $action->environment->label(), 'url' => route('environments.show', [$site->slug, $action->environment->slug])]
                : ['label' => 'Activity', 'url' => route('actions.index', $site->slug)],
            ['label' => $action->type_label . ' #' . $action->id],
        ]),
    );
    $logState = $action->isRunning() ? 'streaming' : ($action->log ? null : 'empty');
    $canRetry =
        $action->status === 'failed' &&
        in_array($action->type, ['deploy', 'sync', 'cache_clear', 'cron', 'provision'], true) &&
        Gate::allows($action->type === 'deploy' ? 'deploy' : 'update', $site);
@endphp
<x-app-layout :title="$action->type_label" :currentSite="$site">
    <div class="space-y-6" data-action-detail data-poll-url="{{ route('actions.json', [$site->slug, $action->id]) }}">
        <x-lifna::page-header :title="$action->type_label" :breadcrumbs="$crumbs">
            <x-slot:meta>
                <x-lifna::badge :tone="$statusTone" data-action-status>{{ ucfirst($action->status) }}</x-lifna::badge>
                <span>Started {{ $action->started_at?->diffForHumans() ?? 'not yet' }}{{ $action->user ? ' by ' . $action->user->name : '' }}</span>
                @if ($action->duration_seconds)
                    <span>Took {{ $action->duration_seconds }}s</span>
                @endif
            </x-slot:meta>
            <x-slot:actions>
                @if ($action->isRunning() && Gate::allows('update', $site))
                    <form method="POST" action="{{ route('actions.cancel', [$site->slug, $action->id]) }}" data-confirm="Whatever is running now is stopped."
                        data-confirm-title="Cancel this action?" data-confirm-label="Cancel action">
                        @csrf
                        <x-lifna::button type="submit" variant="secondary">Cancel action</x-lifna::button>
                    </form>
                @elseif ($canRetry)
                    <form method="POST" action="{{ route('actions.retry', [$site->slug, $action->id]) }}">
                        @csrf
                        <x-lifna::button type="submit" variant="secondary" icon="lucide:rotate-cw">Retry action</x-lifna::button>
                    </form>
                @endif
            </x-slot:actions>
        </x-lifna::page-header>

        <p class="text-sm text-fg-muted" data-action-message>{{ $action->message }}</p>

        @if ($action->isRunning() && $action->progress > 0)
            <div class="rounded-card border border-line bg-surface p-4" data-action-progress>
                <div class="mb-2 flex items-baseline justify-between text-sm">
                    <p class="font-medium text-fg">In progress</p>
                    <span class="font-mono text-xs text-fg-muted" data-action-progress-pct>{{ $action->progress }}%</span>
                </div>
                <div class="h-1.5 w-full overflow-hidden rounded-full bg-subtle" role="progressbar" aria-label="Progress" aria-valuemin="0" aria-valuemax="100"
                    aria-valuenow="{{ $action->progress }}">
                    <div class="h-full rounded-full bg-accent-solid transition-all duration-500 ease-out motion-reduce:transition-none" data-action-progress-bar
                        style="width: {{ $action->progress }}%"></div>
                </div>
            </div>
        @endif

        <section aria-labelledby="technical-log-h">
            <h2 id="technical-log-h" class="text-sm font-semibold text-fg">Technical log</h2>
            <p class="mb-3 text-xs text-fg-muted">Full command output for diagnosing this {{ strtolower($action->type_label) }}.</p>
            <x-lifna::log-viewer id="action-log" :log="(string) $action->log" :source="$action->type_label . ' #' . $action->id" :filename="'action-' . $action->id . '.log'" :state="$logState" empty-message="No log output."
                :highlight="$action->status === 'failed' ? 'first-error' : 'none'" data-action-log />
        </section>
    </div>

    @if ($action->isRunning())
        <script>
            (function() {
                const detail = document.querySelector('[data-action-detail]');
                if (!detail) return;

                const pollUrl = detail.dataset.pollUrl;
                const messageEl = detail.querySelector('[data-action-message]');
                let shownLog = @json((string) $action->log);
                const progressWrap = detail.querySelector('[data-action-progress]');
                const progressBar = detail.querySelector('[data-action-progress-bar]');
                const progressPct = detail.querySelector('[data-action-progress-pct]');
                const progressTrack = progressBar?.parentElement;

                async function pollAction() {
                    try {
                        const response = await fetch(pollUrl, {
                            headers: {
                                'Accept': 'application/json'
                            }
                        });
                        if (!response.ok) throw new Error('HTTP ' + response.status);

                        const data = await response.json();
                        if (!data.is_running) {
                            window.location.reload();
                            return;
                        }

                        if (messageEl && data.message) {
                            messageEl.textContent = data.message;
                        }
                        if (data.log && data.log !== shownLog) {
                            // Logs only grow, so add what is new instead of redrawing the whole thing.
                            if (data.log.startsWith(shownLog)) window.lifnaLog?.append('action-log', data.log.slice(shownLog.length).replace(/^\n/, ''));
                            else window.lifnaLog?.set('action-log', data.log, 'streaming');
                            shownLog = data.log;
                        }
                        if (progressWrap && progressBar && progressPct) {
                            const pct = Math.max(0, Math.min(100, data.progress || 0));
                            progressWrap.classList.toggle('hidden', pct <= 0);
                            progressBar.style.width = pct + '%';
                            progressPct.textContent = pct + '%';
                            progressTrack?.setAttribute('aria-valuenow', pct);
                        }
                    } catch (error) {
                        // Leave the rendered page alone and try again shortly.
                    }

                    window.lifnaWhenAwake(pollAction, 2000);
                }

                window.lifnaWhenAwake(pollAction, 2000);
            })();
        </script>
    @endif
</x-app-layout>
