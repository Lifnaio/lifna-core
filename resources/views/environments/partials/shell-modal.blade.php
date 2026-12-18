{{--
    Browser-based shell into the env's container, brokered by the Node shell-broker.
    Auth: server-side ShellController issues a one-time HMAC token; we never expose
    the broker's signing secret to the browser.
    Logging: every session is recorded as an Action; bash history is dumped + redacted
    on close. The banner inside the modal makes this visible to the user.
--}}
<div id="shell-modal" class="hidden fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm" role="dialog" aria-modal="true" aria-labelledby="shell-title"
    aria-hidden="true">
    <div class="absolute inset-4 md:inset-12 flex flex-col bg-white rounded-2xl shadow-2xl overflow-hidden">
        <div class="flex items-center justify-between gap-4 px-5 py-3 border-b border-slate-200 bg-slate-50">
            <div class="flex min-w-0 items-center gap-2">
                <h2 id="shell-title" class="truncate text-base font-semibold text-slate-900">Console</h2>
                <span id="shell-status" class="rounded-full bg-slate-200/70 px-2 text-[11px] leading-5 text-slate-600 empty:hidden"></span>
            </div>
            <button type="button" id="shell-close"
                class="text-slate-500 hover:text-slate-900 text-sm flex items-center gap-1.5 px-2 py-1 rounded focus:outline-none focus:ring-2 focus:ring-purple-500/30"
                aria-label="Close console">
                <iconify-icon icon="lucide:x" class="text-base"></iconify-icon>
                Close
            </button>
        </div>

        <div class="flex min-h-0 flex-1 flex-col gap-4 px-6 py-5">
            <div class="flex items-start gap-2 rounded-xl border border-amber-200 bg-amber-50 px-4 py-2.5 text-sm text-amber-900">
                <iconify-icon icon="lucide:eye" class="mt-0.5 shrink-0 text-base text-amber-600"></iconify-icon>
                <p><strong class="font-semibold">This session is logged.</strong> Bash history is saved to the activity feed with secrets removed. Set secrets
                    as
                    environment variables rather than typing them here.</p>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <span class="mr-1 text-xs font-medium text-slate-500">Quick commands:</span>
                <button type="button" data-shell-cmd="drush cr"
                    class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-2.5 py-1 font-mono text-xs text-slate-700 shadow-sm hover:border-purple-300 hover:text-purple-700 focus:outline-none focus:ring-2 focus:ring-purple-500/30">
                    <iconify-icon icon="lucide:eraser" class="text-sm text-slate-400"></iconify-icon> drush cr
                </button>
                <button type="button" data-shell-cmd="drush status"
                    class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-2.5 py-1 font-mono text-xs text-slate-700 shadow-sm hover:border-purple-300 hover:text-purple-700 focus:outline-none focus:ring-2 focus:ring-purple-500/30">
                    <iconify-icon icon="lucide:info" class="text-sm text-slate-400"></iconify-icon> drush status
                </button>
                <button type="button" data-shell-cmd="drush updb -y"
                    class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-2.5 py-1 font-mono text-xs text-slate-700 shadow-sm hover:border-purple-300 hover:text-purple-700 focus:outline-none focus:ring-2 focus:ring-purple-500/30">
                    <iconify-icon icon="lucide:database" class="text-sm text-slate-400"></iconify-icon> drush updb
                </button>
                <button type="button" data-shell-cmd="composer install"
                    class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-2.5 py-1 font-mono text-xs text-slate-700 shadow-sm hover:border-purple-300 hover:text-purple-700 focus:outline-none focus:ring-2 focus:ring-purple-500/30">
                    <iconify-icon icon="lucide:package" class="text-sm text-slate-400"></iconify-icon> composer install
                </button>
                <span class="ml-auto text-xs text-slate-400">Inserts at the cursor without pressing Enter</span>
            </div>

            {{-- Padding lives on the wrapper, not on the terminal host. xterm's
                 .xterm-viewport (the scrollable element with the wheel-capture
                 listener) anchors to the host's edges; padding inside the host
                 pushes the rendered terminal off the wheel area, killing scrollback
                 scroll. --}}
            <div
                class="relative min-h-0 flex-1 overflow-hidden rounded-xl bg-slate-900 py-3 pl-4 pr-2 ring-1 ring-slate-800 [color-scheme:dark] focus-within:ring-2 focus-within:ring-purple-500">
                <div id="shell-terminal" class="w-full h-full relative"></div>
            </div>
        </div>

        <div id="shell-secret-pill"
            class="hidden absolute bottom-8 left-1/2 -translate-x-1/2 bg-amber-500 text-amber-950 text-xs font-medium px-3 py-1.5 rounded-full shadow-lg">
            ⚠ Looks like a secret on this line — Ctrl+U clears it.
        </div>
    </div>
</div>

{{-- Hard-confirm modal shown when the user presses Enter on a high-confidence secret match --}}
<div id="shell-secret-confirm" class="hidden fixed inset-0 z-[60] bg-black/80 flex items-center justify-center">
    <div class="bg-white rounded-xl shadow-2xl max-w-md w-full mx-4 p-6">
        <h3 class="text-base font-semibold text-slate-900">Looks like a secret</h3>
        <p class="text-sm text-slate-600 mt-2">
            This command appears to contain a <span id="shell-secret-type" class="font-mono text-slate-900"></span>.
            If you submit it, the command will be redacted in the activity log but will still be sent to the container.
        </p>
        <div class="mt-5 flex justify-end gap-2">
            <button type="button" id="shell-secret-cancel" class="px-4 py-2 bg-purple-600 text-white text-sm font-semibold rounded-lg hover:bg-purple-700">
                Cancel — let me edit
            </button>
            <button type="button" id="shell-secret-send" class="px-4 py-2 border border-slate-300 text-slate-700 text-sm rounded-lg hover:bg-slate-50">
                Send anyway
            </button>
        </div>
    </div>
</div>

{{-- xterm.js from CDN to match the existing Tailwind-CDN-in-dev pattern --}}
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@xterm/xterm@5.5.0/css/xterm.min.css">
<script src="https://cdn.jsdelivr.net/npm/@xterm/xterm@5.5.0/lib/xterm.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/@xterm/addon-fit@0.10.0/lib/addon-fit.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/@xterm/addon-web-links@0.11.0/lib/addon-web-links.min.js"></script>

<script>
    (function() {
        const openButtons = document.querySelectorAll('[data-shell-open]');
        if (!openButtons.length) return;
        const quickButtons = document.querySelectorAll('[data-shell-cmd]');

        const modal = document.getElementById('shell-modal');
        const closeBtn = document.getElementById('shell-close');
        const termHost = document.getElementById('shell-terminal');
        const titleEl = document.getElementById('shell-title');
        const statusEl = document.getElementById('shell-status');
        const pill = document.getElementById('shell-secret-pill');
        const confirm = document.getElementById('shell-secret-confirm');
        const confirmType = document.getElementById('shell-secret-type');
        const confirmCancel = document.getElementById('shell-secret-cancel');
        const confirmSend = document.getElementById('shell-secret-send');

        let term, fit, ws, inputSubscription, resizeObserver, opener, connectionAttempt = 0,
            lineBuffer = '',
            highConfidenceMatch = null,
            pendingEnter = false;

        // Patterns mirror app/Services/LogRedactor.php — keep them in sync.
        // High-confidence: prefix-anchored, no false positives expected → hard confirm on Enter.
        // Low-confidence: generic, may false-positive → soft pill warning only.
        const HIGH = [{
                name: 'Stripe secret key',
                re: /\bsk_(live|test)_[A-Za-z0-9]{16,}\b/
            },
            {
                name: 'Stripe publishable key',
                re: /\bpk_(live|test)_[A-Za-z0-9]{16,}\b/
            },
            {
                name: 'GitHub PAT',
                re: /\bghp_[A-Za-z0-9]{30,}\b/
            },
            {
                name: 'GitHub OAuth token',
                re: /\bgho_[A-Za-z0-9]{30,}\b/
            },
            {
                name: 'AWS access key',
                re: /\bAKIA[0-9A-Z]{16}\b/
            },
            {
                name: 'Slack token',
                re: /\bxox[abprs]-[A-Za-z0-9-]{10,}\b/
            },
            {
                name: 'JWT',
                re: /\beyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\b/
            },
        ];
        const SOFT = [
            /(--?(password|pass|pw|secret|token|api[_-]?key)[\s=:]+)([^\s"']+)/i,
            /\b[A-Z][A-Z0-9_]*(PASSWORD|SECRET|TOKEN|KEY|API_KEY)=([^\s]+)/,
        ];

        function updateLineBuffer(data) {
            // We're tracking what the user has typed since last Enter.
            // This isn't a perfect line buffer (no escape-sequence handling for arrows etc.),
            // but it catches the dominant case of "type a command, press Enter" — paste included.
            for (const ch of data) {
                const code = ch.charCodeAt(0);
                if (code === 13 || code === 10) { // Enter
                    lineBuffer = '';
                } else if (code === 127 || code === 8) { // Backspace / DEL
                    lineBuffer = lineBuffer.slice(0, -1);
                } else if (code === 21) { // Ctrl+U → kill line
                    lineBuffer = '';
                } else if (code === 3) { // Ctrl+C → discard line
                    lineBuffer = '';
                } else if (code >= 32) {
                    lineBuffer += ch;
                }
            }
        }

        function scanLineBuffer() {
            highConfidenceMatch = null;
            for (const p of HIGH) {
                if (p.re.test(lineBuffer)) {
                    highConfidenceMatch = p;
                    break;
                }
            }
            const softMatch = !highConfidenceMatch && SOFT.some(re => re.test(lineBuffer));
            if (highConfidenceMatch || softMatch) {
                pill.classList.remove('hidden');
            } else {
                pill.classList.add('hidden');
            }
        }

        function openModal(btn) {
            const isProd = btn.dataset.isProd === '1';
            if (isProd && !window.confirm('You are opening a console in PRODUCTION. Commands you run here affect the live site. Continue?')) {
                return;
            }
            titleEl.textContent = 'Console — ' + btn.dataset.envName;
            statusEl.textContent = 'connecting';
            quickButtons.forEach(button => button.disabled = true);
            opener = btn;
            const attempt = ++connectionAttempt;
            modal.classList.remove('hidden');
            modal.setAttribute('aria-hidden', 'false');

            if (!term) {
                term = new Terminal({
                    fontFamily: 'ui-monospace, SFMono-Regular, Menlo, monospace',
                    fontSize: 13,
                    cursorBlink: true,
                    scrollback: 5000, // ~5k lines of scrollback
                    scrollOnUserInput: true, // typing snaps back to bottom
                    lineHeight: 1.4,
                    // Matches the variables editor: slate-900 surface, amber keys, teal values.
                    theme: {
                        background: '#0f172a',
                        foreground: '#f1f5f9',
                        cursor: '#ffffff',
                        cursorAccent: '#0f172a',
                        selectionBackground: 'rgba(168, 85, 247, 0.4)',
                        black: '#1e293b',
                        red: '#f87171',
                        green: '#5eead4',
                        yellow: '#fcd34d',
                        blue: '#93c5fd',
                        magenta: '#d8b4fe',
                        cyan: '#67e8f9',
                        white: '#e2e8f0',
                        brightBlack: '#64748b',
                        brightRed: '#fca5a5',
                        brightGreen: '#99f6e4',
                        brightYellow: '#fde68a',
                        brightBlue: '#bfdbfe',
                        brightMagenta: '#e9d5ff',
                        brightCyan: '#a5f3fc',
                        brightWhite: '#ffffff'
                    },
                });
                fit = new FitAddon.FitAddon();
                term.loadAddon(fit);
                // Web links: auto-detect http(s):// URLs in terminal output and open
                // them on click (cmd/ctrl-click on most platforms).
                term.loadAddon(new WebLinksAddon.WebLinksAddon((event, uri) => {
                    window.open(uri, '_blank', 'noopener,noreferrer');
                }));
                term.open(termHost);
            }
            term.clear();
            // The modal was just unhidden — wait a frame for layout to settle so fit()
            // reads non-zero dimensions, otherwise we'd send a 0×0 resize that crashes
            // the PTY (and node-pty closes the WS, surfacing as "session ended").
            requestAnimationFrame(() => {
                try {
                    fit.fit();
                } catch (e) {
                    /* terminal not yet ready */
                }
                term.focus();
            });

            fetch(btn.dataset.startUrl, {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        'Accept': 'application/json'
                    },
                })
                .then(r => r.ok ? r.json() : r.json().catch(() => ({})).then(body => Promise.reject(new Error(body.error || ('start failed: ' + r
                    .status)))))
                .then(payload => {
                    if (attempt === connectionAttempt) connect(payload);
                })
                .catch(err => {
                    if (attempt !== connectionAttempt) return;
                    statusEl.textContent = 'error';
                    term.writeln('\x1b[31mFailed to start console session: ' + err.message + '\x1b[0m');
                });
        }

        function connect(payload) {
            titleEl.textContent = 'Console — ' + payload.site_name + ' / ' + payload.env_name;
            statusEl.textContent = 'connecting';
            ws = new WebSocket(payload.ws_url + '/?token=' + encodeURIComponent(payload.token));
            const socket = ws;
            ws.binaryType = 'arraybuffer';

            ws.onopen = () => {
                if (ws !== socket) return;
                statusEl.textContent = 'connected';
                quickButtons.forEach(button => button.disabled = false);
                // Send initial size so the broker can ioctl(TIOCSWINSZ) the PTY to match.
                // Skip if dimensions haven't settled yet — the browser-side ResizeObserver
                // below will send a real resize once layout completes.
                if (term.cols > 0 && term.rows > 0) {
                    ws.send(JSON.stringify({
                        type: 'resize',
                        cols: term.cols,
                        rows: term.rows
                    }));
                }
            };
            ws.onmessage = (ev) => {
                if (ws !== socket) return;
                if (typeof ev.data === 'string') {
                    try {
                        const msg = JSON.parse(ev.data);
                        if (msg.type === 'status') statusEl.textContent = msg.text;
                        return;
                    } catch {
                        /* fall through to write as text */
                    }
                    term.write(ev.data);
                } else {
                    term.write(new Uint8Array(ev.data));
                }
            };
            ws.onclose = () => {
                if (ws !== socket) return;
                inputSubscription?.dispose();
                resizeObserver?.disconnect();
                quickButtons.forEach(button => button.disabled = true);
                statusEl.textContent = 'disconnected';
                term.writeln('\r\n\x1b[33m[session ended]\x1b[0m');
            };
            ws.onerror = () => {
                if (ws !== socket) return;
                statusEl.textContent = 'error';
                quickButtons.forEach(button => button.disabled = true);
                term.writeln('\r\n\x1b[31mUnable to connect to the console server. Close and reopen Console to retry.\x1b[0m');
            };

            inputSubscription?.dispose();
            inputSubscription = term.onData((data) => {
                if (!ws || ws.readyState !== WebSocket.OPEN) return;
                // Intercept Enter when a high-confidence secret is on the line: pause and confirm.
                const hasEnter = /[\r\n]/.test(data);
                if (hasEnter && highConfidenceMatch && !pendingEnter) {
                    pendingEnter = true;
                    confirmType.textContent = highConfidenceMatch.name;
                    confirm.classList.remove('hidden');
                    return;
                }
                updateLineBuffer(data);
                scanLineBuffer();
                ws.send(data);
            });

            resizeObserver?.disconnect();
            resizeObserver = new ResizeObserver(() => {
                if (!fit) return;
                fit.fit();
                if (ws && ws.readyState === 1) {
                    ws.send(JSON.stringify({
                        type: 'resize',
                        cols: term.cols,
                        rows: term.rows
                    }));
                }
            });
            resizeObserver.observe(termHost);
        }

        confirmCancel.addEventListener('click', () => {
            confirm.classList.add('hidden');
            pendingEnter = false;
            // User chose to edit — clear the in-memory line buffer + send Ctrl+U to clear the
            // shell's line buffer too, so the secret never reaches the container.
            if (ws && ws.readyState === 1) ws.send('\x15');
            lineBuffer = '';
            scanLineBuffer();
            term.focus();
        });
        confirmSend.addEventListener('click', () => {
            confirm.classList.add('hidden');
            pendingEnter = false;
            if (ws && ws.readyState === 1) ws.send('\r');
            updateLineBuffer('\r');
            scanLineBuffer();
            term.focus();
        });

        quickButtons.forEach(btn => {
            btn.addEventListener('click', () => {
                if (ws && ws.readyState === 1) {
                    const cmd = btn.dataset.shellCmd;
                    ws.send(cmd);
                    updateLineBuffer(cmd);
                    scanLineBuffer();
                    term.focus();
                }
            });
        });

        openButtons.forEach(btn => btn.addEventListener('click', () => openModal(btn)));
        closeBtn.addEventListener('click', () => {
            connectionAttempt++;
            inputSubscription?.dispose();
            resizeObserver?.disconnect();
            quickButtons.forEach(button => button.disabled = true);
            if (ws) try {
                ws.close(1000, 'user_quit');
            } catch {}
            ws = null;
            opener?.focus();
            modal.setAttribute('aria-hidden', 'true');
            modal.classList.add('hidden');
            confirm.classList.add('hidden');
            pendingEnter = false;
            lineBuffer = '';
            scanLineBuffer();
        });
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && !modal.classList.contains('hidden') && confirm.classList.contains('hidden')) {
                closeBtn.click();
            }
        });
    })();
</script>
