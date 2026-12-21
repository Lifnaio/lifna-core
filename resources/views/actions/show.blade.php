<x-app-layout :title="$action->type_label">
    <div class="mx-auto max-w-6xl space-y-6" data-action-detail data-poll-url="{{ route('actions.json', [$site->slug, $action->id]) }}">
        <a href="{{ $action->environment ? route('environments.show', [$site->slug, $action->environment->slug]) : route('sites.show', $site->slug) }}"
            class="inline-flex items-center gap-1 text-sm text-fg-muted hover:text-fg">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
            </svg>
            Back to {{ $action->environment->name ?? $site->name }}
        </a>

        <div class="flex items-center gap-3 text-sm text-fg-muted">
            <a href="{{ route('sites.show', $site->slug) }}" class="hover:text-fg">{{ $site->name }}</a>
            @if ($action->environment)
                <span>›</span>
                <a href="{{ route('environments.show', [$site->slug, $action->environment->slug]) }}" class="hover:text-fg">{{ $action->environment->name }}</a>
            @endif
            <span>›</span>
            <span>{{ $action->type_label }} #{{ $action->id }}</span>
        </div>

        <div class="flex items-start justify-between">
            <div>
                <h1 class="text-2xl font-bold text-fg">{{ $action->type_label }}</h1>
                <p class="text-sm text-fg-muted mt-1" data-action-message>{{ $action->message }}</p>
                <p class="text-xs text-fg-subtle mt-1">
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
                <span data-action-status
                    class="inline-flex items-center px-3 py-1 rounded-full text-xs font-semibold
                    {{ $action->status === 'success' ? 'bg-success-soft text-success-fg' : '' }}
                    {{ $action->status === 'failed' ? 'bg-danger-soft text-danger-fg' : '' }}
                    {{ $action->status === 'cancelled' ? 'bg-subtle-active text-fg-muted' : '' }}
                    {{ in_array($action->status, ['pending', 'running']) ? 'bg-info-soft text-info-fg' : '' }}
                ">{{ ucfirst($action->status) }}</span>
                @if ($action->isRunning())
                    <form method="POST" action="{{ route('actions.cancel', [$site->slug, $action->id]) }}"
                        onsubmit="return confirm('Cancel this action? Running operations will be stopped.')">
                        @csrf
                        <button type="submit" class="px-3 py-1 text-xs text-danger-fg border border-danger-line rounded-lg hover:bg-danger-soft font-medium">
                            Cancel action
                        </button>
                    </form>
                @elseif($action->status === 'failed' && in_array($action->type, ['deploy', 'sync', 'cache_clear', 'cron', 'provision']))
                    <form method="POST" action="{{ route('actions.retry', [$site->slug, $action->id]) }}">
                        @csrf
                        <button type="submit" class="px-3 py-1 text-xs text-accent-fg border border-accent-line rounded-lg hover:bg-accent-soft font-medium">
                            Retry action
                        </button>
                    </form>
                @endif
            </div>
        </div>

        @if ($action->isRunning() && $action->progress > 0)
            <div class="bg-info-soft border border-info-line rounded-xl p-5" data-action-progress>
                <div class="flex items-baseline justify-between mb-2">
                    <p class="text-sm font-medium text-info-fg">In progress…</p>
                    <span class="text-xs font-semibold text-info-fg tabular-nums" data-action-progress-pct>{{ $action->progress }}%</span>
                </div>
                <div class="h-2 w-full bg-info-soft rounded-full overflow-hidden" role="progressbar" aria-valuemin="0" aria-valuemax="100"
                    aria-valuenow="{{ $action->progress }}">
                    <div class="h-2 bg-info-solid rounded-full transition-all duration-500 ease-out" data-action-progress-bar
                        style="width: {{ $action->progress }}%"></div>
                </div>
            </div>
        @endif

        <section aria-labelledby="technical-log-h">
            <h2 id="technical-log-h" class="text-sm font-semibold text-fg">Technical log</h2>
            <p class="mb-3 text-xs text-fg-muted">Full command output for diagnosing this {{ strtolower($action->type_label) }}.</p>
            <x-lifna::log-viewer id="action-log" :log="(string) $action->log" :source="$action->type_label . ' #' . $action->id" :filename="'action-' . $action->id . '.log'" :state="$action->log ? ($action->isRunning() ? 'streaming' : null) : ($action->isRunning() ? 'streaming' : 'empty')" empty-message="No log output."
                :highlight="$action->status === 'failed' ? 'first-error' : 'none'" data-action-log />
        </section>
    </div>

    @if ($action->isRunning())
        <form method="POST" action="{{ route('actions.cancel', [$site->slug, $action->id]) }}"
            onsubmit="return confirm('Cancel this action? Running operations will be stopped.')">
            @csrf
            <button type="submit" class="px-3 py-1 text-xs text-danger-fg border border-danger-line rounded-lg hover:bg-danger-soft font-medium">
                Cancel action
            </button>
        </form>
    @elseif($action->status === 'failed' && in_array($action->type, ['deploy', 'sync', 'cache_clear', 'cron', 'provision']))
        <form method="POST" action="{{ route('actions.retry', [$site->slug, $action->id]) }}">
            @csrf
            <button type="submit" class="px-3 py-1 text-xs text-accent-fg border border-accent-line rounded-lg hover:bg-accent-soft font-medium">
                Retry action
            </button>
        </form>
    @endif
    </div>
    </div>

    @if ($action->isRunning() && $action->progress > 0)
        <div class="bg-info-soft border border-info-line rounded-xl p-5" data-action-progress>
            <div class="flex items-baseline justify-between mb-2">
                <p class="text-sm font-medium text-info-fg">In progress…</p>
                <span class="text-xs font-semibold text-info-fg tabular-nums" data-action-progress-pct>{{ $action->progress }}%</span>
            </div>
            <div class="h-2 w-full bg-info-soft rounded-full overflow-hidden" role="progressbar" aria-valuemin="0" aria-valuemax="100"
                aria-valuenow="{{ $action->progress }}">
                <div class="h-2 bg-info-solid rounded-full transition-all duration-500 ease-out" data-action-progress-bar
                    style="width: {{ $action->progress }}%"></div>
            </div>
        </div>
    @endif

    <div class="rounded-xl border border-line bg-surface p-5 shadow-sm">
        <div class="mb-3 flex flex-wrap items-start justify-between gap-3">
            <div>
                <h2 class="text-base font-semibold text-fg">Technical log</h2>
                <p class="mt-1 text-sm text-fg-muted">Full command output for diagnosing this {{ strtolower($action->type_label) }}.</p>
            </div>
            @if ($action->log)
                <button type="button" data-copy-action-log
                    class="inline-flex items-center gap-1 rounded-lg border border-line px-2.5 py-1.5 text-xs font-semibold text-fg-muted hover:bg-subtle">
                    <iconify-icon icon="lucide:copy" class="text-sm"></iconify-icon>
                    <span>Copy log</span>
                </button>
            @endif
        </div>
        @if ($action->log)
            <pre class="max-h-[600px] overflow-x-auto rounded-lg bg-slate-950 p-4 font-mono text-xs leading-5 text-slate-100 whitespace-pre-wrap" data-action-log>{{ $action->log }}</pre>
        @else
            <p class="text-sm text-fg-muted italic" data-action-empty-log>No log output.</p>
            <pre class="hidden bg-slate-950 text-slate-100 text-xs p-4 rounded-lg overflow-x-auto max-h-[600px] whitespace-pre-wrap" data-action-log></pre>
        @endif
    </div>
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
