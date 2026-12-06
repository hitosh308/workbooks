// This document has an opaque origin. It contains no page content or links.
(() => {
    const stream = document.currentScript.dataset.stream;
    const origin = new URL(location.href).origin;
    if (window.parent === window || !/^G-[A-Z0-9]{4,20}$/.test(stream)) return;
    const events = new Set(['page_view', 'certification_view', 'certification_search', 'practice_start',
        'answer_submit', 'practice_complete', 'test_start', 'test_submit', 'review_start', 'sign_up', 'affiliate_click']);
    const screens = new Set(['home', 'catalog', 'detail', 'version', 'search', 'category', 'practice', 'result',
        'individual', 'review', 'mypage', 'information', 'account']);
    window.dataLayer = [];
    function gtag() { window.dataLayer.push(arguments); }
    const privacy = {page_location: origin + '/', page_referrer: '', page_title: 'シカクモ',
        allow_google_signals: false, allow_ad_personalization_signals: false, send_page_view: false};
    gtag('consent', 'default', {analytics_storage: 'granted', ad_storage: 'denied',
        ad_user_data: 'denied', ad_personalization: 'denied'});
    gtag('js', new Date());
    gtag('config', stream, privacy);
    window.addEventListener('pagehide', () => { window['ga-disable-' + stream] = true; }, {capture: true});
    const script = document.createElement('script');
    script.src = 'https://www.googletagmanager.com/gtag/js?id=' + stream;
    script.referrerPolicy = 'no-referrer';
    document.head.append(script);
    window.addEventListener('message', ({source, origin: sender, data}) => {
        if (source !== parent || sender !== origin || !data || !events.has(data.name) || !screens.has(data.screen)) return;
        const params = {...privacy, page_location: origin + '/' + data.screen, screen_type: data.screen};
        if (['direct', 'internal', 'search', 'external'].includes(data.source)) params.traffic_source = data.source;
        if (['affiliate_click', 'certification_view'].includes(data.name)) {
            for (const field of ['certification', 'material', 'edition', 'provider']) {
                if (typeof data[field] === 'string' && /^[A-Za-z0-9_-]{1,64}$/.test(data[field])) {
                    params[field] = data[field];
                }
            }
            if (['S005', 'S006', 'S011', 'S014'].includes(data.placement)) params.placement = data.placement;
        }
        gtag('event', data.name, params);
    });
    parent.postMessage('cw-ready', origin);
})();
