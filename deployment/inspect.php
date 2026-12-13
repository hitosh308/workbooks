<?php
declare(strict_types=1);

use App\Service\Deletion\MemberAdmission;
use App\Service\Practice\OperationContext;
use App\Service\Release\GuestSchema;
use Cake\Cache\Cache;
use Cake\Cache\Engine\FileEngine;
use Cake\Core\Configure;
use Cake\Database\Driver\Mysql;
use Cake\Datasource\ConnectionManager;
use Cake\Utility\Security;

const DEPLOY_LIVE_ROOT = '/home/heibon-salaryman/workbooks';
const DEPLOY_LIVE_ORIGIN = 'https://shikakumo.heibon-salaryman.com';
const DEPLOY_LIVE_DB_HOST = 'mysql3120.db.sakura.ne.jp';
const DEPLOY_LIVE_DB_NAME = 'heibon-salaryman_workbooks';
const DEPLOY_STAGING_ROOT = '/home/heibon-salaryman/staging.workbooks';

// The production bootstrap is scoped to the existing REV02 schema.
const DEPLOY_BOOTSTRAP_TABLES = [
    'admin_audit_logs', 'admin_sessions', 'admins', 'answers', 'bookmarks', 'categories',
    'certification_aliases', 'certification_categories', 'certification_requests', 'certifications',
    'exam_domain_knowledge_items', 'exam_domains', 'exam_question_domains', 'exam_questions',
    'exam_version_sources', 'exam_versions', 'history_migrations', 'import_batches', 'knowledge_items',
    'learning_preferences', 'learning_session_items', 'learning_sessions', 'material_exam_versions',
    'material_links', 'materials', 'media_assets', 'member_consents', 'member_sessions', 'members',
    'notification_outbox', 'operation_receipts', 'policy_versions', 'publication_events', 'quality_review_items',
    'quality_reviews', 'question_choices', 'question_reports', 'question_version_media',
    'question_version_sources', 'question_versions', 'questions', 'rate_limit_counters', 'sources',
    'test_domain_results', 'test_draft_answers', 'test_results', 'withdrawal_deletion_receipts',
];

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
    $mode = $argv[1] ?? null;
    $bootstrap = in_array($mode, ['bootstrap-empty', 'bootstrap-status'], true);
    $live = $root === DEPLOY_LIVE_ROOT;
    if ($bootstrap && !$live) {
        $base = dirname(DEPLOY_LIVE_ROOT) . '/.workbooks-private';
        $require(realpath($root) === $root
            && preg_match('~\A' . preg_quote($base, '~') . '/\.deploy-[0-9a-f]{32}/checkout\z~', $root) === 1);
        define('WORKBOOKS_DEPLOY_PREFLIGHT_ROOT', DEPLOY_LIVE_ROOT);
        $live = true;
    }
    if ($mode === 'staging-preflight') {
        $base = dirname(DEPLOY_STAGING_ROOT) . '/.staging.workbooks-private';
        $require(realpath($root) === $root
            && preg_match('~\A' . preg_quote($base, '~') . '/\.deploy-[0-9a-f]{32}/checkout\z~', $root) === 1);
        define('WORKBOOKS_DEPLOY_PREFLIGHT_ROOT', DEPLOY_STAGING_ROOT);
    }
    $deployment = defined('WORKBOOKS_DEPLOY_PREFLIGHT_ROOT') ? WORKBOOKS_DEPLOY_PREFLIGHT_ROOT : $root;
    $staging = $deployment === DEPLOY_STAGING_ROOT;
    $require(!in_array($mode, ['data-load', 'data-remove'], true) || ($staging && $root === DEPLOY_STAGING_ROOT));
    require_once $root . '/config/environment.php';
    $fixture = getenv('APP_ENV') === 'dev004-isolated';
    $private = dirname($deployment) . ($staging ? '/.staging.workbooks-private' : '/.workbooks-private');
    $profile = null;
    if ($staging) {
        require_once $root . '/config/staging.php';
        $profile = WorkbooksStaging::profile();
    }
    $require(getenv('DEBUG') === 'false' && ($live
        ? getenv('APP_ENV') === 'production' && getenv('APP_FULL_BASE_URL') === DEPLOY_LIVE_ORIGIN
            && $mode !== 'migrate'
        : $fixture || is_array($profile)));
    require $root . '/vendor/autoload.php';
    require $root . '/config/bootstrap.php';
    $site = $staging ? 'staging.workbooks' : 'workbooks';
    $require(Configure::read('debug') === false && Configure::read('App.wwwRoot') === WWW_ROOT
        && WWW_ROOT === dirname($deployment) . "/www/$site/"
        && Configure::read('Asset.timestamp') === 'force'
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
        $value = getenv($key);
        $require($value === false || ($staging && $value === '') || filter_var($value, FILTER_VALIDATE_EMAIL) !== false);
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
    // Production bootstrap inspects the application with its existing admission boundary enabled.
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
    if ($bootstrap) {
        foreach (array_keys(getenv()) as $key) {
            $require(!str_starts_with($key, 'WITHDRAWAL_'));
        }
        $require(!Configure::read('Analytics.measurementId') && !Configure::read('Materials.campaigns')
            && in_array(getenv('QUALITY_APPROVED_RULES'), [false, '', '{}', '[]'], true));
        foreach (['MEMBER_GOOGLE_CLIENT_ID', 'MEMBER_GOOGLE_CLIENT_SECRET', 'MEMBER_GOOGLE_CALLBACK_URL',
            'OPERATIONS_NOTIFICATION_TO', 'OPERATIONS_NOTIFICATION_FROM', 'EMAIL_TRANSPORT_DEFAULT_URL',
            'LOG_DEBUG_URL', 'LOG_ERROR_URL', 'LOG_QUERIES_URL'] as $key) {
            $require(in_array(getenv($key), [false, ''], true));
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
    if ($staging) {
        WorkbooksStaging::database($db, $profile, checkGrants: true);
    }
    $database = $fixture ? 'dev004_sandbox' : ($profile['database'] ?? getenv('DEPLOY_DB_NAME'));
    $user = $fixture ? 'dev004_sandbox' : ($profile['user'] ?? getenv('DEPLOY_DB_USER'));
    $uuid = $profile['uuid'] ?? getenv('DEPLOY_DB_UUID');
    if ($bootstrap) {
        $require($database === DEPLOY_LIVE_DB_NAME && getenv('DEPLOY_DB_HOST') === DEPLOY_LIVE_DB_HOST
            && is_string($uuid) && preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $uuid) === 1);
    }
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
            . "TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), NOW()), UNIX_TIMESTAMP(), SUBSTRING_INDEX(CURRENT_USER(),'@',1)")
            ->fetch('num');
        $require($row && $row[0] === $database && $row[1] === $uuid
            && (!$fixture || (int)$row[2] === 1) && in_array($row[3], ['+00:00', 'UTC'], true)
            && (int)$row[4] === 0 && abs(time() - (int)$row[5]) <= 5 && (!$bootstrap || $row[6] === $user));
    }
    echo "OK database\n";
    $step = 'migration-ledger';
    // Migrations status can bootstrap its tracking table. Only SELECT during inspection.
    if ($bootstrap) {
        $expected = [...DEPLOY_BOOTSTRAP_TABLES, 'cake_migrations'];
        sort($expected, SORT_STRING);
        $ids = null;
        foreach ([$db->getReadDriver(), $db->getWriteDriver()] as $driver) {
            $step = 'bootstrap-schema';
            $tables = $driver->execute('SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES'
                . ' WHERE TABLE_SCHEMA = DATABASE()')->fetchAll('num');
            $names = array_column($tables, 0);
            sort($names, SORT_STRING);
            $require($names === $expected && array_unique(array_column($tables, 1)) === ['InnoDB']);
            $step = 'migration-ledger';
            $ledger = $driver->execute('SELECT version, plugin FROM cake_migrations ORDER BY version')->fetchAll('num');
            $require(count($ledger) === 16 && array_unique(array_column($ledger, 1), SORT_REGULAR) === [null]);
            $seen = array_map('strval', array_column($ledger, 0));
            $require(count(array_unique($seen)) === 16 && ($ids === null || $ids === $seen));
            $ids = $seen;
            if ($mode === 'bootstrap-empty') {
                $step = 'bootstrap-empty';
                foreach (DEPLOY_BOOTSTRAP_TABLES as $table) {
                    $require($driver->execute("SELECT 1 FROM `$table` LIMIT 1")->fetchColumn(0) === false);
                }
            }
        }
        foreach ($ids as $id) {
            $require(preg_match('/\A[0-9]{14}\z/', $id) === 1);
            echo "UP $id\n";
        }
        echo "OK bootstrap-schema\n";
        if ($mode === 'bootstrap-empty') {
            echo "OK bootstrap-empty\n";
        }
        echo "OK migration-ledger\n";
        exit(0);
    }
    $tables = $db->execute('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')
        ->fetchAll('num');
    $names = array_column($tables, 0);
    $query = null;
    if (in_array('phinxlog', $names, true)) {
        $require(!in_array('cake_migrations', $names, true));
        $query = 'SELECT version FROM phinxlog';
    } elseif (in_array('cake_migrations', $names, true)) {
        $query = 'SELECT version FROM cake_migrations WHERE plugin IS NULL';
        $writer = $db->getWriteDriver();
        if ($staging && $writer instanceof Mysql
            && $writer->execute('SELECT 1 FROM cake_migrations WHERE version=20261206000006')->fetchColumn(0) !== false
        ) {
            GuestSchema::verify($writer, GuestSchema::mysqlVersion($writer), baseline: true, allowSeedLedger: true);
        }
    } else {
        $require(!$tables);
    }
    foreach ($query ? $db->execute($query)->fetchAll('num') : [] as [$id]) {
        $require(preg_match('/\A[0-9]{14}\z/', (string)$id) === 1);
        echo "UP $id\n";
    }
    echo "OK migration-ledger\n";
    if (in_array($mode, ['migrate', 'data-load', 'data-remove'], true)) {
        // Keep the validated writer and the launcher's lock through the first write.
        $step = 'migrations';
        $require(isset($argv[2]) && ctype_digit($argv[2]));
        $permit = fopen('php://fd/' . $argv[2], 'r');
        $held = $permit ? fstat($permit) : false;
        $probe = fopen($private . '/deploy.lock', 'r+b');
        $expected = $probe ? fstat($probe) : false;
        $require($held && $expected && $held['dev'] === $expected['dev'] && $held['ino'] === $expected['ino']
            && !flock($probe, LOCK_EX | LOCK_NB, $blocked) && $blocked === 1
            && flock($permit, LOCK_EX | LOCK_NB));
        if ($mode !== 'migrate') {
            $step = 'fixtures';
            $require($staging && $root === DEPLOY_STAGING_ROOT && is_file($private . '/write-window'));
            require $root . '/deployment/staging-data.php';
            WorkbooksStagingData::run($db, $private, $mode);
            echo "OK fixtures\n";
            exit(0);
        }
        $state = json_decode(file_get_contents($private . '/deployment.json'), true);
        $require(($state['step'] ?? null) === 'migrations');
        $require(MemberAdmission::drainBoundary($db, static fn () => (new Migrations\Migrations())->migrate()));
        echo "OK migrations\n";
    }
} catch (Throwable) {
    echo "FAIL $step\n";
    exit(1);
}
