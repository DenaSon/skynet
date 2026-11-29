import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const template = readFileSync(new URL('../../resources/views/live/entry.blade.php', import.meta.url), 'utf8');
const source = template.match(/<script>([\s\S]*?)<\/script>/)[1];
const raw = 'user=%7B%22id%22%3A123%7D&auth_date=1795900000&hash=example%2Bencoded';
const hash = '#tgWebAppData=' + encodeURIComponent(raw) + '&tgWebAppVersion=9.0';

function launch({ fragment = '', legacy = false, closed = false, demo = false, throws = false } = {}) {
    let clock = 0;
    let id = 0;
    const timers = new Map();
    const events = {};
    const calls = [];
    const sdk = {};
    const status = { textContent: '', setAttribute(name) { this[name] = true; } };
    const recovery = { hidden: true };
    const form = {
        elements: { init_data: { value: '' } },
        submit() { calls.push(['legacy', this.elements.init_data.value]); },
    };
    if (!legacy) form.requestSubmit = function () {
        calls.push(['modern', this.elements.init_data.value]);
        if (throws) throw Error('uncertain navigation');
    };
    const entry = { getAttribute(name) { return (name === 'data-closed' ? closed : demo) ? '1' : '0'; } };
    const window = {
        location: { hash: fragment },
        setTimeout(fn, delay) { timers.set(++id, { fn, at: clock + delay }); return id; },
        clearTimeout(key) { timers.delete(key); },
        addEventListener(name, fn) { events[name] = fn; },
    };
    vm.runInNewContext(source, {
        window,
        document: {
            getElementById(name) { return ({ entry, status, 'entry-recovery': recovery, 'telegram-login': form })[name]; },
            createElement() { return sdk; },
            head: { appendChild(element) { assert.equal(element.async, true); } },
        },
    });
    function tick(ms) {
        const until = clock + ms;
        while (true) {
            const next = [...timers.entries()].sort((a, b) => a[1].at - b[1].at)[0];
            if (!next || next[1].at > until) break;
            timers.delete(next[0]);
            clock = next[1].at;
            next[1].fn();
        }
        clock = until;
    }
    function load(data = raw, extra = {}) {
        window.Telegram = { WebApp: { initData: data, ready() {}, ...extra } };
        sdk.onload();
    }
    return { sdk, calls, status, recovery, form, tick, load, events };
}

test('normal SDK path submits original signed payload once even with duplicate callbacks', () => {
    const t = launch({ fragment: hash });
    t.load();
    t.load();
    t.tick(2000);
    assert.deepEqual(t.calls, [['modern', raw]]);
});

test('blocked SDK uses the exact raw fragment after two seconds, without double decoding', () => {
    const t = launch({ fragment: hash });
    t.tick(1999);
    assert.equal(t.calls.length, 0);
    t.tick(1);
    t.load();
    assert.deepEqual(t.calls, [['modern', raw]]);
});

test('failed SDK falls back to native legacy submit, and no retry on timeout', () => {
    const t = launch({ fragment: hash, legacy: true });
    t.sdk.onerror();
    t.tick(15000);
    t.sdk.onerror();
    assert.deepEqual(t.calls, [['legacy', raw]]);
    assert.equal(t.recovery.hidden, false);
    assert.equal(t.form.elements.init_data.value, '');
});

test('missing, malformed and duplicate raw fragments fail closed after SDK failure', () => {
    for (const fragment of ['', '#tgWebAppData=%ZZ', hash + '&tgWebAppData=second']) {
        const t = launch({ fragment });
        t.sdk.onerror();
        assert.equal(t.recovery.hidden, false);
        assert.equal(t.calls.length, 0);
    }
});

test('SDK timeout without a signed payload shows recovery; late load never submits', () => {
    const t = launch();
    t.tick(15000);
    assert.equal(t.recovery.hidden, false);
    t.load();
    assert.equal(t.calls.length, 0);
});

test('browser with no init data shows clear bot-only fallback', () => {
    const t = launch();
    t.load('');
    assert.match(t.status.textContent, /بات فروش/);
    assert.equal(t.recovery.hidden, false);
    assert.equal(t.calls.length, 0);
});

test('uncertain submission and back-forward restore never replay credentials', () => {
    const t = launch({ fragment: hash, throws: true });
    t.load();
    t.sdk.onerror();
    t.events.pageshow({ persisted: true });
    assert.equal(t.calls.length, 1);
    assert.equal(t.recovery.hidden, false);
    assert.equal(t.form.elements.init_data.value, '');
});

test('closed demo never submits even with valid init data and closes the native app', () => {
    let closes = 0;
    const t = launch({ closed: true, demo: true, fragment: hash });
    t.load(raw, { platform: 'android', close() { closes++; } });
    t.tick(20000);
    assert.equal(closes, 1);
    assert.equal(t.calls.length, 0);
});
