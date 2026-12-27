import test from 'node:test';
import assert from 'node:assert/strict';
import {opnameFeedback} from '../../resources/js/stock-opname/feedback.mjs';
import {createOpnameQueue} from '../../resources/js/stock-opname/scan-queue.mjs';

test('individual scan sounds match the confirmed OK, duplicate and NG labels', () => {
    for (const [outcome, label, sound] of [['ok', 'OK', 'success'], ['duplicate', 'Duplikat', 'duplicate'], ['ng', 'NG', 'error']]) {
        assert.deepEqual(opnameFeedback({outcome, box_number: '00000001', message: 'Hasil scan'}, null), {
            outcome, label, sound, message: '00000001 · Hasil scan',
        });
    }
});

test('fast scans are sent sequentially and an NG does not block subsequent boxes', async () => {
    let release;
    const first = new Promise(resolve => { release = resolve; });
    const sent = [], saved = [], states = [];
    const queue = createOpnameQueue({
        send: async payload => { sent.push(payload); if (sent.length === 1) await first; return {outcome: payload.box_number === 'bad' ? 'ng' : 'ok'}; },
        acknowledge: data => saved.push(data.outcome), state: state => states.push(state),
    });
    const processing = queue.enqueue({box_number: 'bad', request_token: 'one'});
    queue.enqueue({box_number: '00000001', request_token: 'two'});
    assert.equal(sent.length, 1);
    assert.equal(queue.size(), 2);
    release();
    await processing;
    assert.deepEqual(saved, ['ng', 'ok']);
    assert.deepEqual(sent.map(row => row.request_token), ['one', 'two']);
    assert.equal(queue.size(), 0);
    assert.equal(states.at(-1).running, false);
});

test('a network failure retains the same token for retry and keeps newly scanned boxes in order', async () => {
    let fail = true;
    const requests = [], states = [], saved = [];
    const queue = createOpnameQueue({
        send: async payload => { requests.push({...payload}); if (fail) throw new Error('Offline'); return {outcome: 'ok'}; },
        acknowledge: data => saved.push(data), state: state => states.push(state),
    });
    await queue.enqueue({box_number: '00000001', request_token: 'original'});
    await queue.enqueue({box_number: '00000002', request_token: 'next'});
    assert.equal(states.at(-1).paused, true);
    assert.equal(requests.length, 1);
    assert.equal(queue.size(), 2);
    fail = false;
    await queue.retry();
    assert.deepEqual(requests.map(row => row.request_token), ['original', 'original', 'next']);
    assert.equal(queue.size(), 0);
    assert.equal(saved.length, 2);
    assert.equal(states.at(-1).error, '');
});

test('an early NG stays with its pasted list across later batches and a retry', async () => {
    const sent = [], states = [], acknowledged = [];
    const queue = createOpnameQueue({
        send: async payload => {
            sent.push(payload);
            if (sent.length === 2) throw new Error('Offline');
            return {outcome: 'ok', batch_ng: sent.length === 1 ? 1 : 0, batch_duplicates: sent.length === 3 ? 1 : 0};
        },
        acknowledge: (result, paste) => acknowledged.push(paste),
        state: state => states.push(state),
    });
    const batch = {scans: [
        {box_number: '00000001', request_token: 'one'},
        {box_number: '00000002', request_token: 'two'},
    ]};
    const nextBatch = {scans: [{box_number: '00000003', request_token: 'three'}]};
    const manual = {box_number: '00000004', request_token: 'four'};
    const cleanBatch = {scans: [{box_number: '00000005', request_token: 'five'}]};

    await queue.enqueuePaste([...batch.scans, ...nextBatch.scans], 2);
    await queue.enqueue(manual);
    await queue.enqueuePaste(cleanBatch.scans, 2);
    assert.deepEqual(states.at(-1).pending, ['00000003', '00000004', '00000005']);
    assert.equal(states.at(-1).paused, true);
    assert.deepEqual(acknowledged, [{total: 3, ng: 1, duplicates: 0, done: false}]);
    await queue.retry();
    assert.deepEqual(sent, [batch, nextBatch, nextBatch, manual, cleanBatch]);
    assert.deepEqual(acknowledged, [
        {total: 3, ng: 1, duplicates: 0, done: false},
        {total: 3, ng: 1, duplicates: 1, done: true},
        null,
        {total: 1, ng: 0, duplicates: 0, done: true},
    ]);
    assert.deepEqual(acknowledged.map(paste => opnameFeedback({outcome: 'ok'}, paste)?.sound),
        [undefined, 'error', 'success', 'success']);
    assert.equal(queue.size(), 0);
});

test('a duplicate in an earlier batch sounds once after the full paste, even after retry', async () => {
    const feedback = [];
    let attempt = 0;
    const queue = createOpnameQueue({
        send: async () => {
            attempt++;
            if (attempt === 2) throw new Error('Offline');
            return {outcome: 'ok', batch_ng: 0, batch_duplicates: attempt === 1 ? 1 : 0};
        },
        acknowledge: (data, paste) => {
            const result = opnameFeedback(data, paste);
            if (result) feedback.push(result);
        },
        state() {},
    });
    const scans = ['00000001', '00000002', '00000003'].map(box_number => ({box_number}));
    await queue.enqueuePaste(scans, 2);
    assert.deepEqual(feedback, []);
    await queue.retry();
    assert.deepEqual(feedback, [{
        outcome: 'duplicate', label: 'Duplikat', sound: 'duplicate', message: '3 ID diperiksa, 0 NG, 1 duplikat.',
    }]);
});

test('inconsistent batch counts pause the queue without playing a false result', async () => {
    const states = [], saved = [];
    const queue = createOpnameQueue({
        send: async () => ({outcome: 'ok', batch_ng: 1, batch_duplicates: 1}),
        acknowledge: result => saved.push(result),
        state: state => states.push(state),
    });
    await queue.enqueuePaste([{box_number: '00000001'}], 50);
    assert.equal(states.at(-1).paused, true);
    assert.equal(queue.size(), 1);
    assert.deepEqual(saved, []);
});
