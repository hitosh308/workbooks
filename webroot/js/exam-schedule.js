(() => {
    'use strict';

    const day = 86400000;
    const jstOffset = 32400000;
    // Anchor elapsed time to the HTML response so loading this script does not delay the clock.
    const receivedAt = performance.getEntriesByType('navigation')[0]?.responseStart || performance.now();
    for (const panel of document.querySelectorAll('[data-exam-schedule]')) {
        const lead = panel.querySelector('[data-schedule-lead]');
        const empty = panel.querySelector('[data-schedule-empty]');
        const more = panel.querySelector('[data-schedule-more]');
        const asOf = Number(panel.dataset.scheduleAsOf);
        if (!more || !Number.isFinite(asOf)) continue;

        const list = more.querySelector('.catalog-occurrences');
        const rounds = Array.from(panel.querySelectorAll('[data-occurrence]'), element => ({
            element,
            ...JSON.parse(element.dataset.occurrence),
        }));
        let timer;

        const rank = (round, now) => {
            if (round.kind === 'FIXED') return now >= round.start ? 0 : 1;
            if (round.kind === 'CBT') return round.start === null || now >= round.start ? 2 : 4;
            return 3;
        };
        const reception = (round, now) => {
            if (round.rolling) return '随時受付';
            if (round.deadline !== null && now >= round.deadline) return '受付終了';
            if (round.opens !== null && now < round.opens) return '受付前';
            return round.opens !== null && round.deadline !== null ? '受付中' : '受付期間未確認';
        };
        const put = (parent, children) => {
            for (const [index, child] of children.entries()) {
                if (parent.children[index] !== child) parent.insertBefore(child, parent.children[index] ?? null);
            }
        };
        function refresh() {
            clearTimeout(timer);
            const now = asOf + (performance.now() - receivedAt);
            const upcoming = rounds.filter(round => round.end === null || now < round.end);
            upcoming.sort((a, b) => rank(a, now) - rank(b, now));
            const primary = upcoming.length && rank(upcoming[0], now) < 4 ? upcoming.shift() : null;

            for (const round of rounds) {
                if (round.end !== null && now >= round.end) round.element.remove();
            }
            put(lead, primary ? [primary.element] : []);
            put(list, upcoming.map(round => round.element));
            empty.hidden = primary !== null;
            more.hidden = upcoming.length === 0;

            let next = now + 2147483647;
            for (const round of [...(primary ? [primary] : []), ...upcoming]) {
                for (const boundary of [round.start, round.end, round.opens, round.deadline]) {
                    if (boundary !== null && now < boundary) next = Math.min(next, boundary);
                }
                const status = round.element.querySelector('[data-reception]');
                if (!status) continue;
                const state = reception(round, now);
                if (status.textContent !== state) status.textContent = state;
                const countdown = round.element.querySelector('[data-countdown]');
                countdown.hidden = state !== '受付中';
                if (countdown.hidden) continue;

                let value;
                if (round.dateOnly) {
                    const today = Math.floor((now + jstOffset) / day);
                    const deadlineDay = Math.floor((round.deadline + jstOffset) / day) - 1;
                    value = deadlineDay === today ? '締切当日' : `あと${deadlineDay - today}日`;
                    next = Math.min(next, (today + 1) * day - jstOffset);
                } else {
                    const minutes = Math.ceil((round.deadline - now) / 60000);
                    value = `あと${Math.floor(minutes / 1440)}日${Math.floor(minutes % 1440 / 60)}時間${minutes % 60}分`;
                    next = Math.min(next, round.deadline - (minutes - 1) * 60000);
                }
                if (countdown.textContent !== value) countdown.textContent = value;
            }
            timer = window.setTimeout(refresh, Math.max(1, Math.ceil(next - now)));
        }

        refresh();
        window.addEventListener('pageshow', refresh);
        document.addEventListener('visibilitychange', () => {
            if (!document.hidden) refresh();
        });
    }
})();
