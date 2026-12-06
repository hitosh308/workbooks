<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2) . '/workbooks';
define('WORKBOOKS_SPLIT_ENTRY', true);
try {
    require_once $root . '/config/environment.php';
    if (getenv('APP_WWW_ROOT') !== __DIR__ || realpath($_SERVER['DOCUMENT_ROOT'] ?? '') !== __DIR__) {
        throw new RuntimeException();
    }
} catch (Throwable) {
    http_response_code(503);
    return;
}
require $root . '/webroot/index.php';
