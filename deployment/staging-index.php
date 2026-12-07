<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2) . '/staging.workbooks';
$environment = $root . '/config/environment.php';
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
