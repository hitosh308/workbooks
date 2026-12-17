<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2) . '/staging.workbooks';
$environment = $root . '/config/environment.php';
$mode = '@STAGING_ACCESS_MODE@';
if (($_SERVER['HTTPS'] ?? null) !== 'on' || !in_array($mode, ['basic', 'general'], true)
    || ($mode === 'basic' && (($_SERVER['AUTH_TYPE'] ?? null) !== 'Basic' || empty($_SERVER['REMOTE_USER'])))) {
    http_response_code(403);
    return;
}
// Apache may reauthorize during internal rewrites. Clear credentials only after its final PHP dispatch.
unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $_SERVER['PHP_AUTH_PW'],
    $_SERVER['PHP_AUTH_USER'], $_SERVER['REMOTE_USER'], $_SERVER['REDIRECT_REMOTE_USER']);
define('WORKBOOKS_SPLIT_ENTRY', true);
try {
    if (realpath($root) !== $root || !is_file($environment)) {
        throw new RuntimeException();
    }
    require_once $environment;
    if ($root !== WORKBOOKS_STAGING_ROOT || getenv('APP_ENV') !== 'staging'
        || getenv('APP_FULL_BASE_URL') !== WORKBOOKS_STAGING_ORIGIN
        || getenv('APP_WWW_ROOT') !== __DIR__ || ($_SERVER['DOCUMENT_ROOT'] ?? null) !== __DIR__) {
        throw new RuntimeException();
    }
    if (strtolower($_SERVER['HTTP_HOST'] ?? '') !== substr(WORKBOOKS_STAGING_ORIGIN, strlen('https://'))) {
        http_response_code(403);
        return;
    }
} catch (Throwable) {
    http_response_code(503);
    return;
}
require $root . '/webroot/index.php';
