import test from 'node:test';
import assert from 'node:assert/strict';
import {createOpnameQueue} from '../../resources/js/stock-opname/scan-queue.mjs';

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
            return {outcome: 'ok', batch_ng: sent.length === 1 ? 1 : 0};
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
    assert.deepEqual(acknowledged, [{total: 3, ng: 1, done: false}]);
    await queue.retry();
    assert.deepEqual(sent, [batch, nextBatch, nextBatch, manual, cleanBatch]);
    assert.deepEqual(acknowledged, [
        {total: 3, ng: 1, done: false},
        {total: 3, ng: 1, done: true},
        null,
        {total: 1, ng: 0, done: true},
    ]);
    assert.equal(queue.size(), 0);
});
