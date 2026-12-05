<?php
declare(strict_types=1);

namespace App\Service\Deletion;

use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;

// Socket probes fail closed without disclosing configuration.
// phpcs:disable Generic.PHP.NoSilencedErrors
final class IsolatedRestoreTarget
{
    private string $lease;
    private string $server;

    /** Construct only inside the closed restore operation. */
    private function __construct(
        private readonly Connection $db,
        private readonly IsolatedRestoreFence $fence,
        private readonly int $generation,
        private readonly string $socket,
    ) {
    }

    /** Bind the isolated writer to a separately provisioned server and hold a connection-owned lease. */
    public static function open(Connection $source, IsolatedRestoreFence $fence, int $generation): self
    {
        MemberAdmission::requireClosedRestore($fence, $generation);
        $socket = getenv('WITHDRAWAL_RESTORE_SOCKET');
        $server = getenv('WITHDRAWAL_RESTORE_SERVER_UUID');
        $password = getenv('WITHDRAWAL_RESTORE_PASSWORD');
        $directory = is_string($socket) ? @stat(dirname($socket, 2)) : false;
        if (
            !MemberAdmission::isolatedDatabase($source)
            || !is_string($socket) || !preg_match('#\A/[a-zA-Z0-9_./-]+\z#', $socket)
            || realpath($socket) !== $socket || @filetype($socket) !== 'socket'
            || $directory === false || ($directory['mode'] & 0077) !== 0
            || !function_exists('posix_geteuid') || $directory['uid'] !== posix_geteuid()
            || !is_string($server) || !preg_match('/\A[0-9a-f-]{36}\z/', $server)
            || !is_string($password) || $password === ''
        ) {
            throw self::unavailable();
        }
        $origin = $source->execute('SELECT @@server_uuid')->fetchColumn(0);
        $sourceSocket = $source->config()['unix_socket'];
        $sourceStat = @stat($sourceSocket);
        $targetStat = @stat($socket);
        if (
            !is_string($origin) || $origin === $server
            || $sourceStat === false || $targetStat === false || $sourceSocket === $socket
            || [$sourceStat['dev'], $sourceStat['ino']] === [$targetStat['dev'], $targetStat['ino']]
        ) {
            throw self::unavailable();
        }
        $db = new Connection([
            'driver' => Mysql::class,
            'database' => 'dev004_sandbox',
            'unix_socket' => $socket,
            'username' => 'restore_sandbox',
            'password' => $password,
            'persistent' => false,
            'encoding' => 'utf8mb4',
            'timezone' => 'UTC',
        ]);
        $target = new self($db, $fence, $generation, $socket);
        $target->server = $server;
        $target->identity();
        $grants = $db->execute('SHOW GRANTS')->fetchAll('num');
        sort($grants);
        $expectedGrants = [
            ['GRANT ALL PRIVILEGES ON `dev004\_sandbox`.* TO `restore_sandbox`@`localhost`'],
            ['GRANT USAGE ON *.* TO `restore_sandbox`@`localhost`'],
        ];
        if ($grants !== $expectedGrants) {
            throw self::unavailable();
        }
        $target->lease = 'withdrawal-restore:dev004_sandbox';
        if ((int)$db->execute('SELECT GET_LOCK(?, 0)', [$target->lease])->fetchColumn(0) !== 1) {
            throw self::unavailable();
        }
        $target->connection();

        return $target;
    }

    /** @return array<int,mixed> Live MySQL identity over the selected Unix socket. */
    private function identity(): array
    {
        $identity = $this->db->getWriteDriver()->execute(
            'SELECT @@server_uuid, @@socket, DATABASE(), @@skip_networking, @@event_scheduler,
                    CONNECTION_ID(), (SELECT PLUGIN_STATUS FROM information_schema.PLUGINS
                                      WHERE PLUGIN_NAME = \'mysqlx\')',
        )->fetch('num');
        if (
            $identity === false || $identity[0] !== $this->server || !is_string($identity[1])
            || $identity[2] !== 'dev004_sandbox' || (int)$identity[3] !== 1
            || !in_array($identity[4], ['OFF', 'DISABLED'], true) || $identity[6] === 'ACTIVE'
        ) {
            throw self::unavailable();
        }

        return $identity;
    }

    /** Recheck the live endpoint and session-owned lease before protected work. */
    public function connection(): Connection
    {
        MemberAdmission::requireClosedRestore($this->fence, $this->generation);
        $identity = $this->identity();
        $owner = $this->db->getWriteDriver()->execute('SELECT IS_USED_LOCK(?)', [$this->lease])->fetchColumn(0);
        if ($owner === null || (string)$owner !== (string)$identity[5]) {
            throw self::unavailable();
        }

        return $this->db;
    }

    /** Stable identity stored in the independent inventory without connection credentials. */
    public function location(): string
    {
        return $this->server . '/dev004_sandbox/' . hash('sha256', $this->socket);
    }

    /** Check both application drivers before dispatch, including a separately configured read driver. */
    public static function matches(Connection $db, string $location): bool
    {
        if (!MemberAdmission::isolatedDatabase($db)) {
            return false;
        }
        $socket = $db->config()['unix_socket'];
        if (!is_string($socket) || realpath($socket) !== $socket) {
            return false;
        }
        foreach ([$db->getWriteDriver(), $db->getReadDriver()] as $driver) {
            if ($driver->config()['unix_socket'] !== $socket) {
                return false;
            }
            $identity = $driver->execute(
                'SELECT @@server_uuid, DATABASE(), @@skip_networking, @@event_scheduler',
            )->fetch('num');
            if (
                $identity === false || !is_string($identity[0]) || $identity[1] !== 'dev004_sandbox'
                || (int)$identity[2] !== 1 || !in_array($identity[3], ['OFF', 'DISABLED'], true)
                || $identity[0] . '/dev004_sandbox/' . hash('sha256', $socket) !== $location
            ) {
                return false;
            }
        }

        return true;
    }

    /** End the session and release its server-side lease. */
    public function close(): void
    {
        $this->db->getWriteDriver()->disconnect();
    }

    /** Avoid disclosing deployment details. */
    private static function unavailable(): WithdrawalTransitionRejected
    {
        return new WithdrawalTransitionRejected('Isolated restore target unavailable');
    }
}
