(() => {
    const root = document.getElementById('opname-notices');
    const dialog = document.getElementById('opname-notice-modal');
    const modal = bootstrap.Modal.getOrCreateInstance(dialog);
    const dock = root.querySelector('[data-opname-dock]');
    const list = root.querySelector('[data-opname-notice-list]');
    const dockTemplate = root.querySelector('[data-opname-dock-timer]');
    const modalTemplate = root.querySelector('[data-opname-modal-timer]');
    const stage = document.querySelector('[data-opname-stage]');
    const startFromNotice = dialog.querySelector('[data-opname-notice-start]');
    const startForm = document.getElementById('opname-start-form');
    const resumeForm = document.getElementById('opname-resume-form');
    const announceDialog = document.getElementById('opname-announce-modal');
    const sessionPage = document.querySelector('[data-opname-session]');
    const motion = window.matchMedia('(prefers-reduced-motion: reduce)');
    const canAnimate = () => !motion.matches && typeof root.animate === 'function';
    const easeOut = 'cubic-bezier(0.23, 1, 0.32, 1)';
    const easeMove = 'cubic-bezier(0.77, 0, 0.175, 1)';
    const delivered = new Map();
    let state;
    let clockOffset = 0;
    let fetching = false;
    let lastRefresh = -Infinity;
    let lastStage = '';
    let restoreFocus;

    function onceFor(notice, kind, callback) {
        const key = `stock-opname.${root.dataset.user}.${notice.scope}.${kind}`;
        const id = String(notice.id);
        if (delivered.get(key) === id) return;

        try {
            if (sessionStorage.getItem(key) === id) {
                delivered.set(key, id);
                return;
            }
            sessionStorage.setItem(key, id);
        } catch {
            // Still deduplicate for the current page when browser storage is unavailable.
        }
        delivered.set(key, id);
        callback();
    }

    function dismissed(notice) {
        const key = `stock-opname.${root.dataset.user}.${notice.scope}.popup`;
        const id = String(notice.id);
        if (delivered.has(key)) return delivered.get(key) === id;

        try {
            return sessionStorage.getItem(key) === id;
        } catch {
            return false;
        }
    }

    function signalLock(notice) {
        onceFor(notice, 'lock', () => window.showToast?.(`Stok ${notice.label} terkunci untuk Stock Opname.`, 'warning'));
    }

    function countdown(milliseconds) {
        const seconds = Math.max(0, Math.ceil(milliseconds / 1000));
        const hours = Math.floor(seconds / 3600);
        const minutes = Math.floor(seconds / 60) % 60;
        const short = `${String(minutes).padStart(2, '0')}:${String(seconds % 60).padStart(2, '0')}`;
        return hours ? `${String(hours).padStart(2, '0')}:${short}` : short;
    }

    function paintTimers(container, template, notices, now, animate) {
        const existing = new Map([...container.children].map(row => [row.dataset.id, row]));
        for (const notice of notices) {
            const id = String(notice.id);
            let row = existing.get(id);
            if (!row) {
                row = template.content.firstElementChild.cloneNode(true);
                row.dataset.id = id;
                row.querySelector('[data-opname-label]').textContent = notice.resumeSessionId ? `Lanjut Stock Opname ${notice.label}` : `Stok ${notice.label}`;
                if (row instanceof HTMLButtonElement) {
                    row.setAttribute('aria-label', `Buka hitung mundur Stock Opname ${notice.label}`);
                }
                container.append(row);
            }
            existing.delete(id);
            const clock = row.querySelector('[data-opname-clock]');
            const time = countdown(notice.locksAt - now);
            if (clock.textContent === time) continue;

            if (clock.textContent && animate && canAnimate()) {
                clock.animate([{ transform: 'translateY(.12em)', opacity: .65 }, { transform: 'none', opacity: 1 }],
                    { duration: 160, easing: easeOut });
            }
            clock.textContent = time;
        }
        existing.forEach(row => row.remove());
    }

    function updateStartPanel(now) {
        if (!stage) return;
        const scope = stage.dataset.opnameStage;
        const active = (state.sessionStates ?? state.activeSessions).some(session => session.scope === scope);
        const pending = state.announcements.find(notice => notice.scope === scope && !notice.resumeSessionId);
        const locked = pending && pending.locksAt <= now;
        const phase = active ? 'active' : pending ? `${pending.id}:${locked ? 'locked' : 'waiting'}` : 'idle';
        if (lastStage === phase) return;

        lastStage = phase;
        stage.querySelector('[data-opname-idle]').hidden = active || Boolean(pending);
        stage.querySelector('[data-opname-waiting]').hidden = active || !pending;
        stage.querySelector('[data-opname-started]').hidden = !active;
        stage.querySelector('[data-opname-stage-status]').textContent = locked ? 'Stok terkunci' : 'Pengumuman terkirim';
        stage.querySelector('[data-opname-stage-message]').textContent = locked
            ? 'Sesi opname siap dimulai. Stok dibuka kembali setelah sesi selesai.'
            : 'Stok akan dikunci saat hitung mundur selesai.';

        if (!startForm) return;
        stage.querySelector('[data-opname-announce]').hidden = active || Boolean(pending);
        startForm.hidden = active || !pending || !(locked || pending.announcedByCurrentUser);
        startFromNotice.hidden = active || !pending?.announcedByCurrentUser || Boolean(locked);
        if (pending) startFromNotice.setAttribute('aria-label', `Mulai Stock Opname ${pending.label} sekarang`);
        startForm.elements.announcement_id.value = pending?.id ?? '';
        startForm.querySelector('[data-opname-start-button]').textContent = locked ? 'Mulai sesi opname' : 'Mulai sekarang';
    }

    function visibleTimers(now) {
        return state.announcements.filter(notice => notice.locksAt > now);
    }

    function updateSessionPage(now) {
        if (!sessionPage || !state.sessionStates) return;
        const id = Number(sessionPage.dataset.opnameSession);
        const session = state.sessionStates.find(session => session.id === id);
        const pending = state.announcements.find(notice => notice.resumeSessionId === id);
        const clock = sessionPage.querySelector('[data-opname-resume-clock]');
        if (clock && pending) {
            clock.textContent = countdown(pending.locksAt - now);
            clock.hidden = false;
        }
        if (resumeForm) startFromNotice.hidden = !pending || pending.locksAt <= now;

        if (!session || session.status !== sessionPage.dataset.opnameStatus ||
            session.revision !== Number(sessionPage.dataset.opnameRevision) ||
            String(pending?.id ?? '') !== sessionPage.dataset.opnameResume || (pending && pending.locksAt <= now)) {
            sessionPage.dispatchEvent(new Event('opname:session-change'));
        }
    }

    function render() {
        if (!state || document.hidden) return;
        const now = performance.now() + clockOffset;
        const timers = visibleTimers(now);
        const open = dialog.classList.contains('show');

        state.activeSessions.forEach(signalLock);
        state.announcements.filter(notice => notice.locksAt <= now).forEach(signalLock);
        updateStartPanel(now);
        updateSessionPage(now);
        const title = dialog.querySelector('#opname-notice-title');
        const resumes = timers.filter(notice => notice.resumeSessionId).length;
        const titleText = !resumes ? 'Stock Opname akan dimulai' : resumes === timers.length
            ? 'Stock Opname akan dilanjutkan' : 'Jadwal Stock Opname';
        if (title.textContent !== titleText) title.textContent = titleText;
        dock.hidden = timers.length === 0;
        paintTimers(dock, dockTemplate, timers, now, !open);
        paintTimers(list, modalTemplate, timers, now, open);
        if (open) {
            timers.forEach(notice => onceFor(notice, 'popup', () => {}));
            if (!timers.length) modal.hide();
        } else if (timers.some(notice => !dismissed(notice)) && !document.querySelector('.modal.show, .swal2-container')) {
            modal.show();
        }
    }

    async function refresh() {
        // focus and visibilitychange commonly fire together on tab switches.
        if (document.hidden || fetching || performance.now() - lastRefresh < 500) return;
        fetching = true;
        lastRefresh = performance.now();
        try {
            const response = await fetch(root.dataset.url, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, cache: 'no-store', signal: AbortSignal.timeout(10000),
            });
            if (!response.ok || response.redirected) return;

            state = await response.json();
            clockOffset = state.serverTime - performance.now();
            render();
        } catch {
            // Keep rendering the last server deadline while the connection recovers.
        } finally {
            fetching = false;
        }
    }

    dock.addEventListener('click', event => {
        if (event.target.closest('button')) modal.show();
    });

    dialog.addEventListener('show.bs.modal', () => {
        restoreFocus = document.activeElement;
        dock.style.visibility = 'hidden';
    });

    dialog.addEventListener('shown.bs.modal', () => {
        dialog.querySelector('.modal-footer [data-bs-dismiss]').focus();
        visibleTimers(performance.now() + clockOffset).forEach(notice => onceFor(notice, 'popup', () => {}));
        if (!canAnimate()) return;

        dialog.querySelector('.modal-content').animate([{ opacity: 0, transform: 'scale(.96)' }, { opacity: 1, transform: 'none' }],
            { duration: 200, easing: easeOut });
    });

    dialog.addEventListener('hide.bs.modal', () => {
        dock.style.visibility = '';
        if (!canAnimate()) return;

        const targets = new Map([...dock.children].map(row => [row.dataset.id, row.querySelector('[data-opname-clock]')]));
        for (const row of list.children) {
            const target = targets.get(row.dataset.id);
            if (!target) continue;

            const source = row.querySelector('[data-opname-clock]');
            const from = source.getBoundingClientRect();
            const to = target.getBoundingClientRect();
            const flight = source.cloneNode(true);
            flight.classList.add('opname-countdown-flight');
            flight.setAttribute('aria-hidden', 'true');
            Object.assign(flight.style, { left: `${from.left}px`, top: `${from.top}px`, fontSize: getComputedStyle(source).fontSize });
            document.body.append(flight);
            const move = `translate(${to.left - from.left}px, ${to.top - from.top}px) scale(${to.height / from.height})`;
            const animation = flight.animate([{ transform: 'none' }, { transform: move }],
                { duration: 250, easing: easeMove });
            animation.finished.then(() => flight.remove(), () => flight.remove());
            target.animate([{ opacity: 0 }, { opacity: 0 }], { duration: 250 });
        }
    });

    dialog.addEventListener('hidden.bs.modal', () => {
        const focus = restoreFocus instanceof HTMLElement && restoreFocus !== document.body && restoreFocus.getClientRects().length
            ? restoreFocus : dock.querySelector('button');
        focus?.focus({ preventScroll: true });
    });

    announceDialog?.addEventListener('shown.bs.modal', () => announceDialog.querySelector('input[name="delay_minutes"]').focus());
    if (resumeForm) {
        startFromNotice.setAttribute('form', resumeForm.id);
        startFromNotice.textContent = 'Lanjutkan sekarang';
    }
    document.addEventListener('visibilitychange', refresh);
    window.addEventListener('focus', refresh);
    setInterval(render, 250);
    setInterval(refresh, 4000);
    refresh();
})();
