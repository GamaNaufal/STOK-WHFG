import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const flush = () => new Promise(setImmediate);
const clipboardScript = readFileSync(new URL('../../public/js/pages/local-delivery-scan-clipboard.js', import.meta.url), 'utf8');

function setup(view, serverBlocked = view === 'scan') {
    const source = readFileSync(new URL(`../../resources/views/operator/delivery/${view}.blade.php`, import.meta.url), 'utf8');
    const script = source.match(/<script>([\s\S]*?)<\/script>/)?.[1];
    const elements = new Map();
    const requests = [];
    const pageEvents = {};
    let activeElement = null;
    const selection = { isCollapsed: true };
    const element = (id) => {
        if (!elements.has(id)) {
            const classes = new Set();
            elements.set(id, {
                disabled: false, hidden: true, value: '', textContent: '1', innerHTML: '',
                dataset: { canCancelBlocked: '0' },
                classList: {
                    add(name) { classes.add(name); },
                    remove(name) { classes.delete(name); },
                    contains(name) { return classes.has(name); },
                },
                addEventListener(name, callback) { this[name] = callback; },
                setAttribute(name, value) { this[name] = value; },
                closest(selector) { return selector === '[data-local-delivery-scan]' ? element('scanPage') : null; },
                focus() { activeElement = this; },
            });
        }
        return elements.get(id);
    };
    const context = vm.createContext({
        Promise,
        window: { ScanFeedback: { success() {}, error() {} }, getSelection: () => selection },
        document: {
            getElementById: element,
            get activeElement() { return activeElement; },
            querySelectorAll() { return []; },
            addEventListener(name, callback) { pageEvents[name] = callback; },
        },
        fetch: async (_url, options) => {
            requests.push(JSON.parse(options.body));
            return {
                status: 422,
                json: async () => serverBlocked
                    ? { success: false, message: 'Sesi diblokir.', session_status: 'blocked' }
                    : { success: false, message: 'Box tidak sesuai.', session_status: null },
            };
        },
        setTimeout() {},
        showToast() {},
    });
    assert.match(source, /local-delivery-scan-clipboard\.js/);
    vm.runInContext(clipboardScript, context);
    vm.runInContext(script, context);
    return { element, requests, pageEvents, selection, get activeElement() { return activeElement; } };
}

function dispatch(handler, fields = {}) {
    let prevented = false;
    handler({ ...fields, preventDefault() { prevented = true; } });
    return prevented;
}

for (const view of ['verify-scan', 'scan']) {
    test(`${view}: mouse click in the scan area returns focus only during active scanning`, () => {
        const app = setup(view);
        const click = app.element('scanPage').click;
        const input = app.element('scanInput');
        const table = app.element('requiredBoxes');
        const button = app.element('btnScan');

        table.focus();
        dispatch(click, { target: table, pointerType: 'mouse', detail: 1 });
        assert.equal(app.activeElement, input);

        button.focus();
        dispatch(click, { target: { closest: () => button }, pointerType: 'mouse', detail: 1 });
        assert.equal(app.activeElement, button);

        table.focus();
        dispatch(click, { target: table, pointerType: 'touch', detail: 1 });
        dispatch(click, { target: table, pointerType: 'mouse', detail: 0 });
        assert.equal(app.activeElement, table);

        app.selection.isCollapsed = false;
        dispatch(click, { target: table, pointerType: 'mouse', detail: 1 });
        assert.equal(app.activeElement, table);

        app.selection.isCollapsed = true;
        input.disabled = true;
        dispatch(click, { target: table, pointerType: 'mouse', detail: 1 });
        assert.equal(app.activeElement, table);
        assert.deepEqual(app.requests, []);
    });

    test(`${view}: a blocked session focuses its notice when scanning loses focus`, async () => {
        const app = setup(view, true);
        const input = app.element('scanInput');
        const notice = app.element(view === 'scan' ? 'scanBlockedNotice' : 'verificationBlockedNotice');
        input.focus();
        input.value = '87654321';
        dispatch(input.keydown, { key: 'Enter' });
        await flush();
        assert.equal(input.disabled, true);
        assert.equal(notice.hidden, false);
        assert.equal(app.activeElement, notice);
    });

    test(`${view}: clipboard actions are blocked and Enter waits for a new scan`, async () => {
        const app = setup(view);
        const input = app.element('scanInput');
        assert.equal(dispatch(app.pageEvents.copy), true);
        assert.equal(dispatch(app.pageEvents.cut), true);

        input.value = '98765432';
        assert.equal(dispatch(app.pageEvents.paste), true);
        assert.equal(input.value, '');
        assert.match(app.element('scanClipboardStatus').textContent, /Salin dan tempel dinonaktifkan/);
        dispatch(input.keydown, { key: 'Enter' });
        app.element('btnScan').click();
        await flush();
        assert.deepEqual(app.requests, []);

        input.value = '00123456';
        dispatch(input.input, { inputType: 'insertText' });
        dispatch(input.keydown, { key: 'Enter' });
        await flush();
        assert.deepEqual(app.requests, [{ box_number: '00123456' }]);
        assert.equal(app.element('scanClipboardStatus').textContent, '');
    });

    test(`${view}: input methods that insert clipboard or dropped text cannot submit it`, async () => {
        const app = setup(view);
        const input = app.element('scanInput');
        assert.equal(dispatch(input.beforeinput, { inputType: 'insertFromPaste' }), true);
        input.value = '99999999';
        dispatch(input.input, { inputType: 'insertFromPaste' });
        assert.equal(input.value, '');
        assert.equal(dispatch(input.drop), true);
        dispatch(input.keydown, { key: 'Enter' });
        await flush();
        assert.deepEqual(app.requests, []);
    });
}

for (const wrongCode of ['87654321', '1', 'abc', '']) {
    test(`scan: submitted ${wrongCode || 'empty'} scan blocks UI and discards queued scans`, async () => {
        const app = setup('scan');
        const input = app.element('scanInput');
        input.value = wrongCode;
        input.keydown({ key: 'Enter', preventDefault() {} });
        input.value = '12345678';
        input.keydown({ key: 'Enter', preventDefault() {} });
        await flush();
        await flush();

        assert.deepEqual(app.requests, [{ box_number: wrongCode }]);
        assert.equal(input.disabled, true);
        assert.equal(app.element('btnScan').disabled, true);
        assert.equal(app.element('sessionStatus').textContent, 'BLOCKED');
        assert.equal(app.element('btnComplete').disabled, true);
        assert.equal(app.element('scanBlockedNotice').hidden, false);
        assert.equal(app.element('btnCancelScan').disabled, true);
    });

    test(`verify-scan: submitted ${wrongCode || 'empty'} scan keeps UI active and processes queued scans`, async () => {
        const app = setup('verify-scan');
        const input = app.element('scanInput');
        input.value = wrongCode;
        input.keydown({ key: 'Enter', preventDefault() {} });
        input.value = '12345678';
        input.keydown({ key: 'Enter', preventDefault() {} });
        await flush();
        await flush();
        await flush();

        assert.deepEqual(app.requests, [{ box_number: wrongCode }, { box_number: '12345678' }]);
        assert.equal(input.disabled, false);
        assert.equal(app.element('btnScan').disabled, false);
        assert.equal(app.element('verificationBlockedNotice').hidden, true);
        assert.equal(app.element('btnCancelVerification').disabled, false);
    });
}
