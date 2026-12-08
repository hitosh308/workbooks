<?php
declare(strict_types=1);

use App\Middleware\RestoreDrainMiddleware;
use Cake\Http\ResponseEmitter;

$root = dirname(__DIR__, 2) . '/workbooks';
define('WORKBOOKS_SPLIT_ENTRY', true);
ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');
try {
    require_once $root . '/config/environment.php';
    if (
        getenv('APP_WWW_ROOT') !== __DIR__ || realpath($_SERVER['DOCUMENT_ROOT'] ?? '') !== __DIR__
        || (getenv('APP_ENV') === 'production' && (
            strtolower($_SERVER['HTTP_HOST'] ?? '') !== parse_url(WORKBOOKS_PRODUCTION_ORIGIN, PHP_URL_HOST)
            || ($_SERVER['HTTPS'] ?? '') !== 'on'
        ))
    ) {
        throw new RuntimeException();
    }
    require $root . '/webroot/index.php';
} catch (Throwable) {
    if (headers_sent()) {
        return;
    }
    try {
        if (is_file($root . '/vendor/autoload.php')) {
            require_once $root . '/vendor/autoload.php';
            $path = explode('?', (string)($_SERVER['REQUEST_URI'] ?? ''), 2)[0];
            (new ResponseEmitter())->emit(RestoreDrainMiddleware::unavailable($path));

            return;
        }
    } catch (Throwable) {
        // Serve the same closed status when dependencies are missing or incomplete.
    }
    http_response_code(503);
    header('Cache-Control: private, no-store');
}
