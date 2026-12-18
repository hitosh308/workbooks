(() => {
    const form = document.getElementById('catalog-receipt-approval');
    if (!form) return;

    const rows = [...form.querySelectorAll('[data-approval-select]')].map(select => {
        const item = select.closest('[data-approval-item]');
        return {
            select,
            details: item.querySelector('[data-approval-details]'),
            confirmations: item.querySelectorAll('[data-approval-confirmation]'),
        };
    });
    const all = form.querySelector('[data-approval-all]');
    const none = form.querySelector('[data-approval-none]');
    const expand = form.querySelector('[data-approval-expand]');
    const count = form.querySelector('[data-approval-count]');
    const actions = form.querySelector('[data-approval-actions]');
    const jump = form.querySelector('[data-approval-jump]');
    const impact = form.elements.impact_confirmed;
    const approve = form.querySelector('[data-admin-reauth]');

    function update() {
        let selected = 0;
        rows.forEach(({ select, confirmations }) => {
            if (select.checked) selected += 1;
            confirmations.forEach(confirmation => {
                if (!select.checked) confirmation.checked = false;
                confirmation.disabled = !select.checked;
            });
        });
        count.textContent = `${selected}件選択中`;
        approve.textContent = `選択した${selected}件を一括承認`;
        actions.hidden = jump.hidden = selected === 0;
        impact.disabled = selected === 0;
        all.disabled = selected === rows.length;
        none.disabled = expand.disabled = selected === 0;
    }

    function setSelection(checked) {
        rows.forEach(({ select }) => { select.checked = checked; });
        impact.checked = false;
        update();
    }

    rows.forEach(({ select }) => {
        select.disabled = false;
        select.addEventListener('change', () => {
            impact.checked = false;
            update();
        });
    });
    all.addEventListener('click', () => setSelection(true));
    none.addEventListener('click', () => setSelection(false));
    expand.addEventListener('click', () => {
        rows.forEach(({ details, select }) => { details.open = select.checked; });
    });
    form.addEventListener('invalid', event => {
        const details = event.target.closest('[data-approval-details]');
        if (details) details.open = true;
    }, true);
    window.addEventListener('pageshow', update);
    update();
})();
