<?php
declare(strict_types=1);

namespace App\Service\Deletion;

use App\Poc07\AtomicFile;
use App\Service\Account\MemberAuthException;
use App\Service\Account\MemberAuthStatus;
use App\Service\Account\OAuthRestartRequired;
use App\Service\Release\ReleaseMode;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\Utility\Security;
use Closure;
use Throwable;

// Lock failures are reported without paths or identifying data.
// phpcs:disable Generic.PHP.NoSilencedErrors
final class MemberAdmission
{
    public const RESTORE_CLOSED = 'restore-closed';
    private const RESTORE_LEDGER = 'restore-ledger';
    private const RESTORE_LIVE = 'restore-live';

    private static ?self $active = null;
    private static ?IsolatedRestoreFence $closedRestore = null;
    private static ?IsolatedRestoreFence $mediaMaintenance = null;
    private ?bool $flowExclusive = null;
    private bool $publishing = false;
    private bool $managedReceipts = false;
    private ?RestorePublication $restorePublication = null;

    /**
     * @var array<string,resource>
     */
    private array $held = [];

    /** Bind admission to the storage, gate and process-lock namespace. */
    private function __construct(
        private readonly string $directory,
        private readonly WithdrawalTransitions $transitions,
        private readonly DeletionLedger $ledger,
        private readonly IsolatedLedgerStorage $storage,
        private readonly Connection $db,
    ) {
    }

    /** Identify environments where member operations require a provisioned admission boundary. */
    public static function required(): bool
    {
        return getenv('APP_ENV') === 'production' || ReleaseMode::guest() || self::drainRequired();
    }

    /** The restore orchestrator is installed only in the configured isolated environment. */
    public static function drainRequired(): bool
    {
        return getenv('WITHDRAWAL_ADMISSION') !== false || getenv('WITHDRAWAL_RESTORE_APPROVAL') !== false
            || (getenv('APP_ENV') === 'dev004-isolated' && getenv('WITHDRAWAL_ADMISSION_ROOT') !== false);
    }

    /** Verify the socket-only synthetic test environment instead of trusting APP_ENV alone. */
    public static function isolatedDatabase(Connection $db, bool $stagingFixture = false): bool
    {
        $config = $db->config();
        $socket = $config['unix_socket'] ?? null;

        $environment = $stagingFixture && defined('WORKBOOKS_TEST_BOOTSTRAP') ? 'staging' : 'dev004-isolated';
        if (
            getenv('APP_ENV') !== $environment || ($config['database'] ?? null) !== 'dev004_sandbox'
            || !is_string($socket) || $socket === '' || $socket !== getenv('DEV004_MYSQL_SOCKET')
            || @filetype($socket) !== 'socket'
        ) {
            return false;
        }
        foreach ([$db->getReadDriver(), $db->getWriteDriver()] as $driver) {
            $active = $driver->config();
            if (
                !$driver instanceof Mysql || ($active['unix_socket'] ?? null) !== $socket
                || ($active['database'] ?? null) !== 'dev004_sandbox'
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Hold a shared drain permit around an entire HTTP request or console command.
     * The narrower member permit may be acquired inside this boundary.
     *
     * @template T
     * @param \Cake\Database\Connection $db Configured application database.
     * @param \Closure():T $work Work to drain before restore management begins.
     * @return T
     */
    public static function drainBoundary(Connection $db, Closure $work): mixed
    {
        if (!self::drainRequired()) {
            return $work();
        }
        try {
            if (!self::isolatedDatabase($db) || getenv('WITHDRAWAL_ADMISSION') !== 'isolated') {
                throw self::unavailable();
            }
            $directory = self::privateDirectory('WITHDRAWAL_ADMISSION_ROOT');
            $witness = self::privateDirectory('WITHDRAWAL_ADMISSION_WITNESS');
            if ($directory === $witness) {
                throw self::unavailable();
            }
            $gate = @fopen($directory . '/gate.lock', 'rb');
            if ($gate === false) {
                throw self::unavailable();
            }
            $deadline = hrtime(true) + 2_000_000_000;
            $locked = false;
            do {
                if (@flock($gate, LOCK_SH | LOCK_NB)) {
                    $locked = true;
                    break;
                }
                usleep(10000);
            } while (hrtime(true) < $deadline);
            if (!$locked) {
                fclose($gate);
                throw self::unavailable();
            }
        } catch (Throwable) {
            throw self::unavailable();
        }
        try {
            self::publication($db, $directory, $witness);

            return $work();
        } finally {
            fclose($gate);
        }
    }

    /**
     * Run the whole request under the publication permit.
     *
     * @template T
     * @param \Cake\Database\Connection $db Writer configuration.
     * @param \Closure():T $work Request or isolated worker operation.
     * @return T
     */
    public static function run(Connection $db, Closure $work): mixed
    {
        ReleaseMode::requireMember();
        if (!self::required()) {
            return $work();
        }
        try {
            if (
                !self::isolatedDatabase($db) || getenv('WITHDRAWAL_ADMISSION') !== 'isolated' || self::$active !== null
            ) {
                throw self::unavailable();
            }
            $directory = self::privateDirectory('WITHDRAWAL_ADMISSION_ROOT');
            $objects = self::privateDirectory('WITHDRAWAL_ADMISSION_OBJECTS');
            $witness = self::privateDirectory('WITHDRAWAL_ADMISSION_WITNESS');
            $key = getenv('WITHDRAWAL_ADMISSION_KEY');
            if (
                !is_string($key) || !preg_match('/\A[0-9a-f]{64}\z/', $key)
                || $directory === $objects || $directory === $witness
            ) {
                throw self::unavailable();
            }
            $storage = new IsolatedLedgerStorage($objects, $witness, $db);
            $ledger = new DeletionLedger($storage, 'fixture', 'withdrawals', 1, [1 => (string)hex2bin($key)]);
            $scope = new self($directory, new WithdrawalTransitions($ledger, $db), $ledger, $storage, $db);
            $scope->lock('gate', exclusive: false, existing: true);
        } catch (Throwable) {
            throw self::unavailable();
        }
        try {
            [$publication, $scope->restorePublication] = self::publication($db, $directory, $witness, $ledger);
            $scope->managedReceipts = $publication === IsolatedReceiptKeys::PUBLICATION;
            self::$active = $scope;

            return $work();
        } finally {
            self::$active = null;
            $scope->releaseExcept([]);
        }
    }

    /** Current permit, or fail closed when the caller skipped admission. */
    public static function current(): ?self
    {
        ReleaseMode::requireMember();
        if (self::$active === null && self::required()) {
            throw self::unavailable();
        }

        return self::$active;
    }

    /** Read managed receipt state only under the existing shared publication permit. */
    public function receiptKeys(): ?IsolatedReceiptKeys
    {
        return $this->managedReceipts
            ? new IsolatedReceiptKeys(
                $this->directory,
                self::privateDirectory('WITHDRAWAL_ADMISSION_WITNESS'),
                $this->restorePublication?->epoch,
            )
            : null;
    }

    /**
     * Exclude admitted writers (including their database commits) before taking the media fence.
     *
     * @template T
     * @param \Cake\Database\Connection $db Isolated writer.
     * @param \Closure(string,string,\App\Service\Deletion\IsolatedRestoreFence,int,?\App\Service\Deletion\RestorePublication):T $work Media operation.
     * @return T
     */
    public static function manageReceipts(Connection $db, Closure $work): mixed
    {
        [$directory, $witness] = self::managementRoots($db);
        $gate = @fopen($directory . '/gate.lock', 'rbe');
        if ($gate === false) {
            throw self::unavailable();
        }
        try {
            if (!@flock($gate, LOCK_EX | LOCK_NB)) {
                throw self::unavailable();
            }
            [$state, $publication] = self::publication($db, $directory, $witness, management: true);
            if ($state !== IsolatedReceiptKeys::PUBLICATION) {
                throw self::unavailable();
            }
            $fence = new IsolatedRestoreFence($directory . '/restore', $db);

            return $fence->run(static function (int $generation) use (
                $directory,
                $witness,
                $fence,
                $publication,
                $work,
            ) {
                self::$mediaMaintenance = $fence;
                try {
                    if ($publication !== null) {
                        self::recordLiveMedia($directory, $witness, $publication, $fence, $generation);
                    }
                    $result = $work($directory, $witness, $fence, $generation, $publication);
                    if ($publication !== null) {
                        self::recordLiveMedia($directory, $witness, $publication, $fence, $generation);
                    }

                    return $result;
                } finally {
                    self::$mediaMaintenance = null;
                }
            });
        } finally {
            fclose($gate);
        }
    }

    /** Require the same drained publication gate and current media fence for maintenance writes. */
    public static function requireMediaMaintenance(IsolatedRestoreFence $fence, int $generation): void
    {
        if (self::$mediaMaintenance !== $fence) {
            throw self::unavailable();
        }
        $fence->requireCurrent($generation);
    }

    /** Reclaim drained per-generation lock files so their names do not retain member UUIDs. */
    public static function clearGenerationLocks(IsolatedRestoreFence $fence, int $generation): void
    {
        self::requireMediaMaintenance($fence, $generation);
        $directory = self::privateDirectory('WITHDRAWAL_ADMISSION_ROOT');
        $files = glob($directory . '/generation-*.lock');
        if ($files === false) {
            throw self::unavailable();
        }
        foreach ($files as $file) {
            DeletionRecord::validateUuid(substr(basename($file), 11, -5));
            $stat = @lstat($file);
            if (
                $stat === false || ($stat['mode'] & 0170000) !== 0100000 || $stat['size'] !== 0
                || $stat['nlink'] !== 1 || !@unlink($file)
            ) {
                throw self::unavailable();
            }
        }
        AtomicFile::syncDirectory($directory);
    }

    /** Publish CLOSED before draining existing shared publication permits. */
    public static function closeForRestore(Connection $db): void
    {
        [$directory, $witness] = self::managementRoots($db);
        $fence = new IsolatedRestoreFence($directory . '/restore', $db);
        $ledger = self::managementLedger($db);
        $marker = @file_get_contents($witness . '/' . self::RESTORE_CLOSED, false, null, 0, 98);
        $previous = null;
        if (is_string($marker) && strlen($marker) === 97) {
            $open = $ledger->restorePublication();
            if ($open !== null && str_starts_with($marker, $open->session . ':')) {
                self::publication($db, $directory, $witness, $ledger, management: true);
                $previous = (int)@file_get_contents($directory . '/restore/generation');
            }
        }
        $close = static function (int $generation) use ($db, $directory, $witness, $fence): void {
            $publication = $directory . '/publication';
            $marker = $witness . '/' . self::RESTORE_CLOSED;
            $gate = @fopen($directory . '/gate.lock', 'rbe');
            if ($gate === false) {
                throw self::unavailable();
            }
            try {
                $state = @file_get_contents($publication);
                clearstatcache(true, $marker);
                $session = @file_get_contents($marker, false, null, 0, 98);
                $ledger = self::managementLedger($db);
                $open = is_string($session) && strlen($session) === 97 ? $ledger->restorePublication() : null;
                if ($open !== null && is_string($session) && str_starts_with($session, $open->session . ':')) {
                    self::publication($db, $directory, $witness, $ledger, management: true, fenceOffset: 1);
                    $session = bin2hex(random_bytes(16));
                    AtomicFile::replace($marker, $session);
                } elseif ($session === false) {
                    self::requireNoClosure($witness);
                    if ($state !== IsolatedReceiptKeys::PUBLICATION) {
                        throw self::unavailable();
                    }
                    // Check that managed receipt state is actually provisioned before closing.
                    (new IsolatedReceiptKeys($directory, $witness))->read();
                    $session = bin2hex(random_bytes(16));
                    AtomicFile::replace($marker, $session);
                } elseif (!preg_match('/\A[0-9a-f]{32}(?::[0-9a-f]{64})?\z/', $session)) {
                    throw self::unavailable();
                }
                AtomicFile::replace($publication, 'CLOSED');
                if (!@flock($gate, LOCK_EX)) {
                    throw self::unavailable();
                }
                $fence->requireCurrent($generation);
                IsolatedRestoreEpoch::begin($witness, substr($session, 0, 32));
                $anchor = $witness . '/' . self::RESTORE_LEDGER;
                $latest = $ledger->latest();
                if (strlen($session) === 32) {
                    $priorOpen = $ledger->restorePublication();
                    if (@lstat($anchor) === false || $priorOpen !== null) {
                        AtomicFile::replace($anchor, json_encode($latest->fields(), JSON_THROW_ON_ERROR));
                    }
                    $bytes = @file_get_contents($anchor);
                    if (
                        $bytes === false
                        || DeletionLedger::commit(json_decode($bytes, true, 8, JSON_THROW_ON_ERROR))->fields()
                            !== $latest->fields()
                    ) {
                        throw self::unavailable();
                    }
                    AtomicFile::replace($marker, $session . ':' . hash('sha256', $bytes));
                }
                self::requireRestoreLedger($ledger, $witness, $latest);
            } finally {
                fclose($gate);
            }
        };
        if ($previous === null) {
            $fence->run($close);
        } else {
            $fence->runIfUnchanged($previous, $close);
        }
    }

    /**
     * Hold the drained publication gate and the restore fence throughout a closed operation.
     *
     * @param \Closure(string,string,string,\App\Service\Deletion\IsolatedRestoreFence,int):void $work Restore operation.
     * @param int|null $previousGeneration Previously inspected fence, for a conditional next generation.
     */
    public static function manageClosedRestore(Connection $db, Closure $work, ?int $previousGeneration = null): void
    {
        [$directory, $witness] = self::managementRoots($db);
        self::closedSession($directory, $witness);
        $gate = @fopen($directory . '/gate.lock', 'rbe');
        if ($gate === false) {
            throw self::unavailable();
        }
        try {
            if (!@flock($gate, LOCK_EX | LOCK_NB)) {
                throw self::unavailable();
            }
            $session = self::closedSession($directory, $witness);
            // Replaying or inspecting a finished session must not advance its live fence.
            if (self::managementLedger($db)->restorePublication()?->session === $session) {
                throw self::unavailable();
            }
            $fence = new IsolatedRestoreFence($directory . '/restore', $db);
            $operation = static function (int $generation) use ($directory, $witness, $session, $fence, $work): void {
                if (self::closedSession($directory, $witness) !== $session) {
                    throw self::unavailable();
                }
                self::$closedRestore = $fence;
                try {
                    $work($directory, $witness, $session, $fence, $generation);
                } finally {
                    self::$closedRestore = null;
                }
            };
            if ($previousGeneration === null) {
                $fence->run($operation);
            } else {
                $fence->runIfUnchanged($previousGeneration, $operation);
            }
        } finally {
            fclose($gate);
        }
    }

    /** Reject a latest ledger that differs from the independently fixed closed-session root. */
    public static function requireRestoreLedger(DeletionLedger $ledger, string $witness, LedgerCommit $latest): void
    {
        $bytes = @file_get_contents($witness . '/' . self::RESTORE_LEDGER);
        $marker = @file_get_contents($witness . '/' . self::RESTORE_CLOSED, false, null, 0, 98);
        if (
            $bytes === false || $marker === false
            || !preg_match('/\A([0-9a-f]{32}):([0-9a-f]{64})\z/', $marker, $matches)
            || $ledger->latest()->fields() !== $latest->fields()
        ) {
            throw self::unavailable();
        }
        $anchor = DeletionLedger::commit(json_decode($bytes, true, 8, JSON_THROW_ON_ERROR));
        if ($anchor->fields() === $latest->fields() && hash_equals($matches[2], hash('sha256', $bytes))) {
            return;
        }
        if (!self::restoreCompletionOnly($ledger, $anchor, $latest)) {
            throw self::unavailable();
        }
        $latestBytes = json_encode($latest->fields(), JSON_THROW_ON_ERROR);
        $latestDigest = hash('sha256', $latestBytes);
        if (
            !hash_equals($matches[2], hash('sha256', $bytes))
            && !hash_equals($matches[2], $latestDigest)
        ) {
            throw self::unavailable();
        }
        // The ledger CAS may have committed immediately before SIGKILL. Publish the new
        // marker first so either side of the pair can be safely reconciled on retry.
        AtomicFile::replace($witness . '/' . self::RESTORE_CLOSED, $matches[1] . ':' . $latestDigest);
        AtomicFile::replace($witness . '/' . self::RESTORE_LEDGER, $latestBytes);
        if (
            @file_get_contents($witness . '/' . self::RESTORE_LEDGER) !== $latestBytes
            || @file_get_contents($witness . '/' . self::RESTORE_CLOSED) !== $matches[1] . ':' . $latestDigest
        ) {
            throw self::unavailable();
        }
    }

    /** Allow only monotonic AUTHORIZED-to-COMPLETED ledger changes made under the closed restore gate. */
    private static function restoreCompletionOnly(
        DeletionLedger $ledger,
        LedgerCommit $anchor,
        LedgerCommit $latest,
    ): bool {
        if ($latest->generation <= $anchor->generation) {
            return false;
        }
        try {
            $ledger->requireSettled($latest);
            $before = $ledger->scan($anchor);
            $after = $ledger->scan($latest);
        } catch (Throwable) {
            return false;
        }
        if (array_keys($before) !== array_keys($after)) {
            return false;
        }
        $changes = 0;
        foreach ($before as $generation => $record) {
            $next = $after[$generation];
            if ($record->fields() === $next->fields()) {
                continue;
            }
            if (
                $record->state !== 'AUTHORIZED' || $next->state !== 'COMPLETED'
                || $record->operation !== $next->operation || $record->authorizedAt !== $next->authorizedAt
                || $record->incarnation !== $next->incarnation || $next->updatedAt < $record->updatedAt
            ) {
                return false;
            }
            $changes++;
        }

        return $changes > 0 && $changes === $latest->generation - $anchor->generation;
    }

    /** Reconcile a restore asset only across completions made under the same closed fence. */
    public static function requireRestoreLedgerAdvance(
        DeletionLedger $ledger,
        LedgerCommit $previous,
        LedgerCommit $latest,
        IsolatedRestoreFence $fence,
        int $generation,
    ): void {
        self::requireClosedRestore($fence, $generation);
        if ($previous->fields() !== $latest->fields() && !self::restoreCompletionOnly($ledger, $previous, $latest)) {
            throw self::unavailable();
        }
    }

    /** Keep restore-only database authorization inside the drained gate scope. */
    public static function requireClosedRestore(IsolatedRestoreFence $fence, int $generation): void
    {
        if (self::$closedRestore !== $fence) {
            throw self::unavailable();
        }
        $fence->requireCurrent($generation);
    }

    /** Read both independent closure records before accepting a restore operation. */
    private static function closedSession(string $directory, string $witness): string
    {
        $session = @file_get_contents($witness . '/' . self::RESTORE_CLOSED, false, null, 0, 98);
        if (
            $session === false || !preg_match('/\A[0-9a-f]{32}:[0-9a-f]{64}\z/', $session)
            || @file_get_contents($directory . '/publication') !== 'CLOSED'
        ) {
            throw self::unavailable();
        }

        return substr($session, 0, 32);
    }

    /** @return array{string,string} Private gate and independent witness directories. */
    private static function managementRoots(Connection $db): array
    {
        if (
            PHP_SAPI !== 'cli' || !self::isolatedDatabase($db) || $db->inTransaction()
            || getenv('WITHDRAWAL_ADMISSION') !== 'isolated' || self::$active !== null
        ) {
            throw self::unavailable();
        }
        $directory = self::privateDirectory('WITHDRAWAL_ADMISSION_ROOT');
        $witness = self::privateDirectory('WITHDRAWAL_ADMISSION_WITNESS');
        $rootStat = @stat($directory);
        $witnessStat = @stat($witness);
        if (
            $rootStat === false || $witnessStat === false || $rootStat['dev'] === $witnessStat['dev']
            || !function_exists('posix_geteuid') || $rootStat['uid'] !== posix_geteuid()
        ) {
            throw self::unavailable();
        }

        return [$directory, $witness];
    }

    /** A closure marker in the independent store also stops admission during publication or rollback. */
    private static function requireNoClosure(string $witness): void
    {
        $files = @scandir($witness);
        if (
            $files === false || in_array(self::RESTORE_CLOSED, $files, true)
            || in_array(self::RESTORE_LEDGER, $files, true) || in_array('restore-auth-epoch', $files, true)
            || in_array(self::RESTORE_LIVE, $files, true)
        ) {
            throw self::unavailable();
        }
    }

    /** Reject missing or downgraded publication state at both admission boundaries. */
    private static function requireReadyPublication(string $directory, string $witness): string
    {
        $publication = @file_get_contents($directory . '/publication');
        if (
            !in_array($publication, ['ready', IsolatedReceiptKeys::PUBLICATION], true)
            || ($publication === 'ready' && (
                @lstat($directory . '/receipt-keys') !== false
                || @lstat($witness . '/receipt-keys.sha256') !== false
            ))
        ) {
            throw self::unavailable();
        }

        return $publication;
    }

    /** @return array{string,?\App\Service\Deletion\RestorePublication} Admission under the shared drain lock. */
    private static function publication(
        Connection $db,
        string $directory,
        string $witness,
        ?DeletionLedger $ledger = null,
        bool $management = false,
        int $fenceOffset = 0,
    ): array {
        $approval = getenv('WITHDRAWAL_RESTORE_APPROVAL');
        if ($approval === false) {
            self::requireNoClosure($witness);

            return [self::requireReadyPublication($directory, $witness), null];
        }
        $record = ($ledger ?? self::configuredLedger($db, $witness))->restorePublication();
        if ($record === null || !hash_equals($record->approval(), $approval)) {
            throw self::unavailable();
        }
        self::verifyRestorePublication($directory, $witness, $record, live: true, fenceOffset: $fenceOffset);
        if (!IsolatedRestoreTarget::matches($db, $record->target)) {
            throw self::unavailable();
        }
        $keys = new IsolatedReceiptKeys($directory, $witness, $record->epoch);
        if ($management) {
            $keys->read();
        } else {
            $keys->forWorker();
        }

        return [IsolatedReceiptKeys::PUBLICATION, $record];
    }

    /** Verify the durable preconditions without acquiring the independent ledger lock again. */
    public static function verifyRestorePublication(
        string $directory,
        string $witness,
        RestorePublication $record,
        bool $live = false,
        int $fenceOffset = 0,
    ): void {
        $anchor = @file_get_contents($witness . '/' . self::RESTORE_LEDGER);
        if (
            $anchor === false || DeletionLedger::commit(json_decode($anchor, true, 8, JSON_THROW_ON_ERROR))->fields()
                !== $record->ledger
            || @file_get_contents($witness . '/' . self::RESTORE_CLOSED)
                !== $record->session . ':' . hash('sha256', $anchor)
            || self::closedSession($directory, $witness) !== $record->session
            || @fileowner($directory) !== $record->operator
            || !hash_equals($record->epoch, IsolatedRestoreEpoch::effective(''))
        ) {
            throw self::unavailable();
        }
        $actual = @file_get_contents($directory . '/restore/generation');
        $catalog = @file_get_contents($witness . '/backup-catalog.sha256');
        $catalogBytes = @file_get_contents($directory . '/restore/catalog');
        if ($catalog === false || $catalogBytes === false || !hash_equals($catalog, hash('sha256', $catalogBytes))) {
            throw self::unavailable();
        }
        $keys = @file_get_contents($witness . '/receipt-keys.sha256');
        if (!is_string($actual) || (string)(int)$actual !== $actual || (int)$actual < $record->fence) {
            throw self::unavailable();
        }
        $prior = (string)((int)$actual - $fenceOffset);
        if ($prior === (string)$record->fence && $catalog === $record->catalog && $keys === $record->receiptKeys) {
            return;
        }
        if (!$live || $prior === (string)$record->fence) {
            throw self::unavailable();
        }
        $bytes = @file_get_contents($witness . '/' . self::RESTORE_LIVE);
        if (
            $bytes !== json_encode([$record->session, $prior, $catalog, $keys], JSON_THROW_ON_ERROR)
            || !is_string($keys)
        ) {
            throw self::unavailable();
        }
    }

    /** Advance the live evidence for a previously approved database under the media fence. */
    private static function recordLiveMedia(
        string $directory,
        string $witness,
        RestorePublication $record,
        IsolatedRestoreFence $fence,
        int $generation,
    ): void {
        self::requireMediaMaintenance($fence, $generation);
        (new IsolatedReceiptKeys($directory, $witness))->read();
        (new IsolatedBackupCatalog(
            $fence,
            $directory . '/restore/catalog',
            $witness . '/backup-catalog.sha256',
        ))->read($generation);
        $state = [
            $record->session,
            (string)$generation,
            @file_get_contents($witness . '/backup-catalog.sha256'),
            @file_get_contents($witness . '/receipt-keys.sha256'),
        ];
        AtomicFile::replace($witness . '/' . self::RESTORE_LIVE, json_encode($state, JSON_THROW_ON_ERROR));
        self::verifyRestorePublication($directory, $witness, $record, live: true);
    }

    /**
     * Reconcile an interrupted approval using a fresh authenticated read of the same witness.
     *
     * @phpstan-impure
     */
    public static function restoreOpenConfirmed(Connection $db, string $asset, string $approval, int $prior): bool
    {
        [$directory, $witness] = self::managementRoots($db);
        $record = self::configuredLedger($db, $witness)->restorePublication();
        if ($record === null || $record->session !== self::closedSession($directory, $witness)) {
            return false;
        }
        if (
            $record->asset !== $asset || $record->fence !== $prior + 1 || !hash_equals($record->approval(), $approval)
        ) {
            throw self::unavailable();
        }
        self::verifyRestorePublication($directory, $witness, $record, live: true);

        return true;
    }

    /** Open the admitted ledger for management checks and fenced restore completion. */
    public static function managementLedger(Connection $db): DeletionLedger
    {
        [, $witness] = self::managementRoots($db);

        return self::configuredLedger($db, $witness);
    }

    /** Create a ledger using the isolated configuration, without assuming a CLI process. */
    private static function configuredLedger(Connection $db, string $witness): DeletionLedger
    {
        $objects = self::privateDirectory('WITHDRAWAL_ADMISSION_OBJECTS');
        $key = getenv('WITHDRAWAL_ADMISSION_KEY');
        if (!is_string($key) || !preg_match('/\A[0-9a-f]{64}\z/', $key)) {
            throw self::unavailable();
        }
        $storage = new IsolatedLedgerStorage($objects, $witness, $db);

        return new DeletionLedger($storage, 'fixture', 'withdrawals', 1, [1 => (string)hex2bin($key)]);
    }

    /** Read the public, non-identifying OAuth start generation from independently committed evidence. */
    public static function oauthFlowGeneration(): int
    {
        return self::current()?->authenticationFlow()['generation'] ?? 0;
    }

    /**
     * Hold the shared registration permit before subject, generation and DB row locks.
     *
     * @template T
     * @param \Closure():T $work OAuth finalization, performed after external provider communication.
     * @return T
     */
    public static function oauthFinalization(Closure $work): mixed
    {
        $scope = self::current();

        return $scope === null ? $work() : $scope->flowPermit(false, $work);
    }

    /**
     * Isolated withdrawal boundary. Acquire before authenticating or opening a transaction.
     *
     * @template T
     * @param \Closure():T $work Protected withdrawal operation.
     * @return T
     */
    public function withdrawalFinalization(Closure $work): mixed
    {
        return $this->flowPermit(true, $work);
    }

    /**
     * The flow lock and the short witness lock protect different operations.
     *
     * @template T
     * @param bool $exclusive Whether to fence new registrations for a withdrawal.
     * @param \Closure():T $work Protected operation.
     * @return T
     */
    private function flowPermit(bool $exclusive, Closure $work): mixed
    {
        if ($this->flowExclusive !== null || array_keys($this->held) !== ['gate'] || $this->db->inTransaction()) {
            throw self::unavailable();
        }

        return $this->phase(function () use ($exclusive, $work) {
            $this->lock('auth-flow', exclusive: $exclusive, existing: true);
            $this->flowExclusive = $exclusive;
            try {
                return $work();
            } finally {
                $this->flowExclusive = null;
            }
        });
    }

    /** Reject an admitted CAS that is outside the exclusive withdrawal boundary. */
    public function requireLedgerPublication(IsolatedLedgerStorage $storage): void
    {
        if (!$this->publishing || $this->flowExclusive !== true || $this->storage !== $storage) {
            throw new WithdrawalTransitionRejected('Withdrawal publication permit required');
        }
    }

    /**
     * Confirm a durably consumed proof using the ledger bound to this permit.
     *
     * @param array{operation:string,generation:string,authenticated:int,expires:int,purpose:string,member:int} $proof
     *   Internal handoff.
     */
    public function confirmWithdrawal(array $proof): bool
    {
        if (
            $this->flowExclusive !== true || $this->publishing
            || !isset($this->held['generation-' . $proof['generation']])
        ) {
            throw new WithdrawalTransitionRejected('Withdrawal publication permit required');
        }
        $this->publishing = true;
        try {
            return $this->transitions->confirmConsumed($proof);
        } finally {
            $this->publishing = false;
        }
    }

    /** Verify registration eligibility within the witness permit. */
    public static function requireRegistration(int $started): void
    {
        $scope = self::current();
        if ($scope !== null && $scope->flowExclusive !== false) {
            throw self::unavailable();
        }
        $flow = $scope?->authenticationFlow() ?? ['generation' => 0, 'deletionInProgress' => false];
        if ($flow['generation'] !== $started) {
            throw new OAuthRestartRequired();
        }
        if ($flow['deletionInProgress']) {
            throw self::unavailable();
        }
    }

    /**
     * Read the latest verified registration state without logging ledger details.
     *
     * @return array{generation:int,deletionInProgress:bool}
     */
    private function authenticationFlow(): array
    {
        try {
            return $this->ledger->authenticationFlow();
        } catch (Throwable) {
            throw self::unavailable();
        }
    }

    /** Serialize a verified Google identity without writing the subject into the lock namespace. */
    public function subject(string $subject): void
    {
        $name = 'subject-' . hash_hmac('sha256', $subject, Security::getSalt());
        if (!isset($this->held[$name])) {
            foreach (array_keys($this->held) as $held) {
                if (str_starts_with($held, 'generation-')) {
                    throw self::unavailable();
                }
            }
        }
        $this->lock($name);
    }

    /** Require both existing locks at a destructive handoff. */
    public function requireWithdrawal(string $generation, string $subject): void
    {
        $provider = 'subject-' . hash_hmac('sha256', $subject, Security::getSalt());
        if ($this->flowExclusive !== true || !isset($this->held[$provider], $this->held['generation-' . $generation])) {
            throw self::unavailable();
        }
    }

    /** Acquire the generation in advance of DB row locks. */
    public function hold(string $generation): void
    {
        DeletionRecord::validateUuid($generation);
        $this->lock('generation-' . $generation);
    }

    /** @return array<string, \App\Service\Deletion\DeletionRecord> */
    public function withdrawalRecords(): array
    {
        return $this->ledger->scan();
    }

    /** Fence delayed authorization using the latest observed version of the same pending intent. */
    public function retirePending(string $generation, string $operation): bool
    {
        if ($this->flowExclusive !== true || !isset($this->held['generation-' . $generation])) {
            throw self::unavailable();
        }
        $snapshot = $this->ledger->inspect($generation);
        if ($snapshot['record']?->operation !== $operation || $snapshot['pending'] === null) {
            return false;
        }
        $this->publishing = true;
        try {
            return $this->ledger->advance(
                $snapshot['commit'],
                $generation,
                $operation,
                'retire',
                $snapshot['pending'],
                $this->db,
            );
        } catch (WithdrawalTransitionRejected) {
            return false;
        } catch (LedgerWriteUnknown) {
            return $this->ledger->inspect($generation)['record'] === null;
        } finally {
            $this->publishing = false;
        }
    }

    /** Read a current maintenance decision under the generation lock. */
    public function permitsPurge(string $generation): bool
    {
        $this->hold($generation);
        $state = $this->transitions->access($generation);
        if ($state === 'unavailable') {
            throw self::unavailable();
        }

        return in_array($state, ['absent', 'prepared'], true);
    }

    /** Read the same operation from the latest authenticated ledger. */
    public function withdrawalState(string $generation, string $operation): string
    {
        $snapshot = $this->ledger->inspect($generation);
        $record = $snapshot['record'];
        if ($record === null) {
            return 'absent';
        }
        if ($record->operation !== $operation) {
            return 'unknown';
        }

        return $snapshot['pending'] === null ? $record->state : 'pending';
    }

    /** Ensure login-file cleanup starts outside every lower lock and transaction. */
    public function requirePublicationOnly(): void
    {
        if (array_keys($this->held) !== ['gate'] || $this->db->inTransaction()) {
            throw self::unavailable();
        }
    }

    /** Publish only evidence verified by the deletion execution. */
    public function recordCompletion(MemberDeletion $deletion, string $generation, string $operation): bool
    {
        if (
            $this->flowExclusive !== true || $this->publishing || !$deletion->confirmsRemoval($generation, $operation)
        ) {
            throw new WithdrawalTransitionRejected('Deletion evidence required');
        }
        $this->hold($generation);
        $this->publishing = true;
        try {
            $this->ledger->complete($generation, $operation, $this->db);
        } catch (LedgerWriteUnknown) {
            // The CAS may already be durable. Only an authenticated read can decide.
        } finally {
            $this->publishing = false;
        }

        return $this->withdrawalState($generation, $operation) === 'COMPLETED';
    }

    /** Physically remove one verified receipt after independent completion. */
    public function cleanCompletedReceipt(string $generation, string $operation): bool
    {
        if ($this->flowExclusive !== true || $this->db->inTransaction()) {
            throw self::unavailable();
        }
        $this->hold($generation);
        $record = $this->ledger->lookup($generation);
        if ($record === null || $record->state !== 'COMPLETED' || $record->operation !== $operation) {
            throw new WithdrawalTransitionRejected('Completion required before receipt cleanup');
        }
        $receipts = WithdrawalDeletionReceipts::isolated($this->db);
        $this->db->begin();
        try {
            $mac = $receipts->verifiedRow($this->db, $record);
            if (
                $mac !== null && $this->db->execute(
                    'DELETE FROM withdrawal_deletion_receipts
                WHERE operation_uuid = ? AND incarnation_uuid = ? AND verification_mac = UNHEX(?)',
                    [$operation, $generation, $mac],
                )->rowCount() !== 1
            ) {
                throw self::unavailable();
            }
        } catch (Throwable $error) {
            $this->db->rollback(true);
            throw $error;
        }
        try {
            if ($this->db->commit()) {
                return true;
            }
        } catch (Throwable) {
            // Reconcile on a separate connection after releasing the failed connection.
        }
        $this->db->getWriteDriver()->disconnect();
        $config = $this->db->config();
        $config['driver'] = Mysql::class;
        $config['persistent'] = false;
        $fresh = new Connection($config);
        $fresh->begin();
        try {
            return $this->withdrawalState($generation, $operation) === 'COMPLETED'
                && $receipts->verifiedRow($fresh, $record) === null;
        } finally {
            $fresh->rollback(true);
            $fresh->getWriteDriver()->disconnect();
        }
    }

    /** Admit only the authorized deletion operation under the protected generation. */
    public function requireAuthorizedDeletion(string $generation, string $operation): DeletionRecord
    {
        DeletionRecord::validateUuid($operation);
        if (!isset($this->held['generation-' . $generation])) {
            throw self::unavailable();
        }
        $record = $this->ledger->lookup($generation);
        if ($record === null || $record->state !== 'AUTHORIZED' || $record->operation !== $operation) {
            throw new WithdrawalTransitionRejected('Deletion operation is not authorized');
        }

        return $record;
    }

    /** Once a row transaction starts, require its generation to already be protected. */
    public function authorize(string $generation, Connection $db): void
    {
        if ($db->inTransaction() && !isset($this->held['generation-' . $generation])) {
            throw self::unavailable();
        }
        $this->hold($generation);
        $decision = $this->transitions->access($generation);
        if ($decision === 'unavailable') {
            throw self::unavailable();
        }
        if (!in_array($decision, ['absent', 'prepared'], true)) {
            throw new MemberAuthException(MemberAuthStatus::AccountDisabled);
        }
    }

    /**
     * Release locks acquired in this phase before external OAuth or independent guest access.
     *
     * @template T
     * @param \Closure():T $work Protected phase.
     * @return T
     */
    public function phase(Closure $work): mixed
    {
        $previous = array_keys($this->held);
        try {
            return $work();
        } finally {
            $this->releaseExcept($previous);
        }
    }

    /** Acquire a stable lock without exposing filesystem diagnostics. */
    private function lock(string $name, bool $exclusive = true, bool $existing = false): void
    {
        if (isset($this->held[$name])) {
            return;
        }
        $handle = @fopen($this->directory . '/' . $name . '.lock', $existing ? 'rb' : 'c');
        if ($handle === false) {
            throw self::unavailable();
        }
        $mode = ($exclusive ? LOCK_EX : LOCK_SH) | LOCK_NB;
        $deadline = hrtime(true) + 2_000_000_000;
        do {
            if (@flock($handle, $mode)) {
                $this->held[$name] = $handle;

                return;
            }
            usleep(10000);
        } while (hrtime(true) < $deadline);
        fclose($handle);
        throw self::unavailable();
    }

    /** @param list<string> $previous Locks owned by a surrounding phase. */
    private function releaseExcept(array $previous): void
    {
        foreach (array_reverse($this->held, true) as $name => $handle) {
            if (!in_array($name, $previous, true)) {
                fclose($handle);
                unset($this->held[$name]);
            }
        }
    }

    /** Require an existing private directory. */
    private static function privateDirectory(string $setting): string
    {
        $value = getenv($setting);
        $path = is_string($value) ? realpath($value) : false;
        $permissions = $path === false ? false : @fileperms($path);
        if ($path === false || $permissions === false || !is_dir($path) || ($permissions & 0077) !== 0) {
            throw self::unavailable();
        }

        return $path;
    }

    /** Report a closed or unverifiable boundary. */
    private static function unavailable(): MemberAuthException
    {
        return new MemberAuthException(MemberAuthStatus::StorageUnavailable);
    }
}
