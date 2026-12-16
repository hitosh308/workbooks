(() => {
    const drawer = document.querySelector('.catalog-search-drawer');
    const panel = document.querySelector('[data-search-panel]');
    const trigger = document.querySelector('[data-search-open]');
    const closeButton = panel.querySelector('[data-search-close]');
    const panelPosition = document.createComment('catalog search panel');
    const desktop = matchMedia('(min-width: 768px)');

    panel.querySelectorAll('.catalog-search-choices').forEach((choices) => {
        choices.addEventListener('change', () => {
            const count = choices.querySelectorAll('input:checked').length;
            choices.querySelector('[data-search-count]').textContent = count ? `${count}件選択中` : 'すべて';
        });
    });

    if (typeof drawer.showModal !== 'function') {
        return;
    }
    panel.before(panelPosition);

    function updateLayout() {
        const focused = document.activeElement;
        if (!desktop.matches) {
            drawer.append(panel);
            trigger.hidden = false;
            closeButton.hidden = false;
            if (panel.contains(focused)) {
                trigger.focus({preventScroll: true});
            }
        } else {
            drawer.removeAttribute('data-open');
            if (drawer.open) {
                drawer.close();
            }
            panelPosition.after(panel);
            trigger.hidden = true;
            closeButton.hidden = true;
            if (focused === trigger || focused === closeButton) {
                panel.querySelector('input').focus({preventScroll: true});
            } else if (panel.contains(focused)) {
                focused.focus({preventScroll: true});
            }
        }
    }

    trigger.addEventListener('click', () => {
        if (drawer.open || desktop.matches) {
            return;
        }
        drawer.showModal();
        drawer.scrollTop = 0;
        closeButton.focus({preventScroll: true});
        // Render the off-screen position before starting the transition.
        drawer.getBoundingClientRect();
        drawer.setAttribute('data-open', '');
    });

    async function closeDrawer() {
        if (!drawer.hasAttribute('data-open')) {
            return;
        }
        drawer.removeAttribute('data-open');
        // Keep the top layer and scroll lock active until the exit finishes.
        drawer.getBoundingClientRect();
        await Promise.allSettled(drawer.getAnimations().map((animation) => animation.finished));
        if (drawer.open && !drawer.hasAttribute('data-open')) {
            drawer.close();
            trigger.focus({preventScroll: true});
        }
    }

    closeButton.addEventListener('click', closeDrawer);
    drawer.addEventListener('cancel', (event) => {
        event.preventDefault();
        closeDrawer();
    });
    drawer.addEventListener('keydown', (event) => {
        if (event.key !== 'Tab') {
            return;
        }
        const controls = [...panel.querySelectorAll('button, input, a[href], summary')].filter((control) =>
            control.getClientRects().length && !control.disabled &&
            (control.tagName === 'SUMMARY' || !control.closest('details:not([open])')),
        );
        const first = controls[0];
        const last = controls.at(-1);
        if (document.activeElement === (event.shiftKey ? first : last)) {
            event.preventDefault();
            (event.shiftKey ? last : first).focus();
        }
    });
    let backdropPress = false;
    drawer.addEventListener('pointerdown', (event) => {
        backdropPress = event.target === drawer;
    });
    drawer.addEventListener('click', (event) => {
        if (backdropPress && event.target === drawer) {
            closeDrawer();
        }
        backdropPress = false;
    });
    desktop.addEventListener('change', updateLayout);
    updateLayout();
})();
