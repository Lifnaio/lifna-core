{{--
    Browser-based shell into the env's container, brokered by the Node shell-broker.
    Auth: server-side ShellController issues a one-time HMAC token; we never expose
    the broker's signing secret to the browser.
    Logging: every session is recorded as an Action; bash history is dumped + redacted
    on close. The banner inside the modal makes this visible to the user.
--}}
<div id="shell-modal" class="hidden fixed inset-0 z-50 bg-black/40 dark:bg-black/60" role="dialog" aria-modal="true" aria-labelledby="shell-title"
    aria-hidden="true">
    <div class="absolute inset-4 md:inset-12 flex flex-col bg-surface rounded-card border border-line shadow-overlay overflow-hidden">
        <div class="flex items-center justify-between gap-4 px-5 py-3 border-b border-line bg-subtle">
            <div class="flex min-w-0 items-center gap-2">
                <h2 id="shell-title" class="truncate text-base font-semibold text-fg">Console</h2>
                <span id="shell-status" class="rounded-full bg-subtle-active/70 px-2 text-[11px] leading-5 text-fg-muted empty:hidden"></span>
            </div>
            <x-lifna::button type="button" size="sm" variant="ghost" icon="lucide:x" id="shell-close" aria-label="Close console">Close</x-lifna::button>
        </div>

        <div class="flex min-h-0 flex-1 flex-col gap-4 px-6 py-5">
            <x-alert tone="neutral" icon="lucide:eye">
                <p><strong class="font-semibold">This session is logged.</strong> Bash history is saved to the activity feed with secrets removed. Set secrets
                    as
                    environment variables rather than typing them here.</p>
            </x-alert>

            <div class="flex flex-wrap items-center gap-2">
                <span class="mr-1 text-xs font-medium text-fg-muted">Quick commands:</span>
                <x-lifna::button type="button" size="sm" variant="secondary" class="font-mono" data-shell-cmd="drush cr">drush cr</x-lifna::button>
                <x-lifna::button type="button" size="sm" variant="secondary" class="font-mono" data-shell-cmd="drush status">drush
                    status</x-lifna::button>
                <x-lifna::button type="button" size="sm" variant="secondary" class="font-mono" data-shell-cmd="drush updb -y">drush updb</x-lifna::button>
                <x-lifna::button type="button" size="sm" variant="secondary" class="font-mono" data-shell-cmd="composer install">composer
                    install</x-lifna::button>
                <span class="ml-auto text-xs text-fg-subtle">Inserts at the cursor without pressing Enter</span>
            </div>

            {{-- Padding lives on the wrapper, not on the terminal host. xterm's
                 .xterm-viewport (the scrollable element with the wheel-capture
                 listener) anchors to the host's edges; padding inside the host
                 pushes the rendered terminal off the wheel area, killing scrollback
                 scroll. --}}
            <div
                class="relative min-h-0 flex-1 overflow-hidden rounded-card bg-terminal py-3 pl-4 pr-2 ring-1 ring-terminal-line [color-scheme:dark] focus-within:ring-2 focus-within:ring-accent">
                <div id="shell-terminal" class="w-full h-full relative"></div>
            </div>
        </div>

        <div id="shell-secret-pill"
            class="hidden absolute bottom-8 left-1/2 -translate-x-1/2 bg-warning-solid text-warning-on text-xs font-medium px-3 py-1.5 rounded-full shadow-overlay">
            Looks like a secret on this line. Ctrl+U clears it.
        </div>
    </div>
</div>

{{-- Hard-confirm modal shown when the user presses Enter on a high-confidence secret match --}}
<x-lifna::dialog id="shell-secret-confirm" title="Looks like a secret" size="sm">
    <p class="text-fg-muted">This command appears to contain a <span id="shell-secret-type" class="font-mono text-fg"></span>. If you send it, it is
        removed from the activity log but still reaches the server.</p>
    <x-slot:footer>
        <x-lifna::button variant="secondary" type="button" id="shell-secret-cancel" data-lifna-initial-focus>Cancel, let me edit</x-lifna::button>
        <x-lifna::button variant="danger" type="button" id="shell-secret-send">Send anyway</x-lifna::button>
    </x-slot:footer>
</x-lifna::dialog>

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

        async function openModal(btn) {
            if (btn.dataset.isProd === '1' && window.lifnaAsk && !(await window.lifnaAsk({
                    title: 'Open a console on Production?',
                    message: 'Commands you run there affect the live site.',
                    label: 'Open console',
                }))) {
                return;
            }
            titleEl.textContent = 'Console: ' + btn.dataset.envName;
            statusEl.textContent = 'connecting';
            quickButtons.forEach(button => button.disabled = true);
            opener = btn;
            const attempt = ++connectionAttempt;
            modal.classList.remove('hidden');
            modal.setAttribute('aria-hidden', 'false');

            if (!term) {
                const surface = getComputedStyle(termHost.parentElement).backgroundColor;
                term = new Terminal({
                    fontFamily: 'ui-monospace, SFMono-Regular, Menlo, monospace',
                    fontSize: 13,
                    cursorBlink: true,
                    scrollback: 5000, // ~5k lines of scrollback
                    scrollOnUserInput: true, // typing snaps back to bottom
                    lineHeight: 1.4,
                    theme: {
                        background: surface,
                        foreground: '#f1f5f9',
                        cursor: '#ffffff',
                        cursorAccent: surface,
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
            titleEl.textContent = 'Console: ' + payload.site_name + ' / ' + payload.env_name;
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
                    window.lifnaOpenDialog('shell-secret-confirm');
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

        // Escape and the close button count as cancelling too, so an unsent line is always cleared.
        confirmCancel.addEventListener('click', () => confirm.close());
        confirm.addEventListener('close', () => {
            if (!pendingEnter) return;
            pendingEnter = false;
            // User chose to edit — clear the in-memory line buffer + send Ctrl+U to clear the
            // shell's line buffer too, so the secret never reaches the container.
            if (ws && ws.readyState === 1) ws.send('\x15');
            lineBuffer = '';
            scanLineBuffer();
            term.focus();
        });
        confirmSend.addEventListener('click', () => {
            pendingEnter = false;
            confirm.close();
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
            pendingEnter = false;
            confirm.close();
            lineBuffer = '';
            scanLineBuffer();
        });
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && !modal.classList.contains('hidden') && !confirm.open) {
                closeBtn.click();
            }
        });
    })();
</script>
