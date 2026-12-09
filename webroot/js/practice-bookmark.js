(() => {
    'use strict';

    const form = document.querySelector('[data-practice-bookmark]');
    if (!form || !window.fetch || !window.AbortController) {
        return;
    }

    const button = form.querySelector('button');
    const label = form.querySelector('[data-bookmark-label]');
    const tooltip = form.querySelector('[role="tooltip"]');
    const error = document.getElementById('practice-bookmark-error');
    const retryMessage = 'ブックマークを更新できませんでした。もう一度お試しください。';
    const statusMessage = 'ブックマークの状態を確認できませんでした。ボタンを押して再確認してください。';
    const headers = {
        Accept: 'application/json',
        'X-Actor-Context': form.elements.actor.value,
        'X-CSRF-Token': form.elements._csrfToken.value,
    };
    let busy = false;
    let pending = null;

    async function request(url, method, body, context) {
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 10000);
        try {
            const response = await fetch(url, {
                method,
                credentials: 'same-origin',
                cache: 'no-store',
                redirect: 'error',
                signal: controller.signal,
                headers: {
                    ...headers,
                    ...(body ? { 'Content-Type': 'application/json' } : {}),
                    ...(context ? { 'X-Operation-Context': context } : {}),
                },
                body: body ? JSON.stringify(body) : undefined,
            });
            const json = response.headers.get('Content-Type')?.includes('application/json')
                ? await response.json() : null;
            return { response, json };
        } finally {
            clearTimeout(timeout);
        }
    }

    function showBookmark(bookmarked) {
        button.setAttribute('aria-pressed', String(bookmarked));
        label.textContent = bookmarked ? '登録済み' : 'ブックマーク';
        tooltip.textContent = bookmarked ? 'ブックマークを解除する' : 'ブックマークに登録する';
    }

    async function reconcile() {
        const { response, json } = await request(form.dataset.itemUrl, 'GET');
        const item = json?.data?.item;
        if (!response.ok || item?.question_code !== form.dataset.practiceBookmark || typeof item.bookmarked !== 'boolean') {
            throw new Error(statusMessage);
        }
        showBookmark(item.bookmarked);
        error.textContent = item.bookmarked === pending.desired ? '' : pending.message;
        pending = null;
    }

    async function update() {
        const desired = button.getAttribute('aria-pressed') === 'false';
        const issued = await request(form.dataset.contextUrl, 'POST', {
            operation: desired ? 'register' : 'remove',
            target: { question_code: form.dataset.practiceBookmark },
        });
        const proof = issued.json?.data;
        if (!issued.response.ok || typeof proof?.operation_id !== 'string' || typeof proof.operation_context !== 'string') {
            error.textContent = issued.json?.error?.message || retryMessage;
            return;
        }

        // An interrupted write may already have committed. Re-read the item before offering a new write.
        pending = { desired, message: retryMessage };
        let result;
        try {
            result = await request(form.dataset.bookmarkUrl, desired ? 'PUT' : 'DELETE', {
                operation_id: proof.operation_id,
            }, proof.operation_context);
        } catch {
            await reconcile();
            return;
        }

        const { response, json } = result;
        if (response.ok && json?.data?.saved === true && json.data.operation_id === proof.operation_id) {
            pending = null;
            showBookmark(desired);
        } else if (response.status >= 400 && response.status < 500 && ![408, 409].includes(response.status)) {
            pending = null;
            error.textContent = json?.error?.message || retryMessage;
        } else {
            pending.message = json?.error?.message || retryMessage;
            await reconcile();
        }
    }

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (busy) {
            return;
        }
        busy = true;
        button.setAttribute('aria-disabled', 'true');
        form.setAttribute('aria-busy', 'true');
        error.textContent = '';
        try {
            if (pending) {
                await reconcile();
            } else {
                await update();
            }
        } catch {
            error.textContent = pending ? statusMessage : retryMessage;
            if (pending) {
                tooltip.textContent = 'ブックマークの状態を再確認する';
            }
        } finally {
            busy = false;
            button.removeAttribute('aria-disabled');
            form.removeAttribute('aria-busy');
        }
    });

    button.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            form.setAttribute('data-tooltip-dismissed', '');
        }
    });
    button.addEventListener('blur', () => form.removeAttribute('data-tooltip-dismissed'));
    form.addEventListener('pointerleave', () => form.removeAttribute('data-tooltip-dismissed'));
})();
