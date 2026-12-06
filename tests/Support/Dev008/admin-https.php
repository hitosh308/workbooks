<?php
declare(strict_types=1);

// Only this loopback TLS test backend is started with the fixture as auto_prepend_file.
if (
    PHP_SAPI === 'cli-server' && getenv('APP_ENV') === 'dev004-isolated' && getenv('DEV014_SETTINGS') === '1'
    && str_starts_with($_SERVER['HTTP_HOST'] ?? '', '127.0.0.1:')
    && ($_SERVER['HTTP_HOST'] ?? '') !== '127.0.0.1:' . (getenv('DEV008_HTTP_PORT') ?: '8769')
) {
    $_SERVER['HTTPS'] = 'on';
}
