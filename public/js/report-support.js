const pending = new Map();

function cancelWithin(scope) {
    for (const [container, request] of pending) {
        if (scope.contains(container)) request.abort();
    }
}

async function loadSupport(event) {
    const link = event.target.closest('a[data-report-support-url]');
    if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    event.preventDefault();

    const container = link.closest('[data-report-support]');
    if (pending.has(container)) return;
    const request = new AbortController();
    pending.set(container, request);
    const status = container.querySelector('[data-report-support-status]');
    status.textContent = 'Memuat…';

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
            if (selected?.value && !Array.from(select.options).some(option => option.value === selected.value)) {
                select.append(selected.cloneNode(true));
            }
            select.value = field.value;
            field.replaceWith(select);
            container.remove();
            if (focused) {
                if (window.WarehouseDataSelect) window.WarehouseDataSelect.focus(select, {preventScroll: true});
                else select.focus({preventScroll: true});
            }
        } else {
            container.innerHTML = html;
            if (focused) {
                container.tabIndex = -1;
                container.focus({preventScroll: true});
            }
        }
    } catch (error) {
        if (!request.signal.aborted) status.textContent = 'Gagal memuat. Coba lagi.';
    } finally {
        pending.delete(container);
        if (request.signal.aborted) status.textContent = '';
    }
}

if (typeof document !== 'undefined') {
    document.addEventListener('report:before-replace', event => cancelWithin(event.target));
    window.addEventListener('pagehide', () => cancelWithin(document));
    document.addEventListener('click', loadSupport);
}
