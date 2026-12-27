const { test } = require('node:test');
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../services/shell-broker/server.js'), 'utf8');
const SECRET = 'test-secret';

// The broker's own packages are not installed here, so its server and terminal are stand-ins.
function loadVerifier() {
    const stubs = {
        http: { createServer: () => ({ listen() {} }) },
        'node-pty': {},
        ws: { WebSocketServer: class { on() {} } },
    };
    const context = vm.createContext({
        require: (name) => stubs[name] ?? require(name),
        process: { env: { LIFNA_SHELL_TOKEN_SECRET: SECRET, LIFNA_SHELL_WEBHOOK_SECRET: 'x', LIFNA_SHELL_WEBHOOK_URL: 'https://core.example/hook' }, exit() {} },
        console: { log() {}, error() {} }, Buffer, setTimeout, clearTimeout, URL,
    });
    vm.runInContext(source, context);
    return (token) => context.verifyToken(token);
}

function sign(payload) {
    const body = Buffer.from(JSON.stringify({ jti: 'a', exp: Math.floor(Date.now() / 1000) + 60, ...payload })).toString('base64url');
    return `${body}.${crypto.createHmac('sha256', SECRET).update(body).digest('base64url')}`;
}

test('accepts a signed token for a site container', () => {
    assert.equal(loadVerifier()(sign({ container: 'lifna-acme-main' })).container, 'lifna-acme-main');
});

test('rejects a signature with multi-byte characters instead of crashing', () => {
    const [body, signature] = sign({ container: 'lifna-acme-main' }).split('.');
    assert.equal(loadVerifier()(`${body}.${'é'.repeat(signature.length)}`), null);
});

test('rejects containers that are not a site', () => {
    for (const container of ['lifna-traefik', 'lifna-shell-broker', 'mysql', '--privileged', ['lifna-acme-main']]) {
        assert.equal(loadVerifier()(sign({ container })), null);
    }
});
