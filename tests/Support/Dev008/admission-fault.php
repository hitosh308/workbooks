<?php
declare(strict_types=1);

use App\Controller\ErrorController;
use Cake\Event\EventInterface;
use Cake\Event\EventManager;

$barrier = $_SERVER['HTTP_X_ADMISSION_TEST_RENDER'] ?? null;
$base = getenv('MEMBER_LOGIN_SESSION_BASE');
if (
    PHP_SAPI !== 'cli-server' || getenv('APP_ENV') !== 'dev004-isolated'
    || getenv('WITHDRAWAL_ADMISSION') !== 'isolated'
    || !is_string($base) || !is_string($barrier) || preg_match('/\A[0-9a-f]{32}\z/', $barrier) !== 1
) {
    return;
}
require_once dirname(__DIR__, 3) . '/vendor/autoload.php';
$marker = $base . '/render-' . $barrier;
file_put_contents($marker . '.entered', '');
if (($_SERVER['HTTP_X_ADMISSION_TEST_STAGE'] ?? null) === 'entry') {
    return;
}
$stage = ($_SERVER['HTTP_X_ADMISSION_TEST_STAGE'] ?? null) === 'startup'
    ? 'Controller.startup' : 'Controller.shutdown';
EventManager::instance()->on($stage, static function (EventInterface $event) use ($marker): void {
    if ($event->getSubject() instanceof ErrorController) {
        return;
    }
    file_put_contents($marker . '.ready', '');
    $deadline = hrtime(true) + 8_000_000_000;
    do {
        if (is_file($marker . '.release')) {
            return;
        }
        usleep(10000);
        clearstatcache(true, $marker . '.release');
    } while (hrtime(true) < $deadline);
    throw new RuntimeException('Admission render barrier timed out.');
});
