(() => {
    'use strict';

    // Match the trimming used by the server when interpreting text input.
    const trimInput = value => value.replace(/^[\t\n\r\v\0 ]+|[\t\n\r\v\0 ]+$/g, '');
    const matches = (values, expected) => {
        if (expected === true) return values.length > 0;
        if (expected === false) return values.length === 0;
        if (expected.not !== undefined) return values.some(value => value !== expected.not);
        if (expected.lacks !== undefined) return values.some(value => !value.includes(expected.lacks));
        return values.includes(expected);
    };

    for (const form of document.forms) {
        const badges = Array.from(form.querySelectorAll('[data-required-when]'), badge => ({
            badge,
            control: (badge.closest('label') ?? badge.previousElementSibling)?.control,
            when: JSON.parse(badge.dataset.requiredWhen),
        }));
        if (!badges.length) continue;

        const fields = new Map();
        for (const field of form.elements) {
            if (!field.name || field.type === 'hidden') continue;
            if (!fields.has(field.name)) fields.set(field.name, []);
            fields.get(field.name).push(field);
        }
        const refresh = () => {
            const values = new Map();
            for (const {badge, control, when} of badges) {
                const active = when.some(rule => Object.entries(rule).every(([name, expected]) => {
                    if (!values.has(name)) {
                        values.set(name, (fields.get(name) ?? [])
                            .filter(field => !field.disabled && (!['checkbox', 'radio'].includes(field.type) || field.checked))
                            .map(field => trimInput(field.value)).filter(value => value !== ''));
                    }
                    return matches(values.get(name), expected);
                }));
                badge.hidden = !active;
                if (control && !control.required) {
                    if (active) control.setAttribute('aria-required', 'true');
                    else control.removeAttribute('aria-required');
                }
            }
        };
        form.addEventListener('input', refresh);
        form.addEventListener('change', refresh);
        form.addEventListener('reset', () => requestAnimationFrame(refresh));
        window.addEventListener('pageshow', refresh);
        refresh();
    }
})();
