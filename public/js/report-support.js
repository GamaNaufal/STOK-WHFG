const pending = new Map();

function cancelWithin(scope) {
    for (const [container, request] of pending) {
        if (scope.contains(container)) request.abort();
    }
}

async function loadSupport(link) {
    const container = link.closest('[data-report-support]');
    if (pending.has(container)) return;
    const request = new AbortController();
    pending.set(container, request);
    const status = container.querySelector('[data-report-support-status]');
    status.textContent = 'Memuat…';
    if (container.hasAttribute('data-report-support-autoload')) {
        container.dataset.reportSupportState = 'loading';
    }

    try {
        const response = await fetch(link.dataset.reportSupportUrl, {
            signal: request.signal,
            headers: {Accept: 'application/json'},
        });
        if (!response.ok) throw new Error('Report support failed');
        const {html} = await response.json();
        if (!container.isConnected || request.signal.aborted) return;
        if (typeof html !== 'string') throw new Error('Invalid report response');

        const target = container.dataset.reportSupportTarget;
        const focused = document.activeElement === link;
        if (target) {
            const field = document.getElementById(target);
            const fragment = document.createElement('template');
            fragment.innerHTML = html;
            const select = fragment.content.querySelector('select');
            if (!field || !select) throw new Error('Missing operator filter');
            // The filter may have been cleared while the options were loading.
            const selected = field.selectedOptions[0];
            const value = field.value;
            if (selected?.value && !Array.from(select.options).some(option => option.value === selected.value)) {
                select.append(selected.cloneNode(true));
            }
            if (container.hasAttribute('data-report-support-on-open')) {
                field.replaceChildren(...select.children);
                field.value = value;
            } else {
                select.value = value;
                field.replaceWith(select);
            }
            container.remove();
            if (focused) {
                const control = document.getElementById(target);
                if (window.WarehouseDataSelect) window.WarehouseDataSelect.focus(control, {preventScroll: true});
                else control.focus({preventScroll: true});
            }
        } else {
            container.innerHTML = html;
            container.dataset.reportSupportState = 'ready';
            if (focused) {
                container.tabIndex = -1;
                container.focus({preventScroll: true});
            }
        }
    } catch (error) {
        if (!request.signal.aborted) {
            status.textContent = 'Gagal memuat. Coba lagi.';
            status.classList.remove('visually-hidden');
            link.hidden = false;
            container.dataset.reportSupportState = 'failed';
        }
    } finally {
        pending.delete(container);
        if (request.signal.aborted) status.textContent = '';
    }
}

function loadAfterPaint() {
    requestAnimationFrame(() => requestAnimationFrame(() => {
        document.querySelectorAll('[data-report-support-autoload]:not([data-report-support-state="failed"]) a[data-report-support-url]')
            .forEach(loadSupport);
    }));
}

if (typeof document !== 'undefined') {
    document.addEventListener('report:before-replace', event => cancelWithin(event.target));
    window.addEventListener('pagehide', () => cancelWithin(document));
    document.addEventListener('click', event => {
        const link = event.target.closest('a[data-report-support-url]');
        if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        loadSupport(link);
    });
    if (window.WarehouseDataSelect) {
        const onOpen = '[data-report-support-on-open]';
        document.querySelectorAll(`${onOpen} a[data-report-support-url]`).forEach(link => { link.hidden = true; });
        document.addEventListener('data-select:open', event => {
            const container = Array.from(document.querySelectorAll(onOpen))
                .find(item => item.dataset.reportSupportTarget === event.target.id);
            const link = container?.querySelector('a[data-report-support-url]');
            if (link) loadSupport(link);
        });
    }
    if (document.querySelector('[data-report-support-autoload]')) {
        window.addEventListener('pageshow', event => { if (event.persisted) loadAfterPaint(); });
        if (document.readyState === 'complete') loadAfterPaint();
        else window.addEventListener('load', loadAfterPaint, { once: true });
    }
}
