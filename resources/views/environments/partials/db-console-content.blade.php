{{-- Inner content shared by /db-console page (full) and the env-show modal. --}}
<div class="flex min-h-full flex-col gap-4">
    @if ($env->isProduction())
        <x-lifna::alert tone="danger" title="You are on the live Production database">
            UPDATE, DELETE, DROP and TRUNCATE here affect real visitors straight away. Take a backup first if in doubt.
        </x-lifna::alert>
    @endif

    {{-- Query editor --}}
    <div class="space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="flex items-center gap-2">
                <label for="sql-template" class="shrink-0 text-xs font-medium text-fg-muted">Common queries:</label>
                <select id="sql-template" class="min-w-0 rounded-lg border-line-control py-1.5 text-xs shadow-sm focus:border-accent focus:ring-accent">
                    <option value="">Pick a query</option>
                    <option value="SHOW TABLES;">List tables</option>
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
            <kbd class="hidden rounded border border-line bg-surface px-1.5 py-0.5 font-mono text-[10px] text-fg-muted shadow-sm sm:block">⌘ / Ctrl + ↵ to
                run</kbd>
        </div>

        <div
            class="relative overflow-hidden rounded-card bg-terminal font-mono text-sm leading-6 ring-1 ring-terminal-line focus-within:ring-2 focus-within:ring-accent">
            <div class="pointer-events-none absolute inset-y-0 left-0 w-12 bg-terminal-header" aria-hidden="true"></div>
            <div class="relative flex">
                <div id="sql-gutter" aria-hidden="true"
                    class="pointer-events-none absolute inset-y-0 left-0 w-12 select-none overflow-hidden py-3 pr-4 text-right text-terminal-muted">
                    <div>1</div>
                </div>
                <textarea id="sql-input" autofocus aria-label="SQL query" spellcheck="false" autocomplete="off" placeholder="SELECT * FROM users_field_data LIMIT 10;"
                    class="block h-32 w-full resize-y border-0 bg-transparent py-3 pl-16 pr-4 font-mono text-sm leading-6 text-terminal-fg caret-terminal-fg selection:bg-accent-solid/40 placeholder:text-terminal-muted focus:outline-none focus:ring-0"></textarea>
            </div>
        </div>

        <div class="flex items-center justify-between gap-2">
            <div id="sql-warning" class="hidden text-xs text-warning-fg flex items-center gap-1.5">
                <iconify-icon icon="lucide:alert-triangle" class="text-base"></iconify-icon>
                <span id="sql-warning-text"></span>
            </div>
            <div class="ml-auto flex items-center gap-2">
                <span id="sql-status" role="status" aria-live="polite" class="text-xs text-fg-muted tabular-nums"></span>
                <x-button id="sql-run" variant="primary" size="sm" icon="lucide:play" type="button">Run query</x-button>
            </div>
        </div>
    </div>

    <x-lifna::log-viewer id="sql-result" :log="null" source="Result" filename="query-result.txt" maxHeight="min-h-0 flex-1"
        emptyMessage="No query run yet." highlight="none" :wrap="false" :expandable="false" class="flex min-h-48 flex-1 basis-0 flex-col" />

    <x-lifna::dialog id="sql-confirm" title="This looks destructive" size="sm">
        <p class="text-fg-muted" id="sql-confirm-text"></p>
        <x-slot:footer>
            <x-lifna::button variant="secondary" type="button" id="sql-confirm-cancel" data-lifna-initial-focus>Cancel, let me edit</x-lifna::button>
            <x-lifna::button variant="danger" type="button" id="sql-confirm-go">Run anyway</x-lifna::button>
        </x-slot:footer>
    </x-lifna::dialog>
</div>

<script>
    (function() {
        const input = document.getElementById('sql-input');
        const tpl = document.getElementById('sql-template');
        const runBtn = document.getElementById('sql-run');
        const status = document.getElementById('sql-status');
        const show = (text, state) => window.lifnaLog.set('sql-result', text, state);
        const warning = document.getElementById('sql-warning');
        const warningText = document.getElementById('sql-warning-text');
        const confirmModal = document.getElementById('sql-confirm');
        const confirmText = document.getElementById('sql-confirm-text');
        const confirmCancel = document.getElementById('sql-confirm-cancel');
        const confirmGo = document.getElementById('sql-confirm-go');
        if (!input || !runBtn) return;
        const gutter = document.getElementById('sql-gutter');

        function refreshGutter() {
            const lines = Math.max(1, input.value.split('\n').length);
            if (gutter.childElementCount !== lines) {
                gutter.replaceChildren(...Array.from({
                    length: lines
                }, (_, i) => {
                    const row = document.createElement('div');
                    row.textContent = String(i + 1);
                    return row;
                }));
            }
            gutter.scrollTop = input.scrollTop;
        }
        input.addEventListener('input', refreshGutter);
        input.addEventListener('scroll', refreshGutter);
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
                warningText.textContent = reason + '. You will be asked to confirm.';
            } else {
                warning.classList.add('hidden');
            }
        }
        async function runQuery() {
            const sql = input.value.trim();
            if (!sql) return;
            const reason = destructiveReason(sql);
            if (reason && !confirmModal._approved) {
                confirmText.textContent = (isProd ? 'This is the Production database. ' : '') + reason + '. Are you sure?';
                window.lifnaOpenDialog('sql-confirm', runBtn);
                return;
            }
            confirmModal._approved = false;
            runBtn.disabled = true;
            status.textContent = 'Running…';
            show('Running…', 'streaming');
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
                show(data.output || '(no output)', 'ready');
                status.textContent = (data.success ? 'Finished in ' : 'Failed after ') + data.duration_ms + ' ms' + (data.truncated ?
                    ', output cut short' : '');
            } catch (e) {
                show('Request failed: ' + e.message, 'ready');
                status.textContent = 'Failed';
            } finally {
                runBtn.disabled = false;
            }
        }

        tpl.addEventListener('change', () => {
            if (tpl.value) {
                input.value = tpl.value;
                refreshWarning();
                refreshGutter();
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
            confirmModal.close();
            input.focus();
        });
        confirmGo.addEventListener('click', () => {
            confirmModal._approved = true;
            confirmModal.close();
            runQuery();
        });
    })();
</script>
