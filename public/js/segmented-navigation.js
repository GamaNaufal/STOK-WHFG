// Native links keep server authorization, forms, history and per-page scripts intact.
// Loaded in the head so pagereveal can run before the first rendered frame.
(() => {
    const nav = () => document.querySelector('[data-view-switch]');
    const reduce = window.matchMedia('(prefers-reduced-motion: reduce)');
    let keyboard = false;
    const reset = () => {
        const control = nav();
        if (!control) return;
        control.dataset.motion = 'false';
        delete control.dataset.pendingView;
        control.removeAttribute('aria-busy');
        keyboard = false;
    };
    const isViewChange = (from, to) => {
        const control = nav();
        if (!control || !from || !to) return false;
        const base = new URL(control.querySelector('[data-view-link="start"]').href);
        const alternate = new URL(control.querySelector('[data-view-link="end"]').href);
        const key = control.dataset.viewParam;
        const alternateValue = alternate.searchParams.get(key);
        const previous = new URL(from), next = new URL(to);
        const matchesPage = url => url.origin === base.origin && url.pathname === base.pathname;
        const isAlternate = url => url.searchParams.get(key) === alternateValue;
        return matchesPage(previous) && matchesPage(next) && isAlternate(previous) !== isAlternate(next);
    };
    document.addEventListener('click', event => {
        const link = event.target.closest?.('[data-view-link]');
        if (!link || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey
            || event.shiftKey || event.altKey || link.hasAttribute('download') || link.target && link.target !== '_self') return;
        const control = link.closest('[data-view-switch]');
        if (!control) return;
        const target = link.dataset.viewLink;
        if (target === control.dataset.viewSwitch && !control.dataset.pendingView) {
            if (control.hasAttribute('data-stay-on-current-view')) event.preventDefault();
            return;
        }
        keyboard = event.detail === 0;
        control.dataset.motion = String(!keyboard && !reduce.matches);
        control.dataset.pendingView = target;
        control.setAttribute('aria-busy', 'true');
        // No timer or interception: navigation starts in this same click.
    });
    document.addEventListener('keydown', event => {
        keyboard = true;
        const control = nav();
        if (control) {
            control.dataset.motion = 'false';
            if (event.key === 'Escape') {
                delete control.dataset.pendingView;
                control.removeAttribute('aria-busy');
            }
        }
    }, true);
    window.addEventListener('pageswap', event => {
        if (event.viewTransition && (keyboard || reduce.matches
            || !isViewChange(location.href, event.activation?.entry?.url))) event.viewTransition.skipTransition();
    });
    window.addEventListener('pagereveal', event => {
        reset();
        if (event.viewTransition && (reduce.matches
            || !isViewChange(window.navigation?.activation?.from?.url, location.href))) event.viewTransition.skipTransition();
    });
    reduce.addEventListener('change', () => {
        if (reduce.matches && nav()) nav().dataset.motion = 'false';
    });
    window.addEventListener('pageshow', reset);
    window.navigation?.addEventListener('navigateerror', reset);
})();
