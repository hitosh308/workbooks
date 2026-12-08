<?php
declare(strict_types=1);

use App\Middleware\RestoreDrainMiddleware;
use Cake\Http\ResponseEmitter;

$root = dirname(__DIR__, 2) . '/workbooks';
define('WORKBOOKS_SPLIT_ENTRY', true);
try {
    require_once $root . '/config/environment.php';
    if (getenv('APP_WWW_ROOT') !== __DIR__ || realpath($_SERVER['DOCUMENT_ROOT'] ?? '') !== __DIR__) {
        throw new RuntimeException();
    }
} catch (Throwable) {
    if (is_file($root . '/vendor/autoload.php')) {
        require_once $root . '/vendor/autoload.php';
        $path = explode('?', (string)($_SERVER['REQUEST_URI'] ?? ''), 2)[0];
        (new ResponseEmitter())->emit(RestoreDrainMiddleware::unavailable($path));
    } else {
        http_response_code(503);
        header('Cache-Control: private, no-store');
    }

    return;
}
require $root . '/webroot/index.php';
