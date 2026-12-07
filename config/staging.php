<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\Log\Engine\FileLog;
use Cake\Mailer\Transport\DebugTransport;

final class WorkbooksStaging
{
    public static function configuration(): void
    {
        $private = dirname(WORKBOOKS_STAGING_ROOT) . '/.staging.workbooks-private';
        foreach ([$private . '/media', $private . '/policies', $private . '/sessions', TMP . 'sessions',
            rtrim(LOGS, '/')] as $path) {
            self::require(realpath($path) === $path && is_dir($path) && (fileperms($path) & 0777) === 0700);
        }
        foreach ((array)Configure::read('Log') as $log) {
            self::require(($log['className'] ?? null) === FileLog::class && ($log['path'] ?? null) === LOGS
                && empty($log['url']) && preg_match('/\A[A-Za-z0-9_-]+\z/', $log['file'] ?? '') === 1);
        }
        self::require(Configure::read('App.fullBaseUrl') === WORKBOOKS_STAGING_ORIGIN);
        Configure::write('debug', false);
        Configure::write('Analytics.measurementId', '');
        Configure::write('Materials.campaigns', []);
        Configure::write('EmailTransport', ['default' => ['className' => DebugTransport::class]]);
        Configure::write('Email', ['default' => ['transport' => 'default']]);
        Configure::write('Session', [
            'defaults' => 'php',
            'cookie' => 'workbooks_staging',
            'ini' => [
                'session.save_handler' => 'files',
                'session.save_path' => TMP . 'sessions',
                'session.cookie_domain' => '',
                'session.cookie_secure' => '1',
                'session.cookie_httponly' => '1',
            ],
        ]);
    }

    /** Independently recorded database identity, shared by all staging entry points. */
    public static function profile(): array
    {
        $path = dirname(WORKBOOKS_STAGING_ROOT) . '/.staging.workbooks-private/verification.json';
        self::require(realpath($path) === $path && is_file($path) && (fileperms($path) & 0777) === 0600
            && stat($path)['nlink'] === 1 && filesize($path) <= 16384);
        $profile = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        self::require(($profile['checkout'] ?? null) === WORKBOOKS_STAGING_ROOT
            && ($profile['origin'] ?? null) === WORKBOOKS_STAGING_ORIGIN
            && ($profile['database'] ?? null) === WORKBOOKS_STAGING_DATABASE);
        foreach (['user', 'host', 'port', 'uuid'] as $field) {
            self::require(is_string($profile[$field] ?? null) && $profile[$field] !== '');
        }
        $host = $profile['host'];
        self::require(filter_var($host, FILTER_VALIDATE_IP) !== false
            || preg_match('/\A[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)*\.?\z/', $host) === 1);
        self::require(preg_match('/\A[a-zA-Z0-9_.-]+\z/', $profile['user']) === 1
            && strtolower(rtrim($host, '.')) !== 'mysql3120.db.sakura.ne.jp'
            && ctype_digit($profile['port']) && (int)$profile['port'] > 0 && (int)$profile['port'] <= 65535
            && preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $profile['uuid']) === 1
            && (!isset($profile['socket']) || (is_string($profile['socket']) && str_starts_with($profile['socket'], '/'))));

        return $profile;
    }

    /** Check both configurations before a driver can make any connection. */
    public static function database(Connection $db, array $profile, bool $checkGrants = false): void
    {
        $writer = $db->getWriteDriver();
        $reader = $db->getReadDriver();
        $drivers = $reader === $writer ? [$writer] : [$reader, $writer];
        foreach ($drivers as $driver) {
            $config = $driver->config();
            self::require($driver instanceof Mysql && ($config['database'] ?? null) === WORKBOOKS_STAGING_DATABASE
                && ($config['username'] ?? null) === $profile['user'] && ($config['host'] ?? null) === $profile['host']
                && (string)($config['port'] ?? '') === $profile['port']
                && ($config['unix_socket'] ?? '') === ($profile['socket'] ?? '') && empty($config['init'])
                && !isset($config['flags'][PDO::MYSQL_ATTR_INIT_COMMAND]));
        }
        foreach ($drivers as $driver) {
            $identity = $driver->execute("SELECT DATABASE(), @@server_uuid, SUBSTRING_INDEX(CURRENT_USER(), '@', 1)")
                ->fetch('num');
            self::require($identity === [WORKBOOKS_STAGING_DATABASE, $profile['uuid'], $profile['user']]);
            if ($checkGrants) {
                self::databaseGrants($driver);
            }
        }
    }

    private static function databaseGrants(Mysql $driver): void
    {
        $literalGrants = (int)$driver->execute('SELECT @@GLOBAL.partial_revokes')->fetchColumn(0) === 1;
        $database = $literalGrants ? WORKBOOKS_STAGING_DATABASE : strtr(WORKBOOKS_STAGING_DATABASE, ['_' => '\_', '%' => '\%']);
        $scope = preg_quote(' ON ' . chr(96) . $database . chr(96) . '.* TO ', '~');
        $schemaGrant = false;
        foreach ($driver->execute('SHOW GRANTS FOR CURRENT_USER()')->fetchAll('num') as [$grant]) {
            if (preg_match('/\AGRANT USAGE ON \*\.\* TO [^ ]+\z/', $grant)) {
                continue;
            }
            self::require(preg_match('~\AGRANT [A-Z, ]+' . $scope . '[^ ]+\z~', $grant) === 1);
            $schemaGrant = true;
        }
        self::require($schemaGrant);
    }

    private static function require(bool $condition): void
    {
        if (!$condition) {
            throw new RuntimeException('Invalid staging configuration.');
        }
    }
}
