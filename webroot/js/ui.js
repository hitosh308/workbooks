'use strict';

document.querySelectorAll('select[data-submit-on-change]').forEach((select) => {
    const form = select.form;
    select.addEventListener('change', () => form.requestSubmit());
    form.querySelector('button[type="submit"]').hidden = true;
});

document.querySelectorAll('img[data-image-fallback]').forEach((image) => {
    const fallback = () => {
        image.alt = '';
        image.src = image.dataset.imageFallback;
    };
    if (image.complete && image.naturalWidth === 0) {
        fallback();
    } else {
        image.addEventListener('error', fallback, {once: true});
    }
});

document.querySelectorAll('button[data-dialog]').forEach((trigger) => {
    const dialog = document.getElementById(trigger.dataset.dialog);
    if (!(dialog instanceof HTMLDialogElement) || typeof dialog.showModal !== 'function') {
        return;
    }

    trigger.hidden = false;
    trigger.addEventListener('click', () => dialog.showModal());
    dialog.addEventListener('close', () => trigger.focus());
});

document.querySelectorAll('select[name="fields[material_type]"]').forEach((select) => {
    const groups = select.form.querySelectorAll('[data-material-types]');
    const sync = () => groups.forEach((group) => {
        const hasValues = group.matches('details')
            ? group.querySelector('input[type="checkbox"]').checked
            : Array.from(group.querySelectorAll('input')).some((input) => input.value !== '');
        const hidden = select.value !== '' && !group.dataset.materialTypes.split(' ').includes(select.value) && !hasValues;
        group.classList.toggle('d-none', hidden);
    });
    select.form.addEventListener('change', sync);
    sync();
});
