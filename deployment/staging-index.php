<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2) . '/staging.workbooks';
$environment = $root . '/config/environment.php';
if (($_SERVER['HTTPS'] ?? null) !== 'on' || ($_SERVER['AUTH_TYPE'] ?? null) !== 'Basic'
    || empty($_SERVER['REMOTE_USER'])) {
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
    if (getenv('APP_WWW_ROOT') !== __DIR__ || realpath($_SERVER['DOCUMENT_ROOT'] ?? '') !== __DIR__) {
        throw new RuntimeException();
    }
} catch (Throwable) {
    http_response_code(503);
    return;
}
require $root . '/webroot/index.php';
