<?php
declare(strict_types=1);

namespace App\Service\Release;

use App\Poc07\AtomicFile;
use App\Service\MaterialImages;
use Cake\Database\Driver\Mysql;
use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use WorkbooksPrivateJson;

final class GuestBackupRecord
{
    private const ROW_COUNTS = [
        'certifications', 'questions', 'exam_questions', 'materials', 'media_assets', 'policy_versions',
    ];

    /** Gather non-sensitive counts from the same drained generation as the dump.
     *
     * @return array<string,string>
     */
    public static function counts(Mysql $db): array
    {
        $tables = self::ROW_COUNTS;
        if ($db->execute('SELECT 1 FROM cake_migrations WHERE version=20261211000001')->fetchColumn(0) !== false) {
            $tables = [...$tables, ...GuestDataInventory::REGISTRATION_TABLES];
        }
        if (GuestDataInventory::catalogInstalled($db)) {
            $tables = [...$tables, ...array_keys(GuestDataInventory::CATALOG_COLUMNS)];
        }
        if (GuestDataInventory::autProductionInstalled($db)) {
            $tables = [...$tables, ...array_keys(GuestDataInventory::AUT_PRODUCTION_COLUMNS)];
        }
        if (GuestDataInventory::announcementsInstalled($db)) {
            $tables[] = 'announcements';
        }
        if (GuestDataInventory::questionGroupsInstalled($db)) {
            $tables = [...$tables, ...GuestDataInventory::QUESTION_GROUP_TABLES];
        }
        $selects = array_map(static fn(string $table): string => "(SELECT COUNT(*) FROM `$table`)", $tables);
        $row = $db->execute('SELECT /*+ MAX_EXECUTION_TIME(10000) */ ' . implode(',', $selects))->fetch('num');
        if (!$row) {
            throw new RuntimeException('Production backup counts are unavailable.');
        }

        return array_combine($tables, array_map('strval', $row));
    }

    /** Validate a complete snapshot ID against its bound operational catalogue.
     *
     * @return array{array<string,string>,string}
     */
    public static function verify(string $snapshot): array
    {
        ProductionGuest::requireDigest($snapshot);
        $directory = ProductionGuest::DIRECTORY . '/snapshots';
        WorkbooksPrivateJson::directory($directory);
        [$row, $digest] = WorkbooksPrivateJson::read("$directory/$snapshot.json");
        [$life, $lifecycle] = ProductionGuest::lifecycle();
        if (
            ($row['snapshot'] ?? '') !== $snapshot || ($row['environment'] ?? '') !== 'production'
            || ($row['lifecycle'] ?? '') !== $lifecycle || ($row['generation'] ?? '') !== $life['generation']
            || ($row['database'] ?? '') !== $life['database'] || ($row['member_data'] ?? '') !== 'zero'
            || !hash_equals(self::keyGeneration(), $row['key_generation'] ?? '')
        ) {
            throw new RuntimeException('Production snapshot provenance mismatch.');
        }

        return [$row, $digest];
    }

    /**
     * Verify that the catalogued snapshot is still in the production repository.
     *
     * @param string $snapshot Complete restic snapshot ID.
     * @param array<string,string> $record The approved catalogue.
     * @param resource $deploy Deployment lock.
     * @param resource $gate Exclusive guest lock.
     */
    public static function available(string $snapshot, array $record, $deploy, $gate): void
    {
        ProductionGuest::requireDigest($snapshot);
        $output = tmpfile();
        if ($output === false) {
            throw new RuntimeException('Production backup lookup is unavailable.');
        }
        try {
            $process = proc_open([...self::restic(), 'snapshots', '--json', $snapshot], [
                ['file', '/dev/null', 'r'], $output, ['file', '/dev/null', 'w'], $deploy, $gate,
            ], $pipes, WORKBOOKS_PRODUCTION_ROOT);
            if (!is_resource($process) || proc_close($process) !== 0 || !rewind($output)) {
                throw new RuntimeException('Production backup lookup failed.');
            }
            $matches = json_decode(stream_get_contents($output, 65536), true, flags: JSON_THROW_ON_ERROR);
            if (
                !is_array($matches) || count($matches) !== 1 || ($matches[0]['id'] ?? '') !== $snapshot
                || ($matches[0]['hostname'] ?? '') !== 'workbooks-production'
                || !is_array($matches[0]['tags'] ?? null)
                || count($matches[0]['tags']) !== 2
                || array_diff(['production', 'workbooks-' . $record['mode']], $matches[0]['tags'])
            ) {
                throw new RuntimeException('Production backup snapshot is unavailable.');
            }
        } finally {
            fclose($output);
        }
    }

    /** @return list<string> Fixed production restic command and private repository. */
    public static function restic(): array
    {
        $base = ProductionGuest::PRIVATE_ROOT;
        WorkbooksPrivateJson::directory($base . '/restic-repository');
        fclose(WorkbooksPrivateJson::open($base . '/restic-password'));
        $tool = '/home/heibon-salaryman/.shikakumo-tools/bin/restic';
        if (realpath($tool) !== $tool || !is_file($tool) || !is_executable($tool)) {
            throw new RuntimeException('Production restic is unavailable.');
        }

        return [
            $tool, '--no-cache', '--repo', $base . '/restic-repository', '--password-file', $base . '/restic-password',
        ];
    }

    /** The key-generation label is random and independent of the password. */
    public static function keyGeneration(): string
    {
        [$key] = WorkbooksPrivateJson::read(ProductionGuest::DIRECTORY . '/backup-key.json');
        ProductionGuest::requireDigest($key['generation'] ?? '');

        return $key['generation'];
    }

    /** Enumerate only approved media names and validate the DB references against those bytes.
     *
     * @return array<string,string>
     */
    public static function media(
        string $public,
        string $media,
        string $policies,
        Mysql $db,
        bool $restored = false,
    ): array {
        $result = [];
        $catalogImages = MaterialImages::inventory($db, $media, GuestDataInventory::catalogInstalled($db));
        foreach (
            [
            'public' => [$public, '~\A[a-zA-Z0-9_/-]+\.(?:png|jpe?g|webp)\z~'],
            'media' => [$media, '~\Aimages/[a-zA-Z0-9_-]+\.(?:png|jpe?g|webp)\z~'],
            'policies' => [$policies, '~\A[a-f0-9]{64}\.txt\z~'],
            ] as $kind => [$root, $pattern]
        ) {
            if (realpath($root) !== $root || !is_dir($root)) {
                throw new RuntimeException('Production backup media root is unavailable.');
            }
            $directory = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
            $selected = new RecursiveCallbackFilterIterator(
                $directory,
                static fn(SplFileInfo $file): bool => !($kind === 'media' && $file->isDir() && !$file->isLink()
                    && ($file->getPathname() === "$root/" . MaterialImages::DIRECTORY
                        || (!$restored && $file->getPathname() === "$root/imports"))),
            );
            $entries = new RecursiveIteratorIterator($selected, RecursiveIteratorIterator::SELF_FIRST);
            foreach ($entries as $file) {
                $path = $file->getPathname();
                if (!is_string($path)) {
                    throw new RuntimeException('Production backup media path is unavailable.');
                }
                $name = substr($path, strlen($root) + 1);
                if ($file->isLink() || realpath($path) !== $path) {
                    throw new RuntimeException('Production backup media path is unsafe.');
                }
                if ($file->isDir() && ($kind === 'public' || ($kind === 'media' && $name === 'images'))) {
                    continue;
                }
                if (
                    !$restored && $kind === 'policies'
                    && in_array($name, ['terms-draft.txt', 'privacy-draft.txt'], true)
                    && $file->isFile()
                ) {
                    continue;
                }
                if (!$file->isFile() || (lstat($path)['nlink'] ?? 0) !== 1 || !preg_match($pattern, $name)) {
                    throw new RuntimeException('Production media inventory is unclassified.');
                }
                $hash = hash_file('sha256', $path);
                if ($hash === false || ($kind === 'policies' && $name !== "$hash.txt")) {
                    throw new RuntimeException('Production backup media hash mismatch.');
                }
                $result["$kind/$name"] = $hash;
            }
        }

        $images = $db->execute("SELECT storage_path, LOWER(HEX(content_hash)) FROM media_assets
            WHERE BINARY media_type='IMAGE'")->fetchAll('num');
        foreach ($images as [$path, $hash]) {
            if (!is_string($hash) || ($result["media/$path"] ?? '') !== $hash) {
                throw new RuntimeException('Production backup image reference mismatch.');
            }
        }
        foreach ($catalogImages as $path => $hash) {
            $result["media/$path"] = $hash;
        }
        $documents = $db->execute('SELECT LOWER(HEX(content_hash)) FROM policy_versions')->fetchAll('num');
        foreach ($documents as [$hash]) {
            if (!is_string($hash) || ($result["policies/$hash.txt"] ?? '') !== $hash) {
                throw new RuntimeException('Production backup policy reference mismatch.');
            }
        }
        ksort($result, SORT_STRING);

        return $result;
    }

    /** Record manual and daily snapshots separately by ID, preserving prior manual generations.
     *
     * @param array<string,string> $manifest Snapshot manifest.
     */
    public static function save(string $snapshot, array $manifest): void
    {
        ProductionGuest::requireDigest($snapshot);
        $directory = ProductionGuest::DIRECTORY . '/snapshots';
        WorkbooksPrivateJson::directory($directory);
        $path = "$directory/$snapshot.json";
        if (file_exists($path) || is_link($path)) {
            throw new RuntimeException('Production backup snapshot record already exists.');
        }
        AtomicFile::replace($path, json_encode($manifest + ['snapshot' => $snapshot], JSON_THROW_ON_ERROR));
    }
}
