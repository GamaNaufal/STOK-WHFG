(() => {
    const input = document.getElementById('scanInput');
    const status = document.getElementById('scanClipboardStatus');
    if (!input || !status) return;

    const clipboardInsertions = new Set(['insertFromPaste', 'insertFromPasteAsQuotation', 'insertFromDrop', 'insertFromYank']);

    function rejectClipboard(event) {
        event.preventDefault();
        status.textContent = 'Salin dan tempel dinonaktifkan. Pindai label box atau ketik ID Box.';
    }

    function rejectInsertion(event) {
        rejectClipboard(event);
        input.value = '';
        input.dataset.clipboardRejected = '1';
    }

    document.addEventListener('copy', rejectClipboard, true);
    document.addEventListener('cut', rejectClipboard, true);
    document.addEventListener('paste', rejectInsertion, true);
    input.addEventListener('drop', rejectInsertion);
    input.addEventListener('beforeinput', (event) => {
        if (clipboardInsertions.has(event.inputType)) rejectInsertion(event);
    });
    input.addEventListener('input', (event) => {
        if (clipboardInsertions.has(event.inputType)) {
            rejectInsertion(event);
        } else if (input.value) {
            delete input.dataset.clipboardRejected;
            status.textContent = '';
        }
    });
})();
