<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\Log\Engine\FileLog;
use Cake\Mailer\Transport\DebugTransport;

final class WorkbooksStaging
{
    private const SAKURA_HOSTS = ['mysql3120.db.sakura.ne.jp', 'mysql80.heibon-salaryman.sakura.ne.jp'];
    private const SAKURA_UUID = 'a8cb78c3-e172-11f1-a547-5254008f6afc';
    private const SAKURA_ACCOUNT = WORKBOOKS_STAGING_DATABASE . '@%';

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
        $private = dirname(WORKBOOKS_STAGING_ROOT) . '/.staging.workbooks-private';
        $profile = self::readRecord($private . '/verification.json');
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
            && ctype_digit($profile['port']) && (int)$profile['port'] > 0 && (int)$profile['port'] <= 65535
            && preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $profile['uuid']) === 1
            && (!isset($profile['socket']) || (is_string($profile['socket']) && str_starts_with($profile['socket'], '/'))));

        $profile['sakura'] = null;
        if (in_array(strtolower(rtrim($host, '.')), self::SAKURA_HOSTS, true) || $profile['uuid'] === self::SAKURA_UUID) {
            self::require(in_array($host, self::SAKURA_HOSTS, true) && $profile['uuid'] === self::SAKURA_UUID
                && $profile['user'] === WORKBOOKS_STAGING_DATABASE && !isset($profile['socket']));
            $approval = self::readRecord($private . '/sakura-shared-mysql.json');
            self::require(($approval['host'] ?? null) === $host && ($approval['port'] ?? null) === $profile['port']
                && ($approval['uuid'] ?? null) === self::SAKURA_UUID
                && ($approval['database'] ?? null) === WORKBOOKS_STAGING_DATABASE
                && ($approval['account'] ?? null) === self::SAKURA_ACCOUNT
                && is_string($approval['server_hostname'] ?? null)
                && preg_match('/\A[A-Za-z0-9_.-]{1,255}\z/', $approval['server_hostname']) === 1
                && is_bool($approval['allow_unescaped_grant'] ?? null));
            $profile['sakura'] = $approval;
        }

        return $profile;
    }

    private static function readRecord(string $path): array
    {
        self::require(realpath($path) === $path && is_file($path) && (fileperms($path) & 0777) === 0600
            && stat($path)['nlink'] === 1 && filesize($path) <= 16384);
        $record = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        self::require(is_array($record));

        return $record;
    }

    /** Check both configurations before a driver can make any connection. */
    public static function database(Connection $db, array $profile, bool $checkGrants = false): void
    {
        $sakura = $profile['sakura'];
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
            if ($sakura !== null) {
                self::require(in_array($config['timezone'] ?? null, ['UTC', '+00:00', '+0:00'], true));
            }
        }
        foreach ($drivers as $driver) {
            $identity = $driver->execute('SELECT DATABASE(), @@server_uuid, CURRENT_USER(), @@hostname, @@port')
                ->fetch('num');
            self::require($identity && $identity[0] === WORKBOOKS_STAGING_DATABASE && $identity[1] === $profile['uuid']
                && is_string($identity[2]) && strrpos($identity[2], '@') === strlen($profile['user'])
                && str_starts_with($identity[2], $profile['user']));
            if ($sakura !== null) {
                self::require($identity[2] === self::SAKURA_ACCOUNT && $identity[3] === $sakura['server_hostname']
                    && (string)$identity[4] === $profile['port']);
            }
            if ($checkGrants || $sakura !== null) {
                self::databaseGrants($driver, $sakura['allow_unescaped_grant'] ?? false);
            }
            if ($sakura !== null) {
                $visible = array_column($driver->execute('SHOW DATABASES')->fetchAll('num'), 0);
                $allowed = [WORKBOOKS_STAGING_DATABASE, 'information_schema', 'performance_schema'];
                self::require(in_array(WORKBOOKS_STAGING_DATABASE, $visible, true) && !array_diff($visible, $allowed));
            }
        }
    }

    private static function databaseGrants(Mysql $driver, bool $allowUnescaped): void
    {
        self::require($driver->execute('SELECT CURRENT_ROLE()')->fetchColumn(0) === 'NONE');
        $partialRevokes = $driver->execute('SELECT @@GLOBAL.partial_revokes')->fetchColumn(0);
        self::require(in_array($partialRevokes, [0, '0', 1, '1'], true));
        $literal = (int)$partialRevokes === 1;
        // Bare SHOW GRANTS includes mandatory roles for the current user.
        $grants = array_column($driver->execute('SHOW GRANTS')->fetchAll('num'), 0);
        if ($allowUnescaped && !$literal) {
            $recipient = '`' . WORKBOOKS_STAGING_DATABASE . '`@`%`';
            $expected = [
                'GRANT ALL PRIVILEGES ON `' . WORKBOOKS_STAGING_DATABASE . '`.* TO ' . $recipient,
                'GRANT USAGE ON *.* TO ' . $recipient,
            ];
            sort($grants, SORT_STRING);
            if ($grants === $expected) {
                return;
            }
        }

        $database = $literal ? WORKBOOKS_STAGING_DATABASE : strtr(WORKBOOKS_STAGING_DATABASE, ['_' => '\_', '%' => '\%']);
        $scope = preg_quote(' ON ' . chr(96) . $database . chr(96) . '.* TO ', '~');
        $schemaGrant = false;
        foreach ($grants as $grant) {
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
