(() => {
    const selector = 'select[data-search-select]:not([multiple])';
    const pickers = new WeakMap();
    let nextId = 0;

    function enhance(select) {
        if (!select?.matches?.(selector)) return null;
        if (pickers.has(select)) return pickers.get(select);

        const id = `data-select-${++nextId}`;
        const wrapper = document.createElement('div');
        wrapper.className = 'data-select-picker';
        const input = document.createElement('input');
        input.id = id;
        if (select.id) input.dataset.selectSource = select.id;
        input.type = 'text';
        input.className = 'form-control';
        input.autocomplete = 'off';
        input.autocapitalize = 'off';
        input.spellcheck = false;
        input.setAttribute('role', 'combobox');
        input.setAttribute('aria-autocomplete', 'list');
        input.setAttribute('aria-controls', `${id}-options`);
        input.setAttribute('aria-expanded', 'false');

        const suggestions = document.createElement('div');
        suggestions.className = 'data-select-suggestions';
        suggestions.hidden = true;
        const list = document.createElement('div');
        list.id = `${id}-options`;
        list.setAttribute('role', 'listbox');
        const empty = document.createElement('p');
        empty.className = 'data-select-empty';
        empty.textContent = 'Tidak ada pilihan yang cocok.';
        empty.setAttribute('role', 'status');
        suggestions.append(list, empty);
        wrapper.append(input, suggestions);
        select.after(wrapper);
        select.classList.add('data-select-source');

        let matches = [];
        let active = -1;
        let editing = false;

        function syncValue() {
            const selected = select.selectedOptions[0];
            input.value = selected?.value ? selected.label : '';
            input.setCustomValidity(select.validationMessage);
        }

        function close() {
            suggestions.hidden = true;
            input.setAttribute('aria-expanded', 'false');
            input.removeAttribute('aria-activedescendant');
            editing = false;
            syncValue();
        }

        function render() {
            const opening = suggestions.hidden;
            const query = editing ? input.value.trim().toLocaleLowerCase('id-ID') : '';
            matches = Array.from(select.options).filter(option => !option.hidden
                && !option.closest('optgroup')?.hidden
                && (!select.required || option.value !== '')
                && `${option.label} ${option.parentElement.label ?? ''}`.toLocaleLowerCase('id-ID').includes(query));
            const rows = document.createDocumentFragment();
            matches.forEach((option, index) => {
                const row = document.createElement('div');
                row.id = `${list.id}-${index}`;
                row.dataset.optionIndex = String(index);
                row.setAttribute('role', 'option');
                row.setAttribute('aria-selected', String(option.selected));
                row.setAttribute('aria-disabled', String(option.matches(':disabled')));
                row.textContent = option.label;
                rows.append(row);
            });
            list.replaceChildren(rows);
            list.scrollTop = 0;
            active = -1;
            empty.hidden = matches.length > 0 || select.getAttribute('aria-busy') === 'true';
            suggestions.hidden = false;
            input.setAttribute('aria-expanded', 'true');
            input.removeAttribute('aria-activedescendant');
            if (opening) select.dispatchEvent(new Event('data-select:open', { bubbles: true }));
        }

        function sync() {
            const labels = Array.from(select.labels ?? [], (label, index) => {
                if (!label.id) label.id = `${id}-label-${index}`;
                return label.id;
            });
            const name = select.getAttribute('aria-label') || 'Cari pilihan';
            const labelledBy = select.getAttribute('aria-labelledby') || labels.join(' ');
            input.setAttribute('aria-label', name);
            list.setAttribute('aria-label', name);
            for (const element of [input, list]) {
                if (labelledBy) element.setAttribute('aria-labelledby', labelledBy);
                else element.removeAttribute('aria-labelledby');
            }
            for (const attribute of ['aria-describedby', 'aria-invalid', 'aria-busy', 'form']) {
                if (select.hasAttribute(attribute)) input.setAttribute(attribute, select.getAttribute(attribute));
                else input.removeAttribute(attribute);
            }
            input.setAttribute('aria-required', String(select.required));
            input.classList.toggle('is-invalid', select.classList.contains('is-invalid'));
            input.disabled = select.matches(':disabled');
            input.placeholder = Array.from(select.options).find(option => option.value === '')?.label || 'Ketik untuk mencari';
            wrapper.hidden = select.hidden || select.classList.contains('d-none') || select.style.display === 'none';
            wrapper.className = ['data-select-picker', ...Array.from(select.classList).filter(name => /^(m[xybtse]?|w|flex-grow)-/.test(name))].join(' ');
            if (input.disabled || wrapper.hidden) close();
            else if (!editing) syncValue();
            if (!suggestions.hidden) render();
        }

        function choose(index) {
            const option = matches[index];
            if (!option || !select.contains(option) || option.matches(':disabled') || input.disabled) return;

            const changed = !option.selected;
            select.selectedIndex = option.index;
            close();
            if (changed) {
                select.dispatchEvent(new Event('input', { bubbles: true }));
                select.dispatchEvent(new Event('change', { bubbles: true }));
            }
            syncValue();
        }

        function open() {
            if (!input.disabled && suggestions.hidden) {
                syncValue();
                input.select();
                render();
            }
        }

        input.addEventListener('focus', open);
        input.addEventListener('click', () => {
            open();
            if (!editing) input.select();
        });
        input.addEventListener('blur', event => {
            close();
            select.dispatchEvent(new FocusEvent('blur', { relatedTarget: event.relatedTarget }));
        });
        input.addEventListener('input', event => {
            event.stopPropagation();
            editing = true;
            render();
        });
        input.addEventListener('change', event => event.stopPropagation());
        input.addEventListener('keydown', event => {
            if (event.isComposing) return;
            if (event.key === 'Escape' && !suggestions.hidden) {
                event.preventDefault();
                event.stopPropagation();
                close();
            } else if (event.key === 'Enter' && !suggestions.hidden) {
                event.preventDefault();
                event.stopPropagation();
                const available = matches.filter(option => !option.matches(':disabled'));
                if (active >= 0) choose(active);
                else if (editing && available.length === 1) choose(matches.indexOf(available[0]));
            } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                event.stopPropagation();
                if (suggestions.hidden) open();
                const available = matches.flatMap((option, index) => option.matches(':disabled') ? [] : [index]);
                if (!available.length) return;
                const down = event.key === 'ArrowDown';
                const current = available.indexOf(active);
                const next = current === -1 ? (down ? 0 : available.length - 1) : current + (down ? 1 : -1);
                list.children[active]?.classList.remove('is-active');
                active = available[(next + available.length) % available.length];
                const row = list.children[active];
                row.classList.add('is-active');
                input.setAttribute('aria-activedescendant', row.id);
                row.scrollIntoView({ block: 'nearest', inline: 'nearest' });
            }
        });
        list.addEventListener('mousedown', event => event.preventDefault());
        list.addEventListener('click', event => {
            const row = event.target.closest('[data-option-index]');
            if (row) choose(Number(row.dataset.optionIndex));
        });
        select.addEventListener('change', close);
        select.addEventListener('invalid', event => {
            event.preventDefault();
            input.setCustomValidity(select.validationMessage);
        });
        new MutationObserver(sync).observe(select, { attributes: true, childList: true, subtree: true, characterData: true });
        function restoreFocus() {
            // Restoring focus after an AJAX update must not reopen the list or request options.
            input.removeEventListener('focus', open);
            input.focus({preventScroll: true});
            input.addEventListener('focus', open);
        }

        const picker = { input, sync, open, close, restoreFocus };
        pickers.set(select, picker);
        sync();
        return picker;
    }

    window.WarehouseDataSelect = {
        restoreFocus(field) {
            enhance(field)?.restoreFocus();
        },
        refresh(field) {
            enhance(field)?.sync();
        },
        focus(field, options) {
            const picker = enhance(field);
            if (!picker) return field?.focus?.(options);
            picker.sync();
            picker.input.focus(options);
            if (document.activeElement === picker.input) picker.open();
        },
    };

    document.addEventListener('click', event => {
        if (event.target.closest('.data-select-picker')) return;
        const select = event.target.closest('label')?.control;
        if (!select?.matches(selector) || select.matches(':disabled')) return;
        event.preventDefault();
        window.WarehouseDataSelect.focus(select);
    });

    document.addEventListener('reset', event => {
        for (const field of event.target.elements) {
            const picker = pickers.get(field);
            if (picker) queueMicrotask(picker.close);
        }
    });

    function init() {
        document.querySelectorAll(selector).forEach(enhance);
        new MutationObserver(records => {
            for (const { addedNodes } of records) {
                for (const node of addedNodes) {
                    if (node.nodeType !== Node.ELEMENT_NODE || !node.isConnected) continue;
                    if (node.matches(selector)) enhance(node);
                    else node.querySelectorAll(selector).forEach(enhance);
                }
            }
        }).observe(document.body, { childList: true, subtree: true });
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, { once: true });
    else init();
})();
