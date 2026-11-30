import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const script = readFileSync(new URL('../../public/js/segmented-navigation.js', import.meta.url), 'utf8');

function setup(path, param, value, { reduced = false, keepCurrent = false } = {}) {
    const start = `https://warehouse.test${path}`;
    const end = `${start}?${param}=${value}`;
    const pageEvents = new Map();
    const documentEvents = new Map();
    const control = {
        dataset: { viewSwitch: 'start', viewParam: param },
        querySelector: selector => ({ href: selector.includes('start') ? start : end }),
        hasAttribute: name => keepCurrent && name === 'data-stay-on-current-view',
        setAttribute() {},
        removeAttribute() {},
    };
    const window = {
        matchMedia: () => ({ matches: reduced, addEventListener() {} }),
        addEventListener: (name, handler) => pageEvents.set(name, handler),
    };
    const document = {
        querySelector: () => control,
        addEventListener: (name, handler) => documentEvents.set(name, handler),
    };
    vm.runInNewContext(script, { window, document, location: { href: start }, URL });

    return {
        control,
        end,
        click(side, detail) {
            const link = { dataset: { viewLink: side }, hasAttribute: () => false, closest: () => control };
            let prevented = false;
            documentEvents.get('click')({ target: { closest: () => link }, button: 0, detail,
                preventDefault() { prevented = true; } });
            return prevented;
        },
        skipsTransition(url) {
            let skipped = false;
            pageEvents.get('pageswap')({ activation: { entry: { url } },
                viewTransition: { skipTransition() { skipped = true; } } });
            return skipped;
        },
    };
}

test('pointer movement animates between announcement statuses without delaying native navigation', () => {
    const view = setup('/delivery-announcements', 'status', 'inactive');
    assert.equal(view.click('start', 1), false);
    assert.equal(view.click('end', 1), false);
    assert.equal(view.control.dataset.pendingView, 'end');
    assert.equal(view.control.dataset.motion, 'true');
    assert.equal(view.skipsTransition(view.end), false);
    assert.equal(view.skipsTransition('https://warehouse.test/delivery-announcements?page=2'), true);
    assert.equal(view.skipsTransition('https://warehouse.test/delivery-announcements/1?status=inactive'), true);
});

test('keyboard and reduced motion skip the slide, and stock preserves its current view', () => {
    const stock = setup('/export/stock', 'customer_view', 'reservations', { keepCurrent: true });
    assert.equal(stock.click('start', 1), true);
    assert.equal(stock.click('end', 1), false);
    assert.equal(stock.skipsTransition(stock.end), false);
    stock.click('end', 0);
    assert.equal(stock.control.dataset.motion, 'false');
    assert.equal(stock.skipsTransition(stock.end), true);

    const announcements = setup('/delivery-announcements', 'status', 'inactive', { reduced: true });
    announcements.click('end', 1);
    assert.equal(announcements.control.dataset.motion, 'false');
    assert.equal(announcements.skipsTransition(announcements.end), true);
});
