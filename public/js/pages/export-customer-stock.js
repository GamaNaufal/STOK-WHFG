(() => {
    const form = document.querySelector('[data-customer-reservations]');
    const editor = form?.querySelector('#reservation-editor');
    if (!editor) return;

    const boxes = [...form.querySelectorAll('input[name^="boxes["]:not(:disabled)')];
    const all = form.querySelector('[data-select-all]');
    const open = form.querySelector('[data-open-reservation]');
    const close = editor.querySelector('[data-close-reservation]');
    const selection = form.querySelector('.customer-stock-selection');
    const setOpen = visible => {
        editor.hidden = !visible;
        editor.disabled = !visible;
        open.setAttribute('aria-expanded', String(visible));
    };
    const update = () => {
        const count = boxes.filter(box => box.checked).length;
        form.querySelector('[data-selected-count]').textContent = String(count);
        open.disabled = count === 0;
        if (!count) setOpen(false);
        all.checked = !!boxes.length && count === boxes.length;
        all.indeterminate = count > 0 && !all.checked;
    };

    selection.insertAdjacentElement('afterend', editor);
    setOpen(boxes.some(box => box.checked) && Boolean(editor.querySelector('[name=reason]').value));
    open.hidden = false;
    close.hidden = false;
    open.addEventListener('click', () => {
        setOpen(true);
        editor.querySelector('[name=customer_id]').focus();
    });
    close.addEventListener('click', () => {
        setOpen(false);
        open.focus();
    });
    boxes.forEach(box => box.addEventListener('change', update));
    all.addEventListener('change', () => {
        boxes.forEach(box => { box.checked = all.checked; });
        update();
    });
    update();
})();
