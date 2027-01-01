import {scanToken} from './export-stock/scan-token.mjs';
import {opnameFeedback} from './stock-opname/feedback.mjs';
import {createOpnameQueue} from './stock-opname/scan-queue.mjs';
import {fetchRead} from '../../public/js/fetch-read.js';

const page = document.querySelector('[data-opname-page]');
if (page) {
    const results = page.querySelector('[data-opname-results]');
    let detailUrl = window.location.href, viewVersion = 0;
    let latestScanCount = Number(page.querySelector('[data-opname-count="scans"]').textContent.replaceAll('.', ''));
    const updateSummary = summary => {
        if (summary.scans < latestScanCount) return;
        latestScanCount = summary.scans;
        for (const [key, value] of Object.entries(summary)) {
            page.querySelectorAll('[data-opname-count="'+key+'"]').forEach(node => { node.textContent = Number(value).toLocaleString('id-ID'); });
        }
    };
    const read = async response => {
        let data;
        try { data = await response.json(); }
        catch (_) { throw new Error('Respons tidak dapat dibaca. Periksa koneksi dan sesi login.'); }
        if (!response.ok) throw new Error(Object.values(data.errors ?? {}).flat()[0] ?? data.message ?? 'Permintaan belum berhasil.');
        if (typeof data.html !== 'string' || !data.summary) throw new Error('Respons sesi tidak sesuai. Periksa sesi login sebelum mengirim ulang.');
        return data;
    };
    let detailRequest;
    const load = async (url, history = true) => {
        const version = ++viewVersion;
        detailRequest?.abort();
        detailRequest = new AbortController();
        results.setAttribute('aria-busy', 'true');
        try {
            const data = await read(await fetchRead(url, {headers: {'Accept': 'application/json'}, signal: detailRequest.signal}));
            if (version !== viewVersion) return;
            const focused = document.activeElement;
            const restoreFocus = results.contains(focused);
            const focusId = focused?.id;
            results.innerHTML = data.html;
            if (restoreFocus) {
                const target = focusId ? document.getElementById(focusId) : results.querySelector('.opname-tabs a[aria-current="page"]');
                target?.focus();
            }
            updateSummary(data.summary);
            detailUrl = url;
            if (history) window.history.pushState({}, '', url);
        } catch (error) {
            if (version !== viewVersion || error.name === 'AbortError') return;
            const message = document.createElement('p');
            message.className = 'alert alert-danger';
            message.setAttribute('role', 'alert');
            message.textContent = 'Rincian belum diperbarui. '+error.message;
            results.prepend(message);
        } finally {
            if (version === viewVersion) results.setAttribute('aria-busy', 'false');
        }
    };
    results.addEventListener('click', event => {
        const link = event.target.closest('.opname-tabs a, .pagination a');
        if (!link || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        load(link.href);
    });
    results.addEventListener('submit', event => {
        const form = event.target.closest('[data-opname-search]');
        if (!form) return;
        event.preventDefault();
        const url = new URL(form.action);
        for (const [key, value] of new FormData(form)) if (value !== '') url.searchParams.set(key, value);
        load(url.href);
    });
    window.addEventListener('popstate', () => load(window.location.href, false));

    const form = page.querySelector('[data-opname-scan]');
    let pendingScanCount = () => 0;
    let sessionChanged = false;
    let reloading = false;
    page.addEventListener('opname:session-change', () => {
        if (reloading) return;
        if (!pendingScanCount()) {
            reloading = true;
            window.location.reload();
            return;
        }
        if (sessionChanged) return;
        sessionChanged = true;
        const message = page.querySelector('[data-opname-session-change]');
        message.textContent = 'Status sesi berubah. Periksa antrean scan. Muat ulang halaman untuk membuka status terbaru dan pindai kembali box yang belum tercatat.';
        message.hidden = false;
    });

    if (form) {
        const input = form.elements.namedItem('box_number');
        const feedback = page.querySelector('[data-opname-feedback]');
        const queueStatus = page.querySelector('[data-opname-queue]');
        let queuePaused = false;
        const queue = createOpnameQueue({
            send: async payload => {
                const version = viewVersion;
                const filters = new URL(detailUrl).searchParams;
                const response = await fetch(form.action, {
                    method: 'POST',
                    headers: {'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': form.elements.namedItem('_token').value},
                    body: JSON.stringify({...payload, scan_revision: Number(form.elements.namedItem('scan_revision').value),
                        tab: filters.get('tab'), q: filters.get('q')}),
                });
                const data = await read(response);
                if (!['ok', 'ng', 'duplicate'].includes(data.outcome)) throw new Error('Hasil scan belum dapat dipastikan.');
                return {...data, viewVersion: version};
            },
            acknowledge: (data, paste) => {
                if (data.viewVersion === viewVersion && !results.contains(document.activeElement)) results.innerHTML = data.html;
                updateSummary(data.summary);
                const result = opnameFeedback(data, paste);
                if (!result) return;
                feedback.dataset.outcome = result.outcome;
                feedback.querySelector('[data-opname-outcome]').textContent = result.label;
                feedback.querySelector('[data-opname-message]').textContent = result.message;
                feedback.querySelector('[data-opname-snapshot]').textContent = !paste && data.snapshot
                    ? (data.snapshot.document_part_number ?? data.snapshot.part_number)+' · '+data.snapshot.pcs_quantity+' PCS · '+data.snapshot.pallet+' · '+data.snapshot.location : '';
                window.ScanFeedback?.[result.sound]?.();
            },
            state: ({pending, paused, error}) => {
                queuePaused = paused;
                input.required = !paused;
                queueStatus.textContent = paused ? error+' '+pending.length+' scan tertunda, mulai dari '+pending[0]+'. Kosongkan kolom ID Box lalu tekan Enter atau Scan untuk melanjutkan.'
                    : pending.length ? pending.length+' scan menunggu tersimpan…' : 'Semua scan sudah tersimpan.';
            },
        });
        pendingScanCount = () => queue.size();
        const scanRequest = number => ({box_number: number, request_token: scanToken()});
        form.addEventListener('submit', event => {
            event.preventDefault();
            const number = input.value.trim();
            if (queuePaused && !number) {
                queue.retry();
                input.focus();
                return;
            }
            if (!number || sessionChanged) return;
            try {
                const request = scanRequest(number);
                input.value = '';
                input.focus();
                queue.enqueue(request);
            } catch (error) {
                queueStatus.textContent = error.message;
            }
        });
        const pasteToggle = page.querySelector('[data-opname-paste-toggle]');
        const pasteForm = page.querySelector('[data-opname-paste]');
        const batchSize = Number(pasteForm.dataset.batchSize);
        const pasteInput = pasteForm.elements.namedItem('box_numbers');
        const pasteError = pasteForm.querySelector('[data-opname-paste-error]');
        const setPasteOpen = open => {
            pasteForm.hidden = !open;
            pasteToggle.setAttribute('aria-expanded', String(open));
        };
        pasteToggle.addEventListener('click', () => {
            setPasteOpen(pasteForm.hidden);
            if (!pasteForm.hidden) pasteInput.focus();
        });
        pasteInput.addEventListener('input', () => {
            pasteError.hidden = true;
            pasteInput.removeAttribute('aria-invalid');
        });
        pasteForm.addEventListener('submit', event => {
            event.preventDefault();
            if (sessionChanged) return;
            const numbers = pasteInput.value.split(/[\s,;]+/u).filter(Boolean);
            if (!numbers.length || numbers.some(number => number.length > input.maxLength)) {
                pasteError.textContent = !numbers.length ? 'Masukkan minimal satu ID Box.'
                    : 'Ada entri yang lebih dari '+input.maxLength+' karakter. Periksa pemisah pada daftar.';
                pasteError.hidden = false;
                pasteInput.setAttribute('aria-invalid', 'true');
                pasteInput.focus();
                return;
            }
            try {
                queue.enqueuePaste(numbers.map(scanRequest), batchSize);
                pasteInput.value = '';
                pasteError.hidden = true;
                setPasteOpen(false);
                input.focus();
            } catch (error) {
                pasteError.textContent = error.message;
                pasteError.hidden = false;
            }
        });
        pasteToggle.hidden = false;
        page.querySelectorAll('[data-opname-action]').forEach(action => {
            action.addEventListener('submit', event => {
                if (queue.size()) {
                    event.preventDefault();
                    queueStatus.textContent = 'Selesaikan pengiriman scan yang tertunda sebelum melanjutkan.';
                }
            });
        });
        window.addEventListener('beforeunload', event => {
            if (queue.size()) { event.preventDefault(); event.returnValue = ''; }
        });
    }
}
