const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

const source = fs.readFileSync(path.join(__dirname, '../../resources/views/environments/partials/shell-modal.blade.php'), 'utf8').match(/<script>([\s\S]*?)<\/script>/)[1];

function setup() {
    const elements = new Map();
    function element(id) {
        if (!elements.has(id)) {
            const classes = new Set(['hidden']);
            elements.set(id, {
                dataset: {}, handlers: {}, attributes: {}, textContent: '', disabled: false,
                classList: { add: c => classes.add(c), remove: c => classes.delete(c), contains: c => classes.has(c) },
                setAttribute(name, value) { this.attributes[name] = value; },
                addEventListener(name, callback) { this.handlers[name] = callback; },
                click() { if (!this.disabled) this.handlers.click?.(); },
                focus() {},
            });
        }
        return elements.get(id);
    }
    const open = element('open');
    open.dataset = { startUrl: '/shell/start', envName: 'develop', isProd: '0' };
    const quick = element('quick');
    quick.dataset.shellCmd = 'drush status';
    const sockets = [], terminals = [], pending = [];
    class Socket {
        static OPEN = 1;
        constructor() { this.readyState = 0; this.sent = []; sockets.push(this); }
        send(data) { assert.equal(this.readyState, 1, 'never send to a disconnected socket'); this.sent.push(data); }
        close() { this.readyState = 3; }
    }
    class Terminal {
        constructor() { this.inputs = new Set(); this.output = []; this.cols = 80; this.rows = 24; terminals.push(this); }
        loadAddon() {}
        open() {}
        clear() {}
        focus() {}
        write(data) { this.output.push(data); }
        writeln(data) { this.output.push(data); }
        onData(callback) { this.inputs.add(callback); return { dispose: () => this.inputs.delete(callback) }; }
        type(data) { for (const callback of this.inputs) callback(data); }
    }
    vm.runInNewContext(source, {
        document: {
            querySelectorAll: selector => selector === '[data-shell-open]' ? [open] : [quick],
            getElementById: element,
            querySelector: () => ({ content: 'test-csrf' }),
            addEventListener() {},
        },
        window: { confirm: () => true }, Terminal, WebSocket: Socket,
        FitAddon: { FitAddon: class { fit() {} } },
        WebLinksAddon: { WebLinksAddon: class {} },
        ResizeObserver: class { observe() {} disconnect() {} },
        requestAnimationFrame: callback => callback(),
        fetch: () => new Promise(resolve => pending.push(resolve)),
    });
    async function issue() {
        pending.shift()({ ok: true, json: async () => ({ ws_url: 'wss://app.example.com/shell', token: 'test', site_name: 'Demo', env_name: 'develop' }) });
        await new Promise(resolve => setImmediate(resolve));
    }
    return { element, open, quick, sockets, terminals, issue };
}

test('typing and quick commands wait for a connection and send once after reopening', async () => {
    const h = setup();
    h.open.click();
    await h.issue();
    const terminal = h.terminals[0], first = h.sockets[0];
    terminal.type('before');
    h.quick.click();
    assert.deepEqual(first.sent, []);
    first.readyState = 1;
    first.onopen();
    terminal.type('pwd');
    h.quick.click();
    assert.deepEqual(first.sent.slice(1), ['pwd', 'drush status']);
    assert.equal(h.element('shell-modal').attributes['aria-hidden'], 'false');
    h.element('shell-close').click();
    assert.equal(h.element('shell-modal').attributes['aria-hidden'], 'true');
    terminal.type('closed');
    h.open.click();
    await h.issue();
    const second = h.sockets[1];
    second.readyState = 1;
    second.onopen();
    first.onclose();
    terminal.type('once');
    assert.deepEqual(second.sent.slice(1), ['once']);
});

test('connection failures show an error and do not send keystrokes', async () => {
    const h = setup();
    h.open.click();
    await h.issue();
    const socket = h.sockets[0];
    socket.readyState = 3;
    socket.onerror();
    h.terminals[0].type('ignored');
    h.quick.click();
    assert.equal(h.quick.disabled, true);
    assert.match(h.terminals[0].output.join(''), /Unable to connect to the console server/);
    assert.deepEqual(socket.sent, []);
});

test('closing before the session response arrives does not open a socket', async () => {
    const h = setup();
    h.open.click();
    h.element('shell-close').click();
    await h.issue();
    assert.equal(h.sockets.length, 0);
});
