import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

function createPlayer(dataset = {}) {
    const source = readFileSync(new URL('../../public/js/scan-feedback.js', import.meta.url), 'utf8');
    const listeners = new Map();
    const requests = [], played = [], stopped = [];
    class AudioContext {
        state = 'running';
        destination = {};
        createGain() { return { gain: { value: 0 }, connect() {} }; }
        createDynamicsCompressor() {
            return { threshold: {}, knee: {}, ratio: {}, attack: {}, release: {}, connect() {} };
        }
        resume() { return Promise.resolve(); }
        decodeAudioData(bytes) { return Promise.resolve(bytes); }
        createBufferSource() {
            return {
                connect(output) { this.output = output; },
                start() { played.push([this.buffer, this.output.gain.value]); },
                stop() { stopped.push(this.buffer); },
            };
        }
    }
    const window = { AudioContext };
    vm.runInNewContext(source, {
        document: {
            currentScript: { dataset: { ok: '/audio/OK.mp3', ng: '/audio/NG.mp3', ...dataset } },
            addEventListener(name, handler) { listeners.set(name, handler); },
        },
        window,
        fetch(url) {
            requests.push(url);
            return Promise.resolve({ ok: true, arrayBuffer: () => Promise.resolve(url) });
        },
    });
    return { listeners, requests, played, stopped, player: window.ScanFeedback };
}

test('status navigation does not fetch scan audio, while scan controls prepare it', () => {
    const {listeners, requests} = createPlayer();
    const navigation = { closest: () => null };
    listeners.get('pointerdown')({ target: navigation });
    listeners.get('keydown')({ target: navigation });
    assert.deepEqual(requests, []);

    listeners.get('pointerdown')({ target: { closest: selector => selector.includes('[data-scan-feedback]') ? {} : null } });
    assert.deepEqual(requests, ['/audio/OK.mp3', '/audio/NG.mp3']);
});

test('opname prepares Duplikat once and plays it at native gain between boosted scan results', async () => {
    const duplicate = '/audio/Duplikat.mp3';
    const {listeners, requests, played, stopped, player} = createPlayer({duplicate});
    const target = { closest: () => ({}) };
    listeners.get('keydown')({target});
    listeners.get('pointerdown')({target});
    assert.deepEqual(requests, ['/audio/OK.mp3', '/audio/NG.mp3', duplicate]);
    await player.success();
    await player.duplicate();
    await player.error();
    assert.deepEqual(played, [['/audio/OK.mp3', 2], [duplicate, 1], ['/audio/NG.mp3', 2]]);
    assert.deepEqual(stopped, ['/audio/OK.mp3', duplicate]);
    assert.equal(requests.length, 3);
});
