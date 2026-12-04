<?php
declare(strict_types=1);

namespace App\Service\Deletion;

use App\Service\Account\MemberAuthException;
use App\Service\Account\MemberAuthStatus;
use App\Service\Account\OAuthRestartRequired;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\Utility\Security;
use Closure;
use Throwable;

// Lock failures are reported without paths or identifying data.
// phpcs:disable Generic.PHP.NoSilencedErrors
final class MemberAdmission
{
    private static ?self $active = null;
    private bool $oauthPermit = false;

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
    ) {
    }

    /** Identify environments where member operations require a provisioned admission boundary. */
    public static function required(): bool
    {
        return getenv('APP_ENV') === 'production' || getenv('WITHDRAWAL_ADMISSION') !== false;
    }

    /** Verify the socket-only synthetic test environment instead of trusting APP_ENV alone. */
    public static function isolatedDatabase(Connection $db): bool
    {
        $config = $db->config();
        $socket = $config['unix_socket'] ?? null;

        return getenv('APP_ENV') === 'dev004-isolated' && $db->getDriver() instanceof Mysql
            && ($config['database'] ?? null) === 'dev004_sandbox'
            && is_string($socket) && $socket !== '' && $socket === getenv('DEV004_MYSQL_SOCKET')
            && @filetype($socket) === 'socket';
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
            $scope = new self($directory, new WithdrawalTransitions($ledger, $db), $ledger, $storage);
            $scope->lock('gate', exclusive: false, existing: true);
        } catch (Throwable) {
            throw self::unavailable();
        }
        try {
            if (@file_get_contents($directory . '/publication') !== 'ready') {
                throw self::unavailable();
            }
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
        if (self::$active === null && self::required()) {
            throw self::unavailable();
        }

        return self::$active;
    }

    /** Read the public, non-identifying OAuth start generation from independently committed evidence. */
    public static function oauthFlowGeneration(): int
    {
        return self::current()?->authenticationFlow()['generation'] ?? 0;
    }

    /**
     * Hold the shared witness permit before subject, generation and DB row locks.
     *
     * @template T
     * @param \Closure():T $work OAuth finalization, performed after external provider communication.
     * @return T
     */
    public static function oauthFinalization(Closure $work): mixed
    {
        $scope = self::current();
        if ($scope === null) {
            return $work();
        }

        if ($scope->oauthPermit || array_keys($scope->held) !== ['gate']) {
            throw self::unavailable();
        }

        return $scope->storage->registration(static function () use ($scope, $work) {
            $scope->oauthPermit = true;
            try {
                return $work();
            } finally {
                $scope->oauthPermit = false;
            }
        });
    }

    /** Verify registration eligibility within the witness permit. */
    public static function requireRegistration(int $started): void
    {
        $scope = self::current();
        if ($scope !== null && !$scope->oauthPermit) {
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
        if (!isset($this->held[$provider], $this->held['generation-' . $generation])) {
            throw self::unavailable();
        }
    }

    /** Acquire the generation in advance of DB row locks. */
    public function hold(string $generation): void
    {
        DeletionRecord::validateUuid($generation);
        $this->lock('generation-' . $generation);
    }

    /** Admit only the authorized deletion operation under the protected generation. */
    public function requireAuthorizedDeletion(string $generation, string $operation): void
    {
        DeletionRecord::validateUuid($operation);
        if (!isset($this->held['generation-' . $generation])) {
            throw self::unavailable();
        }
        $record = $this->ledger->lookup($generation);
        if ($record === null || $record->state !== 'AUTHORIZED' || $record->operation !== $operation) {
            throw new WithdrawalTransitionRejected('Deletion operation is not authorized');
        }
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
