/**
 * Lifna shell broker.
 *
 * Job: take a one-time HMAC token from a browser WebSocket, validate it, spawn a
 * `docker exec -it` PTY into the user's container, and pipe stdio both ways. On
 * close, dump bash history from the container and POST it to Laravel for redaction
 * + persistence.
 *
 * Trust model:
 * - The token is signed by Laravel with LIFNA_SHELL_TOKEN_SECRET. We verify HMAC
 *   in constant time and reject anything that doesn't match.
 * - Laravel chooses the container name (it's in the signed payload). We never trust
 *   client input to specify a container — this prevents a token holder from pivoting
 *   to a different tenant's runtime.
 * - We enforce one-time use via an in-memory jti set with TTL.
 * - All authz (policy checks, agency permissions) lives in Laravel before the token
 *   is minted. The broker is a dumb pipe.
 */

const crypto = require('crypto');
const http = require('http');
const url = require('url');
const pty = require('node-pty');
const { WebSocketServer } = require('ws');

const PORT             = parseInt(process.env.PORT || '9223', 10);
const TOKEN_SECRET     = required('LIFNA_SHELL_TOKEN_SECRET');
const WEBHOOK_SECRET   = required('LIFNA_SHELL_WEBHOOK_SECRET');
const WEBHOOK_URL      = required('LIFNA_SHELL_WEBHOOK_URL');           // e.g. https://lifna.io/webhooks/shell/event
const DOCKER_BIN       = process.env.DOCKER_BIN || 'docker';
const SHELL_USER       = process.env.SHELL_USER || 'www-data';
const WORKDIR          = process.env.SHELL_WORKDIR || '/var/www/html';
// Only a site's own containers, never the router or another service on the host.
const TENANT_CONTAINER = /^(?!lifna-shell-broker$)lifna-[a-z0-9][a-z0-9-]*-[a-z0-9][a-z0-9-]*$/;
const MAX_MESSAGE_BYTES = 16 * 1024 * 1024;
const IDLE_TIMEOUT_MS  = (parseInt(process.env.IDLE_TIMEOUT_SECONDS || '900', 10)) * 1000;

function ignoreExpectedCloseError() {
    // The WebSocket or PTY may already be closed; cleanup remains best-effort.
}

function required(name) {
    const v = process.env[name];
    if (!v) { console.error(`Missing required env: ${name}`); process.exit(1); }
    return v;
}

function base64UrlDecode(s) {
    s = s.replace(/-/g, '+').replace(/_/g, '/');
    while (s.length % 4) s += '=';
    return Buffer.from(s, 'base64');
}

function constantTimeEq(a, b) {
    // Compare byte lengths: timingSafeEqual throws when they differ, and equal string lengths can hide that.
    const left = Buffer.from(a);
    const right = Buffer.from(b);
    return left.length === right.length && crypto.timingSafeEqual(left, right);
}

function verifyToken(token) {
    if (typeof token !== 'string' || token.split('.').length !== 2) return null;
    const [body, sig] = token.split('.');
    const expected = crypto.createHmac('sha256', TOKEN_SECRET).update(body).digest('base64')
        .replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    if (!constantTimeEq(expected, sig)) return null;
    let payload;
    try { payload = JSON.parse(base64UrlDecode(body).toString('utf8')); }
    catch { return null; }
    if (!payload.exp || !payload.jti || !payload.container) return null;
    if (payload.cmd !== undefined
        && (!Array.isArray(payload.cmd) || payload.cmd.length === 0 || !payload.cmd.every((a) => typeof a === 'string'))) return null;
    if (payload.exp < Math.floor(Date.now() / 1000)) return null;
    if (typeof payload.container !== 'string' || !TENANT_CONTAINER.test(payload.container)) return null;
    return payload;
}

const usedJtis = new Map();      // jti -> exp (epoch seconds)
function claimJti(jti, exp) {
    pruneJtis();
    if (usedJtis.has(jti)) return false;
    usedJtis.set(jti, exp);
    return true;
}
function pruneJtis() {
    const now = Math.floor(Date.now() / 1000);
    for (const [jti, exp] of usedJtis) if (exp < now) usedJtis.delete(jti);
}

function postEvent(payload) {
    const body = JSON.stringify(payload);
    const sig = 'sha256=' + crypto.createHmac('sha256', WEBHOOK_SECRET).update(body).digest('hex');
    const u = new URL(WEBHOOK_URL);
    const lib = u.protocol === 'https:' ? require('https') : require('http');
    const req = lib.request({
        method: 'POST', hostname: u.hostname, port: u.port || (u.protocol === 'https:' ? 443 : 80),
        path: u.pathname + u.search, headers: {
            'Content-Type': 'application/json',
            'Content-Length': Buffer.byteLength(body),
            'X-Lifna-Signature': sig,
        },
    }, (res) => {
        if (res.statusCode >= 400) console.error(`webhook ${payload.event} → ${res.statusCode}`);
        res.resume();
    });
    req.on('error', (e) => console.error(`webhook ${payload.event} error: ${e.message}`));
    req.write(body); req.end();
}

function dumpBashHistory(container, cb) {
    // Best-effort read of www-data's bash history. If the file doesn't exist or the
    // shell didn't write to it (e.g. session was too short), we just send empty.
    const { spawn } = require('child_process');
    const proc = spawn(DOCKER_BIN, ['exec', container, 'cat', '/var/www/.bash_history']);
    let out = '';
    proc.stdout.on('data', (d) => out += d.toString('utf8'));
    proc.on('error', () => cb(''));
    proc.on('close', () => cb(out));
}

// `bash --login` puts vendor/bin (drush) on PATH. A command is passed as
// positional args to `exec "$@"`, so it is never re-parsed by a shell.
function loginShellArgs(cmd) {
    return cmd ? ['/bin/bash', '--login', '-c', 'exec "$@"', 'lifna', ...cmd] : ['/bin/bash', '--login'];
}

// Non-interactive exec for the CLI: no PTY, so output is byte-exact and can be
// piped or redirected (e.g. `lifna exec site.main -- drush sql-dump > db.sql`).
// Frames: binary from client = stdin; {"type":"eof"} closes stdin. Binary to
// client is prefixed with one channel byte (1 = stdout, 2 = stderr); the last
// message is {"type":"exit","code":N}.
function runPipedExec(ws, payload) {
    const { spawn } = require('child_process');
    const startedAt = Date.now();
    let closeReason = 'unknown';
    let exitCode = null;
    let finished = false;

    const proc = spawn(DOCKER_BIN, [
        'exec', '-i', '-u', SHELL_USER, '-w', WORKDIR, payload.container,
        ...loginShellArgs(payload.cmd),
    ], { env: process.env });

    postEvent({ jti: payload.jti, event: 'connected' });

    let idleTimer = setTimeout(killForIdle, IDLE_TIMEOUT_MS);
    function bumpIdle() {
        clearTimeout(idleTimer);
        idleTimer = setTimeout(killForIdle, IDLE_TIMEOUT_MS);
    }
    function killForIdle() {
        closeReason = 'idle_timeout';
        try { proc.kill(); } catch { ignoreExpectedCloseError(); }
    }

    function forward(channel) {
        return (chunk) => {
            bumpIdle();
            try { ws.send(Buffer.concat([Buffer.from([channel]), chunk]), { binary: true }); } catch { ignoreExpectedCloseError(); }
        };
    }
    proc.stdout.on('data', forward(1));
    proc.stderr.on('data', forward(2));
    proc.stdin.on('error', ignoreExpectedCloseError);

    proc.on('error', (e) => {
        console.error(`[broker] exec spawn failed jti=${payload.jti}: ${e.message}`);
        closeReason = 'container_died';
    });

    proc.on('close', (code) => {
        clearTimeout(idleTimer);
        exitCode = code;
        if (closeReason === 'unknown') closeReason = 'command_finished';
        try { ws.send(JSON.stringify({ type: 'exit', code })); } catch { ignoreExpectedCloseError(); }
        try { ws.close(1000, closeReason); } catch { ignoreExpectedCloseError(); }
        finish();
    });

    ws.on('message', (raw, isBinary) => {
        bumpIdle();
        if (isBinary) { proc.stdin.write(raw); return; }
        try {
            const msg = JSON.parse(raw.toString('utf8'));
            if (msg.type === 'eof') proc.stdin.end();
        } catch { ignoreExpectedCloseError(); }
    });

    ws.on('close', (code, reasonBuf) => {
        if (reasonBuf?.toString?.('utf8') === 'user_quit' && closeReason === 'unknown') closeReason = 'user_quit';
        try { proc.kill(); } catch { ignoreExpectedCloseError(); }
        finish();
    });

    function finish() {
        if (finished) return;
        finished = true;
        postEvent({
            jti: payload.jti,
            event: 'ended',
            close_reason: closeReason,
            duration_seconds: Math.round((Date.now() - startedAt) / 1000),
            bash_history: null,
            exit_code: exitCode,
        });
    }
}

const server = http.createServer((req, res) => {
    if (req.url === '/healthz') { res.writeHead(200); res.end('ok'); return; }
    res.writeHead(404); res.end();
});

const wss = new WebSocketServer({ server, maxPayload: MAX_MESSAGE_BYTES });

wss.on('connection', (ws, req) => {
    const params = url.parse(req.url, true).query;
    const payload = verifyToken(params.token);
    if (!payload) { console.log('[broker] reject: invalid_token'); ws.close(4401, 'invalid_token'); return; }
    if (!claimJti(payload.jti, payload.exp)) { console.log('[broker] reject: jti_used', payload.jti); ws.close(4409, 'token_already_used'); return; }

    console.log(`[broker] connect jti=${payload.jti} container=${payload.container} user=${payload.sub}${payload.cmd ? ' exec' : ''}`);

    if (payload.cmd && payload.tty === false) {
        runPipedExec(ws, payload);
        return;
    }

    const startedAt = Date.now();
    // Default to "unknown" — only flip to user_quit if the client actually sends it.
    // Previously the default was 'user_quit', which painted every non-clean close as
    // a user action (eg PTY death looked like the user quit).
    let closeReason = 'unknown';
    let closed = false;

    // -i for stdin, -t for PTY allocation, -u for non-root, --workdir for CWD.
    // /bin/bash --login picks up /etc/profile so $PATH includes vendor/bin/drush.
    const ptyProc = pty.spawn(DOCKER_BIN, [
        'exec', '-i', '-t', '-u', SHELL_USER, '-w', WORKDIR, payload.container,
        ...loginShellArgs(payload.cmd),
    ], {
        name: 'xterm-256color',
        cols: 80,
        rows: 24,
        env: process.env,
    });

    postEvent({ jti: payload.jti, event: 'connected' });
    ws.send(JSON.stringify({ type: 'status', text: 'connected as ' + SHELL_USER }));

    let idleTimer = setTimeout(killForIdle, IDLE_TIMEOUT_MS);
    function bumpIdle() {
        clearTimeout(idleTimer);
        idleTimer = setTimeout(killForIdle, IDLE_TIMEOUT_MS);
    }
    function killForIdle() {
        closeReason = 'idle_timeout';
        try { ws.send(JSON.stringify({ type: 'status', text: 'idle timeout — closing' })); } catch { ignoreExpectedCloseError(); }
        try { ptyProc.kill(); } catch { ignoreExpectedCloseError(); }
    }

    ptyProc.onData((data) => {
        bumpIdle();
        try { ws.send(data); } catch { ignoreExpectedCloseError(); }
    });

    let ptyExitCode = null;
    ptyProc.onExit(({ exitCode, signal }) => {
        console.log(`[broker] pty exit jti=${payload.jti} code=${exitCode} signal=${signal} closed=${closed}`);
        ptyExitCode = exitCode;
        if (closed) return;
        if (payload.cmd) closeReason = 'command_finished';
        // The CLI exits with the remote code; the browser ignores unknown types.
        try { ws.send(JSON.stringify({ type: 'exit', code: exitCode })); } catch { ignoreExpectedCloseError(); }
        if (closeReason === 'unknown' && exitCode !== 0 && exitCode !== null) {
            closeReason = 'container_died';
        }
        try { ws.close(1000, closeReason); } catch { ignoreExpectedCloseError(); }
    });

    ws.on('message', (raw, isBinary) => {
        bumpIdle();
        if (!isBinary) {
            const s = raw.toString('utf8');
            // Resize messages are JSON; everything else is keystrokes.
            if (s.startsWith('{')) {
                try {
                    const msg = JSON.parse(s);
                    if (msg.type === 'resize'
                        && Number.isInteger(msg.cols) && msg.cols > 0
                        && Number.isInteger(msg.rows) && msg.rows > 0) {
                        try { ptyProc.resize(msg.cols, msg.rows); }
                        catch (e) { console.log(`[broker] resize failed: ${e.message}`); }
                        return;
                    }
                } catch { /* fall through */ }
            }
            ptyProc.write(s);
        } else {
            ptyProc.write(raw);
        }
    });

    ws.on('close', (code, reasonBuf) => {
        if (closed) return;
        closed = true;
        clearTimeout(idleTimer);

        const reasonFromClient = reasonBuf?.toString?.('utf8');
        if (reasonFromClient === 'user_quit') closeReason = 'user_quit';

        try { ptyProc.kill(); } catch { ignoreExpectedCloseError(); }

        const duration = Math.round((Date.now() - startedAt) / 1000);

        if (payload.cmd) {
            // A one-off command leaves no interactive history; the command itself is
            // already in the Action log Laravel wrote when it minted the token.
            postEvent({
                jti: payload.jti,
                event: 'ended',
                close_reason: closeReason,
                duration_seconds: duration,
                bash_history: null,
                exit_code: ptyExitCode,
            });
            return;
        }

        dumpBashHistory(payload.container, (history) => {
            postEvent({
                jti: payload.jti,
                event: 'ended',
                close_reason: closeReason,
                duration_seconds: duration,
                bash_history: history || null,
            });
        });
    });
});

server.listen(PORT, () => {
    console.log(`lifna shell-broker listening on :${PORT}`);
});
