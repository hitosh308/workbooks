<?php
declare(strict_types=1);

namespace App\Service\Release;

use App\Poc07\AtomicFile;
use App\Service\Content\Queue\QueueDocument;
use App\Service\Drive\Aut017Preservation;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\Datasource\ConnectionManager;
use FilesystemIterator;
use Migrations\Migrations;
use PDO;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use WorkbooksPrivateJson;

final class GuestRestore
{
    /** Verify a snapshot by importing into the separately approved, explicitly empty DB. */
    public static function verify(Connection $live, string $snapshot): void
    {
        GuestMaintenance::run('restore', $live, ['snapshot' => $snapshot], static function (
            array $binding,
            array $approval,
            $deploy,
            $gate,
        ) use ($snapshot): void {
            [$record, $digest] = GuestBackupRecord::verify($snapshot);
            $profile = GuestDatabase::profile(ProductionGuest::DIRECTORY, restore: true);
            [$credentials] = WorkbooksPrivateJson::read(ProductionGuest::DIRECTORY . '/restore-credentials.json');
            if (
                ($approval['catalogue'] ?? '') !== $digest
                || ($approval['destination'] ?? '') !== GuestDatabase::digest($profile)
                || !is_string($credentials['password'] ?? null) || $credentials['password'] === ''
                || ($credentials['profile'] ?? '') !== $approval['destination']
            ) {
                throw new RuntimeException('Production restore approval does not match.');
            }
            $db = new Connection([
                'driver' => Mysql::class, 'host' => $profile['host'], 'port' => (int)$profile['port'],
                'database' => $profile['database'], 'username' => $profile['user'],
                'password' => $credentials['password'], 'timezone' => '+00:00', 'encoding' => 'utf8mb4',
                'persistent' => false, 'flags' => [PDO::MYSQL_ATTR_MULTI_STATEMENTS => false],
            ]);
            $version = GuestDatabase::verify($db, $profile);
            $writer = $db->getWriteDriver();
            if (!$writer instanceof Mysql) {
                throw new RuntimeException('Dedicated restore database is unavailable.');
            }
            $snapshotSha = $record['deployed_sha'] ?? '';
            if (!preg_match('/\A[0-9a-f]{40}\z/', $snapshotSha)) {
                throw new RuntimeException('Production restore code SHA is unavailable.');
            }
            $archive = ProductionGuest::DIRECTORY . '/restore-' . $snapshot;
            if (!mkdir($archive, 0700)) {
                throw new RuntimeException('Production restore work directory is unavailable.');
            }
            $git = ['git', '--no-optional-locks', '-c', 'core.hooksPath=/dev/null'];
            self::command([...$git, 'merge-base', '--is-ancestor', $snapshotSha, $binding['sha']], $deploy, $gate);
            $lock = self::command([...$git, 'show', "$snapshotSha:composer.lock"], $deploy, $gate);
            if (!hash_equals($record['composer'] ?? '', hash('sha256', $lock))) {
                throw new RuntimeException('Production restore Composer lock mismatch.');
            }
            GuestBackupRecord::available($snapshot, $record, $deploy, $gate);
            self::command(
                [...GuestBackupRecord::restic(), 'restore', $snapshot, '--verify', '--target', $archive],
                $deploy,
                $gate,
            );
            $work = $archive . '/.workbooks-private/backup-work';
            [$restored] = WorkbooksPrivateJson::read($work . '/manifest.json');
            unset($record['snapshot']);
            $mediaFile = $work . '/media.json';
            $sql = $work . '/database.sql';
            if (
                $record !== $restored || !hash_equals($record['sql'] ?? '', (string)hash_file('sha256', $sql))
                || !hash_equals($record['media'] ?? '', (string)hash_file('sha256', $mediaFile))
                || ($record['session_tables_schema_only'] ?? '') !== 'admin_sessions,member_sessions'
            ) {
                throw new RuntimeException('Production restore manifest mismatch.');
            }
            $contents = file_get_contents($mediaFile);
            if ($contents === false) {
                throw new RuntimeException('Production restore media catalogue is unavailable.');
            }
            $media = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($media)) {
                throw new RuntimeException('Production restore media catalogue is invalid.');
            }
            $aut017Manifest = $work . '/' . Aut017Preservation::FILE;
            $aut017 = is_file($aut017Manifest) ? QueueDocument::read($aut017Manifest, 16777216) : [];
            self::verifyFiles($archive, $media, $aut017);
            $history = explode(',', $record['migration']);
            $generation = count($history);
            GuestRestoreSql::import($writer, $sql, $generation);
            if (
                GuestSchema::verify($writer, $version, expectedGeneration: $generation) !== $history
                || GuestBackupRecord::counts($writer)
                    !== json_decode($record['counts'], true, flags: JSON_THROW_ON_ERROR)
                || $writer->execute('SELECT 1 FROM admin_sessions LIMIT 1')->fetchColumn(0) !== false
            ) {
                throw new RuntimeException('Production restore database does not match its catalogue.');
            }
            $verifiedAut017 = Aut017Preservation::verifyRestored(
                $db,
                "$archive/.workbooks-private",
                $aut017Manifest,
                'production',
            );
            if (!empty($verifiedAut017['unconfirmed']) || ($verifiedAut017['temporary_work'] ?? false)) {
                throw new RuntimeException('Production restored AUT-017 references require reconciliation.');
            }
            GuestDataInventory::check($writer, history: false);
            $roots = self::roots($archive);
            foreach ($roots as $path) {
                if (!is_dir($path) && !mkdir($path, 0700, true)) {
                    throw new RuntimeException('Production restore media directory is unavailable.');
                }
            }
            $actualMedia = GuestBackupRecord::media(
                $roots['public'],
                $roots['media'],
                $roots['policies'],
                $writer,
                true,
            );
            if ($actualMedia !== $media) {
                throw new RuntimeException('Production restored media inventory mismatch.');
            }
            if (
                $binding['sha'] !== ProductionGuest::FIRST_SHA && $generation < GuestDataInventory::LATEST_GENERATION
            ) {
                if (
                    self::command(
                        [...$git, 'status', '--porcelain', '--untracked-files=all', '--', 'config/Migrations'],
                        $deploy,
                        $gate,
                    ) !== ''
                ) {
                    throw new RuntimeException('Production restore migration files are unapproved.');
                }
                self::migrateVerifiedDatabase($db, $version);
            }
            self::cleanVerifiedWork($archive);
            $proof = $binding + [
                'snapshot' => $snapshot, 'catalogue' => $digest, 'destination' => $approval['destination'],
                'at' => gmdate('c'), 'result' => 'passed',
            ];
            AtomicFile::replace(
                ProductionGuest::DIRECTORY . "/snapshots/$snapshot.verified.json",
                json_encode($proof, JSON_THROW_ON_ERROR),
            );
        });
    }

    /** Advance only the verified dedicated destination, after matching the source snapshot. */
    private static function migrateVerifiedDatabase(Connection $db, string $version): void
    {
        $name = 'guest_restore_migration';
        ConnectionManager::setConfig($name, ['className' => Connection::class] + $db->config());
        try {
            if (
                !(new Migrations())->migrate([
                'connection' => $name, 'target' => (int)GuestDataInventory::SOURCE_PUBLIC_LINKS_MIGRATION,
                ])
            ) {
                throw new RuntimeException('Production isolated restore migration failed.');
            }
            $writer = $db->getWriteDriver();
            if (!$writer instanceof Mysql) {
                throw new RuntimeException('Dedicated restore database is unavailable.');
            }
            GuestSchema::verify($writer, $version);
            GuestDataInventory::check($writer, history: false);
        } finally {
            ConnectionManager::drop($name);
        }
    }

    /**
     * @return array{public:string,media:string,policies:string}
     */
    private static function roots(string $archive): array
    {
        return [
            'public' => "$archive/www/workbooks/img",
            'media' => "$archive/.workbooks-private/media",
            'policies' => "$archive/.workbooks-private/policies",
        ];
    }

    /**
     * Verify hashes and the exact set of restored files.
     *
     * @param array<string,string> $media Expected media paths and hashes.
     * @param array<string,mixed> $aut017 AUT preservation inventory.
     */
    private static function verifyFiles(string $archive, array $media, array $aut017): void
    {
        $roots = self::roots($archive);
        $expected = [
            "$archive/.workbooks-private/backup-work/database.sql",
            "$archive/.workbooks-private/backup-work/manifest.json",
            "$archive/.workbooks-private/backup-work/media.json",
        ];
        if ($aut017 !== []) {
            $expected[] = "$archive/.workbooks-private/backup-work/" . Aut017Preservation::FILE;
            foreach ($aut017['files'] as $name => $hash) {
                if (basename($name) !== $name) {
                    throw new RuntimeException('Production AUT-017 archive path is unapproved.');
                }
                $path = "$archive/.workbooks-private/drive-work/$name";
                if (realpath($path) !== $path || hash_file('sha256', $path) !== $hash) {
                    throw new RuntimeException('Production restored AUT-017 original mismatch.');
                }
                $expected[] = $path;
            }
        }
        foreach ($media as $name => $hash) {
            if (!preg_match('~\A(public|media|policies)/([a-zA-Z0-9_/-]+\.[a-z0-9]+)\z~', $name, $match)) {
                throw new RuntimeException('Production restore path is unapproved.');
            }
            ProductionGuest::requireDigest($hash);
            $path = $roots[$match[1]] . '/' . $match[2];
            if (realpath($path) !== $path || !is_file($path) || hash_file('sha256', $path) !== $hash) {
                throw new RuntimeException('Production restored file does not match its catalogue.');
            }
            $expected[] = $path;
        }
        $actual = [];
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($archive, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($entries as $file) {
            if ($file->isLink()) {
                throw new RuntimeException('Production restore path is unsafe.');
            }
            if (!$file->isDir()) {
                $actual[] = $file->getPathname();
            }
        }
        sort($expected, SORT_STRING);
        sort($actual, SORT_STRING);
        if ($actual !== $expected) {
            throw new RuntimeException('Production restore files are unclassified.');
        }
    }

    /**
     * Remove only the newly verified readback directory.
     */
    private static function cleanVerifiedWork(string $archive): void
    {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($archive, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            if (!($file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname()))) {
                throw new RuntimeException('Production restore work cleanup failed.');
            }
        }
        if (!rmdir($archive)) {
            throw new RuntimeException('Production restore work cleanup failed.');
        }
    }

    /**
     * Run a fixed command with inherited maintenance locks.
     *
     * @param list<string> $args Command and arguments.
     * @param resource $deploy Deployment lock.
     * @param resource $gate Exclusive guest lock.
     */
    private static function command(array $args, $deploy, $gate): string
    {
        $output = tmpfile();
        if ($output === false) {
            throw new RuntimeException('Production restore command unavailable.');
        }
        try {
            $command = proc_open($args, [
                ['file', '/dev/null', 'r'], $output, ['file', '/dev/null', 'w'], $deploy, $gate,
            ], $pipes, WORKBOOKS_PRODUCTION_ROOT);
            if (!is_resource($command) || proc_close($command) !== 0 || !rewind($output)) {
                throw new RuntimeException('Production restore command failed.');
            }

            return stream_get_contents($output, 1048576);
        } finally {
            fclose($output);
        }
    }
}
