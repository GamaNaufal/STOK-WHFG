import {attachSuggestions} from './components/search-suggestions.mjs';

(() => {
    'use strict';
    const el = id => document.getElementById(id);
    const root = el('calibration');
    const initial = JSON.parse(el('cal-data').textContent);
    const { boxes, parts, locations, locked, token } = initial;
    const rows = initial.rows;
    const selected = new Set();
    const maxPosition = Math.max(...rows.concat(locked).map(row => row.position));
    const label = row => 'Pallet ' + row.position;
    const sum = values => Object.values(values).reduce((total, qty) => total + qty, 0);
    const location = id => locations.find(loc => loc.id === id)?.code || '';
    const text = value => String(value).replace(/[&<>"']/g, c => '&#' + c.charCodeAt(0) + ';');
    const part = key => parts[key].part_number + ' · ' + parts[key].pcs_per_box + ' PCS';
    const ids = Object.keys(boxes).map(Number);
    const groups = new Map();
    const search = new Map();
    let visible = [], dirty = false;
    for (const id of ids) {
        const box = boxes[id];
        if (!groups.has(box.source)) groups.set(box.source, []);
        groups.get(box.source).push(id);
        search.set(id, [box.number, part(box.part), box.pallet, box.location].join(' ').toLowerCase());
    }

    function metrics() {
        const targets = new Map();
        let whole = 0, scans = 0;
        for (const row of rows) {
            for (const id of row.boxes) targets.set(id, row.position);
        }
        for (const group of groups.values()) {
            if (group.length === boxes[group[0]].physical && group.every(id => targets.get(id) === targets.get(group[0]))) whole++;
            else scans += group.length;
        }
        return [rows.length, ids.length, whole, groups.size - whole, scans];
    }
    const before = metrics();
    function message(value, error = false) {
        const panel = el('cal-message');
        panel.className = value ? 'alert ' + (error ? 'alert-warning' : 'alert-info') : '';
        panel.textContent = value;
        if (value) panel.focus();
    }
    function changed() {
        dirty = true;
        el('save-calibration').disabled = false;
        message('');
        draw();
    }
    function options(exclude) {
        return rows.filter(row => row !== exclude).map(row =>
            '<option value="' + row.position + '">' + label(row) + ' · ' + text(location(row.location) || 'Pilih lokasi') + '</option>'
        ).join('');
    }
    function updateOptions() {
        for (const [id, hint] of [['move-target', 'Pindahkan ke…'], ['cal-filter', 'Semua tujuan']]) {
            const select = el(id), old = select.value;
            select.innerHTML = '<option value="">' + hint + '</option>' + options();
            select.value = rows.some(row => row.position === Number(old)) ? old : '';
        }
    }
    function card(row) {
        const assigned = {};
        for (const id of row.boxes) {
            const key = boxes[id].part;
            assigned[key] = (assigned[key] || 0) + 1;
        }
        const gap = sum(row.missing);
        const count = row.boxes.length + gap;
        const result = document.createElement('article');
        result.className = 'cal-card';
        result.innerHTML = '<div class="cal-actions"><strong>' + label(row) + '</strong><span>' +
            row.boxes.length + ' / ' + count + ' box</span></div>' +
            '<p>' + (Object.entries(assigned).map(([key, n]) => text(part(key)) + ' × ' + n).join('<br>') || 'Belum ada reservasi') + '</p>' +
            '<label for="location-' + row.position + '">Lokasi ' + label(row) + '</label>' +
            '<input id="location-' + row.position + '" class="form-control" type="search" autocomplete="off" placeholder="Pilih lokasi">' +
            '<div class="cal-actions mt-2"><button type="button" class="btn btn-sm btn-outline-primary">Lihat box</button>' +
            '<button type="button" class="btn btn-sm btn-outline-danger" ' + (count ? 'disabled' : '') + '>Hapus pallet</button></div>';
        const input = result.querySelector('input');
        input.value = location(row.location);
        attachSuggestions(input, {
            options: () => {
                const used = new Set(rows.filter(other => other !== row).map(other => other.location));
                return locations.map(loc => ({label: loc.code, disabled: used.has(loc.id),
                    detail: used.has(loc.id) ? 'Dipakai pallet lain' : 'Tersedia'}));
            },
        });
        input.addEventListener('input', () => {
            const match = locations.find(loc => loc.code.toLowerCase() === input.value.trim().toLowerCase());
            row.location = match?.id || null;
            dirty = true;
            el('save-calibration').disabled = false;
            input.classList.toggle('is-invalid', !match || rows.some(other => other !== row && other.location === match.id));
            updateOptions();
        });
        const [show, remove] = result.querySelectorAll('.cal-actions button');
        show.addEventListener('click', () => {
            el('cal-filter').value = String(row.position);
            el('cal-search').value = '';
            drawList();
            el('cal-search').focus();
        });
        remove.addEventListener('click', () => {
            if (row.boxes.length || sum(row.missing)) return;
            rows.splice(rows.indexOf(row), 1);
            changed();
            el('add-pallet').focus();
        });
        for (const [key, n] of Object.entries(row.missing)) {
            const block = document.createElement('div');
            block.className = 'cal-gap';
            block.innerHTML = '<strong>Menunggu ' + n + ' box</strong> · ' + text(part(key)) +
                '<div class="cal-actions mt-2"><input class="form-control" type="number" min="1" max="' + n + '" value="' + n +
                '" aria-label="Jumlah slot yang menunggu stok"><select class="form-select" aria-label="Tujuan sisa kebutuhan">' +
                '<option value="">Pilih tujuan</option>' + options(row) + '</select><button type="button" class="btn btn-sm btn-outline-primary">Pindah sisa</button></div>';
            block.querySelector('button').addEventListener('click', () => {
                const target = rows.find(r => r.position === Number(block.querySelector('select').value));
                const qty = block.querySelector('input').valueAsNumber;
                if (!target || !Number.isInteger(qty) || qty < 1 || qty > n) return message('Periksa jumlah dan tujuan sisa kebutuhan.', true);
                target.missing[key] = (target.missing[key] || 0) + qty;
                row.missing[key] -= qty;
                if (!row.missing[key]) delete row.missing[key];
                changed();
            });
            result.append(block);
        }
        return result;
    }
    function draw() {
        for (const row of rows) row.missing = { ...row.missing };
        const after = metrics();
        el('cal-metrics').innerHTML = ['Pallet tujuan', 'Box tereservasi', 'Sumber utuh', 'Sumber dibongkar', 'Perlu scan'].map((title, i) =>
            '<div>' + title + '<strong>' + (before[i] === after[i] ? after[i] : before[i] + ' → ' + after[i]) + '</strong></div>').join('');
        const demand = {};
        for (const row of rows) {
            for (const [key, n] of Object.entries(row.missing)) (demand[key] ??= [0, 0])[1] += n;
            for (const id of row.boxes) (demand[boxes[id].part] ??= [0, 0])[0]++;
        }
        el('cal-demand').innerHTML = Object.entries(demand).map(([key, [n, gap]]) =>
            '<tr><th scope="row">' + text(parts[key].part_number) + '</th><td>' + parts[key].pcs_per_box +
            '</td><td>' + (n + gap) + '</td><td>' + n + '</td><td>' + gap + '</td></tr>').join('');
        const panel = el('cal-targets'), scroll = panel.scrollTop;
        panel.replaceChildren(...rows.map(card));
        panel.scrollTop = scroll;
        el('add-pallet').disabled = rows.length + locked.length >= 500;
        updateOptions();
        drawList();
    }

    function updateSelection() {
        const setStatus = (input, group) => {
            const count = group.reduce((n, id) => n + Number(selected.has(id)), 0);
            input.disabled = !group.length;
            input.checked = count > 0 && count === group.length;
            input.indeterminate = count > 0 && count < group.length;
        };
        setStatus(el('check-visible'), visible);
        for (const input of el('cal-boxes').querySelectorAll('[data-source]')) setStatus(input, input.group);
        el('selected-count').textContent = selected.size + ' dipilih';
        el('clear-selection').disabled = !selected.size;
        el('move-boxes').disabled = !selected.size || !el('move-target').value;
    }
    function toggle(group, checked) {
        for (const id of group) checked ? selected.add(id) : selected.delete(id);
        for (const input of el('cal-boxes').querySelectorAll('[data-box]')) input.checked = selected.has(Number(input.dataset.box));
        updateSelection();
    }
    function drawList() {
        const q = el('cal-search').value.trim().toLowerCase();
        const filter = Number(el('cal-filter').value);
        const targets = new Map();
        for (const row of rows) for (const id of row.boxes) targets.set(id, row.position);
        const html = [], shown = [];
        visible = [];
        for (const group of groups.values()) {
            const subset = group.filter(id => (!filter || targets.get(id) === filter) && search.get(id).includes(q));
            if (!subset.length) continue;
            const source = boxes[group[0]];
            visible.push(...subset);
            shown.push(subset);
            html.push('<tr class="cal-origin"><th colspan="5"><label><input type="checkbox" data-source> ' +
                text(source.pallet) + ' · ' + text(source.location) + ' · ' + subset.length + ' dari ' +
                source.physical + ' box</label></th></tr>');
            for (const id of subset) {
                const b = boxes[id];
                html.push('<tr><td><input type="checkbox" id="box-' + id + '" data-box="' + id + '" ' + (selected.has(id) ? 'checked' : '') +
                    '></td><td><label for="box-' + id + '">' + text(b.number) + '</label><small class="cal-compact">' +
                    text(part(b.part)) + '</small></td><td>' + text(parts[b.part].part_number) +
                    '</td><td>' + parts[b.part].pcs_per_box + '</td><td>Pallet ' + targets.get(id) + '</td></tr>');
            }
        }
        el('cal-count').textContent = visible.length + ' dari ' + ids.length + ' box';
        el('cal-boxes').innerHTML = html.join('') || '<tr><td colspan="5">Tidak ada box yang cocok.</td></tr>';
        el('cal-boxes').querySelectorAll('[data-source]').forEach((input, i) => { input.group = shown[i]; });
        updateSelection();
    }

    el('cal-search').addEventListener('input', drawList);
    el('cal-filter').addEventListener('change', drawList);
    el('move-target').addEventListener('change', updateSelection);
    el('check-visible').addEventListener('change', e => toggle(visible, e.target.checked));
    el('cal-boxes').addEventListener('change', e => {
        const input = e.target;
        if (input.group) toggle(input.group, input.checked);
        else {
            const id = Number(input.dataset.box);
            input.checked ? selected.add(id) : selected.delete(id);
            updateSelection();
        }
    });
    el('clear-selection').addEventListener('click', () => toggle([...selected], false));
    el('move-boxes').addEventListener('click', () => {
        const target = rows.find(r => r.position === Number(el('move-target').value));
        if (!target || !selected.size) return;
        for (const row of rows) row.boxes = row.boxes.filter(id => !selected.has(id));
        target.boxes.push(...selected);
        selected.clear();
        changed();
    });
    el('add-pallet').addEventListener('click', () => {
        rows.push({id: null, position: Math.max(maxPosition, ...rows.map(r => r.position)) + 1, location: null, boxes: [], missing: {}});
        changed();
        el('cal-targets').lastElementChild.querySelector('input').focus();
    });

    async function submit(preview) {
        const used = new Set();
        for (const row of rows) {
            if (!row.location || used.has(row.location)) return message('Pilih lokasi unik untuk ' + label(row) + '.', true);
            if (!row.boxes.length && !sum(row.missing)) return message('Isi atau hapus ' + label(row) + ' yang kosong.', true);
            used.add(row.location);
        }
        const button = el(preview ? 'optimize' : 'save-calibration');
        const title = button.innerHTML;
        button.textContent = preview ? 'Menghitung…' : 'Menyimpan…';
        root.inert = true;
        try {
            const response = await fetch(preview ? root.dataset.preview : root.dataset.save, {
                method: preview ? 'POST' : 'PUT',
                headers: {'X-CSRF-TOKEN': root.querySelector('[name="_token"]').value, 'Content-Type': 'application/json', Accept: 'application/json'},
                body: JSON.stringify({ token, rows }),
            });
            const data = await response.json();
            root.inert = false;
            if (!response.ok) return message(Object.values(data.errors || {}).flat()[0] || data.message || 'Periksa kembali kalibrasi.', true);
            if (!preview) {
                dirty = false;
                window.location.assign(data.url);
                return;
            }
            rows.splice(0, rows.length, ...data.rows);
            selected.clear();
            changed();
            message('Pratinjau kalibrasi otomatis. Periksa pembagian sebelum menyimpan.');
        } catch {
            root.inert = false;
            message('Hasil permintaan belum terkonfirmasi. Periksa koneksi dan muat ulang untuk memeriksa reservasi.', true);
        } finally {
            root.inert = false;
            button.innerHTML = title;
        }
    }
    el('optimize').addEventListener('click', () => submit(true));
    el('save-calibration').addEventListener('click', () => submit(false));
    window.addEventListener('beforeunload', event => {
        if (dirty) { event.preventDefault(); event.returnValue = ''; }
    });
    draw();
})();
