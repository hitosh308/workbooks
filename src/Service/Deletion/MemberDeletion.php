<?php
declare(strict_types=1);

namespace App\Service\Deletion;

use App\Service\Account\LoginSessionFiles;
use App\Service\Account\MemberSessions;
use App\Service\Account\WithdrawalRecordStore;
use App\Service\Release\GuestDataInventory;
use App\Service\Release\GuestSchema;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use DateTimeImmutable;
use DateTimeZone;
use HashContext;
use RuntimeException;
use Throwable;

final class MemberDeletion
{
    private const DIRECT = ['learning_sessions', 'bookmarks', 'learning_preferences',
        'operation_receipts', 'member_consents'];

    /**
     * Deletion verified against the live rows in this execution.
     *
     * @var array{string,string}|null
     */
    private ?array $verified = null;
    private bool $loginVerified = false;

    /** Use the isolated writer and its matching short-lived withdrawal record store. */
    public function __construct(private readonly Connection $db, private readonly WithdrawalRecordStore $proofs)
    {
    }

    /**
     * Delete only one authenticated ledger target. No member session authorizes this operation.
     *
     * @return array{database:string,withdrawalProofs:string,oauth:string,complete:bool}
     */
    public function execute(string $generation, string $operation): array
    {
        $result = MemberAdmission::run($this->db, fn(): array => $this->deleteLocked($generation, $operation));
        if ($result['database'] === 'verified') {
            try {
                $result['oauth'] = MemberAdmission::run(
                    $this->db,
                    fn(): string => $this->purgeLogin($generation),
                );
            } catch (Throwable) {
                $result['oauth'] = 'unknown';
            }
        }

        return $result;
    }

    /** @return array{database:string,withdrawalProofs:string,oauth:string,complete:bool} */
    public function deleteLocked(string $generation, string $operation): array
    {
        $this->verified = null;
        $this->loginVerified = false;
        if (!MemberAdmission::isolatedDatabase($this->db) || $this->db->inTransaction()) {
            throw new WithdrawalTransitionRejected('Deletion requires an isolated writer');
        }
        $scope = MemberAdmission::current() ?? throw new WithdrawalTransitionRejected('Deletion permit required');
        $scope->hold($generation);
        $record = $scope->requireAuthorizedDeletion($generation, $operation);
        self::verifySchema($this->db);
        $database = $this->deleteDatabase($record, WithdrawalDeletionReceipts::isolated($this->db));
        $proofs = 'unverified';
        if ($database === 'verified') {
            $scope->requireAuthorizedDeletion($generation, $operation);
            try {
                $proofs = $this->proofs->eraseGeneration($generation) ? 'verified' : 'unknown';
            } catch (Throwable) {
                $proofs = 'unknown';
            }
        }
        if ($proofs === 'verified') {
            $this->verified = [$generation, $operation];
        }

        return [
            'database' => $database, 'withdrawalProofs' => $proofs,
            'oauth' => 'unverified', 'complete' => false,
        ];
    }

    /** Confirm cleanup after the lower locks and the registration permit have been released. */
    public function complete(string $generation, string $operation): bool
    {
        if ($this->verified !== [$generation, $operation]) {
            return false;
        }
        $scope = MemberAdmission::current() ?? throw new WithdrawalTransitionRejected('Deletion permit required');
        $scope->requirePublicationOnly();
        if (!in_array($this->purgeLogin($generation), ['absent', 'erased'], true)) {
            return false;
        }

        $this->loginVerified = true;
        try {
            return $scope->withdrawalFinalization(
                function () use ($scope, $generation, $operation): bool {
                    $scope->hold($generation);
                    if ($scope->withdrawalState($generation, $operation) === 'COMPLETED') {
                        return true;
                    }
                    $record = $scope->requireAuthorizedDeletion($generation, $operation);
                    $this->db->begin();
                    try {
                        self::verifySchema($this->db);
                        self::verifyRemoval($this->db, $generation, []);
                        if (WithdrawalDeletionReceipts::isolated($this->db)->verifiedRow($this->db, $record) === null) {
                            $this->db->rollback();

                            return false;
                        }
                        if (!$this->db->commit()) {
                            $this->db->getWriteDriver()->disconnect();

                            return false;
                        }
                    } catch (Throwable $error) {
                        if ($this->db->inTransaction()) {
                            $this->db->rollback(true);
                        } else {
                            $this->db->getWriteDriver()->disconnect();
                        }
                        throw $error;
                    }
                    if (!$scope->recordCompletion($this, $generation, $operation)) {
                        return false;
                    }
                    try {
                        $scope->cleanCompletedReceipt($generation, $operation);
                    } catch (Throwable) {
                        // The confirmed completion remains authoritative; the operator can retry cleanup.
                    }

                    return true;
                },
            );
        } finally {
            $this->loginVerified = false;
        }
    }

    /** @internal Check evidence belonging to the same execution. */
    public function confirmsRemoval(string $generation, string $operation): bool
    {
        return $this->verified === [$generation, $operation] && $this->loginVerified;
    }

    /** Reconcile target login state under the native session directory lock. */
    private function purgeLogin(string $generation): string
    {
        try {
            $result = LoginSessionFiles::purge(time(), $generation, MemberAdmission::oauthFlowGeneration());

            return $result;
        } catch (Throwable) {
            return 'unknown';
        }
    }

    /** Delete in one transaction and reconcile ambiguous commit on a distinct connection. */
    private function deleteDatabase(DeletionRecord $record, WithdrawalDeletionReceipts $receipts): string
    {
        $generation = $record->incarnation;
        $db = $this->db;
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $commitAttempted = false;
            try {
                $db->begin();
                $member = $db->execute(
                    'SELECT id, incarnation_uuid FROM members WHERE incarnation_uuid = ? FOR UPDATE',
                    [$generation],
                )->fetch('assoc');
                if ($member) {
                    if ($member['incarnation_uuid'] !== $generation || (int)$member['id'] < 1) {
                        throw new RuntimeException('Deletion target changed');
                    }
                    $id = (int)$member['id'];
                    $db->execute('SELECT id FROM member_sessions WHERE member_id = ? ORDER BY id FOR UPDATE', [$id])
                        ->fetchAll('num');
                    $expectedMigrations = self::removeRows($db, $id, $generation);
                    self::verifyRemoval($db, $generation, $expectedMigrations);
                    if ($receipts->verifiedRow($db, $record) !== null) {
                        throw new WithdrawalTransitionRejected('Receipt contradicts live member');
                    }
                    $receipts->insert($db, $record);
                } else {
                    self::verifyRemoval($db, $generation, []);
                    if ($receipts->verifiedRow($db, $record) === null) {
                        $db->rollback();

                        return 'unconfirmed';
                    }
                }
                $commitAttempted = true;
                if ($db->commit()) {
                    return 'verified';
                }
            } catch (Throwable) {
                if (!$commitAttempted) {
                    try {
                        if ($db->inTransaction()) {
                            $db->rollback(true);
                        }
                    } catch (Throwable) {
                        $db->getWriteDriver()->disconnect();

                        return 'unknown';
                    }

                    return $attempt === 0 ? 'incomplete' : 'unknown';
                }
            }
            $db->getWriteDriver()->disconnect();
            // A current lock read on this fresh connection waits for the failed connection to resolve.
            $config = $this->db->config();
            $config['driver'] = Mysql::class;
            $config['persistent'] = false;
            $db = new Connection($config);
            try {
                self::verifySchema($db);
            } catch (Throwable) {
                return 'unknown';
            }
        }

        return 'unknown';
    }

    /**
     * Replay database removal for extant generations from the fixed latest independent ledger.
     *
     * @param array<string, \App\Service\Deletion\DeletionRecord> $records Acquisition snapshot.
     * @param array<string, string> $acceptedMissing Missing-generation operations accepted from acquired evidence.
     * @return array{removed:int,missing:int,accepted:array<string,string>,receipted:array<string,string>}
     */
    public static function replayRestore(
        IsolatedRestoreTarget $target,
        Connection $source,
        LedgerCommit $latest,
        array $records,
        array $acceptedMissing,
        ?WithdrawalDeletionReceipts $receipts,
    ): array {
        $ledger = MemberAdmission::managementLedger($source);
        $ledger->requireSettled($latest);
        $active = $ledger->scan($latest);
        $db = $target->connection();
        self::verifyRestoreSchema($target);

        $db->begin();
        try {
            $removed = 0;
            $missing = 0;
            $accepted = [];
            $receipted = [];
            foreach ($active as $record) {
                if ($record->state === 'PREPARED') {
                    continue;
                }
                $generation = $record->incarnation;
                $id = $db->getWriteDriver()->execute(
                    'SELECT id FROM members WHERE incarnation_uuid = ? FOR UPDATE',
                    [$generation],
                )->fetchColumn(0);
                if ($id === false) {
                    if (isset($acceptedMissing[$generation]) && $acceptedMissing[$generation] === $record->operation) {
                        $accepted[$generation] = $record->operation;
                        continue;
                    }
                    $missing++;
                    continue;
                }
                if ((int)$id < 1 || ($records[$generation]->state ?? null) === 'COMPLETED') {
                    throw new WithdrawalTransitionRejected('Restore generation contradicts the acquisition ledger');
                }
                $receipt = $db->execute(
                    'SELECT 1 FROM withdrawal_deletion_receipts WHERE incarnation_uuid = ? OR operation_uuid = ?',
                    [$generation, $record->operation],
                )->fetchColumn(0);
                if ($receipt !== false) {
                    throw new WithdrawalTransitionRejected('Restore receipt contradicts a live generation');
                }
                $migrations = self::removeRows($db, (int)$id, $generation);
                self::verifyRemoval($db, $generation, $migrations);
                if ($record->state === 'AUTHORIZED' && $receipts !== null) {
                    $receipts->insert($db, $record);
                    $receipted[$generation] = $record->operation;
                }
                $removed++;
            }
            $target->connection();
            $ledger->requireSettled($latest);

            if (!$db->commit()) {
                throw new WithdrawalTransitionRejected('Restore deletion commit could not be confirmed');
            }

            return ['removed' => $removed, 'missing' => $missing, 'accepted' => $accepted, 'receipted' => $receipted];
        } catch (Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollback(true);
            }
            throw $error;
        }
    }

    /** Read back committed replay evidence under the same restore lease and boundary. */
    public static function verifyReplayReceipt(
        IsolatedRestoreTarget $target,
        DeletionRecord $record,
        WithdrawalDeletionReceipts $receipts,
    ): void {
        $db = $target->connection();
        $db->begin();
        try {
            self::verifyRemoval($db, $record->incarnation, []);
            if ($receipts->verifiedRow($db, $record) === null || !$db->commit()) {
                throw new WithdrawalTransitionRejected('Restore deletion evidence could not be confirmed');
            }
        } catch (Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollback(true);
            }
            throw $error;
        }
    }

    /** Hash normalized TB26 rows without retaining their contents in the acquisition catalog. */
    public static function migrationDigest(Connection $db): string
    {
        $columns = [
            'id', 'migration_uuid', 'source_snapshot_uuid', 'member_id', 'snapshot_hash', 'source_guest_hash',
            'migrated_counts', 'completed_at', 'expires_at', 'created',
        ];
        $statement = $db->execute(
            'SELECT ' . implode(', ', $columns) . ' FROM history_migrations ORDER BY id',
        );
        $digest = hash_init('sha256');
        foreach ($columns as $column) {
            self::hashField($digest, 'C', $column);
        }
        while (($row = $statement->fetch('num')) !== false) {
            hash_update($digest, 'R');
            foreach ($row as $value) {
                if ($value === null) {
                    hash_update($digest, 'N');
                } else {
                    self::hashField($digest, 'V', (string)$value);
                }
            }
        }

        return hash_final($digest);
    }

    /** Validate detached TB26 minimization and erase only rows whose preserved Guest expiry has arrived. */
    public static function verifyRestoreMigrations(Connection $db, bool $purgeExpired): void
    {
        $now = $db->execute('SELECT UTC_TIMESTAMP(6)')->fetchColumn(0);
        if (!MemberSessions::validDate($now)) {
            throw new RuntimeException('Restore migration clock unavailable');
        }
        $db->begin();
        try {
            $rows = $db->execute(
                'SELECT id, migrated_counts, completed_at, expires_at, HEX(snapshot_hash) AS digest
                 FROM history_migrations WHERE member_id IS NULL ORDER BY id FOR UPDATE',
            )->fetchAll('assoc');
            foreach ($rows as $row) {
                if (
                    (int)$row['id'] < 1 || $row['migrated_counts'] !== '{}'
                    || $row['digest'] !== str_repeat('0', 64)
                    || !MemberSessions::validDate($row['completed_at'])
                    || !MemberSessions::validDate($row['expires_at'])
                    || $row['expires_at'] <= $row['completed_at']
                ) {
                    throw new RuntimeException('Restore migration state unverifiable');
                }
                if (
                    $purgeExpired && $row['expires_at'] <= $now && $db->execute(
                        'DELETE FROM history_migrations WHERE id = ? AND member_id IS NULL',
                        [(int)$row['id']],
                    )->rowCount() !== 1
                ) {
                    throw new RuntimeException('Expired restore migration removal unconfirmed');
                }
            }
            if (!$db->commit()) {
                throw new RuntimeException('Restore migration verification unconfirmed');
            }
        } catch (Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollback(true);
            }
            throw $error;
        }
    }

    /** Add length framing so null, empty, and binary TB26 values remain distinct. */
    private static function hashField(HashContext $digest, string $tag, string $value): void
    {
        hash_update($digest, $tag . pack('N', strlen($value)) . $value);
    }

    /** @return array<int,?string> Exact minimized TB26 expiry values or confirmed expiry deletion. */
    private static function removeRows(Connection $db, int $id, string $generation): array
    {
        if (self::operationsInstalled($db)) {
            $db->execute('DELETE FROM certification_requests WHERE member_id=?', [$id]);
            $db->execute("DELETE FROM operation_receipts WHERE admin_id IS NOT NULL AND
                ((operation_type='MEMBER_MANAGEMENT'
                AND CAST(JSON_EXTRACT(result_reference,'$.target') AS UNSIGNED)=?) OR
                (operation_type='REPORT_MANAGEMENT' AND CAST(JSON_EXTRACT(result_reference,'$.target') AS UNSIGNED) IN
                (SELECT id FROM question_reports WHERE member_id=?)))", [$id, $id]);
            $db->execute("DELETE o FROM notification_outbox o JOIN question_reports r
                ON r.id=JSON_EXTRACT(o.payload, '$.report_id')
                WHERE o.notification_type='QUESTION_REPORT' AND r.member_id=?", [$id]);
            $db->execute("DELETE FROM rate_limit_counters WHERE subject_hash=UNHEX(SHA2(?,256))
                AND scope IN ('QUESTION_REPORT','CERTIFICATION_REQUEST')", [$generation]);
            $db->execute('UPDATE question_reports SET member_id=NULL,description=NULL,resolution=NULL
                WHERE member_id=?', [$id]);
            $db->execute("UPDATE admin_audit_logs SET target_id=NULL,details=NULL
                WHERE target_type='member' AND target_id=?", [$id]);
        }
        $db->execute('DELETE FROM answers WHERE member_id = ? ORDER BY id', [$id]);
        $db->execute(
            'DELETE FROM test_draft_answers WHERE learning_session_item_id IN '
            . '(SELECT i.id FROM learning_session_items i JOIN learning_sessions s ON s.id = i.learning_session_id '
            . 'WHERE s.member_id = ?) ORDER BY id',
            [$id],
        );
        $db->execute(
            'DELETE FROM test_domain_results WHERE test_result_id IN '
            . '(SELECT r.id FROM test_results r JOIN learning_sessions s ON s.id = r.learning_session_id '
            . 'WHERE s.member_id = ?) ORDER BY id',
            [$id],
        );
        foreach (['learning_session_items', 'test_results'] as $table) {
            $db->execute(
                "DELETE FROM $table WHERE learning_session_id IN "
                . '(SELECT id FROM learning_sessions WHERE member_id = ?) ORDER BY id',
                [$id],
            );
        }
        foreach (self::DIRECT as $table) {
            $db->execute("DELETE FROM $table WHERE member_id = ? ORDER BY id", [$id]);
        }
        $expected = self::minimizeMigrations($db, $id, $generation);
        $db->execute('DELETE FROM member_sessions WHERE member_id = ? ORDER BY id', [$id]);
        $removed = $db->execute(
            'DELETE FROM members WHERE id = ? AND incarnation_uuid = ?',
            [$id, $generation],
        )->rowCount();
        if ($removed !== 1) {
            throw new RuntimeException('Deletion target changed');
        }

        return $expected;
    }

    /** @return array<int,?string> Planned TB26 expiry values or confirmed expiry deletion. */
    private static function minimizeMigrations(Connection $db, int $id, string $generation): array
    {
        $expected = [];
        $now = $db->execute('SELECT UTC_TIMESTAMP(6)')->fetchColumn(0);
        if (!MemberSessions::validDate($now)) {
            throw new RuntimeException('Deletion clock unavailable');
        }
        $rows = $db->execute(
            'SELECT id, migrated_counts, completed_at, expires_at FROM history_migrations '
            . 'WHERE member_id = ? ORDER BY id FOR UPDATE',
            [$id],
        )->fetchAll('assoc');
        foreach ($rows as $row) {
            $date = self::originalGuestExpiry($row, $generation);
            $migration = (int)$row['id'];
            if ($date <= $now) {
                $db->execute('DELETE FROM history_migrations WHERE id = ? AND member_id = ?', [$migration, $id]);
                $expected[$migration] = null;
                continue;
            }
            $db->execute(
                "UPDATE history_migrations SET member_id = NULL, migrated_counts = JSON_OBJECT(),
                     snapshot_hash = UNHEX(REPEAT('00', 32)), expires_at = ?
                 WHERE id = ? AND member_id = ?",
                [$date, $migration, $id],
            );
            $expected[$migration] = $date;
        }

        return $expected;
    }

    /** @param array<string,mixed> $row Attached migration to validate before deletion. */
    public static function originalGuestExpiry(array $row, string $generation): string
    {
        $metadata = json_decode((string)$row['migrated_counts'], true, 16, JSON_THROW_ON_ERROR);
        $raw = $metadata['guest_absolute_expires_at'] ?? null;
        $expiry = is_string($raw) ? DateTimeImmutable::createFromFormat(
            '!Y-m-d\TH:i:s\Z',
            $raw,
            new DateTimeZone('UTC'),
        ) : false;
        if (
            $expiry === false || $expiry->format('Y-m-d\TH:i:s\Z') !== $raw
            || ($metadata['member_incarnation_uuid'] ?? null) !== $generation
            || !MemberSessions::validDate($row['completed_at']) || !MemberSessions::validDate($row['expires_at'])
        ) {
            throw new RuntimeException('Unverifiable original Guest expiry');
        }
        $date = $expiry->format('Y-m-d H:i:s.u');
        if ($date <= $row['completed_at'] || $date > $row['expires_at']) {
            throw new RuntimeException('Unverifiable original Guest expiry');
        }

        return $date;
    }

    /** @param array<int,?string> $migrations Verified original expiry or confirmed expiry deletion. */
    private static function verifyRemoval(Connection $db, string $generation, array $migrations): void
    {
        $member = $db->execute('SELECT id FROM members WHERE incarnation_uuid = ? FOR UPDATE', [$generation]);
        if ($member->fetchColumn(0) !== false) {
            throw new RuntimeException('Deletion remains incomplete');
        }
        foreach ($migrations as $id => $expiry) {
            $row = $db->execute(
                'SELECT member_id, migrated_counts, expires_at, HEX(snapshot_hash) AS digest '
                . 'FROM history_migrations WHERE id = ? FOR UPDATE',
                [$id],
            )->fetch('assoc');
            if ($expiry === null && $row === false) {
                continue;
            }
            if (
                !$row || $row['member_id'] !== null || $row['migrated_counts'] !== '{}'
                || $row['expires_at'] !== $expiry
                || $row['digest'] !== str_repeat('0', 64)
            ) {
                throw new RuntimeException('History minimization unconfirmed');
            }
        }
        $detached = $db->execute(
            "SELECT id FROM history_migrations WHERE member_id IS NULL AND
             (JSON_TYPE(migrated_counts) <> 'OBJECT' OR JSON_LENGTH(migrated_counts) <> 0) LIMIT 1",
        )->fetchColumn(0);
        if ($detached !== false) {
            throw new RuntimeException('Detached migration state unconfirmed');
        }
        $children = [
            'test_draft_answers' => ['learning_session_items', 'learning_session_item_id'],
            'test_domain_results' => ['test_results', 'test_result_id'],
            'learning_session_items' => ['learning_sessions', 'learning_session_id'],
            'test_results' => ['learning_sessions', 'learning_session_id'],
        ];
        foreach ([...self::DIRECT, 'answers', 'history_migrations', 'member_sessions'] as $table) {
            $children[$table] = ['members', 'member_id'];
        }
        foreach ($children as $table => [$parent, $column]) {
            if (
                $db->execute(
                    "SELECT 1 FROM $table c LEFT JOIN $parent p ON p.id = c.$column
                 WHERE c.$column IS NOT NULL AND p.id IS NULL LIMIT 1",
                )->fetchColumn(0) !== false
            ) {
                throw new RuntimeException('Dependent rows are unconfirmed');
            }
        }
    }

    /** Require the deployed member FK boundary and the live FK checks before changing rows. */
    public static function verifySchema(Connection $db): void
    {
        if (!MemberAdmission::isolatedDatabase($db)) {
            throw new RuntimeException('Deletion requires an isolated writer');
        }
        self::verifyForeignKeys($db);
    }

    /** Verify the same schema rules over the fenced restore connection. */
    public static function verifyRestoreSchema(IsolatedRestoreTarget $target): void
    {
        self::verifyForeignKeys($target->connection());
    }

    /** Older verified media predate the four operations tables. Reject partial installations. */
    private static function operationsInstalled(Connection $db): bool
    {
        $count = (int)$db->execute("SELECT COUNT(*) FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN
            ('certification_requests','question_reports','notification_outbox','rate_limit_counters')")->fetchColumn(0);

        $migrated = $db->execute('SELECT 1 FROM cake_migrations WHERE version=20261206000005')->fetchColumn(0);

        return match ([$count, $migrated !== false]) {
            [0, false] => false, [4, true] => true,
            default => throw new RuntimeException('Incomplete operations schema'),
        };
    }

    /** Check the deployed FK boundary on an authorized connection. */
    private static function verifyForeignKeys(Connection $db): void
    {
        if ((int)$db->execute('SELECT @@foreign_key_checks')->fetchColumn(0) !== 1) {
            throw new RuntimeException('Deletion FK checks unavailable');
        }
        $engine = $db->execute(
            'SELECT ENGINE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            ['withdrawal_deletion_receipts'],
        )->fetchColumn(0);
        if ($engine !== 'InnoDB') {
            throw new RuntimeException('Transactional withdrawal receipt storage unavailable');
        }
        $materialMigration = $db->execute('SELECT 1 FROM cake_migrations WHERE version=20261206000006')->fetchColumn(0);
        $driver = $db->getWriteDriver();
        if (!$driver instanceof Mysql) {
            throw new RuntimeException('Deletion schema verification requires MySQL');
        }
        $catalogInstalled = GuestDataInventory::catalogInstalled($driver);
        $materialTables = ['material_exam_versions', 'material_links', 'materials', ...array_keys(
            GuestDataInventory::CATALOG_COLUMNS,
        )];
        $marks = implode(',', array_fill(0, count($materialTables), '?'));
        $materialColumns = $db->execute(
            "SELECT TABLE_NAME,COUNT(*) AS n FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ($marks) GROUP BY TABLE_NAME ORDER BY TABLE_NAME",
            $materialTables,
        )->fetchAll('assoc');
        $htmlMigrated = $db->execute('SELECT 1 FROM cake_migrations WHERE version=20261208000001')->fetchColumn(0)
            !== false;
        $htmlColumn = $db->execute("SELECT DATA_TYPE,IS_NULLABLE FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='material_links'
            AND COLUMN_NAME='affiliate_html'")->fetch('num');
        $expectedMaterials = $materialMigration === false ? [] : [
            'material_exam_versions' => 4, 'material_links' => $htmlMigrated ? 10 : 9,
            'materials' => $catalogInstalled ? 19 : 12,
        ];
        if ($catalogInstalled) {
            $expectedMaterials += GuestDataInventory::CATALOG_COLUMNS;
            ksort($expectedMaterials, SORT_STRING);
            GuestSchema::verify(
                $driver,
                GuestSchema::mysqlVersion($driver),
                expectedGeneration: GuestDataInventory::autProductionInstalled($driver) ? 22 : 21,
                allowSeedLedger: true,
            );
        }
        if (
            array_map('intval', array_column($materialColumns, 'n', 'TABLE_NAME')) !== $expectedMaterials
            || $htmlColumn !== ($htmlMigrated ? ['text', 'YES'] : false)
        ) {
            throw new RuntimeException('Unexpected shared material schema');
        }
        $edges = $db->execute(
            "SELECT DISTINCT TABLE_NAME, REFERENCED_TABLE_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = DATABASE() AND UNIQUE_CONSTRAINT_SCHEMA = DATABASE()
             AND REFERENCED_TABLE_NAME IN ('members','learning_sessions','learning_session_items','test_results')
             ORDER BY TABLE_NAME, REFERENCED_TABLE_NAME",
        )->fetchAll('num');
        $expected = [
            ['answers', 'learning_session_items'], ['answers', 'learning_sessions'], ['answers', 'members'],
            ['bookmarks', 'members'], ['history_migrations', 'members'], ['learning_preferences', 'members'],
            ['learning_session_items', 'learning_sessions'], ['learning_sessions', 'members'],
            ['member_consents', 'members'], ['member_sessions', 'members'], ['operation_receipts', 'members'],
            ['test_domain_results', 'test_results'], ['test_draft_answers', 'learning_session_items'],
            ['test_results', 'learning_sessions'],
        ];
        if (self::operationsInstalled($db)) {
            $expected[] = ['certification_requests', 'members'];
            $expected[] = ['question_reports', 'members'];
            sort($expected);
        }
        $unsafe = $db->execute(
            "SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME
             IN ('members','learning_sessions','learning_session_items','test_results')
             AND DELETE_RULE NOT IN ('RESTRICT','NO ACTION') LIMIT 1",
        )->fetchColumn(0);
        if ($edges !== $expected || $unsafe !== false) {
            throw new RuntimeException('Unexpected deletion FK boundary');
        }
    }
}
