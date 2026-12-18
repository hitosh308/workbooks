(() => {
    const dialog = document.getElementById('admin-reauth');
    if (!dialog || typeof dialog.showModal !== 'function') return;

    const title = dialog.querySelector('h2');
    const action = dialog.querySelector('[data-reauth-action]');
    const summary = dialog.querySelector('[data-reauth-summary]');
    const details = dialog.querySelector('[data-reauth-details]');
    const reason = dialog.querySelector('[data-reauth-reason]');
    const password = dialog.querySelector('[name="current"]');
    const confirm = dialog.querySelector('[data-reauth-submit]');
    const cancel = dialog.querySelector('[data-reauth-cancel]');
    const triggers = document.querySelectorAll('[data-admin-reauth]');
    const protectedForms = new Set();
    const submitAttributes = ['name', 'value', 'formaction'];
    let active = null;
    let submitting = false;
    let sequence = 0;

    function reset() {
        password.value = '';
        password.disabled = true;
        password.removeAttribute('form');
        confirm.disabled = true;
        confirm.removeAttribute('form');
        submitAttributes.forEach(attribute => confirm.removeAttribute(attribute));
        reason.replaceChildren();
        details.replaceChildren();
        cancel.disabled = false;
        active = null;
        submitting = false;
    }

    function dismiss() {
        if (submitting) return;
        const trigger = active?.trigger;
        reset();
        dialog.close();
        trigger?.focus();
    }

    function fieldText(form, name) {
        if (!name) return '';
        const field = form.elements.namedItem(name);
        return field instanceof HTMLSelectElement
            ? field.selectedOptions[0]?.textContent.trim()
            : field?.value.trim();
    }

    function open(trigger) {
        if (active || dialog.open) return;
        const form = trigger.form;
        if (!form.reportValidity()) return;

        const selected = [...form.querySelectorAll('[data-reauth-item]:checked')];
        if (form.querySelector('[data-reauth-item]') && !selected.length) {
            const first = form.querySelector('[data-reauth-item]');
            first.setCustomValidity('操作対象を1件以上選択してください。');
            first.reportValidity();
            first.setCustomValidity('');
            return;
        }
        if (!form.dispatchEvent(new CustomEvent('admin-reauth:prepare', { cancelable: true, detail: details }))) {
            details.replaceChildren();
            return;
        }

        const label = trigger.textContent.trim();
        const operation = fieldText(form, trigger.dataset.reauthActionField) || trigger.dataset.reauthAction || label;
        const targets = [trigger.dataset.reauthTarget, fieldText(form, trigger.dataset.reauthTargetField),
            ...selected.map(item => item.dataset.reauthItem)].filter(Boolean);
        action.textContent = operation;
        summary.textContent = targets.join(' ／ ');
        const template = form.querySelector('template[data-reauth-reason]');
        if (template) reason.replaceChildren(template.content.cloneNode(true));
        reason.hidden = !template;

        // Read the attribute directly because some forms have a control named "id".
        let formId = form.getAttribute('id');
        if (!formId) {
            do {
                sequence += 1;
                formId = 'admin-reauth-form-' + sequence;
            } while (document.getElementById(formId));
            form.setAttribute('id', formId);
        }
        // Keep the browser's native validation and POST on the original form.
        dialog.querySelectorAll('input, select, textarea').forEach(field => field.setAttribute('form', formId));
        confirm.setAttribute('form', formId);
        submitAttributes.forEach(attribute => {
            if (trigger.hasAttribute(attribute)) confirm.setAttribute(attribute, trigger.getAttribute(attribute));
        });
        confirm.textContent = trigger.dataset.reauthConfirm || fieldText(form, trigger.dataset.reauthActionField) || label;
        const dangerous = trigger.matches('.btn-danger, .btn-outline-danger');
        confirm.classList.toggle('btn-danger', dangerous);
        confirm.classList.toggle('btn-primary', !dangerous);
        password.value = '';
        password.disabled = false;
        confirm.disabled = false;
        active = { form, trigger };
        dialog.showModal();
        (details.children.length ? title : reason.querySelector('input, select, textarea') || password).focus();
    }

    cancel.addEventListener('click', dismiss);
    dialog.addEventListener('cancel', event => {
        event.preventDefault();
        dismiss();
    });
    dialog.addEventListener('close', () => {
        if (!dialog.open) reset();
    });

    document.addEventListener('submit', event => {
        const form = event.target;
        if (!protectedForms.has(form)) return;
        if (submitting || (!event.submitter || (dialog.open && event.submitter !== confirm))) {
            event.preventDefault();
            return;
        }
        if (event.submitter !== confirm) return;
        if (active?.form !== form || !dialog.open) {
            event.preventDefault();
            return;
        }
        if (event.defaultPrevented) return;

        submitting = true;
        form.addEventListener('formdata', () => {
            password.value = '';
            confirm.disabled = true;
            cancel.disabled = true;
        }, { once: true });
    });

    window.addEventListener('pagehide', () => {
        reset();
        if (dialog.open) dialog.close();
    });

    triggers.forEach(trigger => {
        if (!trigger.form) return;
        protectedForms.add(trigger.form);
        trigger.addEventListener('click', () => open(trigger));
        trigger.disabled = false;
    });
})();
