export function initStockSuggestions({searchInput, searchDropdown, searchForm, suggestionsUrl, viewMode, fetchRead}) {
    if (!searchInput || !searchDropdown || !searchForm) return;
    const region = searchInput.closest('.stock-toolbar__search');
    let timer;
    let pending;
    const cancel = () => {
        clearTimeout(timer);
        pending?.abort();
    };
    const hide = () => {
        cancel();
        searchDropdown.style.display = 'none';
        searchInput.setAttribute('aria-expanded', 'false');
    };
    const message = text => {
        const label = document.createElement('div');
        label.className = 'stock-toolbar__message';
        label.textContent = text;
        searchDropdown.replaceChildren(label);
    };
    const show = () => {
        cancel();
        const term = searchInput.value.trim();
        if (!term) return hide();
        searchDropdown.style.display = 'block';
        searchInput.setAttribute('aria-expanded', 'true');
        message('Mencari saran…');
        timer = setTimeout(async () => {
            const url = new URL(suggestionsUrl, location.href);
            url.searchParams.set('q', term);
            if (viewMode === 'not_full') url.searchParams.set('not_full', '1');
            pending = new AbortController();
            const {signal} = pending;
            try {
                const response = await fetchRead(url, {signal, headers: {Accept: 'application/json'}});
                if (!response.ok) throw new Error();
                const options = await response.json();
                if (signal.aborted) return;
                if (!options.length) {
                    message('Tidak ada saran yang cocok. Tekan Terapkan untuk mencari.');
                    return;
                }
                searchDropdown.replaceChildren(...options.map(({value, types}) => {
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'stock-toolbar__suggestion';
                    const label = document.createElement('span');
                    label.textContent = value;
                    const tags = document.createElement('span');
                    tags.className = 'stock-toolbar__types';
                    for (const type of types) {
                        const tag = document.createElement('span');
                        tag.textContent = type;
                        tags.append(tag);
                    }
                    button.append(label, tags);
                    button.addEventListener('click', () => {
                        searchInput.value = value;
                        hide();
                        searchForm.requestSubmit();
                    });
                    return button;
                }));
            } catch {
                if (!signal.aborted) message('Saran tidak tersedia. Tekan Terapkan untuk mencari.');
            }
        }, 180);
    };
    searchInput.addEventListener('focus', show);
    searchInput.addEventListener('input', show);
    searchForm.addEventListener('submit', hide);
    region.addEventListener('focusout', event => {
        if (!region.contains(event.relatedTarget)) hide();
    });
    document.addEventListener('pointerdown', event => {
        if (!region.contains(event.target)) hide();
    });
    region.addEventListener('keydown', event => {
        if (event.key === 'Escape') {
            event.preventDefault();
            searchInput.focus();
            hide();
        } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            const options = [...searchDropdown.querySelectorAll('button')];
            if (!options.length || searchInput.getAttribute('aria-expanded') !== 'true') return;
            event.preventDefault();
            const index = options.indexOf(event.target);
            if (event.key === 'ArrowDown') options[(index + 1) % options.length].focus();
            else if (index === 0) searchInput.focus();
            else options[index < 0 ? options.length - 1 : index - 1].focus();
        }
    });
}
