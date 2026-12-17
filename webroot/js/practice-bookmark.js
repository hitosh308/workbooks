(() => {
    'use strict';

    if (!window.fetch || !window.AbortController) {
        return;
    }

    async function bookmarkRequest(form, url, method, {body, context, html = false} = {}) {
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
                    'X-Actor-Context': form.elements.actor.value,
                    'X-CSRF-Token': form.elements._csrfToken.value,
                    Accept: html ? 'text/html' : 'application/json',
                    ...(body ? { 'Content-Type': 'application/json' } : {}),
                    ...(context ? { 'X-Operation-Context': context } : {}),
                },
                body: body ? JSON.stringify(body) : undefined,
            });
            if (html) {
                return { response, html: response.ok ? await response.text() : '' };
            }
            const json = response.headers.get('Content-Type')?.includes('application/json')
                ? await response.json() : null;
            return { response, json };
        } finally {
            clearTimeout(timeout);
        }
    }

    async function sendBookmark(form, intent) {
        try {
            return await bookmarkRequest(form, form.dataset.bookmarkUrl, intent.desired ? 'PUT' : 'DELETE', {
                body: { operation_id: intent.proof.operation_id },
                context: intent.proof.operation_context,
            });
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

    function bindExerciseBookmark(form) {
        const button = form.querySelector('button');
        const label = form.querySelector('[data-bookmark-label]');
        const tooltip = form.querySelector('[role="tooltip"]');
        const error = document.getElementById('practice-bookmark-error');
        const retryMessage = 'ブックマークを更新できませんでした。もう一度お試しください。';
        const statusMessage = 'ブックマークの状態を確認できませんでした。ボタンを押して再確認してください。';
        const pendingMessage = 'ブックマーク操作の結果を確認できませんでした。ボタンを押して同じ操作を再試行してください。';
        const reviewUrl = form.dataset.reviewUrl;
        const request = (url, method, body) => bookmarkRequest(form, url, method, {body, html: url === reviewUrl});
        let busy = false;
        let pending = null;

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

        async function recover() {
            const intent = pending;
            if (intent.needsReplay) {
                // A GET may finish before the original write. Replay the exact signed intent before resolving it.
                const result = await sendBookmark(form, intent);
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
            const result = await sendBookmark(form, pending);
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
    }

    function bindMypageBookmarks(list) {
        const feedback = list.querySelector('[data-bookmark-status]');
        const retry = list.querySelector('[data-bookmark-retry]');
        const bottomNav = document.querySelector('.ui-bottom-nav');
        let expanded = null;
        let pending = null;
        let busy = false;

        function closeConfirmation(restoreFocus = false) {
            if (expanded) {
                expanded.open = false;
                if (restoreFocus) {
                    expanded.querySelector('summary').focus();
                }
                expanded = null;
            }
        }

        function positionConfirmation() {
            if (!expanded) {
                return;
            }
            const popup = expanded.querySelector('form');
            if (getComputedStyle(popup).position === 'fixed') {
                popup.style.removeProperty('max-height');
                popup.classList.remove('my-learning-bookmark-confirm-above');
                return;
            }
            const trigger = expanded.getBoundingClientRect();
            const nav = bottomNav?.getBoundingClientRect();
            const bottom = nav?.height ? Math.min(window.innerHeight, nav.top) : window.innerHeight;
            const below = bottom - trigger.bottom;
            const above = below < popup.scrollHeight + 12 && trigger.top > below;
            popup.classList.toggle('my-learning-bookmark-confirm-above', above);
            popup.style.maxHeight = Math.max(48, (above ? trigger.top : below) - 12) + 'px';
        }

        async function refresh(form, index) {
            const { response, html } = await bookmarkRequest(form, list.dataset.mypageBookmarks, 'GET', { html: true });
            if (!response.ok) {
                throw new Error();
            }
            const page = new DOMParser().parseFromString(html, 'text/html');
            const refreshed = page.querySelector('[data-mypage-bookmarks]');
            const content = refreshed?.querySelector('[data-bookmark-content]');
            const tabs = page.querySelector('[data-mypage-tabs]');
            if (!content || !tabs) {
                throw new Error();
            }

            list.querySelector('[data-bookmark-content]').replaceWith(content);
            document.querySelector('[data-mypage-tabs]').replaceWith(tabs);
            const retention = page.querySelector('[data-mypage-guest-retention]');
            if (retention) {
                document.querySelector('[data-mypage-guest-retention]')?.replaceWith(retention);
            }
            list.dataset.mypageBookmarks = refreshed.dataset.mypageBookmarks;
            history.replaceState(history.state, '', list.dataset.mypageBookmarks + window.location.hash);
            const triggers = content.querySelectorAll('.my-learning-bookmark-remove summary');
            (triggers[Math.min(index, triggers.length - 1)] || list.querySelector('h2')).focus();
        }

        async function remove(replaying = false) {
            busy = true;
            retry.hidden = true;
            feedback.textContent = 'ブックマークを確認しています。';
            list.setAttribute('aria-busy', 'true');
            const intent = pending;
            const { form, proof, index } = intent;
            try {
                if (intent.needsReplay) {
                    let result = await sendBookmark(form, intent);
                    const status = result?.response.status;
                    const rejected = status >= 400 && status < 500 && status !== 408 && result.json?.error;
                    if (!replaying && rejected && status !== 409) {
                        feedback.textContent = result.json.error.message || 'ブックマークを解除できませんでした。';
                        pending = null;
                        form.closest('details').querySelector('summary').focus();
                        return;
                    }
                    if (!replaying && !accepted(result, proof) && !rejected) {
                        // A lost response can follow a committed write. Replay the same signed operation.
                        result = await sendBookmark(form, intent);
                    }
                    intent.saved = accepted(result, proof);
                    intent.needsReplay = !intent.saved && !replayRejected(result) && !(rejected && status === 409);
                    intent.message = result?.json?.error?.message;
                }
                if (intent.needsReplay) {
                    feedback.textContent = '解除の結果を確認できませんでした。同じ操作を再試行してください。';
                    retry.hidden = false;
                    retry.focus();
                    return;
                }
                await refresh(form, index);
                feedback.textContent = intent.saved ? 'ブックマークを解除しました。'
                    : intent.message || '最新のブックマーク一覧を表示しました。';
                pending = null;
            } catch {
                feedback.textContent = 'ブックマーク一覧を更新できませんでした。再試行してください。';
                retry.hidden = false;
                retry.focus();
            } finally {
                busy = false;
                list.removeAttribute('aria-busy');
            }
        }

        list.addEventListener('click', (event) => {
            if (event.target.closest('[data-bookmark-cancel]')) {
                event.preventDefault();
                closeConfirmation(true);
                return;
            }
            const trigger = event.target.closest('.my-learning-bookmark-remove summary');
            if (!trigger) {
                return;
            }
            event.preventDefault();
            if (busy || pending) {
                return;
            }
            const details = trigger.closest('details');
            const opening = expanded !== details;
            closeConfirmation();
            if (opening) {
                expanded = details;
                expanded.open = true;
                positionConfirmation();
                expanded.querySelector('[data-bookmark-cancel]').focus({ preventScroll: true });
            }
        });

        list.addEventListener('submit', (event) => {
            const form = event.target;
            if (!form.matches('form[data-bookmark-url]') || !form.elements.operation_context?.value) {
                return;
            }
            event.preventDefault();
            if (busy || pending) {
                return;
            }
            const row = form.closest('tr');
            pending = {
                form, index: row.sectionRowIndex, desired: false, needsReplay: true,
                proof: {
                    operation_id: form.elements.operation_id.value,
                    operation_context: form.elements.operation_context.value,
                },
            };
            closeConfirmation(true);
            void remove();
        });

        retry.addEventListener('click', () => {
            if (pending && !busy) {
                void remove(true);
            }
        });
        document.addEventListener('click', (event) => {
            if (expanded && !expanded.contains(event.target)) {
                closeConfirmation();
            }
        });
        window.addEventListener('resize', positionConfirmation);
        window.addEventListener('scroll', positionConfirmation, { passive: true });
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && expanded) {
                event.preventDefault();
                closeConfirmation(true);
            }
        });
    }

    const exercise = document.querySelector('[data-practice-bookmark]');
    if (exercise) {
        bindExerciseBookmark(exercise);
    }
    const list = document.querySelector('[data-mypage-bookmarks]');
    if (list) {
        bindMypageBookmarks(list);
    }
})();
