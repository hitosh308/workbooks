'use strict';

document.querySelectorAll('button[data-dialog]').forEach((trigger) => {
    const dialog = document.getElementById(trigger.dataset.dialog);
    if (!(dialog instanceof HTMLDialogElement) || typeof dialog.showModal !== 'function') {
        return;
    }

    trigger.hidden = false;
    trigger.addEventListener('click', () => dialog.showModal());
    dialog.addEventListener('close', () => trigger.focus());
});

document.querySelectorAll('select[name="affiliate_format"]').forEach((select) => {
    const fields = select.form.querySelectorAll('[data-affiliate-format]');
    const sync = () => {
        for (const field of fields) {
            const active = field.dataset.affiliateFormat === select.value;
            const input = field.querySelector('input, textarea');
            field.hidden = !active;
            input.disabled = !active;
            input.required = active;
        }
    };
    select.addEventListener('change', sync);
    sync();
});
