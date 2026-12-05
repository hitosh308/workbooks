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
            $ledger = MemberAdmission::managementLedger($this->db);
            $tables = $this->tables();
            $this->requireNoStoredPrograms($this->db);
            $locked = implode(', ', array_map(static fn(string $table): string => "`$table` READ", $tables));
            $connection = $this->db->execute('SELECT CONNECTION_ID()')->fetchColumn(0);
            $this->db->execute('LOCK TABLES ' . $locked);
            try {
                $root = $ledger->latest();
                $schema = $this->schemaDigest($tables);
                $receipts = WithdrawalDeletionReceipts::acquisitionEvidence($this->db, $state, $ledger->scan($root));
                $boundary = self::DUMP . $state['boundary'] . ':' . $generation;
                $catalog->begin($generation, $id, 'dump', $id . '.sql', [], time());
                $fence->requireCurrent($generation);
                $digest = $this->write($path, fn($output) => $this->dump($output, $tables));
                if (
                    $this->db->execute('SELECT CONNECTION_ID()')->fetchColumn(0) !== $connection
                    || $ledger->latest()->fields() !== $root->fields()
                    || $this->schemaDigest($tables) !== $schema
                ) {
                    throw self::unavailable();
                }
                $catalog->finish($generation, $id, time(), $boundary, $receipts['keyGenerations'], $digest, [
                    'backupId' => $id,
                    'fence' => $generation,
                    'ledger' => $root->fields(),
                    'schema' => $schema,
                    'receipts' => $receipts['digest'],
                ]);
            } finally {
                $this->db->execute('UNLOCK TABLES');
            }
        });
    }

    /** @return list<string> Transactional tables to lock and dump. */
    private function tables(?Connection $db = null, bool $allowEmpty = false): array
    {
        $rows = ($db ?? $this->db)->execute(
            'SELECT TABLE_NAME, TABLE_TYPE, ENGINE FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME',
        )->fetchAll('num');
        $tables = [];
        foreach ($rows as [$name, $type, $engine]) {
            if ($type !== 'BASE TABLE' || $engine !== 'InnoDB' || !preg_match('/\A[a-z][a-z0-9_]*\z/', $name)) {
                throw self::unavailable();
            }
            $tables[] = $name;
        }

        return $tables !== [] || $allowEmpty ? $tables : throw self::unavailable();
    }

    /** @param list<string> $tables Tables selected for this acquisition. */
    private function schemaDigest(array $tables, ?IsolatedRestoreTarget $target = null): string
    {
        $db = $target?->connection() ?? $this->db;
        if ($target === null) {
            MemberDeletion::verifySchema($db);
        } else {
            MemberDeletion::verifyRestoreSchema($target);
        }
        $totals = $db->execute(
            "SELECT COUNT(DISTINCT TABLE_NAME), COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME NOT IN ('cake_migrations', 'cake_seeds')",
        )->fetch('num');
        if ($this->tables($db) !== $tables || $totals === false || array_map('intval', $totals) !== [33, 288]) {
            throw self::unavailable();
        }
        $digest = hash_init('sha256');
        foreach ($tables as $table) {
            $row = $db->execute("SHOW CREATE TABLE `$table`")->fetch('num');
            if ($row === false) {
                throw self::unavailable();
            }
            hash_update($digest, json_encode($row, JSON_THROW_ON_ERROR) . "\n");
        }

        return hash_final($digest);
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

    /** Import a staged work file into the provisioned isolated server under durable CLOSED. */
    public function applyRestore(string $id, string $workId): void
    {
        MemberAdmission::manageClosedRestore($this->db, function (
            string $root,
            string $witness,
            string $session,
            IsolatedRestoreFence $fence,
            int $generation,
        ) use (
            $id,
            $workId,
): void {
            $catalog = new IsolatedBackupCatalog(
                $fence,
                $root . '/restore/catalog',
                $witness . '/backup-catalog.sha256',
            );
            $directory = $root . '/restore/media';
            $entries = $this->inventory($catalog, $directory, $generation, true);
            $work = $entries[$workId] ?? null;
            if (
                $work === null || $work['kind'] !== 'restore' || $work['recoverability'] !== 'available'
                || !isset($work['acquisition'])
            ) {
                throw self::unavailable();
            }
            $keys = (new IsolatedReceiptKeys($root, $witness))->read();
            $available = [$keys['generation']];
            if ($keys['previous'] !== null) {
                $available[] = $keys['generation'] - 1;
            }
            if (
                !str_starts_with($work['boundary'], self::DUMP . $keys['boundary'] . ':')
                || array_diff($work['keyGenerations'], $available) !== []
            ) {
                throw self::unavailable();
            }
            $ledger = MemberAdmission::managementLedger($this->db);
            $latest = $ledger->latest();
            MemberAdmission::requireRestoreLedger($ledger, $witness, $latest);
            $ledger->requireSettled($latest);
            $proof = $work['acquisition'];
            $acquired = $ledger->scan(DeletionLedger::commit($proof['ledger']));
            $target = IsolatedRestoreTarget::open($this->db, $fence, $generation);
            try {
                $db = $target->connection();
                $tables = $this->tables($db, true);
                $existing = $catalog->read($generation)[$id] ?? null;
                if (($existing === null && $tables !== []) || array_diff($tables, $this->tables()) !== []) {
                    throw self::unavailable();
                }
                $this->requireNoStoredPrograms($db);
                $catalog->beginRestoreDatabase($generation, $id, $workId, $target->location(), $session, $latest);
                $path = $this->path($directory, $workId);
                $sql = @file_get_contents($path);
                if ($sql === false || !hash_equals($work['digest'], hash('sha256', $sql))) {
                    throw self::unavailable();
                }
                $this->applySql($target, $sql);
                $actual = WithdrawalDeletionReceipts::restoreEvidence($target, $keys, $acquired);
                if (
                    $this->schemaDigest($this->tables($db), $target) !== $proof['schema']
                    || $actual['digest'] !== $proof['receipts'] || $actual['keyGenerations'] !== $work['keyGenerations']
                ) {
                    throw self::unavailable();
                }
                $this->verifyRestoredReferences($db);
                $ledger->requireSettled($latest);
                $catalog->recordRestoreResult($generation, $id, 'sql-verified');
                $replay = MemberDeletion::replayRestore($target, $this->db, $latest, $acquired);
                if ($replay['missing'] > 0) {
                    $catalog->recordRestoreResult($generation, $id, 'evidence-insufficient');
                    throw self::unavailable();
                }
                if ($replay['removed'] > 0) {
                    $catalog->recordRestoreResult($generation, $id, 'replayed');
                }
            } finally {
                $target->close();
            }
        });
    }

    /** Reject SQL assets outside the ordinary transactional-table dump format. */
    private function requireNoStoredPrograms(Connection $db): void
    {
        if (
            (int)$db->execute(
                'SELECT (SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE())
                + (SELECT COUNT(*) FROM information_schema.EVENTS WHERE EVENT_SCHEMA = DATABASE())
                + (SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE())',
            )->fetchColumn(0) !== 0
        ) {
            throw self::unavailable();
        }
    }

    /** MySQL does not retroactively validate rows when restoring FOREIGN_KEY_CHECKS. */
    private function verifyRestoredReferences(Connection $db): void
    {
        $rows = $db->execute(
            'SELECT TABLE_NAME, CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME,
                    REFERENCED_TABLE_SCHEMA = DATABASE()
             FROM information_schema.KEY_COLUMN_USAGE
             WHERE CONSTRAINT_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL
             ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION',
        )->fetchAll('num');
        $references = [];
        foreach ($rows as [$table, $name, $column, $parent, $parentColumn, $local]) {
            if ((int)$local !== 1) {
                throw self::unavailable();
            }
            foreach ([$table, $column, $parent, $parentColumn] as $identifier) {
                if (!preg_match('/\A[a-z][a-z0-9_]*\z/i', $identifier)) {
                    throw self::unavailable();
                }
            }
            $references[$table][$name]['parent'] = $parent;
            $references[$table][$name]['match'][] = "p.`$parentColumn` = c.`$column`";
            $references[$table][$name]['present'][] = "c.`$column` IS NOT NULL";
            $references[$table][$name]['missing'] = "p.`$parentColumn` IS NULL";
        }
        foreach ($references as $table => $constraints) {
            foreach ($constraints as $constraint) {
                $parent = $constraint['parent'];
                $match = implode(' AND ', $constraint['match']);
                $present = implode(' AND ', $constraint['present']);
                $missing = $constraint['missing'];
                if (
                    $db->execute(
                        "SELECT 1 FROM `$table` c LEFT JOIN `$parent` p ON $match WHERE $present AND $missing LIMIT 1",
                    )->fetchColumn(0) !== false
                ) {
                    throw self::unavailable();
                }
            }
        }
    }

    /** Execute complete statements in the verified mysqldump format on the lease-owning connection. */
    private function applySql(IsolatedRestoreTarget $target, string $sql): void
    {
        $driver = $target->connection()->getWriteDriver();
        $statement = '';
        $offset = 0;
        while (($end = strpos($sql, "\n", $offset)) !== false) {
            $line = substr($sql, $offset, $end - $offset);
            $offset = $end + 1;
            if ($statement === '' && ($line === '' || str_starts_with($line, '--'))) {
                continue;
            }
            $statement .= $line . "\n";
            if (str_ends_with($line, ';')) {
                $driver->execute($statement)->closeCursor();
                $statement = '';
            }
        }
        if ($statement !== '' || $offset !== strlen($sql)) {
            throw self::unavailable();
        }
        $target->connection();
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
                    !isset($parent['acquisition'])
                    || $parent['boundary'] !== $boundary
                    || !str_starts_with($boundary, self::DUMP . $state['boundary'] . ':')
                    || array_diff($parent['keyGenerations'], $available) !== []
                ) {
                    throw self::unavailable();
                }
                MemberAdmission::managementLedger($this->db)->scan(DeletionLedger::commit(
                    $parent['acquisition']['ledger'],
                ));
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
            $catalog->finish(
                $generation,
                $id,
                time(),
                $parent['boundary'],
                $parent['keyGenerations'],
                $digest,
                $parent['acquisition'] ?? null,
            );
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
     * keyGenerations:list<int>,digest:string,recoverability:string,erasure?:mixed,acquisition?:array<string,mixed>}>):void $work Protected operation.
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
     * boundary:string,keyGenerations:list<int>,digest:string,recoverability:string,erasure?:mixed,acquisition?:array<string,mixed>}>
     */
    private function inventory(
        IsolatedBackupCatalog $catalog,
        string $directory,
        int $generation,
        bool $allowRestoreDatabases = false,
    ): array {
        $mode = @fileperms($directory);
        if (realpath($directory) !== $directory || $mode === false || ($mode & 0077) !== 0) {
            throw self::unavailable();
        }
        clearstatcache();
        $files = @scandir($directory);
        if ($files === false) {
            throw self::unavailable();
        }
        $entries = $catalog->read($generation);
        $known = ['.', '..'];
        $validated = [];
        foreach ($entries as $id => $entry) {
            if ($allowRestoreDatabases && ($entry['kind'] ?? null) === 'restore-database') {
                continue;
            }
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
     * keyGenerations:list<int>,digest:string,recoverability:string,erasure?:mixed,acquisition?:array<string,mixed>} $entry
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
        if (array_key_exists('acquisition', $entry)) {
            $acquisition = $entry['acquisition'];
            if (
                !is_array($acquisition) || ($acquisition['fence'] ?? null) !== (int)$boundary[1]
                || !is_string($acquisition['backupId'] ?? null)
                || ($entry['kind'] === 'dump' && $acquisition['backupId'] !== $id)
            ) {
                throw self::unavailable();
            }
            foreach (['schema', 'receipts'] as $field) {
                $digest = $acquisition[$field] ?? null;
                if (!is_string($digest) || !preg_match('/\A[0-9a-f]{64}\z/', $digest)) {
                    throw self::unavailable();
                }
            }
            DeletionLedger::commit($acquisition['ledger'] ?? null);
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
     * boundary:string,keyGenerations:list<int>,digest:string,recoverability:string,erasure?:mixed,acquisition?:array<string,mixed>}> $entries Inventory.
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
                || ($parent['acquisition'] ?? null) !== ($entry['acquisition'] ?? null)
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

    /**
     * @param resource $output Only the fence-owning PHP process may write to the medium.
     * @param list<string> $tables Read-locked table set.
     */
    private function dump($output, array $tables): bool
    {
        $config = $this->db->config();
        $command = [
            'mysqldump', '--no-defaults', '--protocol=socket', '--socket=' . (string)$config['unix_socket'],
            '--user=' . (string)$config['username'], '--single-transaction', '--hex-blob', '--no-tablespaces',
            '--skip-lock-tables', '--skip-triggers',
            '--set-gtid-purged=OFF', '--skip-add-locks', 'dev004_sandbox', ...$tables,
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
