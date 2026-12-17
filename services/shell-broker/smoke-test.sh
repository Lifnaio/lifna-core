#!/usr/bin/env bash
set -euo pipefail
image="${1:-lifna/shell-broker:socket-check}"
target="lifna-shell-smoke-target-$$"
broker="lifna-shell-smoke-broker-$$"
trap 'docker logs "$broker" 2>&1 || true; docker rm -f "$broker" "$target" >/dev/null 2>&1 || true' EXIT
# The broker image is already local, so the target needs no registry pull.
docker run -d --name "$target" --entrypoint sleep "$image" 120 >/dev/null
docker run -d --name "$broker" \
  --group-add "$(stat -c '%g' /var/run/docker.sock)" \
  -v /var/run/docker.sock:/var/run/docker.sock \
  -e LIFNA_SHELL_TOKEN_SECRET=smoke-only-token \
  -e LIFNA_SHELL_WEBHOOK_SECRET=smoke-only-webhook \
  -e LIFNA_SHELL_WEBHOOK_URL=http://127.0.0.1:1/events \
  -e SHELL_WORKDIR=/tmp \
  -e TEST_CONTAINER="$target" \
  "$image" >/dev/null
docker exec "$broker" sh -c 'test "$(id -u)" != 0 && id && docker version'
docker exec "$broker" node -e '
  (async () => {
    for (let attempt = 0; attempt < 50; attempt++) {
      try { if ((await fetch("http://127.0.0.1:9223/healthz")).ok) return; } catch {}
      await new Promise(resolve => setTimeout(resolve, 100));
    }
    process.exit(1);
  })();
'
docker exec -i "$broker" node <<'JS'
const crypto = require('crypto');
const WebSocket = require('ws');
const body = Buffer.from(JSON.stringify({jti:crypto.randomUUID(), container:process.env.TEST_CONTAINER, sub:1, exp:Math.floor(Date.now()/1000)+60})).toString('base64url');
const signature = crypto.createHmac('sha256', process.env.LIFNA_SHELL_TOKEN_SECRET).update(body).digest('base64url');
const socket = new WebSocket('ws://127.0.0.1:9223/?token=' + body + '.' + signature);
const timer = setTimeout(() => { console.error('Shell smoke test timed out'); process.exit(1); }, 15000);
let output = '';
socket.on('open', () => socket.send("printf 'LIFNA_%s\\n' 'SOCKET_OK'; exit\r"));
socket.on('message', data => {
  output += data.toString();
  if (output.includes('LIFNA_SOCKET_OK')) {
    console.log('PASS: non-root broker executed a command through the tenant PTY');
    clearTimeout(timer);
    socket.close();
  }
});
socket.on('error', error => { console.error(error.message); process.exit(1); });
socket.on('close', () => { clearTimeout(timer); process.exit(output.includes('LIFNA_SOCKET_OK') ? 0 : 1); });
JS
docker exec -i "$broker" node <<'JS'
const crypto = require('crypto');
const WebSocket = require('ws');
const body = Buffer.from(JSON.stringify({jti:crypto.randomUUID(), container:process.env.TEST_CONTAINER, sub:1, exp:Math.floor(Date.now()/1000)+60, cmd:['sh', '-c', 'cat; echo "$1" >&2; exit 3', 'x', 'ERR_OK'], tty:false})).toString('base64url');
const signature = crypto.createHmac('sha256', process.env.LIFNA_SHELL_TOKEN_SECRET).update(body).digest('base64url');
const socket = new WebSocket('ws://127.0.0.1:9223/?token=' + body + '.' + signature);
const timer = setTimeout(() => { console.error('Exec smoke test timed out'); process.exit(1); }, 15000);
let stdout = '', stderr = '', exit = null;
socket.on('open', () => { socket.send(Buffer.from('STDIN_OK')); socket.send(JSON.stringify({type: 'eof'})); });
socket.on('message', (data, isBinary) => {
  if (isBinary) { (data[0] === 1 ? (s) => stdout += s : (s) => stderr += s)(data.subarray(1).toString()); return; }
  const msg = JSON.parse(data.toString());
  if (msg.type === 'exit') exit = msg.code;
});
socket.on('error', error => { console.error(error.message); process.exit(1); });
socket.on('close', () => {
  clearTimeout(timer);
  const ok = stdout === 'STDIN_OK' && stderr.trim() === 'ERR_OK' && exit === 3;
  console.log(ok ? 'PASS: piped exec streamed stdin, stdout, stderr and exit code' : `FAIL: ${JSON.stringify({stdout, stderr, exit})}`);
  process.exit(ok ? 0 : 1);
});
JS
