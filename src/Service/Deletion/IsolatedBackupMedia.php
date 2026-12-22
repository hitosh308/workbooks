<?php
declare(strict_types=1);

namespace App\Service\Deletion;

use App\Poc07\AtomicFile;
use App\Service\Account\LoginSessionFiles;
use App\Service\Account\MemberSessions;
use App\Service\Account\WithdrawalReauthentication;
use App\Service\MaterialImages;
use App\Service\Practice\GuestSessionFiles;
use App\Service\Release\GuestDataInventory;
use App\Service\Release\GuestSchema;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Closure;
use Throwable;

// Filesystem and child-process failures produce content-free failures.
// phpcs:disable Generic.PHP.NoSilencedErrors
final class IsolatedBackupMedia
{
    private const DUMP = 'mysqldump-single-transaction:';
    private const IMAGE_RECORD = '-- workbooks-material-image-v1 ';

    /** Bind media operations to the socket-only isolated writer. */
    public function __construct(private readonly Connection $db)
    {
    }

    /** Capture the isolated DB and register the real file before writing any dump bytes. */
    public function acquire(string $id): void
    {
        $this->run(function ($fence, $catalog, $keys, $directory, $generation, $entries, $publication) use ($id): void {
            $state = $keys->read();
            $state['boundary'] = $publication->epoch ?? $state['boundary'];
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
                $records = $ledger->scan($root);
                $receipts = WithdrawalDeletionReceipts::acquisitionEvidence($this->db, $state, $records);
                $postDeletionVerified = $receipts['digest'] === hash('sha256', '')
                    && $this->completedMembersAbsent($this->db, $records);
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
                    'postDeletionVerified' => $postDeletionVerified,
                    'tb26' => MemberDeletion::migrationDigest($this->db),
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
        $adminTables = array_intersect(['admins', 'admin_sessions', 'admin_audit_logs'], $tables);
        $contentTables = array_intersect(['exam_domain_knowledge_items', 'exam_version_sources'], $tables);
        $expected = match ([count($adminTables), count($contentTables), in_array('import_batches', $tables, true)]) {
            [0, 0, false] => [33, 288],
            [3, 0, false] => [36, 315],
            [3, 2, false] => [38, 327],
            [3, 2, true] => in_array('publication_events', $tables, true) ? [40, 349] : [39, 338],
            default => throw self::unavailable(),
        };
        if ($expected === [40, 349] && in_array('question_reports', $tables, true)) {
            $expected = [44, 386];
        }
        $materials = array_intersect(['materials', 'material_exam_versions', 'material_links'], $tables);
        if ($materials) {
            if ($expected !== [44, 386] || count($materials) !== 3) {
                throw self::unavailable();
            }
            $htmlMigrated = $db->execute('SELECT 1 FROM cake_migrations WHERE version=20261208000001')->fetchColumn(0)
                !== false;
            $expected = [47, $htmlMigrated ? 412 : 411];
        }
        $registrationMigrated = $db->execute(
            'SELECT 1 FROM cake_migrations WHERE version=20261211000001',
        )->fetchColumn(0) !== false;
        $registrationTables = array_intersect(['aut_registration_results', 'aut_preregistration_reviews'], $tables);
        if ($registrationMigrated || $registrationTables) {
            if ($expected !== [47, 412] || !$registrationMigrated || count($registrationTables) !== 2) {
                throw self::unavailable();
            }
            $expected = [49, 432];
        }
        if (in_array('material_images', $tables, true)) {
            // MemberDeletion above checked the exact generation and all catalog metadata.
            if ($expected !== [49, 432]) {
                throw self::unavailable();
            }
            $iconMigrated = $db->execute(
                'SELECT 1 FROM cake_migrations WHERE version=?',
                [GuestDataInventory::CATEGORY_ICON_MIGRATION],
            )->fetchColumn(0) !== false;
            $expected = [55, $iconMigrated ? 524 : 523];
            $autMigrated = $db->execute(
                'SELECT 1 FROM cake_migrations WHERE version=?',
                [GuestDataInventory::AUT_PRODUCTION_MIGRATION],
            )->fetchColumn(0) !== false;
            if ($autMigrated) {
                $expected = [60, 562];
            }
            $driver = $db->getWriteDriver();
            if ($driver instanceof Mysql && GuestDataInventory::announcementsInstalled($driver)) {
                $expected = [61, 571];
            }
            if ($driver instanceof Mysql && GuestDataInventory::questionGroupsInstalled($driver)) {
                $expected = [64, 588];
            }
            if ($driver instanceof Mysql && GuestDataInventory::sourcePublicLinksInstalled($driver)) {
                $expected = [64, 591];
            }
        }
        $oldGeneration = match ($expected) {
            [47, 411] => 16,
            [47, 412] => 17,
            [49, 432] => 18,
            default => null,
        };
        if ($oldGeneration !== null) {
            $driver = $db->getWriteDriver();
            if (!$driver instanceof Mysql) {
                throw self::unavailable();
            }
            GuestSchema::verify(
                $driver,
                GuestSchema::mysqlVersion($driver),
                expectedGeneration: $oldGeneration,
                allowSeedLedger: true,
            );
        }
        if (
            $this->tables($db) !== $tables
            || $totals === false || array_map('intval', $totals) !== $expected
        ) {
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

    /**
     * Inspect a restored target without issuing an authorization or opening the gate.
     * Expose the exact approval digest the operator must explicitly apply.
     *
     * @return array<string,mixed> Non-identifying isolated inspection summary.
     */
    public function inspectRestore(string $id): array
    {
        return $this->verifyRestore($id);
    }

    /** Revalidate the reviewed target while locked and commit, or reconcile, the operator decision. */
    public function openRestore(string $id, int $previous, string $approval): void
    {
        if ($previous < 1 || $previous === PHP_INT_MAX || !preg_match('/\A[0-9a-f]{64}\z/', $approval)) {
            throw self::unavailable();
        }
        if (!MemberAdmission::restoreOpenConfirmed($this->db, $id, $approval, $previous)) {
            try {
                $this->verifyRestore($id, $previous, $approval);
            } catch (Throwable $error) {
                if (!MemberAdmission::restoreOpenConfirmed($this->db, $id, $approval, $previous)) {
                    throw $error;
                }
            }
        }
    }

    /** @return array<string,mixed> Inspection result or committed decision. */
    private function verifyRestore(string $id, ?int $previous = null, ?string $approval = null): array
    {
        $summary = null;
        MemberAdmission::manageClosedRestore($this->db, function (
            string $root,
            string $witness,
            string $session,
            IsolatedRestoreFence $fence,
            int $generation,
        ) use (
            $id,
            $approval,
            &$summary,
        ): void {
            $catalog = new IsolatedBackupCatalog(
                $fence,
                $root . '/restore/catalog',
                $witness . '/backup-catalog.sha256',
            );
            $media = $this->inventory($catalog, $root . '/restore/media', $generation, true);
            $initialCatalogDigest = @file_get_contents($witness . '/backup-catalog.sha256');
            $asset = $catalog->read($generation)[$id] ?? null;
            $parent = is_array($asset) && is_array($asset['parents'] ?? null) ? $asset['parents'] : [];
            $work = count($parent) === 1 && is_string($parent[0]) ? ($media[$parent[0]] ?? null) : null;
            if (
                !is_array($asset) || ($asset['kind'] ?? null) !== 'restore-database'
                || ($asset['result'] ?? null) !== 'replayed' || ($asset['session'] ?? null) !== $session
                || ($asset['recoverability'] ?? null) !== 'unknown'
                || !is_int($asset['attemptFence'] ?? null) || $asset['attemptFence'] < 1
                || $asset['attemptFence'] >= $generation
                || !is_array($work) || $work['kind'] !== 'restore' || $work['recoverability'] !== 'available'
                || ($asset['keyGenerations'] ?? null) !== $work['keyGenerations']
                || !is_array($work['acquisition'] ?? null)
            ) {
                throw self::unavailable();
            }
            $keys = (new IsolatedReceiptKeys($root, $witness))->read();
            $receiptDigest = @file_get_contents($witness . '/receipt-keys.sha256');
            if (!is_string($receiptDigest) || !preg_match('/\A[0-9a-f]{64}\z/', $receiptDigest)) {
                throw self::unavailable();
            }
            $this->acquisitionKeys($keys, $work['boundary'], $work['keyGenerations']);
            $ledger = MemberAdmission::managementLedger($this->db);
            $latest = $ledger->latest();
            $ledger->requireSettled($latest);
            MemberAdmission::requireRestoreLedger($ledger, $witness, $latest);
            MemberAdmission::requireRestoreLedgerAdvance(
                $ledger,
                DeletionLedger::commit($asset['ledger'] ?? null),
                $latest,
                $fence,
                $generation,
            );
            $this->requireEmptyRestoreAuthentication($fence, $generation);
            $epoch = IsolatedRestoreEpoch::effective('');
            $target = IsolatedRestoreTarget::open($this->db, $fence, $generation);
            try {
                if (($asset['location'] ?? null) !== $target->location()) {
                    throw self::unavailable();
                }
                $db = $target->connection();
                $tables = $this->tables($db);
                $this->requireNoStoredPrograms($db);
                $locks = [];
                foreach ($tables as $table) {
                    $locks[] = "`$table` READ";
                    $locks[] = "`$table` AS `c_$table` READ";
                    $locks[] = "`$table` AS `p_$table` READ";
                }
                $db->execute('SET SESSION lock_wait_timeout = 2');
                $db->execute('LOCK TABLES ' . implode(', ', $locks));
                try {
                    $schema = $this->schemaDigest($tables, $target);
                    if ($schema !== ($work['acquisition']['schema'] ?? null)) {
                        throw self::unavailable();
                    }
                    $this->verifyRestoredReferences($db);
                    $this->inspectRestoreRows($db, $ledger->scan($latest));
                    $fingerprint = $this->databaseFingerprint($db, $tables, $schema);
                    $target->connection();
                    $ledger->requireSettled($latest);
                    MemberAdmission::requireRestoreLedger($ledger, $witness, $latest);
                    $catalogDigest = @file_get_contents($witness . '/backup-catalog.sha256');
                    $catalog->read($generation);
                    if (
                        !is_string($catalogDigest) || !preg_match('/\A[0-9a-f]{64}\z/', $catalogDigest)
                        || !is_string($initialCatalogDigest) || !hash_equals($initialCatalogDigest, $catalogDigest)
                    ) {
                        throw self::unavailable();
                    }
                    if ($generation === PHP_INT_MAX && $approval === null) {
                        throw self::unavailable();
                    }
                    $operator = @fileowner($root);
                    if ($operator === false) {
                        throw self::unavailable();
                    }
                    $record = new RestorePublication(
                        $keys['environment'],
                        $session,
                        $id,
                        $target->location(),
                        $latest->fields(),
                        $approval === null ? $generation + 1 : $generation,
                        $epoch,
                        $catalogDigest,
                        $schema,
                        $fingerprint,
                        $receiptDigest,
                        $operator,
                    );
                    if ($approval !== null) {
                        if (!hash_equals($record->approval(), $approval)) {
                            throw self::unavailable();
                        }
                        $committed = $ledger->openForRestore(
                            $latest,
                            $record,
                            $fence,
                            $generation,
                            static function () use ($root, $witness, $record, $catalog, $generation, $target): void {
                                MemberAdmission::verifyRestorePublication($root, $witness, $record);
                                $catalog->read($generation);
                                (new IsolatedReceiptKeys($root, $witness))->read();
                                $target->connection();
                            },
                        );
                        if (!$committed) {
                            throw self::unavailable();
                        }
                    }
                    $summary = [
                        'status' => $approval === null ? 'review-required' : 'OPEN',
                        'openAuthorized' => $approval !== null,
                        'environment' => $keys['environment'],
                        'session' => $session,
                        'asset' => $id,
                        'target' => $target->location(),
                        'ledger' => $latest->fields(),
                        'fence' => $generation,
                        'epochDigest' => $epoch,
                        'catalogDigest' => $catalogDigest,
                        'schemaDigest' => $schema,
                        'databaseDigest' => $fingerprint,
                        'approval' => $record->approval(),
                    ];
                } finally {
                    $db->execute('UNLOCK TABLES');
                }
            } finally {
                $target->close();
            }
        }, $previous);

        return $summary ?? throw self::unavailable();
    }

    /** @param array<string, \App\Service\Deletion\DeletionRecord> $records Authenticated latest ledger. */
    private function inspectRestoreRows(Connection $db, array $records): void
    {
        foreach ($records as $record) {
            if (
                $record->state !== 'PREPARED'
                && $db->execute('SELECT 1 FROM members WHERE incarnation_uuid = ?', [$record->incarnation])
                    ->fetchColumn(0) !== false
            ) {
                throw self::unavailable();
            }
        }
        if (
            (in_array('admin_sessions', $this->tables($db), true)
                && (int)$db->execute('SELECT COUNT(*) FROM admin_sessions')->fetchColumn(0) !== 0)
            || (int)$db->execute('SELECT COUNT(*) FROM member_sessions')->fetchColumn(0) !== 0
            || (int)$db->execute('SELECT COUNT(*) FROM withdrawal_deletion_receipts')->fetchColumn(0) !== 0
        ) {
            throw self::unavailable();
        }
        $rows = $db->execute(
            'SELECT id, migrated_counts, completed_at, expires_at, HEX(snapshot_hash) AS digest
             FROM history_migrations WHERE member_id IS NULL ORDER BY id',
        );
        while (($row = $rows->fetch('assoc')) !== false) {
            if (
                (int)$row['id'] < 1 || $row['migrated_counts'] !== '{}' || $row['digest'] !== str_repeat('0', 64)
                || !MemberSessions::validDate($row['completed_at']) || !MemberSessions::validDate($row['expires_at'])
                || $row['expires_at'] <= $row['completed_at']
            ) {
                throw self::unavailable();
            }
        }
    }

    /**
     * Hash a locked snapshot without retaining or printing its rows.
     *
     * @param list<string> $tables Verified transactional tables.
     */
    private function databaseFingerprint(Connection $db, array $tables, string $schema): string
    {
        $digest = hash_init('sha256');
        hash_update($digest, 'restore-inspection:' . $schema);
        foreach ($tables as $table) {
            $rows = $db->execute("SELECT * FROM `$table`");
            $hashes = [];
            while (($row = $rows->fetch('num')) !== false) {
                $rowHash = hash_init('sha256');
                foreach ($row as $value) {
                    if ($value === null) {
                        hash_update($rowHash, 'N');
                    } else {
                        if (!is_string($value) && !is_int($value) && !is_float($value) && !is_bool($value)) {
                            throw self::unavailable();
                        }
                        $bytes = (string)$value;
                        if (strlen($bytes) > 0xffffffff) {
                            throw self::unavailable();
                        }
                        hash_update($rowHash, 'V' . pack('N', strlen($bytes)) . $bytes);
                    }
                }
                $hashes[] = hash_final($rowHash);
            }
            sort($hashes, SORT_STRING);
            if (count($hashes) > 0xffffffff) {
                throw self::unavailable();
            }
            hash_update($digest, pack('N', strlen($table)) . $table . pack('N', count($hashes)));
            foreach ($hashes as $hash) {
                hash_update($digest, $hash);
            }
        }

        return hash_final($digest);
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
            $ring = (new IsolatedReceiptKeys($root, $witness))->read();
            $keys = $this->acquisitionKeys($ring, $work['boundary'], $work['keyGenerations']);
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
                $catalog->beginRestoreDatabase(
                    $generation,
                    $id,
                    $workId,
                    $target->location(),
                    $session,
                    $latest,
                    $ledger,
                );
                $path = $this->path($directory, $workId);
                $sql = @file_get_contents($path);
                if ($sql === false || !hash_equals($work['digest'], hash('sha256', $sql))) {
                    throw self::unavailable();
                }
                // Retry from the verified SQL under the same closed session. A new receipt
                // requires a real deletion again, and a completed operation never issues one.
                $this->applySql($target, $sql);
                $actual = WithdrawalDeletionReceipts::restoreEvidence($target, $keys, $acquired);
                if (
                    $this->schemaDigest($this->tables($db), $target) !== $proof['schema']
                    || $actual['digest'] !== $proof['receipts'] || $actual['keyGenerations'] !== $work['keyGenerations']
                ) {
                    throw self::unavailable();
                }
                $this->verifyCatalogImages($db, $sql);
                $this->verifyRestoredReferences($db);
                $ledger->requireSettled($latest);
                $retired = array_diff_key($acquired, $ledger->scan($latest));
                foreach ($retired as $record) {
                    if (
                        $record->state !== 'PREPARED' && ($record->state !== 'COMPLETED'
                            || ($proof['postDeletionVerified'] ?? null) !== true
                            || $actual['digest'] !== hash('sha256', ''))
                    ) {
                        throw self::unavailable();
                    }
                }
                if (!$this->completedMembersAbsent($db, $retired)) {
                    throw self::unavailable();
                }
                $hasTb26Proof = is_string($proof['tb26'] ?? null)
                    && preg_match('/\A[0-9a-f]{64}\z/', $proof['tb26']) === 1;
                if ($hasTb26Proof && !hash_equals($proof['tb26'], MemberDeletion::migrationDigest($db))) {
                    $catalog->recordRestoreResult($generation, $id, 'evidence-insufficient');
                    throw self::unavailable();
                }
                $deletionInProgress = $ledger->authenticationFlow()['deletionInProgress'];
                try {
                    MemberDeletion::verifyRestoreMigrations($db, !$deletionInProgress);
                } catch (Throwable $error) {
                    $catalog->recordRestoreResult($generation, $id, 'evidence-insufficient');
                    throw $error;
                }
                $acceptedMissing = $hasTb26Proof ? $this->acceptedMissing($db, $latest, $acquired) : [];
                $receipts = $hasTb26Proof && $deletionInProgress
                    ? WithdrawalDeletionReceipts::forRestoreReplay($target, $ring)
                    : null;
                // An interrupted private target may retain its committed receipt while another target is opened.
                $catalog->recordRestoreResult(
                    $generation,
                    $id,
                    'sql-verified',
                    $receipts === null ? null : $ring['generation'],
                );
                $replay = MemberDeletion::replayRestore(
                    $target,
                    $this->db,
                    $latest,
                    $acquired,
                    $acceptedMissing,
                    $receipts,
                );
                if ($replay['missing'] > 0) {
                    $catalog->recordRestoreResult($generation, $id, 'evidence-insufficient');
                    throw self::unavailable();
                }
                $this->invalidateRestoreAuthentication($target, $session, $fence, $generation);
                $this->requireEmptyRestoreAuthentication($fence, $generation);
                $this->verifyRestoredReferences($db);
                MemberDeletion::verifyRestoreMigrations($db, false);
                $this->completeAcceptedRestores(
                    $ledger,
                    $witness,
                    $target,
                    $acquired,
                    $replay['accepted'],
                    $replay['receipted'],
                    $receipts,
                    $fence,
                    $generation,
                );
                MemberDeletion::verifyRestoreMigrations($db, !$ledger->authenticationFlow()['deletionInProgress']);
                $ledger->requireSettled($ledger->latest());
                if ((int)$db->execute('SELECT COUNT(*) FROM withdrawal_deletion_receipts')->fetchColumn(0) !== 0) {
                    throw self::unavailable();
                }
                $catalog->recordRestoreResult($generation, $id, 'replayed');
            } finally {
                $target->close();
            }
        });
    }

    /** Independently read back the empty authentication stores before completion or OPEN. */
    private function requireEmptyRestoreAuthentication(IsolatedRestoreFence $fence, int $generation): void
    {
        $reauth = WithdrawalReauthentication::isolated($this->db, new MemberSessions($this->db));
        $guest = TMP . 'sessions' . DIRECTORY_SEPARATOR . 'guest-practice';
        if (
            $reauth === null || !$reauth->restoreIsEmpty($fence, $generation)
            || !LoginSessionFiles::restoreIsEmpty($fence, $generation)
            || !GuestSessionFiles::restoreIsEmpty($guest, $fence, $generation)
        ) {
            throw self::unavailable();
        }
    }

    /** @param array<string,\App\Service\Deletion\DeletionRecord> $records Fixed ledger snapshot. */
    private function completedMembersAbsent(Connection $db, array $records): bool
    {
        foreach ($records as $record) {
            if (
                $record->state === 'COMPLETED'
                && $db->execute('SELECT 1 FROM members WHERE incarnation_uuid = ?', [$record->incarnation])
                    ->fetchColumn(0) !== false
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Accept only missing generations whose acquired and current ledger states explain the restored rows.
     *
     * @param array<string, \App\Service\Deletion\DeletionRecord> $acquired
     * @return array<string, string>
     */
    private function acceptedMissing(Connection $db, LedgerCommit $latest, array $acquired): array
    {
        $ledger = MemberAdmission::managementLedger($this->db);
        $records = $ledger->scan($latest);
        $accepted = [];
        foreach ($records as $generation => $record) {
            if ($record->state === 'PREPARED') {
                continue;
            }
            $member = $db->execute(
                'SELECT id FROM members WHERE incarnation_uuid = ?',
                [$generation],
            )->fetchColumn(0);
            if ($member !== false) {
                continue;
            }
            $prior = $acquired[$generation] ?? null;
            if (
                $prior === null || $prior->operation !== $record->operation
                || $prior->authorizedAt !== $record->authorizedAt
                || !in_array($prior->state, ['AUTHORIZED', 'COMPLETED'], true)
            ) {
                continue;
            }
            $receipts = $db->execute(
                'SELECT operation_uuid, incarnation_uuid FROM withdrawal_deletion_receipts
                 WHERE incarnation_uuid = ? OR operation_uuid = ?',
                [$generation, $record->operation],
            )->fetchAll('assoc');
            $receiptPresent = count($receipts) === 1
                && $receipts[0]['operation_uuid'] === $record->operation
                && $receipts[0]['incarnation_uuid'] === $generation;
            if (
                $prior->state === 'AUTHORIZED' && $receiptPresent
                && in_array($record->state, ['AUTHORIZED', 'COMPLETED'], true)
            ) {
                $accepted[$generation] = $record->operation;
            } elseif ($prior->state === 'COMPLETED' && $record->state === 'COMPLETED') {
                // D has its old receipt; E was captured after receipt cleanup.
                if ($receiptPresent || $receipts === []) {
                    $accepted[$generation] = $record->operation;
                }
            }
        }

        return $accepted;
    }

    /** Invalidate old sessions and short-lived auth state while the durable restore gate is closed. */
    private function invalidateRestoreAuthentication(
        IsolatedRestoreTarget $target,
        string $session,
        IsolatedRestoreFence $fence,
        int $generation,
    ): void {
        MemberAdmission::requireClosedRestore($fence, $generation);
        $db = $target->connection();
        $db->begin();
        try {
            if (in_array('admin_sessions', $this->tables($db), true)) {
                $db->execute('DELETE FROM admin_sessions ORDER BY id');
                if ((int)$db->execute('SELECT COUNT(*) FROM admin_sessions')->fetchColumn(0) !== 0) {
                    throw self::unavailable();
                }
            }
            $db->execute('DELETE FROM member_sessions ORDER BY id');
            if ((int)$db->execute('SELECT COUNT(*) FROM member_sessions')->fetchColumn(0) !== 0 || !$db->commit()) {
                throw self::unavailable();
            }
        } catch (Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollback(true);
            }
            throw $error;
        }

        if (!in_array(LoginSessionFiles::purgeAllForRestore(), ['absent', 'erased'], true)) {
            throw self::unavailable();
        }
        $guestDirectory = TMP . 'sessions' . DIRECTORY_SEPARATOR . 'guest-practice';
        $guestPurge = GuestSessionFiles::purgeRestoreDirectory($guestDirectory, $fence, $generation);
        if (!in_array($guestPurge, ['absent', 'erased'], true)) {
            throw self::unavailable();
        }
        $reauth = WithdrawalReauthentication::isolated($this->db, new MemberSessions($this->db));
        if ($reauth === null || !$reauth->eraseAllForRestore($session, $fence, $generation)) {
            throw self::unavailable();
        }
        MemberAdmission::requireClosedRestore($fence, $generation);
    }

    /**
     * Complete A/B from replay evidence and C from verified acquisition provenance.
     *
     * @param array<string, \App\Service\Deletion\DeletionRecord> $acquired
     * @param array<string, string> $accepted
     * @param array<string, string> $receipted
     */
    private function completeAcceptedRestores(
        DeletionLedger $ledger,
        string $witness,
        IsolatedRestoreTarget $target,
        array $acquired,
        array $accepted,
        array $receipted,
        ?WithdrawalDeletionReceipts $receipts,
        IsolatedRestoreFence $fence,
        int $fenceGeneration,
    ): void {
        foreach ($accepted + $receipted as $generation => $operation) {
            $fromReplay = isset($receipted[$generation]);
            $prior = $acquired[$generation] ?? null;
            if (
                !$fromReplay && ($prior === null || $prior->operation !== $operation || $prior->authorizedAt === null)
            ) {
                throw self::unavailable();
            }
            $snapshot = $ledger->latest();
            $ledger->requireSettled($snapshot);
            MemberAdmission::requireRestoreLedger($ledger, $witness, $snapshot);
            $record = $ledger->scan($snapshot)[$generation] ?? null;
            if (
                $record === null || $record->operation !== $operation
                || (!$fromReplay && $record->authorizedAt !== $prior?->authorizedAt)
                || !in_array($record->state, ['AUTHORIZED', 'COMPLETED'], true)
            ) {
                throw self::unavailable();
            }
            $db = $target->connection();
            $rows = $db->execute(
                'SELECT operation_uuid, incarnation_uuid FROM withdrawal_deletion_receipts
                 WHERE incarnation_uuid = ? OR operation_uuid = ?',
                [$generation, $operation],
            )->fetchAll('assoc');
            $hasReceipt = count($rows) === 1
                && $rows[0]['operation_uuid'] === $operation && $rows[0]['incarnation_uuid'] === $generation;
            if (($fromReplay || $prior?->state === 'AUTHORIZED') && !$hasReceipt) {
                throw self::unavailable();
            }
            if ($fromReplay) {
                if ($receipts === null || $record->state !== 'AUTHORIZED') {
                    throw self::unavailable();
                }
                MemberDeletion::verifyReplayReceipt($target, $record, $receipts);
            }
            if ($record->state === 'AUTHORIZED') {
                if (
                    (!$fromReplay && $prior?->state !== 'AUTHORIZED')
                    || !$ledger->completeForRestore(
                        $generation,
                        $operation,
                        $this->db,
                        $fence,
                        $fenceGeneration,
                        $snapshot,
                    )
                ) {
                    throw self::unavailable();
                }
                $snapshot = $ledger->latest();
                $ledger->requireSettled($snapshot);
                MemberAdmission::requireRestoreLedger($ledger, $witness, $snapshot);
                $record = $ledger->scan($snapshot)[$generation] ?? null;
            }
            if ($record === null || $record->operation !== $operation || $record->state !== 'COMPLETED') {
                throw self::unavailable();
            }
            if ($hasReceipt) {
                $this->eraseRestoredReceipt($target, $operation, $generation, $fence, $fenceGeneration);
            }
        }
        $latest = $ledger->latest();
        $ledger->requireSettled($latest);
        MemberAdmission::requireRestoreLedger($ledger, $witness, $latest);
    }

    /** Delete a provenance-only receipt after COMPLETED is confirmed in the fixed independent ledger. */
    private function eraseRestoredReceipt(
        IsolatedRestoreTarget $target,
        string $operation,
        string $generation,
        IsolatedRestoreFence $fence,
        int $fenceGeneration,
    ): void {
        MemberAdmission::requireClosedRestore($fence, $fenceGeneration);
        $db = $target->connection();
        $db->begin();
        try {
            $rows = $db->execute(
                'SELECT operation_uuid, incarnation_uuid FROM withdrawal_deletion_receipts
                 WHERE incarnation_uuid = ? OR operation_uuid = ? FOR UPDATE',
                [$generation, $operation],
            )->fetchAll('assoc');
            if (
                count($rows) !== 1 || $rows[0]['operation_uuid'] !== $operation
                || $rows[0]['incarnation_uuid'] !== $generation
                || $db->execute(
                    'DELETE FROM withdrawal_deletion_receipts WHERE operation_uuid = ? AND incarnation_uuid = ?',
                    [$operation, $generation],
                )->rowCount() !== 1 || !$db->commit()
            ) {
                throw self::unavailable();
            }
        } catch (Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollback(true);
            }
            throw $error;
        }
        if (
            $db->execute(
                'SELECT 1 FROM withdrawal_deletion_receipts WHERE operation_uuid = ? OR incarnation_uuid = ?',
                [$operation, $generation],
            )->fetchColumn(0) !== false
        ) {
            throw self::unavailable();
        }
        MemberAdmission::requireClosedRestore($fence, $fenceGeneration);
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
            $child = 'c_' . $table;
            $parentAlias = 'p_' . $parent;
            $references[$table][$name]['parent'] = $parent;
            $references[$table][$name]['match'][] = "`$parentAlias`.`$parentColumn` = `$child`.`$column`";
            $references[$table][$name]['present'][] = "`$child`.`$column` IS NOT NULL";
            $references[$table][$name]['missing'] = "`$parentAlias`.`$parentColumn` IS NULL";
        }
        foreach ($references as $table => $constraints) {
            foreach ($constraints as $constraint) {
                $parent = $constraint['parent'];
                $match = implode(' AND ', $constraint['match']);
                $present = implode(' AND ', $constraint['present']);
                $missing = $constraint['missing'];
                $child = 'c_' . $table;
                $parentAlias = 'p_' . $parent;
                if (
                    $db->execute(
                        "SELECT 1 FROM `$table` AS `$child` LEFT JOIN `$parent` AS `$parentAlias` ON $match "
                        . "WHERE $present AND $missing LIMIT 1",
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
                if (!isset($parent['acquisition']) || $parent['boundary'] !== $boundary) {
                    throw self::unavailable();
                }
                $this->acquisitionKeys($keys->read(), $boundary, $parent['keyGenerations']);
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
        $this->run(function (
            $fence,
            $catalog,
            $keys,
            $directory,
            $generation,
            $entries,
            $publication,
        ) use ($rotate): void {
            $state = $keys->read();
            $current = $state;
            $current['boundary'] = $publication->epoch ?? $state['boundary'];
            $this->db->begin();
            try {
                $required = WithdrawalDeletionReceipts::requiredGenerations($this->db, $current);
                foreach ($entries as $entry) {
                    if ($entry['recoverability'] === 'available') {
                        $required = array_merge($required, $entry['keyGenerations']);
                    }
                }
                foreach ($this->restoreDatabases($catalog, $generation, $entries) as $asset) {
                    $required = array_merge($required, $asset['keyGenerations']);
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
     * Compact using a fixed inventory and live DB proof under the media fence.
     *
     * @return array{completed:int,prepared:int,heldCompleted:int,heldPrepared:int,files:int}
     */
    public function compactLedger(): array
    {
        return $this->run(function ($fence, $catalog, $keys, $directory, $generation, $entries, $publication): array {
            $acquisitions = [];
            $clean = [];
            $uncertainDatabase = false;
            foreach ($entries as $entry) {
                if ($entry['recoverability'] === 'available') {
                    if (!isset($entry['acquisition'])) {
                        throw self::unavailable();
                    }
                    $snapshot = DeletionLedger::commit($entry['acquisition']['ledger']);
                    $acquisitions[] = $snapshot;
                    $clean[$snapshot->root] = ($clean[$snapshot->root] ?? true)
                        && ($entry['acquisition']['postDeletionVerified'] ?? null) === true
                        && $entry['acquisition']['receipts'] === hash('sha256', '');
                }
            }
            foreach ($this->restoreDatabases($catalog, $generation, $entries) as $asset) {
                $acquisitions[] = DeletionLedger::commit($asset['ledger']);
                $acquisitions[] = DeletionLedger::commit($asset['acquisition']['ledger']);
                $uncertainDatabase = true;
            }

            $tables = $this->tables();
            $locks = implode(', ', array_map(static fn(string $table): string => "`$table` READ", $tables));
            $this->requireNoStoredPrograms($this->db);
            $connection = $this->db->execute('SELECT CONNECTION_ID()')->fetchColumn(0);
            $this->db->execute('LOCK TABLES ' . $locks);
            try {
                $ledger = MemberAdmission::managementLedger($this->db);
                $cleanSnapshots = [];
                foreach ($acquisitions as $snapshot) {
                    if ($clean[$snapshot->root] ?? false) {
                        $cleanSnapshots[$snapshot->root] ??= $ledger->scan($snapshot);
                    }
                }
                $allSqlProven = !in_array(false, $clean, true);
                $state = $keys->read();
                $state['boundary'] = $publication->epoch ?? $state['boundary'];
                WithdrawalDeletionReceipts::acquisitionEvidence($this->db, $state, $ledger->scan());
                if ($connection !== $this->db->execute('SELECT CONNECTION_ID()')->fetchColumn(0)) {
                    throw self::unavailable();
                }

                $result = $ledger->compactForMaintenance(
                    $this->db,
                    $fence,
                    $generation,
                    $acquisitions,
                    function (DeletionRecord $record) use (
                        $uncertainDatabase,
                        $allSqlProven,
                        $cleanSnapshots,
                        $connection,
                    ): bool {
                        if ($connection !== $this->db->execute('SELECT CONNECTION_ID()')->fetchColumn(0)) {
                            throw self::unavailable();
                        }

                        if ($uncertainDatabase || !$allSqlProven) {
                            return false;
                        }
                        foreach ($cleanSnapshots as $snapshot) {
                            if (($snapshot[$record->incarnation] ?? null)?->fields() !== $record->fields()) {
                                return false;
                            }
                        }

                        return $this->db->execute(
                            'SELECT 1 FROM members WHERE incarnation_uuid = ?',
                            [$record->incarnation],
                        )->fetchColumn(0) === false && $this->db->execute(
                            'SELECT 1 FROM withdrawal_deletion_receipts
                             WHERE incarnation_uuid = ? OR operation_uuid = ?',
                            [$record->incarnation, $record->operation],
                        )->fetchColumn(0) === false;
                    },
                );
                MemberAdmission::clearGenerationLocks($fence, $generation);

                return $result;
            } finally {
                $this->db->execute('UNLOCK TABLES');
            }
        });
    }

    /**
     * @template T
     * @param \Closure(\App\Service\Deletion\IsolatedRestoreFence, \App\Service\Deletion\IsolatedBackupCatalog,
     * \App\Service\Deletion\IsolatedReceiptKeys, string, int, array<string,
     * array{kind:string,parents:list<string>,startedAt:int,endedAt:int,retainUntil:int,boundary:string,
     * keyGenerations:list<int>,digest:string,recoverability:string,erasure?:mixed,acquisition?:array<string,mixed>}>,
     * ?\App\Service\Deletion\RestorePublication):T $work Protected operation.
     * @return T
     */
    private function run(Closure $work): mixed
    {
        return MemberAdmission::manageReceipts($this->db, function (
            string $root,
            string $witness,
            IsolatedRestoreFence $fence,
            int $generation,
            ?RestorePublication $publication,
        ) use ($work) {
            $catalog = new IsolatedBackupCatalog(
                $fence,
                $root . '/restore/catalog',
                $witness . '/backup-catalog.sha256',
            );
            $media = $root . '/restore/media';
            $mode = @fileperms($media);
            if (
                !str_starts_with($media, '/dev/shm/') || realpath($media) !== $media
                || !is_dir($media) || $mode === false || ($mode & 0077) !== 0
            ) {
                throw self::unavailable();
            }
            $entries = $this->inventory($catalog, $media, $generation, true);

            return $work(
                $fence,
                $catalog,
                new IsolatedReceiptKeys($root, $witness),
                $media,
                $generation,
                $entries,
                $publication,
            );
        });
    }

    /**
     * @param array{environment:string,boundary:string,generation:int,current:string,previous:?string} $state Key ring.
     * @param list<int> $required Keys witnessed by the acquisition.
     * @return array{environment:string,boundary:string,generation:int,current:string,previous:?string}
     */
    private function acquisitionKeys(array $state, string $boundary, array $required): array
    {
        $available = [$state['generation']];
        if ($state['previous'] !== null) {
            $available[] = $state['generation'] - 1;
        }
        if (
            !preg_match('/\Amysqldump-single-transaction:([0-9a-f]{32,128}):[1-9][0-9]*\z/', $boundary, $parts)
            || array_diff($required, $available) !== []
        ) {
            throw self::unavailable();
        }
        $state['boundary'] = $parts[1];

        return $state;
    }

    /**
     * @param array<string,array{kind:string,parents:list<string>,startedAt:int,endedAt:int,retainUntil:int,boundary:string,
     * keyGenerations:list<int>,digest:string,recoverability:string,erasure?:mixed,acquisition?:array<string,mixed>}> $media Verified SQL inventory.
     * @return array<string,array{ledger:mixed,acquisition:array<string,mixed>,keyGenerations:list<int>}>
     */
    private function restoreDatabases(IsolatedBackupCatalog $catalog, int $generation, array $media): array
    {
        $databases = [];
        foreach ($catalog->read($generation) as $id => $entry) {
            if (($entry['kind'] ?? null) !== 'restore-database') {
                continue;
            }
            $source = $entry['parents'][0] ?? null;
            $parent = is_string($source) ? ($media[$source] ?? null) : null;
            if (
                $parent === null || $parent['kind'] !== 'restore' || $entry['parents'] !== [$source]
                || !isset($parent['acquisition'])
                || !is_array($entry['keyGenerations'] ?? null) || !array_is_list($entry['keyGenerations'])
                || array_diff($parent['keyGenerations'], $entry['keyGenerations']) !== []
                || !is_string($entry['location'] ?? null)
                || !preg_match('#\A[0-9a-f-]{36}/dev004_sandbox/[0-9a-f]{64}\z#', $entry['location'])
                || !is_int($entry['startedAt'] ?? null) || $entry['startedAt'] < 1
                || !is_int($entry['retainUntil'] ?? null)
                || $entry['retainUntil'] < $entry['startedAt'] + IsolatedBackupCatalog::RETENTION_SECONDS
                || ($entry['recoverability'] ?? null) !== 'unknown'
            ) {
                throw self::unavailable();
            }
            foreach ($entry['keyGenerations'] as $keyGeneration) {
                if (!is_int($keyGeneration) || $keyGeneration < 1) {
                    throw self::unavailable();
                }
            }
            DeletionLedger::commit($entry['ledger'] ?? null);
            $databases[$id] = [
                'ledger' => $entry['ledger'],
                'acquisition' => $parent['acquisition'],
                'keyGenerations' => $entry['keyGenerations'],
            ];
        }

        return $databases;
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
            if (
                array_key_exists('postDeletionVerified', $acquisition)
                && !is_bool($acquisition['postDeletionVerified'])
            ) {
                throw self::unavailable();
            }
            if (
                array_key_exists('tb26', $acquisition)
                && (!is_string($acquisition['tb26']) || !preg_match('/\A[0-9a-f]{64}\z/', $acquisition['tb26']))
            ) {
                throw self::unavailable();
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

        if (!$copied || $status !== 0) {
            return false;
        }
        $driver = $this->db->getWriteDriver();
        if (!$driver instanceof Mysql) {
            throw self::unavailable();
        }
        $root = MaterialImages::root();
        $images = MaterialImages::inventory($driver, $root, in_array('material_images', $tables, true));
        foreach ($images as $path => $hash) {
            $bytes = @file_get_contents("$root/$path");
            if ($bytes === false || !hash_equals($hash, hash('sha256', $bytes))) {
                throw self::unavailable();
            }
            // The existing whole-file digest and copy/erasure lineage cover the image bytes.
            $record = self::IMAGE_RECORD . $path . ' ' . base64_encode($bytes) . "\n";
            if (fwrite($output, $record) !== strlen($record)) {
                throw self::unavailable();
            }
        }

        return true;
    }

    /** Read the image records into a private transient root and check them against the restored rows. */
    private function verifyCatalogImages(Connection $db, string $sql): void
    {
        $driver = $db->getWriteDriver();
        if (!$driver instanceof Mysql) {
            throw self::unavailable();
        }
        $installed = GuestDataInventory::catalogInstalled($driver);
        $prefix = "\n" . self::IMAGE_RECORD;
        $offset = strpos($sql, $prefix);
        if ($offset === false) {
            if ($installed && $driver->execute('SELECT 1 FROM material_images LIMIT 1')->fetchColumn(0) !== false) {
                throw self::unavailable();
            }

            return;
        }
        $root = '/dev/shm/workbooks-material-' . bin2hex(random_bytes(16));
        $directory = "$root/" . MaterialImages::DIRECTORY;
        if (!$installed || !mkdir($directory, 0700, true)) {
            throw self::unavailable();
        }
        try {
            while ($offset !== false) {
                $start = $offset + strlen($prefix);
                $end = strpos($sql, "\n", $start);
                $space = strpos($sql, ' ', $start);
                if ($end === false || $space === false || $space >= $end) {
                    throw self::unavailable();
                }
                $path = substr($sql, $start, $space - $start);
                $bytes = base64_decode(substr($sql, $space + 1, $end - $space - 1), true);
                if (
                    !preg_match('~\Amaterial-images/material-[a-f0-9]{64}\.(?:png|jpg|webp)\z~', $path)
                    || $bytes === false || @lstat("$root/$path") !== false
                ) {
                    throw self::unavailable();
                }
                AtomicFile::replace("$root/$path", $bytes);
                $offset = strpos($sql, $prefix, $end);
            }
            MaterialImages::inventory($driver, $root, true);
        } finally {
            foreach (glob("$directory/*") ?: [] as $file) {
                unlink($file);
            }
            rmdir($directory);
            rmdir($root);
        }
    }

    /** Report inability to prove safe operation without exposing paths or keys. */
    private static function unavailable(): WithdrawalTransitionRejected
    {
        return new WithdrawalTransitionRejected('Isolated backup media or key transition unavailable');
    }
}
