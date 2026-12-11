(() => {
    const form = document.querySelector('[data-warehouse-address]');
    if (!form) return;

    const country = form.querySelector('select');
    const rules = JSON.parse(form.querySelector('[data-address-rules]').textContent);
    const fields = new Map(Array.from(form.querySelectorAll('[data-address-field]'), (row) => [row.dataset.addressField, row]));
    const input = (field) => fields.get(field).querySelector('input');
    let timer;
    let activeRequest;

    function updateFields() {
        const format = rules[country.value] ?? { line_1: { label: 'Alamat utama', required: true } };
        for (const [key, row] of fields) {
            const rule = format[key];
            row.hidden = !rule;
            input(key).disabled = !rule;
            input(key).required = Boolean(rule?.required);
            row.querySelector('[data-required-marker]').hidden = !rule?.required;
            if (rule) row.querySelector('[data-field-label]').textContent = rule.label;
        }
    }

    function suggest(field, delay) {
        clearTimeout(timer);
        activeRequest?.abort();
        const target = input(field);
        const list = target.list;
        list.replaceChildren();
        if (!country.value || target.disabled) return;

        const region = input('region').disabled ? '' : input('region').value.trim();
        const city = input('city').disabled ? '' : input('city').value.trim();
        if (field === 'district' && !city) return;

        timer = setTimeout(async () => {
            const request = new AbortController();
            activeRequest = request;
            const url = new URL(form.dataset.optionsUrl, window.location.href);
            url.search = new URLSearchParams({ country: country.value, field, q: target.value.trim(), region, city });
            try {
                const response = await fetch(url, { signal: request.signal, headers: { Accept: 'application/json' } });
                if (!response.ok) return;
                const names = await response.json();
                if (!request.signal.aborted) list.replaceChildren(...names.map((name) => new Option(name, name)));
            } catch {
                // Typing remains available while the suggestions cannot be loaded.
            }
        }, delay);
    }

    country.addEventListener('change', () => {
        clearTimeout(timer);
        activeRequest?.abort();
        for (const key of ['region', 'city', 'district', 'postal_code', 'sorting_code']) {
            input(key).value = '';
            input(key).list?.replaceChildren();
        }
        updateFields();
    });

    for (const key of ['region', 'city', 'district']) {
        input(key).addEventListener('focus', () => suggest(key, 0));
        input(key).addEventListener('input', () => suggest(key, 180));
    }
    updateFields();
})();
