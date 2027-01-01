import {fetchRead} from './fetch-read.js';

const pending = new Map();

function cancelWithin(scope) {
    for (const [container, request] of pending) {
        if (scope.contains(container)) request.abort();
    }
}

async function loadSupport(container) {
    if (pending.has(container)) return;
    const request = new AbortController();
    pending.set(container, request);
    const status = container.querySelector('[data-report-support-status]');
    const target = container.dataset.reportSupportTarget;
    const field = target ? document.getElementById(target) : null;
    status.classList.add('visually-hidden');
    status.textContent = target ? 'Memuat pilihan…' : 'Memuat ringkasan…';
    container.dataset.reportSupportState = 'loading';
    field?.setAttribute('aria-busy', 'true');

    try {
        const response = await fetchRead(container.dataset.reportSupportUrl, {
            signal: request.signal,
            headers: {Accept: 'application/json'},
        });
        if (response.status === 401 || response.status === 403) {
            status.textContent = response.status === 401 ? 'Sesi berakhir. Muat ulang halaman untuk masuk kembali.' : 'Akses data tidak tersedia.';
            status.classList.remove('visually-hidden');
            container.dataset.reportSupportState = 'failed';
            return;
        }
        if (!response.ok) throw new Error('Report support failed');
        const {html} = await response.json();
        if (!container.isConnected || request.signal.aborted) return;
        if (typeof html !== 'string' || !html.trim()) throw new Error('Invalid report response');

        if (target) {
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
            field.replaceChildren(...select.children);
            field.value = value;
            container.remove();
        } else {
            container.innerHTML = html;
            container.dataset.reportSupportState = 'ready';
        }
    } catch (error) {
        if (!request.signal.aborted) {
            status.textContent = target ? 'Pilihan belum tersedia. Buka kembali kolom ini.' : 'Ringkasan belum tersedia. Muat ulang halaman.';
            status.classList.remove('visually-hidden');
            container.dataset.reportSupportState = 'failed';
        }
    } finally {
        pending.delete(container);
        field?.removeAttribute('aria-busy');
        if (request.signal.aborted) status.textContent = '';
    }
}

function loadAfterPaint(scope) {
    if (!scope.querySelector('[data-report-support-autoload]')) return;
    requestAnimationFrame(() => requestAnimationFrame(() => {
        if (!scope.isConnected) return;
        scope.querySelectorAll('[data-report-support-autoload]:not([data-report-support-state="failed"], [data-report-support-state="ready"])')
            .forEach(loadSupport);
    }));
}

if (typeof document !== 'undefined') {
    document.addEventListener('report:before-replace', event => cancelWithin(event.target));
    document.addEventListener('report:after-replace', event => loadAfterPaint(event.target));
    window.addEventListener('pagehide', () => cancelWithin(document));
    document.addEventListener(window.WarehouseDataSelect ? 'data-select:open' : 'focusin', event => {
        if (!event.target.matches('select[data-search-select]')) return;
        const container = Array.from(document.querySelectorAll('[data-report-support-on-open]'))
            .find(item => item.dataset.reportSupportTarget === event.target.id);
        if (container) loadSupport(container);
    });
    window.addEventListener('pageshow', event => { if (event.persisted) loadAfterPaint(document); });
    loadAfterPaint(document);
}
