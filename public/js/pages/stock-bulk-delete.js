(() => {
    const root = document.getElementById('stock-bulk-delete');
    const dialog = root?.querySelector('dialog');
    if (!dialog?.showModal) return;

    const {preview, confirm, csrf, storageKey, limit} = root.dataset;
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
        select('review').disabled = reviewing || selected.size === 0;
        select('review').textContent = reviewing ? 'Memeriksa Box…' : 'Tinjau Penghapusan';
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
        const next = new Set(selected);
        numbers.forEach(number => add ? next.add(number) : next.delete(number));
        const message = next.size > Number(limit) ? 'Pilih maksimal ' + limit + ' box per penghapusan.' : '';
        showMessage(select('error'), message);
        if (!message) {
            selected.clear();
            next.forEach(number => selected.add(number));
            save();
        }
        render();
        return !message;
    }

    async function request(url, body) {
        const response = await fetch(url, {
            method: 'POST',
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
        const blocked = data.rows.length - data.count;
        select('summary').textContent = format(data.count) + ' box bisa dihapus, ' + format(data.pcs) + ' PCS'
            + (blocked ? '. ' + format(blocked) + ' box tidak dapat dihapus.' : '.');
        showMessage(select('locations'), data.locations.length
            ? 'Lokasi yang akan kosong · ' + data.locations.join(', ') : '');
        const rows = data.rows.map(box => {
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
        });
        select('rows').replaceChildren(...rows);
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
        if (updateSelection(numbers, true)) {
            field.value = '';
            event.target.hidden = true;
            select('paste-toggle').setAttribute('aria-expanded', 'false');
            select('review').focus();
        }
    });

    select('close').addEventListener('click', () => dialog.close());
    dialog.addEventListener('cancel', event => {
        if (confirming) event.preventDefault();
    });
    dialog.addEventListener('close', () => {
        token = null;
        select('review')?.focus();
    });

    select('confirm').addEventListener('submit', async event => {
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
            const result = await request(confirm, {token, reason: explanation, confirmed: true});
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

    const results = document.getElementById('export-stock-results');
    if (results) new MutationObserver(render).observe(results, {childList: true});
    render();

    if (saved?.result) {
        const destination = select('result');
        showMessage(destination, format(saved.result.count) + ' box berhasil dihapus. Referensi audit · ' + saved.result.reference);
        destination.focus();
        save();
    }
})();
