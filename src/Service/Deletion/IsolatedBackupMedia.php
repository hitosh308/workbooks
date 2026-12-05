<?php
declare(strict_types=1);

namespace App\Service\Deletion;

use App\Poc07\AtomicFile;
use Cake\Database\Connection;
use Closure;

// Filesystem and child-process failures produce content-free failures.
// phpcs:disable Generic.PHP.NoSilencedErrors
final class IsolatedBackupMedia
{
    private const DUMP = 'mysqldump-single-transaction:';

    /** Bind media operations to the socket-only isolated writer. */
    public function __construct(private readonly Connection $db)
    {
    }

    /** Capture the isolated DB and register the real file before writing any dump bytes. */
    public function acquire(string $id): void
    {
        $this->run(function ($fence, $catalog, $keys, $directory, $generation) use ($id): void {
            $state = $keys->read();
            $path = $this->path($directory, $id);
            $this->db->begin();
            try {
                $required = WithdrawalDeletionReceipts::requiredGenerations($this->db, $state);
                $nonTransactional = $this->db->execute(
                    "SELECT COUNT(*) FROM information_schema.TABLES
                    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND ENGINE <> 'InnoDB'",
                )->fetchColumn(0);
                if ((string)$nonTransactional !== '0') {
                    throw self::unavailable();
                }
                $boundary = self::DUMP . $state['boundary'] . ':' . $generation;
                $catalog->begin($generation, $id, 'dump', $id . '.sql', [], time());
                $fence->requireCurrent($generation);
                $digest = $this->write($path, fn($output) => $this->dump($output));
                $catalog->finish($generation, $id, time(), $boundary, $required, $digest);
            } finally {
                $this->db->rollback(true);
            }
        });
    }

    /** Copy a verified full dump or its verified derivative, carrying forward the acquisition boundary and keys. */
    public function copy(string $source, string $id): void
    {
        $this->copyMedia($source, $id, null);
    }

    /** Stage an independently selected acquisition boundary as a tracked restore work file. */
    public function stageRestore(string $source, string $id, string $boundary): void
    {
        $this->copyMedia($source, $id, $boundary);
    }

    /** Register and reproduce bytes under the same fence as key management. */
    private function copyMedia(string $source, string $id, ?string $boundary): void
    {
        $this->run(function (
            $fence,
            $catalog,
            $keys,
            $directory,
            $generation,
            $entries,
        ) use (
            $source,
            $id,
            $boundary,
        ): void {
            $parent = $entries[$source] ?? null;
            if ($parent === null || $parent['recoverability'] !== 'available') {
                throw self::unavailable();
            }
            $kind = 'derived';
            if ($boundary !== null) {
                $state = $keys->read();
                $available = [$state['generation']];
                if ($state['previous'] !== null) {
                    $available[] = $state['generation'] - 1;
                }
                if (
                    $parent['boundary'] !== $boundary
                    || !str_starts_with($boundary, self::DUMP . $state['boundary'] . ':')
                    || array_diff($parent['keyGenerations'], $available) !== []
                ) {
                    throw self::unavailable();
                }
                $kind = 'restore';
            }
            $path = $this->path($directory, $id);
            $catalog->begin($generation, $id, $kind, $id . '.sql', [$source], time());
            $fence->requireCurrent($generation);
            $input = @fopen($this->path($directory, $source), 'rb');
            if ($input === false) {
                throw self::unavailable();
            }
            try {
                $digest = $this->write($path, static fn($output) => stream_copy_to_stream($input, $output) > 0);
            } finally {
                fclose($input);
            }
            if (!hash_equals($parent['digest'], $digest)) {
                throw self::unavailable();
            }
            $catalog->finish($generation, $id, time(), $parent['boundary'], $parent['keyGenerations'], $digest);
        });
    }

    /** Erase only an expired file in the isolated inventory and verify durable absence. */
    public function erase(string $id): void
    {
        $this->run(function ($fence, $catalog, $keys, $directory, $generation, $entries) use ($id): void {
            $entry = $entries[$id] ?? null;
            if ($entry === null || $entry['retainUntil'] > time()) {
                throw self::unavailable();
            }
            if ($entry['recoverability'] === 'erased') {
                return;
            }
            $path = $this->path($directory, $id);
            $file = @fopen($path, 'r+be');
            if ($file === false) {
                throw self::unavailable();
            }
            try {
                $fence->requireCurrent($generation);
                if (!@ftruncate($file, 0) || !@fflush($file) || !@fsync($file)) {
                    throw self::unavailable();
                }
            } finally {
                fclose($file);
            }
            $fence->requireCurrent($generation);
            if (!@unlink($path)) {
                throw self::unavailable();
            }
            AtomicFile::syncDirectory($directory);
            clearstatcache(true, $path);
            if (@lstat($path) !== false) {
                throw self::unavailable();
            }
            $catalog->recordErasure($generation, $id, $entry['digest'], time());
        });
    }

    /** Drop an unused previous key, or rotate and retain the current key as the sole previous key. */
    public function updateKeys(bool $rotate): void
    {
        $this->run(function ($fence, $catalog, $keys, $directory, $generation, $entries) use ($rotate): void {
            $state = $keys->read();
            $this->db->begin();
            try {
                $required = WithdrawalDeletionReceipts::requiredGenerations($this->db, $state);
                foreach ($entries as $entry) {
                    if ($entry['recoverability'] === 'available') {
                        $required = array_merge($required, $entry['keyGenerations']);
                    }
                }
                if (array_diff($required, [$state['generation']]) !== []) {
                    throw self::unavailable();
                }
                if ($rotate) {
                    if ($state['generation'] === PHP_INT_MAX) {
                        throw self::unavailable();
                    }
                    $state['generation']++;
                    $state['previous'] = $state['current'];
                    $state['current'] = bin2hex(random_bytes(32));
                } else {
                    $state['previous'] = null;
                }
                $keys->publish($fence, $generation, $state);
            } finally {
                $this->db->rollback(true);
            }
        });
    }

    /**
     * @param \Closure(\App\Service\Deletion\IsolatedRestoreFence, \App\Service\Deletion\IsolatedBackupCatalog,
     * \App\Service\Deletion\IsolatedReceiptKeys, string, int, array<string,
     * array{kind:string,parents:list<string>,startedAt:int,endedAt:int,retainUntil:int,boundary:string,
     * keyGenerations:list<int>,digest:string,recoverability:string,erasure?:mixed}>):void $work Protected operation.
     */
    private function run(Closure $work): void
    {
        MemberAdmission::manageReceipts($this->db, function (string $root, string $witness) use ($work): void {
            $fence = new IsolatedRestoreFence($root . '/restore', $this->db);
            $catalog = new IsolatedBackupCatalog(
                $fence,
                $root . '/restore/catalog',
                $witness . '/backup-catalog.sha256',
            );
            $media = $root . '/restore/media';
            $fence->run(function (int $generation) use ($fence, $catalog, $root, $witness, $media, $work): void {
                $mode = @fileperms($media);
                if (
                    !str_starts_with($media, '/dev/shm/') || realpath($media) !== $media
                    || !is_dir($media) || $mode === false || ($mode & 0077) !== 0
                ) {
                    throw self::unavailable();
                }
                $entries = $this->inventory($catalog, $media, $generation);
                $work($fence, $catalog, new IsolatedReceiptKeys($root, $witness), $media, $generation, $entries);
            });
        });
    }

    /**
     * Verify the entire closed inventory, including lineage, hashes, and erasure evidence.
     *
     * @return array<string, array{kind:string,parents:list<string>,startedAt:int,endedAt:int,retainUntil:int,
     * boundary:string,keyGenerations:list<int>,digest:string,recoverability:string,erasure?:mixed}>
     */
    private function inventory(IsolatedBackupCatalog $catalog, string $directory, int $generation): array
    {
        clearstatcache();
        $files = @scandir($directory);
        if ($files === false) {
            throw self::unavailable();
        }
        $entries = $catalog->read($generation);
        $known = ['.', '..'];
        $validated = [];
        foreach ($entries as $id => $entry) {
            $this->validateEntry($id, $entry, $generation);
            $validated[$id] = $entry;
            $path = $this->path($directory, $id);
            if ($entry['recoverability'] === 'erased') {
                if (@lstat($path) !== false) {
                    throw self::unavailable();
                }
            } else {
                $known[] = $id . '.sql';
                if (!hash_equals($entry['digest'], $this->digest($path))) {
                    throw self::unavailable();
                }
            }
        }
        if (array_diff($files, $known) !== []) {
            throw self::unavailable();
        }
        $this->verifyLineage($validated);

        return $validated;
    }

    /**
     * @phpstan-assert array{kind:string,parents:list<string>,startedAt:int,endedAt:int,retainUntil:int,boundary:string,
     * keyGenerations:list<int>,digest:string,recoverability:string,erasure?:mixed} $entry
     */
    private function validateEntry(string $id, mixed $entry, int $generation): void
    {
        if (
            !is_array($entry) || ($entry['location'] ?? null) !== $id . '.sql'
            || !in_array($entry['kind'] ?? null, ['dump', 'derived', 'restore'], true)
            || !is_array($entry['parents'] ?? null) || !array_is_list($entry['parents'])
            || !is_int($entry['startedAt'] ?? null) || $entry['startedAt'] < 1
            || !is_int($entry['endedAt'] ?? null) || $entry['endedAt'] < $entry['startedAt']
            || $entry['endedAt'] > time()
            || ($entry['retainUntil'] ?? null) !== $entry['endedAt'] + IsolatedBackupCatalog::RETENTION_SECONDS
            || !is_string($entry['boundary'] ?? null)
            || !preg_match(
                '/\Amysqldump-single-transaction:[0-9a-f]{32,128}:([1-9][0-9]*)\z/',
                $entry['boundary'],
                $boundary,
            )
            || (int)$boundary[1] >= $generation
            || !is_array($entry['keyGenerations'] ?? null) || !array_is_list($entry['keyGenerations'])
            || !is_string($entry['digest'] ?? null) || !preg_match('/\A[0-9a-f]{64}\z/', $entry['digest'])
            || !in_array($entry['recoverability'] ?? null, ['available', 'erased'], true)
        ) {
            throw self::unavailable();
        }
        foreach ($entry['keyGenerations'] as $key) {
            if (!is_int($key) || $key < 1) {
                throw self::unavailable();
            }
        }
        $proof = $entry['erasure'] ?? null;
        if (
            $entry['recoverability'] === 'erased' && (
            !is_array($proof) || ($proof['method'] ?? null) !== 'truncate-unlink'
            || ($proof['digest'] ?? null) !== $entry['digest']
            || !is_int($proof['fence'] ?? null) || $proof['fence'] < 1 || $proof['fence'] >= $generation
            || !is_int($proof['at'] ?? null) || $proof['at'] < $entry['retainUntil'] || $proof['at'] > time()
            )
        ) {
            throw self::unavailable();
        }
    }

    /**
     * @param array<string, array{kind:string,parents:list<string>,startedAt:int,endedAt:int,retainUntil:int,
     * boundary:string,keyGenerations:list<int>,digest:string,recoverability:string,erasure?:mixed}> $entries Inventory.
     */
    private function verifyLineage(array $entries): void
    {
        $seen = [];
        foreach ($entries as $id => $entry) {
            $source = $entry['parents'][0] ?? '';
            $parent = $seen[$source] ?? null;
            if (
                $entry['kind'] === 'dump' ? $entry['parents'] !== [] : (
                count($entry['parents']) !== 1 || $parent === null || $parent['endedAt'] > $entry['startedAt']
                || $parent['digest'] !== $entry['digest'] || $parent['boundary'] !== $entry['boundary']
                || $parent['keyGenerations'] !== $entry['keyGenerations']
                )
            ) {
                throw self::unavailable();
            }
            $seen[$id] = $entry;
        }
    }

    /** Resolve an opaque identifier within the managed media directory. */
    private function path(string $directory, string $id): string
    {
        if (!preg_match('/\A[a-z][a-z0-9_-]{0,79}\z/', $id)) {
            throw self::unavailable();
        }

        return $directory . '/' . $id . '.sql';
    }

    /** Require an unaliased private file before hashing it. */
    private function digest(string $path): string
    {
        $stat = @lstat($path);
        if ($stat === false || ($stat['mode'] & 0170077) !== 0100000 || $stat['nlink'] !== 1) {
            throw self::unavailable();
        }
        $digest = @hash_file('sha256', $path);
        if ($digest === false) {
            throw self::unavailable();
        }

        return $digest;
    }

    /** @param \Closure(resource):bool $write Stream producer. */
    private function write(string $path, Closure $write): string
    {
        $oldMask = umask(0077);
        try {
            $output = @fopen($path, 'xbe');
        } finally {
            umask($oldMask);
        }
        if ($output === false) {
            throw self::unavailable();
        }
        try {
            if (!$write($output) || !@fflush($output) || !@fsync($output)) {
                throw self::unavailable();
            }
        } finally {
            fclose($output);
        }
        AtomicFile::syncDirectory(dirname($path));

        return $this->digest($path);
    }

    /** @param resource $output Only the fence-owning PHP process may write to the medium. */
    private function dump($output): bool
    {
        $config = $this->db->config();
        $command = [
            'mysqldump', '--no-defaults', '--protocol=socket', '--socket=' . (string)$config['unix_socket'],
            '--user=' . (string)$config['username'], '--single-transaction', '--hex-blob', '--no-tablespaces',
            '--set-gtid-purged=OFF', '--skip-add-locks', 'dev004_sandbox',
        ];
        $process = @proc_open($command, [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['file', '/dev/null', 'w'],
        ], $pipes, null, ['PATH' => (string)getenv('PATH'), 'MYSQL_PWD' => (string)$config['password']]);
        if (!is_resource($process)) {
            throw self::unavailable();
        }
        try {
            $copied = stream_copy_to_stream($pipes[1], $output);
        } finally {
            fclose($pipes[1]);
            $status = proc_close($process);
        }

        return $copied > 0 && $status === 0;
    }

    /** Report inability to prove safe operation without exposing paths or keys. */
    private static function unavailable(): WithdrawalTransitionRejected
    {
        return new WithdrawalTransitionRejected('Isolated backup media or key transition unavailable');
    }
}
