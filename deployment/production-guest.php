<?php
declare(strict_types=1);

use App\Service\Release\GuestMaintenance;
use App\Service\Release\ProductionGuest;
use App\Service\Release\ReleaseMode;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;

const GUEST_LIVE_ROOT = '/home/heibon-salaryman/workbooks';
const GUEST_CANDIDATE = '/home/heibon-salaryman/.workbooks-private/guest-candidate';

function guestEnvironment(string $code): void
{
    if (PHP_SAPI !== 'cli' || getcwd() !== GUEST_LIVE_ROOT || realpath($code) !== $code
        || !in_array($code, [GUEST_LIVE_ROOT, GUEST_CANDIDATE], true)) {
        throw new RuntimeException('Invalid production guest runner location.');
    }
    if ($code === GUEST_CANDIDATE) {
        define('WORKBOOKS_DEPLOY_PREFLIGHT_ROOT', GUEST_LIVE_ROOT);
    }
    require_once $code . '/config/environment.php';
    require_once $code . '/vendor/autoload.php';
    if (!ReleaseMode::productionGuest()) {
        throw new RuntimeException('Invalid production guest mode.');
    }
}

function guestConnection(string $code): Connection
{
    if ($code !== GUEST_LIVE_ROOT) {
        $digest = static function (string $file): string {
            $handle = WorkbooksPrivateJson::open($file);
            try {
                $hash = hash_init('sha256');
                hash_update_stream($hash, $handle);

                return hash_final($hash);
            } finally {
                fclose($handle);
            }
        };
        if ($digest($code . '/config/app_local.php') !== $digest(GUEST_LIVE_ROOT . '/config/app_local.php')) {
            throw new RuntimeException('Candidate guest settings differ from live settings.');
        }
    }
    require $code . '/config/bootstrap.php';
    $db = ConnectionManager::get('default');
    if (!$db instanceof Connection) {
        throw new RuntimeException('Invalid production guest connection.');
    }

    return $db;
}

function guestInheritedWindow(int $deployFd, int $gateFd): array
{
    $deploy = fopen("php://fd/$deployFd", 'r');
    $gate = fopen("php://fd/$gateFd", 'r');
    GuestMaintenance::inherited($deploy, ProductionGuest::PRIVATE_ROOT . '/deploy.lock');
    GuestMaintenance::inherited($gate, ProductionGuest::DIRECTORY . '/gate');
    [$fence] = WorkbooksPrivateJson::read(ProductionGuest::DIRECTORY . '/fence.json');
    ProductionGuest::requireDigest($fence['fence'] ?? '');
    if (($fence['state'] ?? '') !== 'CLOSED') {
        throw new RuntimeException('Production guest maintenance window closed.');
    }

    return [$fence, $deploy, $gate];
}
