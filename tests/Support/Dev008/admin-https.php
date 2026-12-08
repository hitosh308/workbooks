<?php
declare(strict_types=1);

// Only this loopback TLS test backend is started with the fixture as auto_prepend_file.
if (
    PHP_SAPI === 'cli-server' && getenv('APP_ENV') === 'dev004-isolated' && (getenv('DEV014_SETTINGS') === '1' || getenv('DEV021_GUEST_RELEASE') === '1')
    && str_starts_with($_SERVER['HTTP_HOST'] ?? '', '127.0.0.1:')
    && ($_SERVER['HTTP_HOST'] ?? '') !== '127.0.0.1:' . (getenv('DEV008_HTTP_PORT') ?: '8769')
) {
    $_SERVER['HTTPS'] = 'on';
    if (getenv('DEV021_GUEST_RELEASE') === '1') {
        return;
    }
    if (preg_match('~\A/certifications/sample-ai(?:/2026)?(?:\?|\z)~', $_SERVER['REQUEST_URI'] ?? '')) {
        header("Content-Security-Policy: style-src 'self'");
    }
    putenv('GA4_MEASUREMENT_ID=G-FIXTURE20');
    putenv('MATERIAL_CAMPAIGNS=' . json_encode([
        'fixture' => ['hosts' => ['shop.invalid'], 'urls' => ['https://shop.invalid/book']],
        'second' => ['hosts' => ['seller.invalid'], 'urls' => ['https://seller.invalid/book']],
        'rakuten' => ['hosts' => ['hb.afl.rakuten.co.jp'], 'urls' => [
            'https://hb.afl.rakuten.co.jp/ichiba/dev-021-aff01.fixture/'
            . '?pc=https%3A%2F%2Fshop.invalid%2Fbook&link_type=text&ut=fixture',
            'https://hb.afl.rakuten.co.jp/ichiba/dev-021-aff01.fixture/'
            . '?pc=https%3A%2F%2Fshop.invalid%2Fbook&link_type=text&ut=fixture-other',
        ]],
    ], JSON_THROW_ON_ERROR));
}
