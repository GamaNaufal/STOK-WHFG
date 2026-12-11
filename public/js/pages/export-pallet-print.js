(() => {
    function fitPallets() {
        document.querySelectorAll('.pallet-label-page').forEach((page) => {
            const content = page.querySelector('.pallet-label-content');
            content.style.zoom = '';
            content.style.width = '';
            content.style.minHeight = '';
            page.classList.remove('pallet-label-compact');
            const style = getComputedStyle(page);
            const available = page.clientHeight - parseFloat(style.paddingTop) - parseFloat(style.paddingBottom);
            page.classList.toggle('pallet-label-compact', content.scrollHeight > available + 1);
            let scale = 1;
            for (let attempt = 0; attempt < 3; attempt++) {
                const height = content.getBoundingClientRect().height;
                if (height <= available + 1) break;
                scale *= available / height;
                content.style.zoom = scale;
                content.style.width = `${190 / scale}mm`;
                content.style.minHeight = `${275 / scale}mm`;
            }
        });
    }

    window.addEventListener('beforeprint', fitPallets);
    window.addEventListener('resize', fitPallets);
    document.fonts.ready.then(fitPallets);
    fitPallets();
})();
