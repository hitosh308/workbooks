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
    const pendingMessage = 'ブックマーク操作の結果を確認できませんでした。ボタンを押して同じ操作を再試行してください。';
    const reviewUrl = form.dataset.reviewUrl;
    const headers = {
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
                    Accept: url === reviewUrl ? 'text/html' : 'application/json',
                    ...(body ? { 'Content-Type': 'application/json' } : {}),
                    ...(context ? { 'X-Operation-Context': context } : {}),
                },
                body: body ? JSON.stringify(body) : undefined,
            });
            if (url === reviewUrl) {
                return { response, html: response.ok ? await response.text() : '' };
            }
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
        const { response, json, html } = await request(reviewUrl || form.dataset.itemUrl, 'GET');
        if (!response.ok) {
            throw new Error(statusMessage);
        }
        let code = json?.data?.item?.question_code;
        let bookmarked = json?.data?.item?.bookmarked;
        if (reviewUrl) {
            // The item API still serves only the current position in ordinary practice.
            const page = new DOMParser().parseFromString(html, 'text/html');
            const reviewed = page.querySelector('[data-practice-bookmark]');
            const pressed = reviewed?.querySelector('button')?.getAttribute('aria-pressed');
            code = reviewed?.dataset.practiceBookmark;
            bookmarked = pressed === 'true' || pressed === 'false' ? pressed === 'true' : undefined;
        }
        if (code !== form.dataset.practiceBookmark || typeof bookmarked !== 'boolean') {
            throw new Error(statusMessage);
        }
        showBookmark(bookmarked);
        if (pending.needsReplay) {
            error.textContent = pending.message || pendingMessage;
            tooltip.textContent = '同じブックマーク操作を再試行する';
            return;
        }
        error.textContent = bookmarked === pending.desired ? '' : pending.message;
        pending = null;
    }

    async function sendBookmark(intent) {
        try {
            return await request(form.dataset.bookmarkUrl, intent.desired ? 'PUT' : 'DELETE', {
                operation_id: intent.proof.operation_id,
            }, intent.proof.operation_context);
        } catch {
            return null;
        }
    }

    function accepted(result, proof) {
        return result?.response.ok && result.json?.data?.saved === true
            && result.json.data.operation_id === proof.operation_id;
    }

    function replayRejected(result) {
        if (result?.response.status !== 409) {
            return false;
        }
        const { code, message } = result.json?.error ?? {};
        // The guest bookmark limit also returns REVISION_CONFLICT, but may change before a delayed write arrives.
        return code === 'DUPLICATE_CONFLICT' || (code === 'REVISION_CONFLICT' && [
            '別の操作でブックマークが更新されました。最新の状態を確認してください。',
            '操作文脈の有効期限が切れました。最新の状態を確認してください。',
            'この操作IDの有効期限が切れました。最新の状態を確認してください。',
            '同じ操作IDに異なる内容が指定されました。',
        ].includes(message));
    }

    async function recover() {
        const intent = pending;
        if (intent.needsReplay) {
            // A GET may finish before the original write. Replay the exact signed intent before resolving it.
            const result = await sendBookmark(intent);
            const saved = accepted(result, intent.proof);
            if (saved || replayRejected(result)) {
                intent.needsReplay = false;
            }
            intent.message = saved ? '' : result?.json?.error?.message || pendingMessage;
        }
        // A replay can refer to an older receipt or be rejected. Display the current state before a new write.
        await reconcile();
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

        pending = { desired, proof, needsReplay: true, message: '' };
        const result = await sendBookmark(pending);
        const status = result?.response.status;
        if (accepted(result, proof)) {
            pending = null;
            showBookmark(desired);
        } else if (status >= 400 && status < 500 && status !== 408 && result.json?.error) {
            const message = result.json.error.message || retryMessage;
            if (status === 409) {
                pending.needsReplay = false;
                pending.message = message;
                await reconcile();
            } else {
                pending = null;
                error.textContent = message;
            }
        } else {
            await recover();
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
                await recover();
            } else {
                await update();
            }
        } catch {
            error.textContent = pending ? (pending.needsReplay ? pendingMessage : statusMessage) : retryMessage;
            if (pending) {
                tooltip.textContent = pending.needsReplay ? '同じブックマーク操作を再試行する'
                    : 'ブックマークの状態を再確認する';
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
