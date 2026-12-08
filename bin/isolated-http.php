<?php
declare(strict_types=1);

use App\Service\Deletion\MemberAdmission;
use App\Service\Release\GuestAdmission;
use App\Service\Release\ReleaseMode;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;

// Pass this router to the isolated PHP server to gate direct static responses as well as Cake routes.
if (PHP_SAPI !== 'cli-server' || getenv('APP_ENV') !== 'dev004-isolated'
    || (getenv('WITHDRAWAL_ADMISSION') !== 'isolated' && getenv('APP_RELEASE_MODE') !== 'guest')) {
    header('Cache-Control: private, no-store');
    http_response_code(503);

    return;
}

$webroot = dirname(__DIR__) . '/webroot';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
$relative = is_string($path) ? rawurldecode($path) : '';
$file = realpath($webroot . $relative);
$types = ['css' => 'text/css', 'js' => 'text/javascript', 'png' => 'image/png', 'LICENSE' => 'text/plain'];
$type = is_string($file) ? ($types[pathinfo($file, PATHINFO_EXTENSION)] ?? $types[basename($file)] ?? null) : null;
if (
    $type === null || !is_string($file) || !is_file($file)
    || !preg_match('~\A/(?:css|js|img|vendor)/[a-zA-Z0-9_./-]+\z~', $relative)
    || !str_starts_with($file, realpath($webroot) . '/')
) {
    require $webroot . '/index.php';

    return;
}

require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/config/bootstrap.php';

try {
    $db = ConnectionManager::get('default');
    if (!$db instanceof Connection) {
        throw new RuntimeException('Admission database unavailable');
    }
    $emit = static function () use ($file, $type): void {
        $method = $_SERVER['REQUEST_METHOD'] ?? '';
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            header('Allow: GET, HEAD');
            http_response_code(405);

            return;
        }
        header('Content-Type: ' . $type);
        header('X-Content-Type-Options: nosniff');
        // A cached pre-closure response must not substitute for a new permit.
        header('Cache-Control: private, no-store');
        if ($method === 'GET') {
            readfile($file);
        }
    };
    if (ReleaseMode::guarded()) {
        GuestAdmission::run($db, $emit);
    } else {
        MemberAdmission::drainBoundary($db, $emit);
    }
} catch (Throwable) {
    header('Cache-Control: private, no-store');
    http_response_code(503);
}
