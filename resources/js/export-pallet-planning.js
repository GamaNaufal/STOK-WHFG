import {parseCount} from './export-delivery/document-parser.mjs';
import {analyzePallets, availableForRow} from './export-delivery/pallet-planning.mjs';
import {updatePalletLoad} from './export-stock/pallet-load.mjs';
import {attachSuggestions} from './components/search-suggestions.mjs';
import {initStockReview} from './export-delivery/stock-review.mjs';

initStockReview();

const page = document.getElementById('pallet-planning-editor');
if (page) {
    const byId = id => document.getElementById(id);
    const initial = JSON.parse(byId('pallet-bootstrap').textContent);
    const form = byId('pallet-planning-form'), container = byId('planned-pallets');
    const draft = byId('pallet-save-draft'), finalize = byId('pallet-finalize'), confirm = byId('pallet-confirm');
    const unconfirm = byId('pallet-unconfirm'), revise = byId('pallet-revise');
    const print = byId('pallet-print-active');
    const navigation = byId('pallet-active'), status = byId('pallet-editor-status');
    const search = byId('pallet-part-search'), incomplete = byId('pallet-incomplete-only');
    const parts = new Map(initial.catalog.map(part => [String(part.key ?? part.part_setting_id), part]));
    const places = new Map(initial.locations.map(place => [String(place.id), place]));
    const summaryRows = new Map([...byId('allocation-summary').children].map(row => [row.dataset.partId, row]));
    const format = value => Number(value).toLocaleString('id-ID');
    const maxPosition = Math.max(0, ...Object.values(initial.positions));
    let dirty = false, submitting = false, activeIndex = 0, latestAnalysis;

    const itemRows = card => [...card.querySelector('.pallet-items').children];
    const collect = () => [...container.children].map(card => ({
        id: card.dataset.id ? Number(card.dataset.id) : null,
        confirmed: Object.hasOwn(initial.confirmation, card.dataset.id),
        retained_location_id: initial.revisionLocations?.[card.dataset.id] ?? null,
        master_location_id: card.querySelector('.pallet-location').value ? Number(card.querySelector('.pallet-location').value) : null,
        items: itemRows(card).map(row => ({
            part_setting_id: parts.get(row.querySelector('.pallet-part').value)?.part_setting_id ?? '',
            pcs_per_box: parts.get(row.querySelector('.pallet-part').value)?.pcs_per_box ?? null,
            box_quantity: row.querySelector('.pallet-quantity').value,
        })).filter(item => item.part_setting_id || item.box_quantity !== ''),
    }));
    const focusField = field => {
        field.focus({preventScroll: true});
        (field.closest('.pallet-item') ?? field).scrollIntoView({block: 'nearest', inline: 'nearest', behavior: 'instant'});
    };
    const addPart = (card, item = {}) => {
        const fragment = byId('pallet-item-template').content.cloneNode(true);
        const row = fragment.querySelector('.pallet-item'), select = row.querySelector('.pallet-part');
        initial.catalog.forEach(part => {
            const option = document.createElement('option');
            option.value = part.key ?? part.part_setting_id;
            option.textContent = part.part_number + (part.is_not_full ? ' · Not Full ' : ' · ') + part.pcs_per_box + ' PCS/box' + (part.required === 0 ? ' (tidak ada di revisi delivery)' : '');
            select.append(option);
        });
        select.value = item.part_setting_id ? (item.pcs_per_box ? item.part_setting_id+':'+item.pcs_per_box : initial.catalog.find(p=>String(p.part_setting_id)===String(item.part_setting_id))?.key ?? item.part_setting_id) : '';
        row.querySelector('.pallet-quantity').value = item.box_quantity ?? '';
        card.querySelector('.pallet-items').append(fragment);
        return row;
    };
    const addPallet = (row = {}) => {
        const fragment = byId('planned-pallet-template').content.cloneNode(true);
        const card = fragment.querySelector('.planned-pallet'), select = card.querySelector('.pallet-location');
        const searchInput = card.querySelector('.pallet-location-search');
        if (row.id) card.dataset.id = row.id;
        select.value = row.master_location_id ?? '';
        searchInput.value = places.get(String(select.value))?.code ?? '';
        const items = Array.isArray(row.items) && row.items.length ? row.items : [{}];
        items.forEach(item => addPart(card, item));
        container.append(fragment);
        const options = () => initial.locations.map(location => {
            const used = [...container.children].some(other => other !== card && other.querySelector('.pallet-location').value === String(location.id));
            const retained = Number(initial.revisionLocations?.[row.id]) === Number(location.id);
            return {value: location.id, label: location.code, disabled: Boolean((location.blocked && !retained) || used),
                detail: used ? 'Dipakai pallet lain dalam susunan ini' : location.blocked ? 'Tidak tersedia · terisi atau direservasi rencana lain' : location.reserved ? 'Direservasi untuk rencana ini' : 'Tersedia'};
        });
        attachSuggestions(searchInput, {options,
            onSelect: option => { select.value = option.value; },
            onEdit: value => { select.value = options().find(option => option.label === value && !option.disabled)?.value ?? ''; },
        });
        if (Object.hasOwn(initial.confirmation, row.id)) {
            card.querySelectorAll('input, select, button').forEach(control => { control.disabled = true; });
            card.querySelector('.pallet-remove').hidden = true;
            card.querySelector('.pallet-card-footer').hidden = true;
            card.querySelectorAll('.pallet-remove-part, .pallet-fill-remaining').forEach(button => { button.hidden = true; });
        }
        if (initial.pendingReturns || (initial.onlyRevision && !Object.hasOwn(initial.revisionLocations, row.id))) {
            card.querySelectorAll('input, select, button').forEach(control => { control.disabled = true; });
        }
    };
    const filterParts = () => {
        const query = search.value.trim().toLocaleLowerCase('id-ID');
        let visible = 0;
        latestAnalysis.summary.forEach(part => {
            const row = summaryRows.get(String(part.key ?? part.part_setting_id));
            if (!row) return;
            row.hidden = !part.part_number.toLocaleLowerCase('id-ID').includes(query) || (incomplete.checked && part.remaining === 0);
            if (!row.hidden) visible++;
        });
        byId('pallet-parts-empty').hidden = visible > 0;
        const required = latestAnalysis.summary.filter(part => part.required > 0);
        const complete = required.filter(part => part.remaining === 0).length;
        byId('pallet-part-progress').textContent = format(complete) + ' dari ' + format(required.length) + ' kebutuhan sesuai · ' + format(visible) + ' ditampilkan';
    };
    const refresh = () => {
        const rows = collect(), analysis = analyzePallets(rows, initial.catalog, initial.locations);
        latestAnalysis = analysis;
        activeIndex = Math.max(0, Math.min(activeIndex, rows.length - 1));
        const progress = new Map(analysis.summary.map(part => [String(part.key ?? part.part_setting_id), part]));
        while (navigation.options.length > rows.length) navigation.remove(navigation.options.length - 1);
        while (navigation.options.length < rows.length) navigation.add(new Option('', navigation.options.length));
        let nextPosition = maxPosition;
        [...container.children].forEach((card, i) => {
            const locked = rows[i].confirmed || initial.pendingReturns
                || (initial.onlyRevision && !Object.hasOwn(initial.revisionLocations, rows[i].id));
            const position = initial.positions[rows[i].id] ?? ++nextPosition;
            card.dataset.position = position;
            card.hidden = i !== activeIndex;
            card.querySelector('.pallet-title').textContent = 'Pallet ' + position;
            card.querySelector('.pallet-remove').setAttribute('aria-label', 'Hapus pallet ' + position);
            const location = card.querySelector('.pallet-location');
            const locationSearch = card.querySelector('.pallet-location-search');
            location.id = 'pallet-location-value-' + i;
            locationSearch.id = 'pallet-location-' + i;
            card.querySelector('.pallet-location-label').htmlFor = locationSearch.id;
            card.querySelector('.pallet-location-label').textContent = 'Lokasi pallet ' + position;
            const selectedPlace = places.get(String(location.value));
            card.querySelector('.pallet-location-field').classList.toggle('has-location', Boolean(selectedPlace));
            card.querySelector('.pallet-location-choice').textContent = selectedPlace ? 'Tujuan dipilih: ' + selectedPlace.code : 'Pilih tujuan dengan mengetik atau memilih rekomendasi di bawah.';
            const entries = itemRows(card);
            entries.forEach((entry, j) => {
                const part = entry.querySelector('.pallet-part'), quantity = entry.querySelector('.pallet-quantity');
                const info = parts.get(part.value), counts = progress.get(part.value);
                part.id = 'pallet-part-' + i + '-' + j;
                quantity.id = 'pallet-quantity-' + i + '-' + j;
                entry.querySelector('.pallet-part-label').htmlFor = part.id;
                entry.querySelector('.pallet-quantity-label').htmlFor = quantity.id;
                part.setAttribute('aria-label', 'Nomor part pallet ' + position + ' baris ' + (j + 1));
                quantity.setAttribute('aria-label', 'Jumlah box pallet ' + position + ' baris ' + (j + 1));
                entry.querySelector('.pallet-capacity').textContent = info ? format(info.pcs_per_box) + ' PCS / box' : 'Pilih dari daftar kebutuhan part.';
                const indicator = entry.querySelector('.pallet-item-progress');
                indicator.id = 'pallet-progress-' + i + '-' + j;
                quantity.setAttribute('aria-describedby', indicator.id);
                entry.querySelector('.pallet-item-required').textContent = counts ? format(counts.required) : '—';
                entry.querySelector('.pallet-item-allocated').textContent = counts ? format(counts.allocated) : '—';
                entry.querySelector('.pallet-item-remaining').textContent = counts ? (counts.remaining < 0 ? 'Lebih ' : '') + format(Math.abs(counts.remaining)) : '—';
                entry.querySelector('.pallet-item-remainder').classList.toggle('is-excess', Boolean(counts && counts.remaining < 0));
                const available = availableForRow(analysis.summary, part.value, quantity.value);
                const duplicate = entries.some(other => other !== entry && other.querySelector('.pallet-part').value === part.value);
                const fill = entry.querySelector('.pallet-fill-remaining');
                fill.disabled = locked || submitting || !available || available === parseCount(quantity.value) || duplicate;
                fill.title = available ? 'Jadikan ' + format(available) + ' box tanpa mengubah alokasi di pallet lain' : 'Tidak ada sisa kebutuhan untuk baris ini';
            });
            const result = analysis.pallets[i];
            const loadLevel = updatePalletLoad(card.querySelector('.pallet-box-count'), result.boxes);
            const errors = card.querySelector('.pallet-errors');
            errors.textContent = [...result.errors, ...result.finalErrors].join(' ');
            errors.classList.toggle('text-danger', result.errors.length > 0);
            card.querySelector('.pallet-add-part').disabled = locked || submitting || entries.length >= 500;
            const locationLabel = places.get(String(rows[i].master_location_id))?.code ?? 'Belum ada lokasi';
            const suffix = (loadLevel === 'danger' ? ' · Perlu perhatian' : loadLevel === 'warning' ? ' · Peringatan' : '')
                + (result.errors.length ? ' · Periksa isian' : result.finalErrors.length ? ' · Belum lengkap' : '');
            navigation.options[i].textContent = 'Pallet ' + position + ' · ' + locationLabel + ' · ' + format(result.boxes) + ' box'
                + (locked ? ' · Dikonfirmasi' : suffix);
        });
        navigation.value = String(activeIndex);
        byId('pallet-previous').disabled = activeIndex === 0;
        byId('pallet-next').disabled = activeIndex === rows.length - 1;
        const activeCard = container.children[activeIndex];
        const activeRow = rows[activeIndex];
        const activeConfirmation = initial.confirmation[activeRow.id];
        const activeParts = new Set(itemRows(activeCard).map(row => row.querySelector('.pallet-part').value));
        analysis.summary.forEach(part => {
            const row = summaryRows.get(String(part.key ?? part.part_setting_id));
            if (!row) return;
            row.querySelector('.allocation-allocated').textContent = format(part.allocated);
            const cell = row.querySelector('.allocation-remaining');
            cell.textContent = part.remaining === 0 ? 'Sesuai' : (part.remaining > 0 ? 'Kurang ' : 'Lebih ') + format(Math.abs(part.remaining));
            cell.classList.toggle('text-danger', part.remaining < 0);
            cell.classList.toggle('text-success', part.remaining === 0);
            const inActive = activeParts.has(String(part.key ?? part.part_setting_id));
            row.classList.toggle('is-active-part', inActive);
            const pick = row.querySelector('.allocation-pick');
            pick.disabled = activeRow.confirmed || initial.pendingReturns || submitting || part.required === 0
                || (initial.onlyRevision && !Object.hasOwn(initial.revisionLocations, activeRow.id)) || (!inActive && part.remaining <= 0);
            pick.title = inActive ? 'Fokus ke jumlah box pada pallet aktif' : 'Tambahkan ke pallet ' + activeCard.dataset.position;
        });
        filterParts();
        byId('pallets-json').value = JSON.stringify(rows);
        byId('pallet-selected').value = activeIndex + 1;
        byId('pallet-confirmed-count').textContent = format(rows.filter(row => row.confirmed).length);
        byId('pallet-total-count').textContent = format(rows.length);
        byId('pallet-total-boxes').textContent = format(analysis.totalBoxes);
        draft.disabled = initial.pendingReturns || submitting || !analysis.draftValid;
        finalize.disabled = initial.pendingReturns || submitting || !analysis.finalValid;
        confirm.hidden = activeRow.confirmed || confirm.dataset.accessDenied === 'true';
        confirm.disabled = confirm.hidden || initial.pendingReturns || submitting || !analysis.pallets[activeIndex].canConfirm;
        confirm.setAttribute('aria-label', 'Konfirmasi Pallet ' + activeCard.dataset.position + ' siap');
        unconfirm.hidden = !activeConfirmation?.unconfirm;
        revise.hidden = !activeConfirmation?.revise;
        if (print) {
            const printLink = initial.printLinks[activeRow.id];
            print.hidden = !printLink;
            if (printLink) {
                print.href = printLink.url;
                print.dataset.printNumber = printLink.number;
                print.setAttribute('aria-label', 'Cetak pallet ' + activeCard.dataset.position);
            }
        }
        byId('pallet-confirmation-status').textContent = activeRow.confirmed
            ? 'Pallet ' + activeCard.dataset.position + ' dikonfirmasi'
            : (Object.hasOwn(initial.revisionLocations ?? {}, activeRow.id) ? 'Pallet ' + activeCard.dataset.position + ' sedang direvisi'
                : (analysis.pallets[activeIndex].canConfirm ? 'Pallet ' + activeCard.dataset.position + ' siap dikonfirmasi' : ''));
        byId('pallet-add').disabled = initial.onlyRevision || initial.pendingReturns || rows.length >= 500 || submitting;
        byId('pallet-add-count').disabled = initial.onlyRevision || initial.pendingReturns;
        byId('pallet-save-help').textContent = analysis.finalValid ? 'Seluruh alokasi sesuai.' : !analysis.draftValid ? 'Periksa isian part, jumlah box, atau lokasi sebelum menyimpan draft.' : 'Lengkapi lokasi dan alokasi RD untuk mengonfirmasi semua pallet.';
        return analysis;
    };
    const activate = index => {
        activeIndex = index;
        status.textContent = '';
        refresh();
        container.scrollTop = 0;
    };
    navigation.addEventListener('change', () => activate(Number(navigation.value)));
    byId('pallet-previous').addEventListener('click', () => activate(activeIndex - 1));
    byId('pallet-next').addEventListener('click', () => activate(activeIndex + 1));
    search.addEventListener('input', filterParts);
    incomplete.addEventListener('change', filterParts);
    byId('pallet-clear-search').addEventListener('click', () => {
        search.value = '';
        incomplete.checked = false;
        filterParts();
        search.focus({preventScroll: true});
    });
    search.addEventListener('keydown', event => {
        if (event.key !== 'Enter') return;
        event.preventDefault();
        const first = [...summaryRows.values()].find(row => !row.hidden && !row.querySelector('.allocation-pick').disabled);
        first?.querySelector('.allocation-pick').focus();
    });
    byId('allocation-summary').addEventListener('click', event => {
        const button = event.target.closest('.allocation-pick');
        if (!button || button.disabled) return;
        const card = container.children[activeIndex], entries = itemRows(card);
        let entry = entries.find(row => row.querySelector('.pallet-part').value === button.dataset.partId);
        if (!entry) {
            entry = entries.find(row => !row.querySelector('.pallet-part').value && !row.querySelector('.pallet-quantity').value);
            if (!entry && entries.length >= 500) {
                status.textContent = 'Maksimal 500 baris part pada satu pallet.';
                return;
            }
            entry ??= addPart(card);
            entry.querySelector('.pallet-part').value = button.dataset.partId;
            dirty = true;
            refresh();
        }
        focusField(entry.querySelector('.pallet-quantity'));
    });
    container.addEventListener('input', () => { dirty = true; status.textContent = ''; refresh(); });
    container.addEventListener('change', () => { dirty = true; status.textContent = ''; refresh(); });
    container.addEventListener('click', event => {
        const button = event.target.closest('button');
        if (!button) return;
        const card = button.closest('.planned-pallet');
        if (button.classList.contains('pallet-add-part')) {
            const entry = addPart(card);
            dirty = true;
            refresh();
            focusField(entry.querySelector('.pallet-part'));
        } else if (button.classList.contains('pallet-fill-remaining')) {
            const entry = button.closest('.pallet-item'), quantity = entry.querySelector('.pallet-quantity');
            const available = availableForRow(latestAnalysis.summary, entry.querySelector('.pallet-part').value, quantity.value);
            if (!available || button.disabled) return;
            quantity.value = available;
            dirty = true;
            status.textContent = format(available) + ' box dialokasikan pada baris ini.';
            refresh();
            focusField(quantity);
        } else if (button.classList.contains('pallet-remove-part')) {
            button.closest('.pallet-item').remove();
            if (!itemRows(card).length) addPart(card);
            dirty = true;
            refresh();
        } else if (button.classList.contains('pallet-remove')) {
            WarehouseAlert.confirm({title: 'Hapus pallet dari susunan?', message: 'Alokasi pada pallet ini akan dikeluarkan dari susunan. Simpan draft untuk menerapkan perubahan.', confirmText: 'Hapus pallet', onConfirm: () => {
                card.remove();
                if (!container.children.length) addPallet();
                dirty = true;
                activate(activeIndex);
                status.textContent = 'Pallet dihapus dari susunan. Simpan draft untuk menerapkan perubahan.';
                navigation.focus({preventScroll: true});
            }});
        }
    });
    byId('pallet-add').addEventListener('click', () => {
        const count = parseCount(byId('pallet-add-count').value), firstNew = container.children.length;
        if (!count || count + firstNew > 500) {
            status.textContent = 'Tambahkan jumlah bulat yang valid. Maksimal 500 pallet per rencana.';
            return;
        }
        for (let i = 0; i < count; i++) addPallet();
        dirty = true;
        activate(firstNew);
        status.textContent = format(count) + ' pallet ditambahkan. Pallet ' + container.children[activeIndex].dataset.position + ' sedang aktif.';
        navigation.focus({preventScroll: true});
    });
    form.addEventListener('submit', event => {
        const analysis = refresh(), isFinal = event.submitter?.value === 'confirm_all';
        const isSingle = event.submitter?.value === 'confirm';
        if (!analysis.draftValid || (isFinal && !analysis.finalValid) || (isSingle && !analysis.pallets[activeIndex].canConfirm)) {
            event.preventDefault();
            const invalid = analysis.pallets.findIndex(pallet => pallet.errors.length || (isFinal && pallet.finalErrors.length));
            if (invalid >= 0) activate(invalid);
            status.textContent = 'Periksa isian dan sisa kebutuhan sebelum menyimpan.';
            return;
        }
        // Reveal an invalid hidden pallet before native validation reports its field.
        const invalid = [...container.querySelectorAll('.pallet-quantity')].find(input => !input.checkValidity());
        if (invalid) {
            event.preventDefault();
            activate([...container.children].indexOf(invalid.closest('.planned-pallet')));
            invalid.reportValidity();
            return;
        }
        submitting = true;
        // Keep submitter enabled so native submission includes the action.
    });
    const palletAction = revising => {
        const card = container.children[activeIndex];
        const confirmation = initial.confirmation[card.dataset.id];
        const action = confirmation?.[revising ? 'revise' : 'unconfirm'];
        if (!action || submitting) return;
        if ((revising && initial.pendingReturns) || confirmation.verifying) {
            status.textContent = (revising && initial.pendingReturns)
                ? 'Selesaikan seluruh box di antrean pengembalian RD ini sebelum melanjutkan perencanaan.'
                : 'Tidak dapat ' + (revising ? 'merevisi pallet' : 'membatalkan konfirmasi') + ' karena verifikasi box sedang berjalan. Selesaikan penempatan atau batalkan verifikasi.';
            return;
        }
        const submit = () => {
            const actionForm = byId('pallet-unconfirm-form');
            actionForm.action = action;
            submitting = true;
            actionForm.requestSubmit();
        };
        if (revising && !dirty) {
            submit();
            return;
        }
        WarehouseAlert.confirm({
            title: (revising ? 'Revisi Pallet ' : 'Batalkan konfirmasi Pallet ') + card.dataset.position + '?',
            message: (revising ? 'Konfirmasi pallet dilepas untuk membuka editor.' : 'Box yang sudah ditempatkan akan masuk antrean pengembalian.')
                + (dirty ? ' Perubahan yang belum disimpan di editor akan dibuang.' : ''),
            confirmText: revising ? 'Revisi Pallet' : 'Batalkan konfirmasi',
            onConfirm: submit,
        });
    };
    unconfirm.addEventListener('click', () => palletAction(false));
    revise.addEventListener('click', () => palletAction(true));
    window.addEventListener('beforeunload', event => {
        if (dirty && !submitting) { event.preventDefault(); event.returnValue = ''; }
    });
    const rows = Array.isArray(initial.rows) && initial.rows.length ? initial.rows : [{items: []}];
    rows.forEach(row => addPallet(row));
    activeIndex = initial.selected ? initial.selected - 1 : rows.findIndex(row => initial.positions[row.id] === initial.active);
    refresh();

    const fitWorkspace = () => {
        const workspace = byId('pallet-workspace');
        form.style.setProperty('--pallet-save-bar-height', (byId('pallet-save-bar').offsetHeight + 24) + 'px');
        if (window.innerWidth < 992) { workspace.style.removeProperty('--pallet-workspace-height'); return; }
        const top = workspace.getBoundingClientRect().top + window.scrollY;
        const available = window.innerHeight - top - byId('pallet-save-bar').offsetHeight - 28;
        workspace.style.setProperty('--pallet-workspace-height', Math.max(352, available) + 'px');
    };
    window.addEventListener('resize', fitWorkspace);
    if ('ResizeObserver' in window) {
        const observer = new ResizeObserver(fitWorkspace);
        observer.observe(byId('pallet-save-bar'));
        observer.observe(page.querySelector('.plan-header'));
    }
    requestAnimationFrame(fitWorkspace);
}
