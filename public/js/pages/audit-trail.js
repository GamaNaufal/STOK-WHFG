const processSelect = document.getElementById('audit-process');
const eventSelect = document.getElementById('audit-event');
const options = JSON.parse(eventSelect.dataset.events);

function updateEvents() {
    const actions = options[processSelect.value];
    const previous = eventSelect.value;
    eventSelect.replaceChildren(new Option(actions ? 'Semua aksi' : 'Pilih proses dahulu', ''));
    eventSelect.disabled = !actions;
    for (const [key, label] of Object.entries(actions || {})) {
        eventSelect.add(new Option(label, key, false, key === previous));
    }
}

processSelect.addEventListener('change', () => {
    // Old bookmarks may carry a specific technical type/action. A new process replaces both.
    processSelect.form.querySelectorAll('[data-legacy-filter]').forEach(input => input.remove());
    updateEvents();
});
window.addEventListener('pageshow', updateEvents);
