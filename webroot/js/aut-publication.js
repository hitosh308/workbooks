(() => {
    const section = document.getElementById('aut-publication');
    if (!section) return;

    section.querySelectorAll('[data-aut-detail]').forEach(button => {
        const detail = document.getElementById(button.getAttribute('aria-controls'));
        button.addEventListener('click', () => {
            detail.hidden = !detail.hidden;
            button.setAttribute('aria-expanded', String(!detail.hidden));
            button.textContent = detail.hidden ? '詳細' : '閉じる';
        });
    });

    const storageKey = 'admin.aut-publication.selection';
    const scope = section.dataset.autScope;

    function save(claims) {
        try {
            sessionStorage.setItem(storageKey, JSON.stringify({ scope, claims }));
        } catch {
            // Selection is still available on the current page.
        }
    }

    function restore() {
        try {
            const previous = JSON.parse(sessionStorage.getItem(storageKey));
            return previous?.scope === scope && Array.isArray(previous.claims) ? previous.claims : [];
        } catch {
            return [];
        }
    }

    const receiptForm = section.querySelector('#aut-receipt-form');
    receiptForm?.addEventListener('submit', () => {
        if (receiptForm.elements.aut_result.value !== scope.split(':')[0]) save([]);
    });
    section.querySelectorAll('[data-aut-switch]').forEach(link => {
        link.addEventListener('click', () => save([]));
    });

    const form = section.querySelector('#aut-approve-form');
    if (!form) {
        save([]);
        return;
    }

    const configuration = section.querySelector('[data-aut-candidates]');
    const { candidates, selected: posted, limit } = JSON.parse(configuration.content.textContent);
    const claims = Object.keys(candidates);
    const rows = Array.from(section.querySelectorAll('[data-aut-row]'));
    const controls = section.querySelector('[data-aut-controls]');
    const pageToggle = controls.querySelector('[data-aut-select-all] input');
    const allToggle = controls.querySelector('[data-aut-all]');
    const count = controls.querySelector('[data-aut-count]');
    const error = controls.querySelector('[data-aut-error]');
    const review = controls.querySelector('[data-aut-review]');
    const dialog = form.querySelector('dialog');
    const targets = dialog.querySelector('[data-aut-targets]');
    const replacements = dialog.querySelector('[data-aut-replacements]');
    const confirmCount = dialog.querySelector('[data-aut-confirm-count]');
    const password = form.elements.current;
    const submit = dialog.querySelector('[data-aut-submit]');
    const payload = form.querySelector('[data-aut-payload]');
    const initial = posted ?? restore();
    let selected = new Set(initial.filter(claim => Object.hasOwn(candidates, claim)));
    let submitting = false;

    function toggleState(toggle, checked, total) {
        toggle.disabled = total === 0;
        toggle.checked = total > 0 && checked === total;
        toggle.indeterminate = checked > 0 && checked < total;
    }

    function message(text) {
        error.textContent = text;
        error.hidden = !text;
    }

    function update() {
        let pageCount = 0;
        rows.forEach(row => {
            row.checked = selected.has(row.value);
            if (row.checked) pageCount += 1;
        });
        toggleState(pageToggle, pageCount, rows.length);
        toggleState(allToggle, selected.size, claims.length);
        count.textContent = `${selected.size}件選択中`;
        save([...selected]);
    }

    function changeSelection(items, checked) {
        for (const claim of items) {
            if (checked) selected.add(claim);
            else selected.delete(claim);
        }
        message('');
        update();
    }

    function requiredCheck(container, text) {
        const checkbox = document.createElement('input');
        checkbox.type = 'checkbox';
        checkbox.required = true;
        checkbox.className = 'form-check-input me-2';
        const label = document.createElement('label');
        label.className = 'd-block mb-2';
        label.append(checkbox, text);
        container.append(label);
        return checkbox;
    }

    function field(name, value) {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = name;
        input.value = value;
        payload.append(input);
    }

    function groupTargets() {
        const groups = new Map();
        for (const claim of selected) {
            const candidate = candidates[claim];
            if (!groups.has(candidate.target)) groups.set(candidate.target, { ...candidate, claims: [] });
            groups.get(candidate.target).claims.push(claim);
        }
        return groups.values();
    }

    let parentDecisions = [];
    let replacementDecisions = [];

    function showConfirmation() {
        if (selected.size === 0) {
            message('公開対象を1件以上選択してください。');
            return;
        }
        if (selected.size > limit) {
            message(`一度に公開できる上限は${limit}件です。選択を${limit}件以下にしてください。`);
            return;
        }

        message('');
        targets.replaceChildren();
        replacements.replaceChildren();
        confirmCount.textContent = `公開対象 ${selected.size}件`;
        parentDecisions = [];
        replacementDecisions = [];
        for (const group of groupTargets()) {
            const heading = document.createElement('p');
            heading.className = 'mb-1 fw-semibold text-break';
            heading.textContent = `${group.certification} / ${group.exam} · ${group.claims.length}件`;
            targets.append(heading);
            if (group.certDraft || group.examDraft) {
                const label = group.certDraft && group.examDraft ? '資格と試験版' : group.certDraft ? '資格' : '試験版';
                parentDecisions.push({
                    claims: group.claims,
                    control: requiredCheck(targets, `この${label}を初公開する（必須）`),
                });
            } else {
                const state = document.createElement('p');
                state.className = 'mb-2 text-body-secondary';
                state.textContent = '資格・試験版の初公開なし';
                targets.append(state);
            }
        }

        for (const claim of selected) {
            const replacement = candidates[claim].replacement;
            if (!replacement) continue;
            const heading = document.createElement('p');
            heading.className = 'mb-1 text-break';
            heading.textContent = `${replacement.body}（第${replacement.prior}版 → 第${replacement.version}版）`;
            const minor = replacement.change === 'MINOR';
            const type = document.createElement('p');
            type.className = 'mb-1 text-break';
            type.textContent = `${minor ? '軽微修正' : '採点影響修正'} · ${replacement.reason}`;
            replacements.append(heading, type);
            const control = requiredCheck(replacements, '表示の有効収録を置換する（必須）');
            let inherit = null;
            if (minor) {
                const label = document.createElement('label');
                label.className = 'mb-3 d-block';
                label.textContent = '学習履歴の継承（必須）';
                inherit = document.createElement('select');
                inherit.required = true;
                inherit.className = 'form-select';
                inherit.add(new Option('選択', ''));
                inherit.add(new Option('継承しない', '0'));
                inherit.add(new Option('継承する', '1'));
                label.append(inherit);
                replacements.append(label);
            }
            replacementDecisions.push({ version: claim.split(':')[0], control, inherit });
        }

        password.value = '';
        dialog.showModal();
    }

    rows.forEach(row => {
        row.disabled = false;
        row.addEventListener('change', () => changeSelection([row.value], row.checked));
    });
    pageToggle.addEventListener('change', () => changeSelection(rows.map(row => row.value), pageToggle.checked));
    allToggle.addEventListener('change', () => changeSelection(claims, allToggle.checked));
    review.addEventListener('click', showConfirmation);
    dialog.querySelector('[data-aut-cancel]').addEventListener('click', () => {
        password.value = '';
        dialog.close();
    });
    dialog.addEventListener('cancel', () => { password.value = ''; });

    form.addEventListener('submit', event => {
        if (submitting || !dialog.open || event.submitter !== submit || !form.reportValidity()) {
            event.preventDefault();
            return;
        }

        payload.replaceChildren();
        for (const claim of selected) field('selected[]', claim);
        for (const { claims: confirmed, control } of parentDecisions) {
            if (!control.checked) continue;
            for (const claim of confirmed) field(`parents[${claim.split(':')[0]}]`, '1');
        }
        for (const { version, control, inherit } of replacementDecisions) {
            if (control.checked) field(`replace[${version}]`, '1');
            field(`inherit[${version}]`, inherit?.value ?? '0');
        }
        submitting = true;
        submit.disabled = true;
    });

    window.addEventListener('pageshow', event => {
        password.value = '';
        if (!event.persisted) return;
        submitting = false;
        submit.disabled = false;
        if (dialog.open) dialog.close();
        selected = new Set(restore().filter(claim => Object.hasOwn(candidates, claim)));
        update();
    });

    controls.hidden = false;
    if (initial.length !== selected.size) message('状態が変わった問題の選択を解除しました。公開対象を確認してください。');
    update();
})();
