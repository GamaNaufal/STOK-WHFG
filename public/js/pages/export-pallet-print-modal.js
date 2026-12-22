(() => {
    const modal = document.getElementById('pallet-print-modal');
    const title = document.getElementById('pallet-print-title');
    const form = modal.querySelector('form');
    const number = form.elements.print_number;
    const total = form.elements.print_total;

    const validate = () => {
        number.setCustomValidity(number.valueAsNumber > total.valueAsNumber
            ? 'Nomor pallet tidak boleh melebihi total pallet.' : '');
    };

    modal.addEventListener('show.bs.modal', event => {
        const trigger = event.relatedTarget;
        title.textContent = trigger.getAttribute('aria-label');
        form.action = trigger.href;
        number.value = trigger.dataset.printNumber;
        total.value = modal.dataset.printTotal;
        validate();
    });
    modal.addEventListener('shown.bs.modal', () => {
        number.focus();
        number.select();
    });
    form.addEventListener('input', validate);
    form.addEventListener('submit', () => {
        number.value = String(number.valueAsNumber);
        total.value = String(total.valueAsNumber);
        bootstrap.Modal.getInstance(modal).hide();
    });
})();
