(() => {
    const {screen, certification, edition, consented} = document.currentScript.dataset;
    const channel = typeof BroadcastChannel === 'function' ? new BroadcastChannel('cw-measurement') : null;
    let frame, generation, ready, pending = [];
    const signal = () => {
        const value = document.cookie.match(/(?:^|; )cw_measurement=([^;]*)/)?.[1];
        if (value === undefined && consented === '1') return '0000000000000000';
        return /^[a-f0-9]{16}$/.test(value || '') ? value : undefined;
    };
    const send = (name, fields = {}) => {
        if (!frame || !generation || generation !== signal()) return;
        const data = {...fields, name, screen};
        if (ready) frame.contentWindow.postMessage(data, '*');
        else pending.push(data);
    };
    const business = new Set(['practice_start', 'answer_submit', 'practice_complete', 'test_start',
        'test_submit', 'review_start', 'sign_up']);
    const drain = () => {
        if (!ready || !signal() || !navigator.locks) return;
        navigator.locks.request('cw-consume-events', () => {
            for (const item of document.cookie.split('; ')) {
                const match = /^(cw_event_[a-f0-9]{16})=([a-f0-9]{16})\.([a-z_.]+)$/.exec(item);
                if (!match) continue;
                document.cookie = match[1] + '=; Max-Age=0; Path=/; SameSite=Lax';
                if (match[2] !== generation) continue;
                for (const name of match[3].split('.')) if (business.has(name)) send(name);
            }
        }).catch(() => {});
    };
    const sync = () => {
        const next = signal();
        if (next === generation) return;
        frame?.remove();
        frame = null;
        ready = false;
        pending = [];
        generation = next;
        if (!next) return;
        frame = document.createElement('iframe');
        frame.hidden = true;
        frame.title = 'アクセス解析';
        frame.sandbox = 'allow-scripts';
        frame.referrerPolicy = 'no-referrer';
        frame.src = '/analytics/frame';
        document.body.append(frame);
        let source = 'direct';
        if (document.referrer) {
            const ref = new URL(document.referrer);
            source = ref.origin === location.origin ? 'internal'
                : ['www.google.com', 'www.google.co.jp', 'search.yahoo.co.jp', 'www.bing.com'].includes(ref.hostname)
                    ? 'search' : 'external';
        }
        send('page_view', {source});
        if (performance.getEntriesByType('navigation')[0]?.type === 'reload') return;
        if (screen === 'detail' || screen === 'version') send('certification_view', {certification, edition});
        if (screen === 'search') send('certification_search');
    };
    window.addEventListener('message', event => {
        if (frame && event.source === frame.contentWindow && event.origin === 'null' && event.data === 'cw-ready') {
            ready = true;
            for (const data of pending) send(data.name, data);
            pending = [];
            drain();
        }
    });
    document.addEventListener('click', event => {
        const link = event.target.closest?.('li[data-material] > a[rel~="sponsored"]');
        if (link) {
            const {material, certification, edition, placement, provider} = link.parentElement.dataset;
            send('affiliate_click', {material, certification, edition, placement, provider});
        }
    }, true);
    channel?.addEventListener('message', sync);
    window.addEventListener('measurement-change', sync);
    window.addEventListener('pageshow', sync);
    window.addEventListener('pagehide', () => {
        frame?.remove();
        frame = null;
        generation = undefined;
    });
    window.cookieStore?.addEventListener('change', () => { sync(); drain(); });
    window.setInterval(() => { sync(); drain(); }, 1000);
    sync();
})();
