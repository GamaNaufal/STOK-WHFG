(() => {
    const root = document.getElementById('stock-bulk-delete');
    const dialog = root?.querySelector('[data-bulk-delete-dialog]');
    const moveDialog = root?.querySelector('[data-bulk-move-dialog]');
    if (!dialog?.showModal && !moveDialog?.showModal) return;

    const {preview, confirm, csrf, storageKey, moveDestinations, movePreview, moveConfirm} = root.dataset;
    const select = name => document.querySelector('[data-bulk-' + name + ']');
    const pageBoxes = () => Array.from(document.querySelectorAll('[data-bulk-box]'));
    const numberFormat = new Intl.NumberFormat('id-ID');
    const format = value => numberFormat.format(value);
    const reason = document.getElementById('stock-bulk-reason');
    let saved;
    try {
        saved = JSON.parse(sessionStorage.getItem(storageKey));
    } catch {
        saved = null;
    }

    const selected = new Set(saved?.boxes ?? []);
    let active = !!saved?.active;
    let reviewing = false;
    let confirming = false;
    let token = null;
    let deleteNumbers = [];

    function save(result = null) {
        try {
            sessionStorage.setItem(storageKey, JSON.stringify({boxes: [...selected], active, result}));
        } catch {
            // Selection still works on the current page when storage is unavailable.
        }
    }

    function showMessage(element, message) {
        if (!element) return;
        element.textContent = message;
        element.hidden = !message;
    }

    function render() {
        const toggle = select('toggle');
        if (!toggle) return;
        toggle.hidden = false;
        toggle.disabled = reviewing;
        toggle.setAttribute('aria-pressed', String(active));
        toggle.textContent = active ? 'Batal Pilih Box' : 'Pilih Box';
        select('toolbar').hidden = !active;
        select('count').textContent = format(selected.size) + ' box dipilih';
        const deleteReview = select('review');
        if (deleteReview) {
            deleteReview.disabled = reviewing || selected.size === 0;
            deleteReview.textContent = reviewing ? 'Memeriksa Box…' : 'Tinjau Penghapusan';
        }
        const moveOpen = select('move-open');
        if (moveOpen) moveOpen.disabled = reviewing || selected.size === 0;
        select('clear').disabled = reviewing || selected.size === 0;
        select('paste-toggle').disabled = reviewing;
        document.querySelectorAll('[data-bulk-cell]').forEach(cell => { cell.hidden = !active; });

        const boxes = pageBoxes();
        boxes.forEach(box => {
            box.checked = selected.has(box.value);
            box.disabled = reviewing;
        });
        const page = select('page');
        const checked = boxes.filter(box => box.checked).length;
        page.disabled = reviewing || !boxes.length;
        page.checked = !!checked && checked === boxes.length;
        page.indeterminate = !!checked && !page.checked;
    }

    function updateSelection(numbers, add) {
        numbers.forEach(number => add ? selected.add(number) : selected.delete(number));
        showMessage(select('error'), '');
        save();
        render();
    }

    function paginateReview(container, rows, renderPage) {
        const controls = container.querySelector('[data-bulk-review-pages]');
        const previous = controls.querySelector('[data-bulk-review-prev]');
        const next = controls.querySelector('[data-bulk-review-next]');
        const range = controls.querySelector('[data-bulk-review-range]');
        const pageSize = 100;
        const total = Math.ceil(rows.length / pageSize);
        let page = 0;

        function showPage() {
            const start = page * pageSize;
            const end = Math.min(start + pageSize, rows.length);
            renderPage(rows.slice(start, end));
            previous.disabled = page === 0;
            next.disabled = page >= total - 1;
            range.textContent = 'Box ' + format(start + 1) + '–' + format(end) + ' dari ' + format(rows.length);
        }

        controls.hidden = total <= 1;
        previous.onclick = () => { page--; showPage(); };
        next.onclick = () => { page++; showPage(); };
        showPage();
    }

    async function request(url, body) {
        const response = await fetch(url, {
            method: body === undefined ? 'GET' : 'POST',
            headers: {'X-CSRF-TOKEN': csrf, Accept: 'application/json', 'Content-Type': 'application/json'},
            body: JSON.stringify(body),
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok || !Object.keys(data).length) {
            const errors = Object.values(data.errors ?? {}).flat();
            const fallback = response.status === 419 ? 'Sesi berakhir. Muat ulang halaman lalu coba kembali.'
                : 'Permintaan belum terkonfirmasi. Periksa daftar stok dan tinjau ulang pilihan.';
            const error = new Error(errors.join('\n') || fallback);
            error.status = response.status;
            throw error;
        }
        return data;
    }

    function showReview(data) {
        token = data.token;
        deleteNumbers = data.rows.filter(box => !box.reason).map(box => box.number);
        const blocked = data.rows.length - data.count;
        select('summary').textContent = format(data.count) + ' box bisa dihapus, ' + format(data.pcs) + ' PCS'
            + (blocked ? '. ' + format(blocked) + ' box tidak dapat dihapus.' : '.');
        showMessage(select('locations'), data.locations.length
            ? 'Lokasi yang akan kosong · ' + data.locations.join(', ') : '');
        paginateReview(dialog, data.rows, page => select('rows').replaceChildren(...page.map(box => {
            const row = document.createElement('tr');
            const pallets = box.pallets?.map(pallet => [pallet.label, pallet.location].filter(Boolean).join(' · '));
            [box.number, box.part ?? '—', box.pcs == null ? '—' : format(box.pcs),
                pallets?.join(', ') || '—', box.reason ?? 'Bisa dihapus'].forEach((value, index) => {
                const cell = document.createElement(index === 0 ? 'th' : 'td');
                if (index === 0) cell.scope = 'row';
                cell.textContent = value;
                row.append(cell);
            });
            return row;
        })));
        reason.value = '';
        reason.disabled = !token;
        select('reason-field').hidden = !token;
        select('submit').hidden = !token;
        select('submit').disabled = !token;
        select('submit').textContent = 'Hapus ' + format(data.count) + ' Box';
        showMessage(select('confirm-error'), '');
        dialog.showModal();
        document.getElementById('stock-bulk-title').focus();
    }

    async function review() {
        if (reviewing || !selected.size) return;
        reviewing = true;
        showMessage(select('error'), '');
        render();
        try {
            showReview(await request(preview, {box_numbers: [...selected]}));
        } catch (error) {
            showMessage(select('error'), error.message);
        } finally {
            reviewing = false;
            render();
        }
    }

    document.addEventListener('change', event => {
        const box = event.target;
        if (box.matches('[data-bulk-box]')) updateSelection([box.value], box.checked);
        if (box.matches('[data-bulk-page]')) updateSelection(pageBoxes().map(item => item.value), box.checked);
    });

    document.addEventListener('click', event => {
        const button = event.target.closest('button');
        if (button?.matches('[data-bulk-toggle]')) {
            active = !active;
            if (!active) {
                selected.clear();
                select('paste').hidden = true;
                select('paste-toggle').setAttribute('aria-expanded', 'false');
            }
            showMessage(select('error'), '');
            save();
            render();
        }
        if (button?.matches('[data-bulk-clear]')) {
            updateSelection([...selected], false);
            select('paste-toggle').focus();
        }
        if (button?.matches('[data-bulk-paste-toggle]')) {
            const form = select('paste');
            form.hidden = !form.hidden;
            button.setAttribute('aria-expanded', String(!form.hidden));
            if (!form.hidden) form.querySelector('textarea').focus();
        }
        if (button?.matches('[data-bulk-review]')) review();
        if (button?.matches('[data-bulk-move-open]')) openMove();
    });

    document.addEventListener('submit', event => {
        if (!event.target.matches('[data-bulk-paste]')) return;
        event.preventDefault();
        if (reviewing) return;
        const field = event.target.querySelector('textarea');
        const numbers = field.value.split(/[\s,;]+/u).filter(Boolean);
        if (!numbers.length || numbers.some(number => number.length > 255)) {
            showMessage(select('error'), 'Masukkan daftar ID Box yang valid.');
            field.focus();
            return;
        }
        updateSelection(numbers, true);
        field.value = '';
        event.target.hidden = true;
        select('paste-toggle').setAttribute('aria-expanded', 'false');
        (select('move-open') ?? select('review'))?.focus();
    });

    select('close')?.addEventListener('click', () => dialog.close());
    dialog?.addEventListener('cancel', event => {
        if (confirming) event.preventDefault();
    });
    dialog?.addEventListener('close', () => {
        token = null;
        deleteNumbers = [];
        select('review')?.focus();
    });

    select('confirm')?.addEventListener('submit', async event => {
        event.preventDefault();
        if (!token || confirming) return;
        const explanation = reason.value.trim();
        const error = select('confirm-error');
        if (explanation.length < 3) {
            showMessage(error, 'Isi alasan penghapusan minimal 3 karakter.');
            reason.focus();
            return;
        }
        confirming = true;
        select('close').disabled = true;
        select('submit').disabled = true;
        select('submit').textContent = 'Menghapus Box…';
        showMessage(error, '');
        try {
            const result = await request(confirm, {token, box_numbers: deleteNumbers, reason: explanation, confirmed: true});
            selected.clear();
            active = false;
            save(result);
            window.location.reload();
        } catch (failure) {
            confirming = false;
            token = null;
            select('close').disabled = false;
            select('submit').hidden = true;
            const prefix = failure.status === 422 ? 'Penghapusan dibatalkan. ' : '';
            showMessage(error, prefix + failure.message);
            error.focus();
        }
    });

    const moveTarget = select('move-target');
    const moveSearch = select('move-search');
    const moveReviewForm = select('move-review');
    const moveSubmit = select('move-submit');
    const physicalConfirmed = select('move-physical');
    let moveToken = null;
    let moveNumbers = [];
    let moveBusy = false;
    let searchVersion = 0;

    function resetMoveReview() {
        moveToken = null;
        moveNumbers = [];
        select('move-details').hidden = true;
        select('move-physical-field').hidden = true;
        physicalConfirmed.checked = false;
        moveSubmit.hidden = true;
        moveSubmit.disabled = true;
        showMessage(select('move-error'), '');
    }

    async function findDestinations() {
        const version = ++searchVersion;
        resetMoveReview();
        moveTarget.replaceChildren(new Option('Pilih pallet tujuan', ''));
        select('move-preview').disabled = true;
        select('move-search-status').textContent = 'Mencari pallet…';
        try {
            const url = new URL(moveDestinations, window.location.origin);
            url.searchParams.set('q', moveSearch.querySelector('input').value.trim());
            const data = await request(url);
            if (!moveDialog.open || version !== searchVersion) return;

            for (const pallet of data.pallets) {
                const space = pallet.limit === null ? '' : ' · sisa ' + format(Math.max(0, pallet.limit - pallet.count));
                moveTarget.add(new Option(pallet.label + ' · ' + pallet.location + ' · ' + format(pallet.count) + ' box' + space, pallet.id));
            }
            select('move-search-status').textContent = !data.pallets.length
                ? 'Pallet tujuan tidak ditemukan.' : format(data.pallets.length) + ' pallet ditampilkan.';
        } catch (error) {
            if (!moveDialog.open || version !== searchVersion) return;
            select('move-search-status').textContent = '';
            showMessage(select('move-error'), error.message);
        }
    }

    function openMove() {
        if (!moveDialog || !selected.size || reviewing) return;
        moveSearch.reset();
        moveDialog.showModal();
        moveSearch.querySelector('input').focus();
        findDestinations();
    }

    function groupBySource(boxes) {
        const groups = new Map();
        for (const row of boxes) {
            const label = row.source ? row.source.label + ' · ' + row.source.location : 'Pallet asal belum tersedia';
            if (!groups.has(label)) groups.set(label, []);
            groups.get(label).push(row);
        }
        return groups;
    }

    function showMoveReview(data) {
        moveToken = data.token;
        moveNumbers = data.rows.map(box => box.number);
        paginateReview(moveDialog, [...groupBySource(data.rows).values()].flat(), renderMovePage);
        const blocked = data.rows.filter(row => row.reason).length;
        const target = data.destination;
        select('move-summary').textContent = format(data.count) + ' box · ' + format(data.pcs) + ' PCS'
            + (target ? ' · Tujuan ' + target.label + ' · ' + target.location : '')
            + (blocked ? ' · ' + format(blocked) + ' box terhalang' : '');
        showMessage(select('move-capacity'), target ? 'Isi pallet tujuan · '
            + format(target.count) + ' → ' + format(target.count + data.count)
            + (target.limit === null ? ' box' : ' dari kapasitas ' + format(target.limit) + ' box') : '');
        showMessage(select('move-error'), data.destination_error || (blocked ? 'Koreksi pilihan box sebelum mengonfirmasi.' : ''));
        select('move-details').hidden = false;
        select('move-physical-field').hidden = !moveToken;
        moveSubmit.hidden = !moveToken;
        moveSubmit.textContent = 'Konfirmasi ' + format(data.count) + ' Box Sudah Dipindahkan';
        document.getElementById('stock-bulk-move-review-title').focus();
    }

    function renderMovePage(boxes) {
        const table = select('move-rows');
        const groups = groupBySource(boxes);
        [...table.tBodies].forEach(body => body.remove());
        for (const [label, rows] of groups) {
            const body = document.createElement('tbody');
            const heading = body.insertRow();
            const cell = document.createElement('th');
            cell.scope = 'rowgroup';
            cell.colSpan = 4;
            cell.textContent = label;
            heading.append(cell);
            for (const box of rows) {
                const row = body.insertRow();
                const id = document.createElement('th');
                id.scope = 'row';
                id.textContent = box.number;
                row.append(id);
                row.insertCell().textContent = box.part ?? '—';
                row.insertCell().textContent = box.pcs == null ? '—' : format(box.pcs);
                row.insertCell().textContent = box.reason ?? 'Bisa dipindahkan';
            }
            table.append(body);
        }
    }

    moveSearch?.addEventListener('submit', event => {
        event.preventDefault();
        if (!moveBusy) findDestinations();
    });
    moveTarget?.addEventListener('change', () => {
        resetMoveReview();
        select('move-preview').disabled = !moveTarget.value;
    });
    moveReviewForm?.addEventListener('submit', async event => {
        event.preventDefault();
        if (moveBusy || !moveTarget.value) return;
        const palletId = moveTarget.value;
        resetMoveReview();
        moveBusy = true;
        moveTarget.disabled = true;
        select('move-preview').disabled = true;
        select('move-preview').textContent = 'Memeriksa Box…';
        try {
            const data = await request(movePreview, {pallet_id: Number(palletId), box_numbers: [...selected]});
            if (moveDialog.open) showMoveReview(data);
        } catch (error) {
            if (moveDialog.open) showMessage(select('move-error'), error.message);
        } finally {
            moveBusy = false;
            moveTarget.disabled = false;
            select('move-preview').disabled = !moveTarget.value;
            select('move-preview').textContent = 'Tinjau Pemindahan';
        }
    });
    select('move-close')?.addEventListener('click', () => {
        if (!moveBusy) moveDialog.close();
    });
    moveDialog?.addEventListener('cancel', event => {
        if (moveBusy) event.preventDefault();
    });
    moveDialog?.addEventListener('close', () => {
        searchVersion++;
        resetMoveReview();
        select('move-open')?.focus();
    });
    physicalConfirmed?.addEventListener('change', () => {
        moveSubmit.disabled = !moveToken || !physicalConfirmed.checked || moveBusy;
    });
    select('move-submit-form')?.addEventListener('submit', async event => {
        event.preventDefault();
        if (!moveToken || !physicalConfirmed.checked || moveBusy) return;
        const error = select('move-error');
        moveBusy = true;
        moveTarget.disabled = true;
        physicalConfirmed.disabled = true;
        select('move-preview').disabled = true;
        select('move-close').disabled = true;
        moveSubmit.disabled = true;
        showMessage(error, '');
        try {
            const result = await request(moveConfirm, {token: moveToken, box_numbers: moveNumbers, confirmed: true});
            selected.clear();
            active = false;
            save({...result, action: 'moved'});
            window.location.reload();
        } catch (failure) {
            if (failure.status === 422) {
                moveToken = null;
                moveSubmit.hidden = true;
                select('move-physical-field').hidden = true;
            }
            moveBusy = false;
            moveTarget.disabled = false;
            physicalConfirmed.disabled = false;
            select('move-preview').disabled = !moveTarget.value;
            select('move-close').disabled = false;
            moveSubmit.disabled = !moveToken;
            showMessage(error, failure.message);
            error.focus();
        }
    });

    const results = document.getElementById('export-stock-results');
    if (results) new MutationObserver(render).observe(results, {childList: true});
    render();

    if (saved?.result) {
        const destination = select('result');
        const action = saved.result.action === 'moved' ? 'dipindahkan' : 'dihapus';
        const target = saved.result.destination ? ' ke ' + saved.result.destination : '';
        showMessage(destination, format(saved.result.count) + ' box berhasil ' + action + target + '. Referensi audit · ' + saved.result.reference);
        destination.focus();
        save();
    }
})();
