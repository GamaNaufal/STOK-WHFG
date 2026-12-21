(() => {
    const country = document.getElementById('warehouse-address-country');
    const address = document.getElementById('warehouse-address-text');
    const count = document.getElementById('warehouse-address-count');
    const legacyNote = document.getElementById('warehouse-address-legacy-note');
    const limit = Number(address.dataset.addressLimit);

    function updateLength() {
        const length = Array.from(address.value.trim()).length;
        const keepLegacy = legacyNote && address.value === address.defaultValue
            && country.value.trim() === country.defaultValue;
        const tooLong = length > limit && !keepLegacy;

        if (legacyNote) legacyNote.hidden = !keepLegacy;
        count.textContent = `${length} / ${limit} karakter`;
        count.classList.toggle('text-danger', tooLong);
        address.setCustomValidity(tooLong ? `Alamat gudang maksimal ${limit} karakter.` : '');
    }

    address.addEventListener('input', updateLength);
    country.addEventListener('input', updateLength);
    window.addEventListener('pageshow', updateLength);
    updateLength();
})();
