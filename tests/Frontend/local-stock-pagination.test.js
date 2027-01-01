import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import test from 'node:test';
import {runInNewContext} from 'node:vm';
import {initStockSuggestions} from '../../public/js/pages/local-stock-suggestions.mjs';

class Element extends EventTarget {
    children = [];
    style = {};
    value = '';
    append(...elements) { this.children.push(...elements); }
    replaceChildren(...elements) { this.children = elements; }
    setAttribute(name, value) { this[name] = value; }
    getAttribute(name) { return this[name]; }
    querySelectorAll(tag) { return this.children.filter(child => child.tag === tag); }
    focus() { this.focused = true; }
}

test('stock suggestions cancel stale reads, stay in scope and submit the chosen ID', async t => {
    t.mock.timers.enable({apis: ['setTimeout']});
    const doc = new Element(), region = new Element(), searchInput = new Element();
    const searchDropdown = new Element(), searchForm = new Element(), requests = [];
    doc.createElement = tag => Object.assign(new Element(), {tag});
    globalThis.document = doc;
    globalThis.location = {href: 'https://example.test/stock-view'};
    t.after(() => { delete globalThis.document; delete globalThis.location; });
    searchInput.closest = () => region;
    let submitted;
    searchForm.requestSubmit = () => { submitted = searchInput.value; };
    initStockSuggestions({searchInput, searchDropdown, searchForm, viewMode: 'not_full',
        suggestionsUrl: '/stock-view/suggestions',
        fetchRead: (url, {signal}) => new Promise(resolve => requests.push({url, signal,
            reply: value => resolve({ok: true, json: () => [{value, types: ['ID Box']}]})}))});
    const type = value => {
        searchInput.value = value;
        searchInput.dispatchEvent(new Event('input'));
        t.mock.timers.tick(180);
    };
    type('');
    type('000');
    type('00000051');
    assert.equal(requests.length, 2);
    assert.equal(requests[0].signal.aborted, true);
    assert.equal(requests[1].url.searchParams.get('not_full'), '1');
    assert.equal(requests[1].url.searchParams.get('q'), '00000051');
    requests[1].reply('00000051');
    await new Promise(resolve => setImmediate(resolve));
    requests[0].reply('00000001');
    await new Promise(resolve => setImmediate(resolve));
    region.dispatchEvent(Object.assign(new Event('keydown'), {key: 'ArrowDown'}));
    const button = searchDropdown.children[0];
    assert.equal(button.focused, true);
    button.dispatchEvent(new Event('click'));
    assert.equal(submitted, '00000051');
    assert.equal(searchInput['aria-expanded'], 'false');
});

test('select page retains previous box IDs and unselecting affects only the current page', () => {
    const script = readFileSync(new URL('../../public/js/pages/stock-bulk-delete.js', import.meta.url), 'utf8');
    const saved = new Map();
    const sessionStorage = {getItem: key => saved.get(key), setItem: (key, value) => saved.set(key, value)};
    function loadPage(values) {
        const listeners = {}, controls = {};
        const boxes = values.map(value => Object.assign(new Element(), {value}));
        const dialog = Object.assign(new Element(), {showModal() {}});
        const root = {dataset: {storageKey: 'local-user'}, querySelector: () => dialog};
        const document = {
            getElementById: id => id === 'stock-bulk-delete' ? root : null,
            querySelector: selector => controls[selector] ??= new Element(),
            querySelectorAll: selector => selector === '[data-bulk-box]' ? boxes : [],
            addEventListener: (name, callback) => { listeners[name] = callback; },
        };
        runInNewContext(script, {document, sessionStorage});
        const toggle = {matches: selector => selector === '[data-bulk-toggle]'};
        return {
            boxes,
            toggle: () => listeners.click({target: {closest: () => toggle}}),
            select: checked => listeners.change({target: {checked, matches: selector => selector === '[data-bulk-page]'}}),
            count: () => controls['[data-bulk-count]'].textContent,
        };
    }
    const first = loadPage(['00000001', '00000002']);
    first.toggle();
    first.select(true);
    const last = loadPage(['00000051']);
    assert.equal(last.count(), '2 box dipilih');
    assert.equal(last.boxes[0].checked, false);
    last.select(true);
    assert.equal(last.count(), '3 box dipilih');
    last.select(false);
    const back = loadPage(['00000001', '00000002']);
    assert.equal(back.count(), '2 box dipilih');
    assert.ok(back.boxes.every(box => box.checked));
});
