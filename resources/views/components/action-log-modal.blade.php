{{-- Reusable action-log modal. Include once per page; trigger with [data-action-log-url="..."] on any element. --}}
<dialog id="lifna-action-log" class="rounded-xl shadow-xl p-0 backdrop:bg-slate-900/40 w-[min(900px,92vw)] max-h-[85vh]">
    <div class="flex flex-col max-h-[85vh]">
        <header class="flex items-start justify-between gap-3 px-5 py-4 border-b border-slate-200 sticky top-0 bg-white">
            <div class="min-w-0">
                <h2 id="lifna-action-log-title" class="text-base font-semibold text-slate-900 truncate"></h2>
                <p id="lifna-action-log-meta" class="text-xs text-slate-500 mt-0.5"></p>
            </div>
            <div class="flex items-center gap-2 flex-shrink-0">
                <span id="lifna-action-log-status" class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold"></span>
                <button type="button" data-action-log-close class="p-1 rounded-lg text-slate-400 hover:text-slate-700 hover:bg-slate-100" aria-label="Close">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                    </svg>
                </button>
            </div>
        </header>

        <div id="lifna-action-log-progress" class="hidden px-5 pt-3">
            <div class="flex items-baseline justify-between mb-1">
                <span class="text-xs text-blue-700">In progress…</span>
                <span id="lifna-action-log-percent" class="text-xs font-semibold text-blue-700 tabular-nums"></span>
            </div>
            <div class="h-1.5 w-full bg-blue-100 rounded-full overflow-hidden">
                <div id="lifna-action-log-bar" class="h-1.5 bg-blue-600 rounded-full transition-all duration-500 ease-out" style="width:0"></div>
            </div>
        </div>

        <main class="flex-1 overflow-y-auto px-5 py-4">
            <pre id="lifna-action-log-text" class="bg-slate-950 text-slate-100 text-xs p-4 rounded-lg whitespace-pre-wrap min-h-[200px]"></pre>
        </main>

        <footer class="flex items-center justify-between gap-2 px-5 py-3 border-t border-slate-200 bg-slate-50">
            <div id="lifna-action-log-actions" class="flex items-center gap-2"></div>
            <button type="button" data-action-log-close class="px-3 py-1.5 text-sm border border-slate-300 rounded-lg hover:bg-slate-100">Close</button>
        </footer>
    </div>
</dialog>

<script>
    (function() {
        const dlg = document.getElementById('lifna-action-log');
        if (!dlg) return;

        // JS-driven page reload (replaces <meta http-equiv="refresh">). Pauses while
        // the action-log modal is open so the user can read the log without it disappearing.
        let reloadTimer = null;

        function schedulePageReload() {
            const seconds = window.lifnaAutoRefreshSeconds || 0;
            if (!seconds || dlg.open) return;
            clearTimeout(reloadTimer);
            reloadTimer = setTimeout(() => location.reload(), seconds * 1000);
        }
        window.lifnaPauseRefresh = () => {
            clearTimeout(reloadTimer);
            reloadTimer = null;
        };
        window.lifnaResumeRefresh = schedulePageReload;
        schedulePageReload();
        const title = document.getElementById('lifna-action-log-title');
        const meta = document.getElementById('lifna-action-log-meta');
        const status = document.getElementById('lifna-action-log-status');
        const progressBox = document.getElementById('lifna-action-log-progress');
        const percent = document.getElementById('lifna-action-log-percent');
        const bar = document.getElementById('lifna-action-log-bar');
        const logText = document.getElementById('lifna-action-log-text');
        const actions = document.getElementById('lifna-action-log-actions');

        let currentUrl = null;
        let pollHandle = null;

        const statusClasses = {
            success: 'bg-green-100 text-green-800',
            failed: 'bg-red-100 text-red-800',
            cancelled: 'bg-slate-200 text-slate-700',
            pending: 'bg-blue-100 text-blue-800',
            running: 'bg-blue-100 text-blue-800',
        };

        function postForm(url, csrf) {
            const f = document.createElement('form');
            f.method = 'POST';
            f.action = url;
            const t = document.createElement('input');
            t.type = 'hidden';
            t.name = '_token';
            t.value = csrf;
            f.appendChild(t);
            document.body.appendChild(f);
            f.submit();
        }

        async function refresh() {
            if (!currentUrl) return;
            try {
                const res = await fetch(currentUrl, {
                    headers: {
                        'Accept': 'application/json'
                    }
                });
                const data = await res.json();

                title.textContent = data.type_label + (data.environment_name ? ' · ' + data.environment_name : '');
                const metaParts = [];
                if (data.started_at_human) metaParts.push('started ' + data.started_at_human);
                if (data.duration_seconds) metaParts.push(data.duration_seconds + 's');
                if (data.user_name) metaParts.push('by ' + data.user_name);
                meta.textContent = (data.message || '') + (metaParts.length ? ' · ' + metaParts.join(' · ') : '');

                status.className = 'inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold ' + (statusClasses[data.status] ||
                    'bg-slate-100 text-slate-700');
                status.textContent = data.status.charAt(0).toUpperCase() + data.status.slice(1);

                if (data.is_running && data.progress > 0) {
                    progressBox.classList.remove('hidden');
                    percent.textContent = data.progress + '%';
                    bar.style.width = data.progress + '%';
                } else {
                    progressBox.classList.add('hidden');
                }

                logText.textContent = (data.log && data.log.replace(/\\n/g, '\n')) || 'No log output.';

                actions.innerHTML = '';
                if (data.can_cancel) {
                    const btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'px-3 py-1.5 text-xs text-red-600 border border-red-300 rounded-lg hover:bg-red-50 font-medium';
                    btn.textContent = 'Cancel';
                    btn.addEventListener('click', () => {
                        if (confirm('Cancel this action? Running operations will be stopped.')) {
                            postForm(data.cancel_url, data.csrf);
                        }
                    });
                    actions.appendChild(btn);
                }
                if (data.can_retry) {
                    const btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'px-3 py-1.5 text-xs text-purple-600 border border-purple-300 rounded-lg hover:bg-purple-50 font-medium';
                    btn.textContent = 'Retry';
                    btn.addEventListener('click', () => postForm(data.retry_url, data.csrf));
                    actions.appendChild(btn);
                }

                if (data.is_running) {
                    pollHandle = setTimeout(refresh, 2000);
                }
            } catch (e) {
                logText.textContent = 'Failed to load: ' + e.message;
            }
        }

        function open(url) {
            if (pollHandle) {
                clearTimeout(pollHandle);
                pollHandle = null;
            }
            currentUrl = url;
            logText.textContent = 'Loading…';
            actions.innerHTML = '';
            progressBox.classList.add('hidden');
            window.lifnaPauseRefresh && window.lifnaPauseRefresh();
            dlg.showModal();
            refresh();
        }

        function close() {
            if (pollHandle) {
                clearTimeout(pollHandle);
                pollHandle = null;
            }
            dlg.close();
            window.lifnaResumeRefresh && window.lifnaResumeRefresh();
        }

        dlg.addEventListener('click', (e) => {
            if (e.target === dlg) close();
        });
        dlg.addEventListener('close', () => {
            if (pollHandle) {
                clearTimeout(pollHandle);
                pollHandle = null;
            }
        });
        document.querySelectorAll('[data-action-log-close]').forEach(el => el.addEventListener('click', close));

        document.addEventListener('click', (e) => {
            const trigger = e.target.closest('[data-action-log-url]');
            if (!trigger) return;
            e.preventDefault();
            open(trigger.dataset.actionLogUrl);
        });
    })();
</script>
