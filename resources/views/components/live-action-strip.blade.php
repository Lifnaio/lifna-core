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
            'promote_db' => 'Promoting database',
            'env_var_change' => 'Applying env vars',
            default => 'Working',
        };
    $elapsed = $action->started_at ? abs(now()->diffInSeconds($action->started_at)) : 0;
    $elapsedLabel = $elapsed < 60 ? $elapsed . 's' : intdiv($elapsed, 60) . 'm ' . $elapsed % 60 . 's';
    $progressPct = max(5, min(100, $action->progress ?? 5));
@endphp
<div data-live-action data-poll-url="{{ route('actions.json', [$site->slug, $action->id]) }}" data-action-id="{{ $action->id }}"
    class="rounded-2xl border border-purple-200 bg-gradient-to-br from-purple-50 to-white shadow-sm p-5" role="status" aria-live="polite">
    <div class="flex items-start justify-between gap-4">
        <div class="flex items-start gap-3 min-w-0 flex-1">
            <div class="w-10 h-10 rounded-full bg-purple-100 text-purple-700 flex items-center justify-center flex-shrink-0">
                <iconify-icon icon="lucide:loader-2" class="text-xl animate-spin"></iconify-icon>
            </div>
            <div class="min-w-0 flex-1">
                <div class="flex items-center gap-2 flex-wrap">
                    <p data-state-label class="text-sm font-semibold text-purple-900 uppercase tracking-wide">{{ $stateLabel }}</p>
                    <x-status-dot tone="running" size="sm" />
                    <span class="text-xs text-slate-500 tabular-nums">elapsed <span data-elapsed>{{ $elapsedLabel }}</span></span>
                </div>
                <p data-step class="text-sm text-slate-700 mt-1 truncate {{ $action->message ? '' : 'hidden' }}">
                    <iconify-icon icon="lucide:chevron-right" class="text-slate-400 text-xs"></iconify-icon>
                    <span class="font-mono text-xs" data-step-text>{{ $action->message }}</span>
                </p>
            </div>
        </div>
        <a href="{{ route('actions.show', [$site->slug, $action->id]) }}"
            class="inline-flex items-center gap-1 text-xs font-medium text-purple-700 hover:text-purple-900 px-2.5 py-1 rounded-md hover:bg-purple-100 focus:outline-none focus:ring-2 focus:ring-purple-500/30 flex-shrink-0">
            <iconify-icon icon="lucide:file-text" class="text-sm"></iconify-icon>
            View logs
        </a>
    </div>
    <div class="mt-3 h-1.5 bg-purple-100 rounded-full overflow-hidden relative" role="progressbar" aria-valuenow="{{ $progressPct }}" aria-valuemin="0"
        aria-valuemax="100">
        <div data-progress-bar class="h-full bg-purple-600 transition-all duration-700 ease-out" style="width: {{ $progressPct }}%"></div>
        {{-- Indeterminate shimmer overlay (revealed via JS when progress hasn't advanced for >3s) --}}
        <div data-shimmer class="absolute inset-0 opacity-0 transition-opacity duration-300 pointer-events-none"
            style="background: linear-gradient(90deg, transparent 0%, rgba(168,85,247,.6) 50%, transparent 100%); background-size: 30% 100%; background-repeat: no-repeat; animation: lifna-shimmer 1.6s linear infinite;">
        </div>
    </div>
    <div class="mt-1 flex items-center justify-between text-[11px] text-slate-500 tabular-nums">
        <span>{{ $action->type_label }}</span>
        <span data-progress-pct>{{ $progressPct }}%</span>
    </div>
</div>
@once
    <style>
        @keyframes lifna-shimmer {
            0% {
                background-position: -30% 0;
            }

            100% {
                background-position: 130% 0;
            }
        }
    </style>
    <script>
        (function() {
            // Polls the action JSON endpoint every 2s. Updates the live strip in
            // place (no full page reload, no flicker). When the action finishes,
            // performs ONE full reload so the page reflects the new site state.
            function pollOne(strip) {
                const url = strip.dataset.pollUrl;
                const startedAt = Date.now() - parseElapsedSeconds(strip.querySelector('[data-elapsed]')?.textContent || '0s') * 1000;
                const barEl = strip.querySelector('[data-progress-bar]');
                const pctEl = strip.querySelector('[data-progress-pct]');
                const stepWrap = strip.querySelector('[data-step]');
                const stepEl = strip.querySelector('[data-step-text]');
                const elapsedEl = strip.querySelector('[data-elapsed]');
                const shimmer = strip.querySelector('[data-shimmer]');
                let lastPct = parseInt(pctEl?.textContent ?? '0', 10);
                let lastChangeMs = Date.now();

                async function tick() {
                    try {
                        const r = await fetch(url, {
                            headers: {
                                'Accept': 'application/json'
                            }
                        });
                        if (!r.ok) throw new Error('HTTP ' + r.status);
                        const d = await r.json();

                        // Progress + percent
                        const pct = Math.max(5, Math.min(100, d.progress || 5));
                        if (pct !== lastPct) {
                            lastPct = pct;
                            lastChangeMs = Date.now();
                        }
                        if (barEl) barEl.style.width = pct + '%';
                        if (pctEl) pctEl.textContent = pct + '%';
                        strip.setAttribute('aria-valuenow', pct);

                        // Step message
                        if (stepEl && d.message) {
                            stepEl.textContent = d.message;
                            stepWrap?.classList.remove('hidden');
                        }

                        // Elapsed (recompute from started_at_human is awkward; just bump our local counter)
                        const elapsedSec = Math.max(0, Math.floor((Date.now() - startedAt) / 1000));
                        if (elapsedEl) elapsedEl.textContent = formatElapsed(elapsedSec);

                        // Shimmer kicks in when progress hasn't moved in >3s while still running.
                        if (shimmer) {
                            const stuck = (Date.now() - lastChangeMs) > 3000 && d.is_running;
                            shimmer.style.opacity = stuck ? '1' : '0';
                        }

                        if (!d.is_running) {
                            // Finished — single full reload so the rest of the page reflects new state.
                            window.location.reload();
                            return;
                        }
                    } catch (e) {
                        // Soft fail — keep trying. If the server is down or the action vanished
                        // (e.g. deleted), the next request will either succeed or 404.
                    }
                    setTimeout(tick, 2000);
                }
                tick();
            }

            function parseElapsedSeconds(label) {
                // 'NNs' or 'Nm Ss'
                const m = /^(?:(\d+)m\s+)?(\d+)s$/.exec(label.trim());
                if (!m) return 0;
                return (parseInt(m[1] || '0', 10) * 60) + parseInt(m[2], 10);
            }

            function formatElapsed(sec) {
                if (sec < 60) return sec + 's';
                return Math.floor(sec / 60) + 'm ' + (sec % 60) + 's';
            }

            document.querySelectorAll('[data-live-action]').forEach(pollOne);
        })
        ();
    </script>
@endonce
