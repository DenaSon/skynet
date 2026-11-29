import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const source = readFileSync(new URL('../../resources/js/live.js', import.meta.url), 'utf8')
    .replace(/^import .*;$/m, '');

for (const status of [401, 403, 419, 422, 429, 503, 500, 200]) {
    test(`Livewire error ${status} preserves safe recovery and never retries an action`, () => {
        let handler;
        let started = false;
        const locations = [];
        let prevented = false;
        vm.runInNewContext(source, {
            Livewire: {
                interceptRequest(register) {
                    assert.equal(started, false);
                    register({ onError(callback) { handler = callback; } });
                },
                start() { started = true; },
            },
            window: { location: { assign(url) { locations.push(url); } } },
        });
        assert.equal(started, true);
        handler({ response: { status }, preventDefault() { prevented = true; } });
        const recover = [401, 403, 419, 422, 429, 503].includes(status);
        assert.equal(prevented, recover);
        assert.deepEqual(locations, recover ? [`/?notice=${status}`] : []);
    });
}


test('opt-in timing records numeric diagnostics without sending or replaying requests', () => {
    const requests = [];
    let action;
    let time = 0;
    const logs = [];
    const window = { location: { assign() { assert.fail('Unexpected redirect'); } } };
    vm.runInNewContext(source, {
        window,
        document: { querySelector() { return {}; } },
        performance: { now() { return time; } },
        console: { info(event, value) { logs.push([event, value]); } },
        Livewire: {
            interceptRequest(callback) { requests.push(callback); },
            interceptAction(callback) { action = callback; },
            start() {},
        },
    });

    const hooks = {};
    action({
        action: { name: 'openService', params: ['PRIVATE'] },
        onSend(fn) { hooks.actionSend = fn; },
        onFinish(fn) { hooks.actionFinish = fn; },
    });
    requests[1]({
        onSend(fn) { hooks.requestSend = fn; },
        onResponse(fn) { hooks.response = fn; },
        onParsed(fn) { hooks.parsed = fn; },
        onFinish(fn) { hooks.requestFinish = fn; },
    });
    time = 5;
    hooks.actionSend();
    hooks.requestSend();
    time = 45;
    hooks.response({ response: { status: 200, headers: { get() { return 'Trace12345678901'; } } } });
    time = 50;
    hooks.parsed({ body: 'PRIVATE_RESPONSE' });
    time = 70;
    hooks.requestFinish();
    hooks.actionFinish();

    assert.equal(logs[0][1].trace, 'Trace12345678901');
    assert.equal(logs[0][1].response_ms, 40);
    assert.equal(logs[0][1].parsed_ms, 45);
    assert.equal(logs[1][1].action_ms, 70);
    assert.equal(logs[1][1].queue_ms, 5);
    assert.equal(JSON.stringify(logs).includes('PRIVATE'), false);
});
