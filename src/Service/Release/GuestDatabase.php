<?php
declare(strict_types=1);

namespace App\Service\Release;

use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use PDO;
use RuntimeException;
use WorkbooksPrivateJson;

final class GuestDatabase
{
    public const LIVE = 'heibon-salaryman_workbooks';
    public const RESTORE = 'heibon-salaryman_workbooks_rst';
    private const HOST = 'mysql3120.db.sakura.ne.jp';
    private const SHARED_RESTORE_UUID = 'a8cb78c3-e172-11f1-a547-5254008f6afc';

    /** Load the separately approved profile for the one named operation.
     *
     * @return array<string,string>
     */
    public static function profile(string $directory, bool $restore = false): array
    {
        [$profile] = WorkbooksPrivateJson::read($directory . ($restore ? '/restore-db.json' : '/live-db.json'));
        $database = $restore ? self::RESTORE : self::LIVE;
        $excludedUser = $restore ? self::LIVE : self::RESTORE;
        $accountPrefix = preg_quote($profile['user'] ?? '', '/');
        if (
            ($profile['database'] ?? null) !== $database || ($profile['host'] ?? null) !== self::HOST
            || !preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $profile['uuid'] ?? '')
            || !preg_match('/\A[A-Za-z0-9_.-]{1,255}\z/', $profile['server_hostname'] ?? '')
            || !preg_match('/\A[1-9][0-9]{0,4}\z/', $profile['port'] ?? '') || (int)$profile['port'] > 65535
            || !in_array($profile['allow_unescaped_grant'] ?? '', ['yes', 'no'], true)
            || ($restore && $profile['allow_unescaped_grant'] === 'yes' && !self::sharedRestoreIdentity($profile))
            || !preg_match('/\A[A-Za-z0-9_.-]+\z/', $profile['user'] ?? '')
            || in_array($profile['user'], ['heibon-salaryman_workbooks_stg', $excludedUser], true)
            || !preg_match('/\A' . $accountPrefix . '@[A-Za-z0-9_.:%-]+\z/', $profile['account'] ?? '')
            || !preg_match('/\A[0-9a-f]{64}\z/', $profile['grants'] ?? '')
        ) {
            throw new RuntimeException('Guest database profile is unapproved.');
        }

        return $profile;
    }

    /** Return the digest of the approved connection identity; the password is never included.
     *
     * @param array<string,string> $profile Approved database profile.
     */
    public static function digest(array $profile): string
    {
        ksort($profile, SORT_STRING);

        return hash('sha256', json_encode($profile, JSON_THROW_ON_ERROR));
    }

    /** Check both configurations before connecting, then check every distinct connection.
     *
     * @param array<string,string> $profile Approved database profile.
     */
    public static function verify(Connection $db, array $profile): string
    {
        $writer = $db->getWriteDriver();
        $reader = $db->getReadDriver();
        $drivers = $writer === $reader ? [$writer] : [$writer, $reader];
        foreach ($drivers as $driver) {
            $config = $driver->config();
            if (
                !$driver instanceof Mysql || ($config['database'] ?? '') !== $profile['database']
                || ($config['host'] ?? '') !== $profile['host'] || ($config['username'] ?? '') !== $profile['user']
                || (string)($config['port'] ?? '') !== $profile['port'] || !empty($config['unix_socket'])
                || !empty($config['init']) || !empty($config['persistent'])
                || !empty($config['flags'][PDO::ATTR_PERSISTENT])
                || isset($config['flags'][PDO::MYSQL_ATTR_INIT_COMMAND])
                || !in_array($config['timezone'] ?? '', ['UTC', '+00:00', '+0:00'], true)
            ) {
                throw new RuntimeException('Guest database configuration mismatch.');
            }
        }
        $version = null;
        foreach ($drivers as $driver) {
            $row = $driver->execute('SELECT /*+ MAX_EXECUTION_TIME(2000) */ DATABASE(), @@server_uuid, CURRENT_USER(),
                @@hostname, @@port, @@session.time_zone, CURRENT_ROLE(), @@GLOBAL.partial_revokes,
                VERSION(), TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), NOW())')->fetch('num');
            if (
                !$row || array_slice($row, 0, 4) !== [
                    $profile['database'], $profile['uuid'], $profile['account'], $profile['server_hostname'],
                ] || (string)$row[4] !== $profile['port'] || !in_array($row[5], ['UTC', '+00:00'], true)
                || $row[6] !== 'NONE' || !in_array((string)$row[7], ['0', '1'], true)
                || !preg_match('/\A(8\.0\.46|8\.4\.13)(?:[-+][A-Za-z0-9.+-]+)?\z/', $row[8], $match)
                || (int)$row[9] !== 0 || ($version !== null && $version !== $match[1])
            ) {
                throw new RuntimeException('Guest database identity mismatch.');
            }
            $version = $match[1];
            $grants = array_column($driver->execute('SHOW GRANTS')->fetchAll('num'), 0);
            self::verifyGrants($profile, $grants, (string)$row[7] === '1');
            $visible = array_column($driver->execute('SHOW DATABASES')->fetchAll('num'), 0);
            if (
                !in_array($profile['database'], $visible, true)
                || array_diff($visible, [$profile['database'], 'information_schema', 'performance_schema'])
            ) {
                throw new RuntimeException('Guest database visibility mismatch.');
            }
        }

        return $version;
    }

    /** STG-J03/J04 exact schema scope, including individually approved shared-host spelling.
     *
     * @param array<string,string> $profile Approved database profile.
     * @param list<string> $grants Observed grants.
     */
    public static function verifyGrants(array $profile, array $grants, bool $literal): void
    {
        sort($grants, SORT_STRING);
        [$user, $host] = explode('@', $profile['account'], 2);
        $database = $profile['database'];
        $scope = $literal ? $database : strtr($database, ['_' => '\\_', '%' => '\\%']);
        $scopes = [$scope];
        // The wildcard spelling is only accepted for the exact audited two-row form.
        if (
            !$literal && $profile['allow_unescaped_grant'] === 'yes'
            && ($database === self::LIVE || self::sharedRestoreIdentity($profile))
        ) {
            $scopes[] = $database;
        }
        $recipient = "`$user`@`$host`";
        $usage = "GRANT USAGE ON *.* TO $recipient";
        $valid = false;
        foreach ($scopes as $name) {
            $privileges = '[A-Z]+(?: [A-Z]+)*(?:, [A-Z]+(?: [A-Z]+)*)*';
            $pattern = $name === $database && !$literal ? 'ALL PRIVILEGES' : $privileges;
            $suffix = preg_quote(" ON `$name`.* TO $recipient", '~');
            $valid = $valid || (
                count($grants) === 2 && in_array($usage, $grants, true)
                && count(preg_grep('~\AGRANT ' . $pattern . $suffix . '\z~', $grants) ?: []) === 1
            );
        }
        if (!$valid || !hash_equals($profile['grants'], hash('sha256', implode("\n", $grants) . "\n"))) {
            throw new RuntimeException('Guest database grants mismatch.');
        }
    }

    /**
     * Limit the restored database's wildcard exception to the reported Sakura account and server.
     *
     * @param array<string,string> $profile Approved database profile.
     */
    private static function sharedRestoreIdentity(array $profile): bool
    {
        return ($profile['database'] ?? '') === self::RESTORE && ($profile['user'] ?? '') === self::RESTORE
            && ($profile['account'] ?? '') === self::RESTORE . '@%' && ($profile['host'] ?? '') === self::HOST
            && ($profile['uuid'] ?? '') === self::SHARED_RESTORE_UUID;
    }
}
