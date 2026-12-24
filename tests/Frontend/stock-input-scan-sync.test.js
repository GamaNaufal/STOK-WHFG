import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

function createElement(id, initial = {}) {
    const listeners = new Map();
    const attrs = new Map();
    return {
        id,
        value: '',
        textContent: '',
        innerHTML: '',
        disabled: Boolean(initial.disabled),
        checked: Boolean(initial.checked),
        hidden: Boolean(initial.hidden),
        focused: 0,
        style: { display: '' },
        className: '',
        dataset: {},
        children: [],
        get childElementCount() { return this.children.length; },
        addEventListener(name, handler) {
            if (!listeners.has(name)) listeners.set(name, []);
            listeners.get(name).push(handler);
        },
        dispatch(name, event = {}) {
            for (const handler of listeners.get(name) || []) {
                handler.call(this, {
                    preventDefault() {},
                    stopPropagation() {},
                    ...event,
                });
            }
        },
        focus() {
            this.focused += 1;
        },
        setAttribute(name, value) {
            attrs.set(name, value);
        },
        removeAttribute(name) {
            attrs.delete(name);
        },
        getAttribute(name) {
            return attrs.get(name);
        },
        appendChild(child) {
            this.children.push(child);
        },
        replaceChildren(...children) {
            this.children = children;
        },
        contains() {
            return false;
        },
        checkValidity() {
            return true;
        },
        reportValidity() {},
    };
}

function setupPage({ getPalletDataResponse, ajaxResponder }) {
    const source = readFileSync(
        new URL('../../public/js/pages/operator-stock-input.js', import.meta.url),
        'utf8',
    );

    const elements = new Map();
    const init = (id, opts) => {
        const el = createElement(id, opts);
        elements.set(id, el);
        return el;
    };

    const barcodeInput = init('barcodeInput', { disabled: false });
    const partInput = init('partInput', { disabled: true });
    const barcodeSubmitBtn = init('barcodeSubmitBtn', { disabled: false });
    const partSubmitBtn = init('partSubmitBtn', { disabled: true });
    init('scanForm');
    init('info-box');
    init('info-text');
    init('error-message');
    init('error-text');
    init('barcode-status');
    init('barcode-status-text');
    init('barcode-error');
    init('barcode-error-text');
    init('part-status');
    init('part-status-text');
    init('part-error');
    init('part-error-text');
    init('step-2');
    init('step-3');
    init('palletModeNew', { checked: true });
    init('palletModeExisting', { checked: false });
    init('clear-pallet-btn');
    init('cancel-btn');
    init('save-btn');
    init('display_pallet_number');
    init('box_count');
    init('itemsList');
    init('palletSaveStatus');
    init('boxInputStatus');

    const docListeners = new Map();
    const timers = [];
    const feedback = { ok: 0, ng: 0 };

    const document = {
        activeElement: barcodeInput,
        body: {},
        getElementById(id) {
            return elements.get(id) || null;
        },
        createElement(tag) {
            return createElement(tag);
        },
        addEventListener(name, handler) {
            if (!docListeners.has(name)) docListeners.set(name, []);
            docListeners.get(name).push(handler);
        },
    };

    const window = {
        stockInputConfig: {
            csrfToken: 'test-token',
            scanBarcodeUrl: '/stock-input/scan-barcode',
            scanPartUrl: '/stock-input/scan-part',
            getPalletDataUrl: '/stock-input/get-pallet-data',
            clearSessionUrl: '/stock-input/clear-session',
            storeUrl: '/stock-input/store',
            indexUrl: '/stock-input',
            locationSearchUrl: '/api/locations/search',
        },
        ScanFeedback: {
            success() { feedback.ok += 1; },
            error() { feedback.ng += 1; },
        },
        location: { origin: 'http://localhost', href: 'http://localhost/stock-input' },
    };

    const $ = {
        ajax(options) {
            ajaxResponder(options);
        },
    };

    vm.runInNewContext(source, {
        window,
        document,
        $,
        fetch(url) {
            if (url === '/stock-input/get-pallet-data') {
                return Promise.resolve({
                    ok: true,
                    json: () => Promise.resolve(getPalletDataResponse),
                });
            }
            return Promise.resolve({ ok: true, json: () => Promise.resolve({}) });
        },
        sessionStorage: { getItem: () => null, removeItem() {}, setItem() {} },
        setTimeout(fn) {
            timers.push(fn);
            return timers.length;
        },
        clearTimeout() {},
        console,
        URL,
        FormData: class {},
        WarehouseAlert: { confirm() {} },
        showToast() {},
    });

    const flushTimers = () => {
        while (timers.length) {
            timers.shift()();
        }
    };

    const triggerDomReady = async () => {
        for (const handler of docListeners.get('DOMContentLoaded') || []) {
            handler();
        }
        await new Promise((resolve) => setImmediate(resolve));
        await new Promise((resolve) => setImmediate(resolve));
    };

    return {
        elements,
        barcodeInput,
        partInput,
        barcodeSubmitBtn,
        partSubmitBtn,
        feedback,
        flushTimers,
        triggerDomReady,
    };
}

test('barcode scan error requiring part unlocks and focuses part input', () => {
    const ctx = setupPage({
        getPalletDataResponse: { success: false, expected_step: 'barcode', pending_box_number: null },
        ajaxResponder(options) {
            if (options.url === '/stock-input/scan-barcode') {
                options.error({
                    responseJSON: {
                        success: false,
                        message: 'Selesaikan scan No Part untuk box sebelumnya terlebih dahulu.',
                        expected_step: 'part',
                        pending_box_number: '00123456',
                    },
                });
                options.complete();
            }
        },
    });

    ctx.barcodeInput.value = '00123457';
    ctx.barcodeInput.dispatch('keydown', { key: 'Enter', keyCode: 13 });
    ctx.flushTimers();

    assert.equal(ctx.barcodeInput.disabled, true);
    assert.equal(ctx.barcodeSubmitBtn.disabled, true);
    assert.equal(ctx.partInput.disabled, false);
    assert.equal(ctx.partSubmitBtn.disabled, false);
    assert.equal(ctx.partInput.focused, 1);
    assert.equal(ctx.feedback.ng, 1);
    assert.match(ctx.elements.get('barcode-error-text').textContent, /00123456/);
});

test('part scan error requiring box unlocks and focuses barcode input', () => {
    const ctx = setupPage({
        getPalletDataResponse: { success: false, expected_step: 'barcode', pending_box_number: null },
        ajaxResponder(options) {
            if (options.url === '/stock-input/scan-part') {
                options.error({
                    responseJSON: {
                        success: false,
                        message: 'Scan box terlebih dahulu.',
                        expected_step: 'barcode',
                        pending_box_number: null,
                    },
                });
                options.complete();
            }
        },
    });

    ctx.barcodeInput.disabled = true;
    ctx.barcodeSubmitBtn.disabled = true;
    ctx.partInput.disabled = false;
    ctx.partSubmitBtn.disabled = false;
    ctx.partInput.value = 'PART-001';
    ctx.partInput.dispatch('keydown', { key: 'Enter', keyCode: 13 });
    ctx.flushTimers();

    assert.equal(ctx.barcodeInput.disabled, false);
    assert.equal(ctx.barcodeSubmitBtn.disabled, false);
    assert.equal(ctx.partInput.disabled, true);
    assert.equal(ctx.partSubmitBtn.disabled, true);
    assert.equal(ctx.barcodeInput.focused, 1);
    assert.equal(ctx.feedback.ng, 1);
});

test('page load restores pending box part step and focuses part input', async () => {
    const ctx = setupPage({
        getPalletDataResponse: {
            success: true,
            expected_step: 'part',
            pending_box_number: '00123456',
            pallet: {
                id: 1,
                pallet_number: 'PLT-001',
                source: 'new',
                has_stock_location: false,
                warehouse_location: null,
                boxes: [],
                total_boxes: 0,
            },
        },
        ajaxResponder(options) {
            if (options.url === '/stock-input/get-pallet-data') {
                options.success({
                    success: true,
                    expected_step: 'part',
                    pending_box_number: '00123456',
                    pallet: {
                        id: 1,
                        pallet_number: 'PLT-001',
                        source: 'new',
                        has_stock_location: false,
                        warehouse_location: null,
                        boxes: [],
                        total_boxes: 0,
                    },
                });
            }
        },
    });

    await ctx.triggerDomReady();
    ctx.flushTimers();

    assert.equal(ctx.barcodeInput.disabled, true);
    assert.equal(ctx.barcodeSubmitBtn.disabled, true);
    assert.equal(ctx.partInput.disabled, false);
    assert.equal(ctx.partSubmitBtn.disabled, false);
    assert.equal(ctx.partInput.focused, 1);
    assert.match(ctx.elements.get('barcode-status-text').textContent, /00123456/);
    assert.equal(ctx.elements.get('info-text').textContent, 'Palet aktif ditemukan.');
});

test('confirmed part clears the pending prompt and a late pallet response cannot switch the scanner', () => {
    const pallet = { id: 1, pallet_number: 'PLT-001', boxes: [], total_boxes: 0 };
    let refresh;
    const ctx = setupPage({
        ajaxResponder(options) {
            if (options.url === '/stock-input/get-pallet-data') {
                refresh = options.success;
                return;
            }
            const isBox = options.url === '/stock-input/scan-barcode';
            options.success({ success: true, pallet_id: 1, box_number: options.data.barcode,
                part_number: 'PART-001', expected_step: isBox ? 'part' : 'barcode' });
            options.complete();
        },
    });
    const enter = (field, value) => {
        field.value = value;
        field.dispatch('keydown', { key: 'Enter' });
    };

    enter(ctx.barcodeInput, '00123456');
    assert.match(ctx.elements.get('barcode-status-text').textContent, /Lanjut scan No Part/);
    enter(ctx.partInput, 'PART-001');
    assert.equal(ctx.elements.get('barcode-status').style.display, 'none');
    assert.match(ctx.elements.get('part-status-text').textContent, /Lanjut scan ID Box/);
    assert.equal(ctx.barcodeInput.focused, 1);
    assert.equal(ctx.feedback.ok, 2);

    enter(ctx.barcodeInput, '00123457');
    refresh({ success: true, expected_step: 'barcode', pallet });
    assert.equal(ctx.barcodeInput.disabled, true);
    assert.equal(ctx.partInput.disabled, false);
    assert.match(ctx.elements.get('barcode-status-text').textContent, /00123457/);
});

test('late initial state cannot overwrite a scan already accepted by the server', async () => {
    let restore;
    const ctx = setupPage({
        getPalletDataResponse: new Promise(resolve => { restore = resolve; }),
        ajaxResponder(options) {
            options.success({ success: true, expected_step: 'part', box_number: '00123456' });
            options.complete();
        },
    });
    const ready = ctx.triggerDomReady();
    ctx.barcodeInput.value = '00123456';
    ctx.barcodeInput.dispatch('keydown', { key: 'Enter' });
    restore({ success: false, expected_step: 'barcode' });
    await ready;
    assert.equal(ctx.barcodeInput.disabled, true);
    assert.equal(ctx.partInput.disabled, false);
    assert.equal(ctx.partInput.focused, 1);
});

test('150 box and part pairs append 150 rows without requesting the full pallet', () => {
    let pending;
    let confirmed = 0;
    let requests = 0;
    const ctx = setupPage({
        ajaxResponder(options) {
            requests++;
            if (options.url === '/stock-input/scan-barcode') {
                pending = options.data.barcode;
                options.success({ success: true, pallet_id: 1, box_number: pending, expected_step: 'part' });
            } else {
                assert.equal(options.url, '/stock-input/scan-part');
                options.success({ success: true, pallet_id: 1, pallet_number: 'PLT-150', box_number: pending,
                    part_number: options.data.part_number, pcs_quantity: 12, qty_box: 12,
                    boxes_in_pallet: ++confirmed, expected_step: 'barcode' });
            }
            options.complete();
        },
    });
    for (let i = 1; i <= 150; i++) {
        ctx.barcodeInput.value = String(i).padStart(8, '0');
        ctx.barcodeInput.dispatch('keydown', { key: 'Enter' });
        ctx.partInput.value = 'PART-150';
        ctx.partInput.dispatch('keydown', { key: 'Enter' });
    }

    const rows = ctx.elements.get('itemsList').children;
    assert.equal(requests, 300);
    assert.equal(rows.length, 150);
    assert.match(rows[0].innerHTML, /00000001/);
    assert.match(rows[149].innerHTML, /00000150/);
    assert.equal(ctx.feedback.ok, 300);
    assert.equal(ctx.elements.get('box_count').textContent, 150);
});
