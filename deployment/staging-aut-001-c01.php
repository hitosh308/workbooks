<?php
declare(strict_types=1);

header('Content-Type: application/json');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
ini_set('display_errors', '0');
ini_set('log_errors', '0');

$home = '/home/heibon-salaryman';
if (__DIR__ !== "$home/www/staging.workbooks" || realpath($_SERVER['DOCUMENT_ROOT'] ?? '') !== __DIR__
    || ($_SERVER['REQUEST_URI'] ?? '') !== '/aut-001-c01.php'
    || ($_SERVER['HTTPS'] ?? '') !== 'on'
    || strtolower($_SERVER['HTTP_HOST'] ?? '') !== 'staging-shikakumo.heibon-salaryman.com'
    || ($_SERVER['AUTH_TYPE'] ?? '') !== 'Basic' || ($_SERVER['REMOTE_USER'] ?? '') !== 'aut-001-c01'
) {
    http_response_code(403);
    echo '{"error":"forbidden"}';

    return;
}

unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $_SERVER['PHP_AUTH_PW'],
    $_SERVER['PHP_AUTH_USER'], $_SERVER['REMOTE_USER'], $_SERVER['REDIRECT_REMOTE_USER']);
try {
    require "$home/staging.workbooks/config/private-json.php";
    require "$home/staging.workbooks/deployment/aut-001-c01.php";
    (new Aut001C01("$home/.staging.workbooks-private"))->respond();
} catch (Throwable) {
    http_response_code(503);
    echo '{"error":"unavailable"}';
}
