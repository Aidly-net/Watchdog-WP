const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const script = fs.readFileSync(path.join(__dirname, '..', 'assets', 'js', 'aidly-website-watchdog-frontend.js'), 'utf8');

function captureError(message, stack, url = 'https://example.test/') {
    let body, request;
    const window = { location: { href: url } };
    const context = {
        window,
        location: window.location,
        navigator: {},
        aidlyWebsiteWatchdogFrontend: { endpoint: 'https://example.test/wp-json/aidly-website-watchdog/v1/js-error', nonce: 'rest-nonce' },
        fetch: (endpoint, options) => {
            request = { endpoint, options };
            body = options.body;
            return Promise.resolve({ ok: true });
        },
        Blob,
    };
    vm.runInNewContext(script, context);
    window.onerror(message, 'app.js', 1, 2, { stack });
    return { body, payload: JSON.parse(body), request };
}

test('sends the REST nonce with the authenticated error report', () => {
    const { request } = captureError('Boom', '');

    assert.equal(request.endpoint, 'https://example.test/wp-json/aidly-website-watchdog/v1/js-error');
    assert.equal(request.options.headers['X-WP-Nonce'], 'rest-nonce');
    assert.equal(request.options.keepalive, true);
});

test('preserves long messages and stack lines when the request fits', () => {
    const message = 'm'.repeat(1000);
    const stack = Array.from({ length: 20 }, (_, i) => `frame-${i}`).join('\n');
    const { payload } = captureError(message, stack);

    assert.equal(payload.message, message);
    assert.equal(payload.stack, stack);
});

test('keeps the first ten and last five frames when the request is oversized', () => {
    const frames = Array.from({ length: 30 }, (_, i) => `frame-${i}-${'x'.repeat(600)}`);
    const message = 'm'.repeat(5500);
    const { body, payload } = captureError(message, frames.join('\n'));

    assert.ok(Buffer.byteLength(body) <= 16384);
    assert.equal(payload.message, message);
    assert.deepEqual(payload.stack.split('\n'), [...frames.slice(0, 10), '.........', ...frames.slice(-5)]);
});

test('bounds escaped fields and each retained frame for oversized requests', () => {
    const frames = Array.from({ length: 30 }, (_, i) => `frame-${i}-${'😀'.repeat(1000)}`);
    const { body, payload } = captureError('"'.repeat(20000), frames.join('\n'), 'https://example.test/' + '\\'.repeat(20000));
    const sentFrames = payload.stack.split('\n');

    assert.ok(Buffer.byteLength(body) <= 16384);
    assert.equal(sentFrames.length, 16);
    assert.equal(sentFrames[10], '.........');
    assert.ok(sentFrames[0].startsWith('frame-0-'));
    assert.ok(sentFrames[15].startsWith('frame-29-'));
    assert.ok(sentFrames[0].endsWith('...[truncated]'));
    assert.ok(payload.message.endsWith('...[truncated]'));
    assert.ok(payload.url.endsWith('...[truncated]'));
});

test('notification recipient remains available and required in Cloud mode', () => {
    const script = fs.readFileSync(path.join(__dirname, '..', 'assets', 'js', 'settings.js'), 'utf8');
    let onChange;
    const method = { value: 'cloud', addEventListener: (_event, callback) => { onChange = callback; } };
    const recipient = { required: false };
    const cloudField = { disabled: false, type: 'text' };
    const cloudRow = { hidden: false, style: {}, querySelectorAll: () => [cloudField] };
    const document = {
        getElementById: (id) => id === 'aidly_website_watchdog_notification_method' ? method : recipient,
        querySelectorAll: () => [cloudRow],
        addEventListener: (_event, callback) => callback(),
    };
    vm.runInNewContext(script, { document });
    assert.equal(recipient.required, true);
    assert.equal(cloudRow.hidden, false);
    method.value = 'email';
    onChange();
    assert.equal(cloudRow.hidden, true);
    assert.equal(cloudField.disabled, true);
    assert.equal(recipient.required, true);
});
