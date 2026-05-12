{{-- Inner content shared by /db-console page (full) and the env-show modal. --}}
<div class="space-y-4">
    @if ($env->isProduction())
        <div role="alert" class="rounded-xl border-2 border-red-300 bg-red-50 p-4 shadow-sm">
            <div class="flex items-start gap-3">
                <div class="w-10 h-10 rounded-full bg-red-100 text-red-700 flex items-center justify-center flex-shrink-0">
                    <iconify-icon icon="lucide:alert-octagon" class="text-2xl"></iconify-icon>
                </div>
                <div class="flex-1">
                    <p class="font-bold text-red-900 uppercase tracking-wide text-sm">You are on the live production database</p>
                    <p class="text-sm text-red-800 mt-1">
                        <code class="bg-red-100 px-1 rounded font-mono">UPDATE</code> /
                        <code class="bg-red-100 px-1 rounded font-mono">DELETE</code> /
                        <code class="bg-red-100 px-1 rounded font-mono">DROP</code> /
                        <code class="bg-red-100 px-1 rounded font-mono">TRUNCATE</code> here affect real users immediately. Take a backup first if in doubt.
                    </p>
                </div>
            </div>
        </div>
    @endif

    {{-- Query editor --}}
    <div class="bg-white rounded-xl border border-slate-200 overflow-hidden shadow-sm">
        <div class="flex items-center justify-between gap-2 px-4 py-2 border-b border-slate-200 bg-slate-50">
            <div class="flex items-center gap-2">
                <label for="sql-template" class="text-xs text-slate-500 font-medium">Common queries:</label>
                <select id="sql-template" class="rounded-md border-slate-300 text-xs focus:border-purple-700 focus:ring-purple-700">
                    <option value="">— pick a template —</option>
                    <option value="SELECT name FROM sqlite_master WHERE type='table' ORDER BY name;">List tables (SQLite)</option>
                    <option value="SHOW TABLES;">List tables (MySQL)</option>
                    <option value="SELECT COUNT(*) AS users FROM users_field_data WHERE uid > 0;">Count active users</option>
                    <option value="SELECT nid, type, title, FROM_UNIXTIME(created) AS created FROM node_field_data ORDER BY created DESC LIMIT 20;">Recent 20
                        nodes</option>
                    <option value="SELECT COUNT(*) AS sessions FROM sessions;">Logged-in sessions</option>
                    <option value="SELECT severity, type, COUNT(*) AS n FROM watchdog GROUP BY severity, type ORDER BY n DESC LIMIT 20;">Watchdog summary
                    </option>
                    <option value="SELECT name, status, schema_version FROM key_value WHERE collection='system.schema' ORDER BY name;">Module schema versions
                    </option>
                </select>
            </div>
            <kbd class="text-[10px] text-slate-500 bg-white border border-slate-200 rounded px-1.5 py-0.5 font-mono shadow-sm">⌘ / Ctrl + ↵ to run</kbd>
        </div>
        <textarea id="sql-input" aria-label="SQL query" class="w-full h-40 px-4 py-3 text-sm font-mono border-0 focus:ring-0 resize-y"
            placeholder="SELECT * FROM users_field_data LIMIT 10;" spellcheck="false" autocomplete="off"></textarea>
        <div class="flex items-center justify-between gap-2 px-4 py-2 border-t border-slate-200 bg-slate-50">
            <div id="sql-warning" class="hidden text-xs text-amber-700 flex items-center gap-1.5">
                <iconify-icon icon="lucide:alert-triangle" class="text-base"></iconify-icon>
                <span id="sql-warning-text"></span>
            </div>
            <div class="ml-auto flex items-center gap-2">
                <span id="sql-status" class="text-xs text-slate-500 tabular-nums"></span>
                <x-button id="sql-run" variant="primary" size="sm" icon="lucide:play" type="button">Run query</x-button>
            </div>
        </div>
    </div>

    {{-- Result --}}
    <div class="bg-slate-950 rounded-xl border border-slate-200 overflow-hidden shadow-sm">
        <div class="px-4 py-2 border-b border-slate-800 bg-slate-900 text-xs text-slate-400 flex items-center justify-between">
            <span class="inline-flex items-center gap-1.5"><iconify-icon icon="lucide:table-2" class="text-sm"></iconify-icon>Result</span>
            <span id="sql-result-meta" class="font-mono tabular-nums"></span>
        </div>
        <pre id="sql-result" role="status" aria-live="polite" class="px-4 py-3 text-xs font-mono text-slate-100 overflow-auto max-h-[50vh] whitespace-pre">No query run yet.</pre>
    </div>

    {{-- Destructive-confirm overlay (z above feature-modal) --}}
    <div id="sql-confirm" class="hidden fixed inset-0 z-[60] bg-black/70 flex items-center justify-center">
        <div class="bg-white rounded-xl shadow-2xl max-w-md w-full mx-4 p-6">
            <h3 class="text-base font-semibold text-gray-900">This looks destructive</h3>
            <p class="text-sm text-gray-600 mt-2" id="sql-confirm-text"></p>
            <div class="mt-5 flex justify-end gap-2">
                <button type="button" id="sql-confirm-cancel"
                    class="px-4 py-2 bg-purple-600 text-white text-sm font-semibold rounded-lg hover:bg-purple-700">Cancel — let me edit</button>
                <button type="button" id="sql-confirm-go" class="px-4 py-2 border border-gray-300 text-gray-700 text-sm rounded-lg hover:bg-gray-50">Run
                    anyway</button>
            </div>
        </div>
    </div>
</div>

<script>
    (function() {
        const input = document.getElementById('sql-input');
        const tpl = document.getElementById('sql-template');
        const runBtn = document.getElementById('sql-run');
        const status = document.getElementById('sql-status');
        const result = document.getElementById('sql-result');
        const resultMeta = document.getElementById('sql-result-meta');
        const warning = document.getElementById('sql-warning');
        const warningText = document.getElementById('sql-warning-text');
        const confirmModal = document.getElementById('sql-confirm');
        const confirmText = document.getElementById('sql-confirm-text');
        const confirmCancel = document.getElementById('sql-confirm-cancel');
        const confirmGo = document.getElementById('sql-confirm-go');
        if (!input || !runBtn) return;
        const csrf = document.querySelector('meta[name="csrf-token"]').content;
        const runUrl = @json(route('environments.db-console.run', [$site->slug, $env->slug]));
        const isProd = @json($env->isProduction());

        function destructiveReason(sql) {
            const s = sql.replace(/--.*$/gm, '').replace(/\/\*[\s\S]*?\*\//g, '').trim();
            if (/\bdrop\s+(table|database|schema|index)\b/i.test(s)) return 'DROP statement';
            if (/\btruncate\s+table\b/i.test(s) || /\btruncate\s+\w+/i.test(s)) return 'TRUNCATE statement';
            if (/\balter\s+table\b/i.test(s)) return 'ALTER TABLE statement';
            if (/\bdelete\s+from\b/i.test(s) && !/\bwhere\b/i.test(s)) return 'DELETE without WHERE';
            if (/\bupdate\s+\w+\s+set\b/i.test(s) && !/\bwhere\b/i.test(s)) return 'UPDATE without WHERE';
            return null;
        }

        function refreshWarning() {
            const reason = destructiveReason(input.value);
            if (reason) {
                warning.classList.remove('hidden');
                warningText.textContent = reason + ' detected — you will be asked to confirm';
            } else {
                warning.classList.add('hidden');
            }
        }
        async function runQuery() {
            const sql = input.value.trim();
            if (!sql) return;
            const reason = destructiveReason(sql);
            if (reason && !confirmModal._approved) {
                confirmText.textContent = (isProd ? 'PRODUCTION database. ' : '') + reason + ' — are you sure?';
                confirmModal.classList.remove('hidden');
                return;
            }
            confirmModal._approved = false;
            runBtn.disabled = true;
            status.textContent = 'running…';
            result.textContent = '';
            resultMeta.textContent = '';
            try {
                const resp = await fetch(runUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrf,
                        'Accept': 'application/json'
                    },
                    body: JSON.stringify({
                        sql
                    }),
                });
                const data = await resp.json();
                result.textContent = data.output || '(no output)';
                resultMeta.textContent = (data.success ? '✓' : '✗') + ' ' + data.duration_ms + 'ms' + (data.truncated ? ' · output truncated' : '');
                status.textContent = data.success ? 'ok' : 'failed';
            } catch (e) {
                result.textContent = 'Request failed: ' + e.message;
                status.textContent = 'error';
            } finally {
                runBtn.disabled = false;
            }
        }

        tpl.addEventListener('change', () => {
            if (tpl.value) {
                input.value = tpl.value;
                refreshWarning();
                input.focus();
            }
        });
        input.addEventListener('input', refreshWarning);
        runBtn.addEventListener('click', runQuery);
        input.addEventListener('keydown', (e) => {
            if ((e.metaKey || e.ctrlKey) && e.key === 'Enter') {
                e.preventDefault();
                runQuery();
            }
        });
        confirmCancel.addEventListener('click', () => {
            confirmModal.classList.add('hidden');
            input.focus();
        });
        confirmGo.addEventListener('click', () => {
            confirmModal._approved = true;
            confirmModal.classList.add('hidden');
            runQuery();
        });
    })();
</script>
