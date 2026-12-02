(() => {
    const form = document.getElementById('analytics-consent');
    const controls = form.querySelector('fieldset');
    const current = document.getElementById('analytics-current');
    const result = document.getElementById('analytics-result');
    let attempt;

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        const data = new FormData(form);
        const enabled = data.get('analytics_enabled') === '1';
        if (attempt?.analytics_enabled !== enabled) {
            attempt = {operation_id: crypto.randomUUID(), analytics_enabled: enabled};
        }

        controls.disabled = true;
        result.textContent = '保存しています。';
        try {
            const response = await fetch(form.action, {
                method: 'PUT',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Actor-Context': form.dataset.actor,
                    'X-CSRF-Token': data.get('_csrfToken'),
                },
                body: JSON.stringify(attempt),
            });
            if (!response.ok) {
                throw new Error('Consent update rejected');
            }
            const {data: receipt} = await response.json();
            if (receipt.operation_id !== attempt.operation_id || receipt.saved !== true) {
                throw new Error('Invalid consent response');
            }
            current.textContent = enabled ? '同意する' : '同意しない';
            result.textContent = '解析設定を保存しました。';
            attempt = undefined;
        } catch {
            result.textContent = '解析設定を保存できませんでした。画面を開き直すか、もう一度お試しください。';
        } finally {
            controls.disabled = false;
        }
    });
    controls.disabled = false;
})();
