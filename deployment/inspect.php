<?php
declare(strict_types=1);

use App\Service\Deletion\MemberAdmission;
use App\Service\Practice\OperationContext;
use Cake\Cache\Cache;
use Cake\Cache\Engine\FileEngine;
use Cake\Core\Configure;
use Cake\Database\Driver\Mysql;
use Cake\Datasource\ConnectionManager;
use Cake\Utility\Security;

// Only group names and applied migration IDs may cross this process boundary.
$step = 'PHP';
$require = static function (bool $ok): void {
    if (!$ok) {
        throw new RuntimeException();
    }
};
try {
    $require(PHP_SAPI === 'cli' && PHP_VERSION_ID >= 80200);
    foreach (['intl', 'mbstring', 'pdo_mysql', 'openssl', 'fileinfo', 'curl', 'zip', 'gd', 'dom'] as $ext) {
        $require(extension_loaded($ext));
    }
    echo "OK PHP\n";
    $step = 'environment';
    $root = getcwd();
    require_once $root . '/config/environment.php';
    $live = $root === '/home/heibon-salaryman/workbooks';
    $fixture = getenv('APP_ENV') === 'dev004-isolated';
    $profile = null;
    if (getenv('APP_ENV') === 'staging') {
        $path = dirname($root) . '/.workbooks-private/verification.json';
        $require(realpath($path) === $path && is_file($path) && (fileperms($path) & 0777) === 0600);
        $profile = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $require($profile['checkout'] === $root && $profile['origin'] === getenv('APP_FULL_BASE_URL')
            && parse_url($profile['origin'], PHP_URL_SCHEME) === 'https'
            && strtolower((string)parse_url($profile['origin'], PHP_URL_HOST)) !== 'shikakumo.heibon-salaryman.com');
    }
    $require(getenv('DEBUG') === 'false' && ($live
        ? getenv('APP_ENV') === 'production' && getenv('APP_FULL_BASE_URL') === 'https://shikakumo.heibon-salaryman.com'
            && ($argv[1] ?? null) !== 'migrate'
        : $fixture || is_array($profile)));
    require $root . '/vendor/autoload.php';
    require $root . '/config/bootstrap.php';
    $require(Configure::read('debug') === false && Configure::read('App.wwwRoot') === WWW_ROOT
        && WWW_ROOT === dirname($root) . '/www/workbooks/' && Configure::read('Asset.timestamp') === 'force'
        && Configure::read('App.fullBaseUrl') === getenv('APP_FULL_BASE_URL'));
    $require(preg_match('/\A[0-9a-f]{64}\z/i', (string)getenv('SECURITY_SALT')) === 1
        && hash_equals(Security::getSalt(), (string)getenv('SECURITY_SALT')));
    $require(preg_match('/\A[A-Za-z0-9_-]{16,128}\z/', (string)getenv('LEARNING_SESSION_EPOCH')) === 1
        && getenv('LEARNING_SESSION_EPOCH') !== getenv('OPERATION_CONTEXT_EPOCH'));
    $google = ['MEMBER_GOOGLE_CLIENT_ID', 'MEMBER_GOOGLE_CLIENT_SECRET', 'MEMBER_GOOGLE_CALLBACK_URL'];
    if (array_filter(array_map('getenv', $google))) {
        $require(count(array_filter(array_map('getenv', $google))) === 3
            && getenv('MEMBER_GOOGLE_CALLBACK_URL') === getenv('APP_FULL_BASE_URL') . '/account/login/callback');
    }
    foreach (['OPERATIONS_NOTIFICATION_TO', 'OPERATIONS_NOTIFICATION_FROM'] as $key) {
        $require(getenv($key) === false || filter_var(getenv($key), FILTER_VALIDATE_EMAIL) !== false);
    }
    // The deployment clears only these two private caches, never a shared store.
    foreach (['_cake_model_' => 'models', '_cake_translations_' => 'persistent'] as $name => $subdir) {
        $cache = Cache::getConfig($name);
        $expected = $root . '/tmp/cache/' . $subdir;
        $require(in_array($cache['className'] ?? null, [FileEngine::class, 'File'], true)
            && rtrim($cache['path'] ?? '', '/') === $expected && realpath($expected) === $expected
            && is_writable($expected));
    }
    echo "OK environment\n";
    $step = 'admission';
    // Never mutate a deployment taking part in a restore or using the production boundary.
    $require(MemberAdmission::required() === $live && !MemberAdmission::drainRequired());
    foreach (['DEBUG_KIT_FORCE_ENABLE', 'DEBUG_KIT_IGNORE_AUTHORIZATION', 'POC_GOOGLE_OIDC_ENABLED',
        'POC02_ENABLED', 'POC03_ENABLED', 'UI_PREVIEW_ENABLED'] as $flag) {
        $require(in_array(getenv($flag), [false, '0', 'false', ''], true));
    }
    foreach (['MEMBER_POLICY_ROOT', 'MEMBER_LOGIN_SESSION_BASE', 'QUESTION_MEDIA_ROOT'] as $key) {
        if (($directory = getenv($key)) !== false) {
            $require(is_dir($directory) && realpath($directory) === $directory
                && !str_starts_with($directory . '/', WWW_ROOT));
        }
    }
    echo "OK admission\n";
    $step = 'signature';
    $db = ConnectionManager::get('default');
    (new OperationContext($db))->configuration();
    echo "OK signature\n";
    $step = 'database';
    if ($fixture) {
        $require(MemberAdmission::isolatedDatabase($db));
    }
    $database = $fixture ? 'dev004_sandbox' : ($profile['database'] ?? getenv('DEPLOY_DB_NAME'));
    $user = $fixture ? 'dev004_sandbox' : ($profile['user'] ?? getenv('DEPLOY_DB_USER'));
    $uuid = $profile['uuid'] ?? getenv('DEPLOY_DB_UUID');
    if ($profile !== null) {
        foreach (['database', 'user', 'uuid', 'host', 'port'] as $field) {
            $require(is_string($profile[$field] ?? null) && $profile[$field] !== '');
        }
    }
    foreach ([$db->getReadDriver(), $db->getWriteDriver()] as $driver) {
        $cfg = $driver->config();
        $require($driver instanceof Mysql && $database && $user && $cfg['database'] === $database
            && $cfg['username'] === $user && empty($cfg['init']) && !isset($cfg['flags'][PDO::MYSQL_ATTR_INIT_COMMAND]));
        if (!$fixture) {
            $host = $profile['host'] ?? getenv('DEPLOY_DB_HOST');
            $port = $profile['port'] ?? getenv('DEPLOY_DB_PORT');
            $require($host && $cfg['host'] === $host && (string)$cfg['port'] === $port
                && ($cfg['unix_socket'] ?? '') === ($profile['socket'] ?? ''));
        }
        $row = $driver->execute('SELECT DATABASE(), @@server_uuid, @@skip_networking, @@session.time_zone, '
            . 'TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), NOW()), UNIX_TIMESTAMP()')->fetch('num');
        $require($row && $row[0] === $database && $row[1] === $uuid
            && (!$fixture || (int)$row[2] === 1) && in_array($row[3], ['+00:00', 'UTC'], true)
            && (int)$row[4] === 0 && abs(time() - (int)$row[5]) <= 5);
    }
    echo "OK database\n";
    $step = 'migration-ledger';
    // Migrations status can bootstrap its tracking table. Only SELECT during inspection.
    $tables = $db->execute('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')
        ->fetchAll('num');
    $names = array_column($tables, 0);
    $query = null;
    if (in_array('phinxlog', $names, true)) {
        $require(!in_array('cake_migrations', $names, true));
        $query = 'SELECT version FROM phinxlog';
    } elseif (in_array('cake_migrations', $names, true)) {
        $query = 'SELECT version FROM cake_migrations WHERE plugin IS NULL';
    } else {
        $require(!$tables);
    }
    foreach ($query ? $db->execute($query)->fetchAll('num') : [] as [$id]) {
        $require(preg_match('/\A[0-9]{14}\z/', (string)$id) === 1);
        echo "UP $id\n";
    }
    echo "OK migration-ledger\n";
    if (($argv[1] ?? null) === 'migrate') {
        // Keep the validated ConnectionManager instance through the first DDL statement.
        $step = 'migrations';
        $require(isset($argv[2]) && ctype_digit($argv[2]));
        $permit = fopen('php://fd/' . $argv[2], 'r');
        $held = $permit ? fstat($permit) : false;
        $probe = fopen(dirname($root) . '/.workbooks-private/deploy.lock', 'r+b');
        $expected = $probe ? fstat($probe) : false;
        $require($held && $expected && $held['dev'] === $expected['dev'] && $held['ino'] === $expected['ino']
            && !flock($probe, LOCK_EX | LOCK_NB, $blocked) && $blocked === 1
            && flock($permit, LOCK_EX | LOCK_NB));
        $state = json_decode(file_get_contents(dirname($root) . '/.workbooks-private/deployment.json'), true);
        $require(($state['step'] ?? null) === 'migrations');
        $require(MemberAdmission::drainBoundary($db, static fn () => (new Migrations\Migrations())->migrate()));
        echo "OK migrations\n";
    }
} catch (Throwable) {
    echo "FAIL $step\n";
    exit(1);
}
