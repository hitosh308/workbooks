<?php
declare(strict_types=1);

use App\Service\Release\GuestDataInventory;
use App\Service\Release\GuestMaintenance;
use App\Service\Release\ProductionGuest;
use Cake\Cache\Cache;
use Cake\Cache\Engine\FileEngine;
use Cake\Core\Configure;
use Migrations\Migrations;

require __DIR__ . '/production-guest.php';
try {
    $code = dirname(__DIR__);
    guestEnvironment($code);
    $mode = $argv[1] ?? '';
    if ($argc !== 3 || !in_array($mode, ['inspect', 'status', 'migrate', 'verify', 'cache'], true)
        || !preg_match('/\A[0-9a-f]{40}\z/', $argv[2])) {
        throw new RuntimeException();
    }
    $mutation = in_array($mode, ['migrate', 'verify', 'cache'], true);
    if ($mode !== 'status') {
        [$fence, $deploy, $gate] = guestInheritedWindow(3, 4);
    }
    if ($mutation) {
        $base = ProductionGuest::PRIVATE_ROOT;
        [$step] = WorkbooksPrivateJson::read($base . '/deployment.json');
        [$life, $lifecycle] = ProductionGuest::lifecycle();
        $expectedStep = $mode === 'cache' ? 'cache' : 'migrations';
        if (
            $code !== GUEST_LIVE_ROOT || ($step['target'] ?? '') !== $argv[2] || ($step['step'] ?? '') !== $expectedStep
            || ($step['fence'] ?? '') !== $fence['fence']
        ) {
            throw new RuntimeException();
        }
        ProductionGuest::signed('deploy', [
            'candidate' => $argv[2], 'fence' => $fence['fence'], 'generation' => $life['generation'],
            'lifecycle' => $lifecycle, 'settings' => ProductionGuest::settings(), 'database' => $life['database'],
        ]);
    }
    $db = guestConnection($code);
    if (Configure::read('debug') !== false || Configure::read('Asset.timestamp') !== 'force') {
        throw new RuntimeException();
    }
    $baseline = in_array($mode, ['migrate', 'inspect'], true);
    [, , $history] = ProductionGuest::validate($db, baseline: $baseline);
    if ($mode === 'migrate' && count($history) < GuestDataInventory::CATALOG_GENERATION) {
        if (!(new Migrations())->migrate(['target' => (int)GuestDataInventory::AUT_PRODUCTION_MIGRATION])) {
            throw new RuntimeException();
        }
        [, , $history] = ProductionGuest::validate($db);
    }
    if ($mode === 'cache') {
        foreach (['_cake_model_' => 'models', '_cake_translations_' => 'persistent'] as $name => $subdir) {
            $config = Cache::getConfig($name);
            $path = rtrim((string)($config['path'] ?? ''), '/');
            if (!in_array($config['className'] ?? '', [FileEngine::class, 'File'], true)
                || $path !== "$code/tmp/cache/$subdir" || realpath($path) !== $path || !Cache::clear($name)) {
                throw new RuntimeException();
            }
        }
    }
    if ($mode === 'status') {
        ProductionGuest::deployedSha();
    }
    foreach ($history as $id) {
        echo "UP $id\n";
    }
    echo "OK production guest $mode\n";
} catch (Throwable) {
    echo "FAIL production guest inspection\n";
    exit(1);
}
