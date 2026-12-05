<?php
declare(strict_types=1);

namespace App\Test\TestCase\Database;

use App\Service\Account\MemberAuthException;
use App\Service\Account\MemberAuthStatus;
use App\Service\Account\MemberSessions;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\Datasource\ConnectionManager;
use Cake\Http\Exception\ConflictException;
use Migrations\Migrations;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class MemberAuthenticationTest extends TestCase
{
    private const CONNECTION = 'rev03';
    private const REV02 = 20261201000003;
    private const PROFILE = ['subject' => 'fictional-sub', 'email' => 'example@example.invalid'];

    private ?Connection $db = null;
    private string $root;

    protected function setUp(): void
    {
        if (getenv('APP_ENV') !== 'dev004-isolated') {
            self::markTestSkipped('Use tests/Support/Dev004/run-mysql.sh for the isolated MySQL suite.');
        }
        $socket = getenv('DEV004_MYSQL_SOCKET');
        $password = getenv('DEV004_MYSQL_PASSWORD');
        self::assertIsString($socket);
        self::assertMatchesRegularExpression('~^/tmp/dev004-ci\.[A-Za-z0-9]+/socket/mysql\.sock$~D', $socket);
        self::assertIsString($password);
        ConnectionManager::setConfig(self::CONNECTION, [
            'className' => Connection::class, 'driver' => Mysql::class,
            'unix_socket' => $socket, 'username' => 'dev004_sandbox', 'password' => $password,
            'database' => 'dev004_sandbox', 'encoding' => 'utf8mb4', 'timezone' => '+00:00',
        ]);
        $db = ConnectionManager::get(self::CONNECTION);
        self::assertInstanceOf(Connection::class, $db);
        $this->db = $db;
        $this->root = sys_get_temp_dir() . '/rev03-policy-' . bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
        putenv('MEMBER_POLICY_ROOT=' . $this->root);
    }

    protected function tearDown(): void
    {
        if ($this->db !== null) {
            $options = ['connection' => self::CONNECTION];
            (new Migrations())->rollback($options + ['target' => 0]);
            $this->db->execute('DROP TABLE IF EXISTS existing_data');
            $this->db->execute('DROP TABLE IF EXISTS cake_seeds');
            $this->db->execute('DROP TABLE IF EXISTS cake_migrations');
            ConnectionManager::drop(self::CONNECTION);
            putenv('MEMBER_POLICY_ROOT');
            foreach (glob($this->root . '/*.txt') ?: [] as $file) {
                unlink($file);
            }
            rmdir($this->root);
        }
    }

    public function testExistingRowsMigrationRoundTripAndConstraints(): void
    {
        $db = $this->database();
        $migrations = new Migrations();
        $options = ['connection' => self::CONNECTION];
        self::assertTrue($migrations->migrate($options + ['target' => self::REV02]));
        foreach (['DevelopmentMastersSeed', 'DevelopmentCatalogSeed'] as $seed) {
            self::assertTrue($migrations->seed($options + ['seed' => $seed]));
        }
        $policy = $this->policy('TERMS', 'v1', false);
        $db->execute("INSERT INTO members (id,google_sub,email,status,created,modified)
            VALUES (101,'old-a','same@example.invalid','ACTIVE',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)),
                   (102,'old-b','same@example.invalid','SUSPENDED',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");
        $db->execute('INSERT INTO member_consents (member_id,policy_version_id,consented_at,created)
            VALUES (101,?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))', [$policy]);
        $db->execute("INSERT INTO learning_sessions
            (id,member_id,exam_version_id,mode,settings,status,started_at,created,modified)
            SELECT 'd77e288e-a3ba-4ce8-90ea-2c39dcba2a85',101,id,'PRACTICE',JSON_OBJECT(),'IN_PROGRESS',
                UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6) FROM exam_versions ORDER BY id LIMIT 1");
        $db->execute("INSERT INTO member_sessions
            (member_id,token_hash,authenticated_at,last_accessed_at,expires_at,created,modified)
            VALUES (101,UNHEX(SHA2('fixture-session',256)),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),
                UTC_TIMESTAMP(6)+INTERVAL 30 DAY,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");
        $unchanged = $this->persistentRows($db);

        // Simulate a process stopping after the first ALTER and one backfill.
        $db->execute('ALTER TABLE members ADD incarnation_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL');
        $uuid = '2b1c5191-eeb2-4505-8cf4-41f7e2a91d65';
        $db->execute('UPDATE members SET incarnation_uuid=? WHERE id=101', [$uuid]);
        self::assertTrue($migrations->migrate($options + ['target' => 20261203000002]));
        $uuids = $db->execute('SELECT incarnation_uuid FROM members ORDER BY id')->fetchAll('num');
        self::assertSame($uuid, $uuids[0][0]);
        self::assertNotEquals($uuid, $uuids[1][0]);
        self::assertSame($unchanged, $this->persistentRows($db));
        $this->rejectSql('UPDATE members SET incarnation_uuid=? WHERE id=102', [$uuid], 1062);
        $this->rejectSql("UPDATE members SET google_sub='old-a' WHERE id=102", [], 1062);
        $this->rejectSql("UPDATE members SET status='active' WHERE id=101", [], 3819);
        $this->rejectSql('UPDATE member_sessions SET expires_at=authenticated_at', [], 3819);
        $this->rejectSql('UPDATE member_sessions SET revoked_at=last_accessed_at-INTERVAL 1 SECOND', [], 3819);
        $this->rejectSql('DELETE FROM members WHERE id=101', [], 1451);
        self::assertSame([
            ['idx_member_sessions_expires', 'expires_at'], ['idx_member_sessions_revoked', 'member_id,revoked_at'],
            ['member_id', 'member_id,expires_at'], ['PRIMARY', 'id'], ['token_hash', 'token_hash'],
        ], $db->execute("SELECT index_name,GROUP_CONCAT(column_name ORDER BY seq_in_index)
            FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='member_sessions'
            GROUP BY index_name ORDER BY index_name")->fetchAll('num'));
        self::assertTrue($migrations->rollback($options + ['target' => self::REV02]));
        self::assertFalse($db->execute("SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE()
            AND table_name='members' AND column_name='incarnation_uuid'")->fetchColumn(0));
        self::assertSame($unchanged, $this->persistentRows($db));

        // Unexpected legacy data must stop before altering the schema.
        $db->execute("UPDATE members SET status='unexpected' WHERE id=101");
        try {
            $migrations->migrate($options + ['target' => 20261203000002]);
            self::fail('Expected migration to stop.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Authentication migration stopped', $exception->getMessage());
        }
        self::assertSame('unexpected', $db->execute('SELECT status FROM members WHERE id=101')->fetchColumn(0));
        $db->execute("UPDATE members SET status='ACTIVE' WHERE id=101");
        self::assertTrue($migrations->migrate($options + ['target' => 20261203000002]));
        self::assertSame($unchanged, $this->persistentRows($db));
        self::assertNotSame($uuid, $db->execute('SELECT incarnation_uuid FROM members WHERE id=101')->fetchColumn(0));
    }

    public function testIdentityTokensConsentAndDeadlines(): void
    {
        $db = $this->database();
        self::assertTrue((new Migrations())->migrate(['connection' => self::CONNECTION, 'target' => 20261203000002]));
        $privacy = $this->policy('PRIVACY', 'v1', false);
        $terms = $this->policy('TERMS', 'v1', false);
        $service = new MemberSessions($db);
        self::assertNull($service->signIn(self::PROFILE));
        self::assertSame(0, $this->rowCount('members'));
        $accepted = [$privacy, $terms];
        $first = $service->signIn(self::PROFILE, $accepted);
        self::assertIsString($first);
        self::assertMatchesRegularExpression('/^v1\.[0-9a-f]{64}\.[0-9a-f]{64}$/D', $first);
        $id = $service->authenticate($first)->requireMember();
        $uuid = $db->execute('SELECT incarnation_uuid FROM members WHERE id=?', [$id])->fetchColumn(0);
        $consent = $db->execute('SELECT * FROM member_consents ORDER BY id')->fetchAll('num');
        $second = $service->signIn(['subject' => self::PROFILE['subject'], 'email' => 'changed@example.invalid']);
        self::assertIsString($second);
        $third = $service->signIn(self::PROFILE, $accepted, $first);
        self::assertIsString($third);
        self::assertNotSame($first, $third);
        self::assertSame($id, $service->authenticate($second)->requireMember());
        self::assertSame(MemberAuthStatus::RevokedSession, $service->authenticate($first)->status);
        self::assertSame($uuid, $db->execute('SELECT incarnation_uuid FROM members WHERE id=?', [$id])->fetchColumn(0));
        self::assertSame($consent, $db->execute('SELECT * FROM member_consents ORDER BY id')->fetchAll('num'));
        self::assertSame(strtoupper(hash('sha256', $third)), $db->execute(
            'SELECT HEX(token_hash) FROM member_sessions ORDER BY id DESC LIMIT 1',
        )->fetchColumn(0));
        self::assertSame(1, $this->rowCount('members'));
        self::assertSame(MemberAuthStatus::Anonymous, $service->authenticate(null)->status);
        self::assertSame(MemberAuthStatus::InvalidSession, $service->authenticate(str_repeat('0', 64))->status);
        $legacy = bin2hex(random_bytes(32));
        $db->execute(
            'INSERT INTO member_sessions (member_id,token_hash,authenticated_at,last_accessed_at,expires_at,
                created,modified)
             SELECT member_id,UNHEX(?),authenticated_at,last_accessed_at,expires_at,created,modified
             FROM member_sessions WHERE token_hash=UNHEX(?)',
            [hash('sha256', $legacy), hash('sha256', $third)],
        );
        self::assertSame($id, $service->authenticate($legacy)->requireMember());
        $db->execute('UPDATE members SET incarnation_uuid=UUID() WHERE id=?', [$id]);
        self::assertSame(MemberAuthStatus::InvalidSession, $service->authenticate($second)->status);
        $db->execute('UPDATE members SET incarnation_uuid=? WHERE id=?', [$uuid, $id]);
        self::assertSame($id, $service->authenticate($second)->requireMember());
        $hash = hash('sha256', $second);
        $db->execute('SET timestamp=UNIX_TIMESTAMP(UTC_TIMESTAMP())+60');
        try {
            $db->execute('UPDATE member_sessions SET authenticated_at=UTC_TIMESTAMP()-INTERVAL 9 DAY,
                expires_at=UTC_TIMESTAMP()-INTERVAL 9 DAY+INTERVAL 30 DAY,
                last_accessed_at=UTC_TIMESTAMP()-INTERVAL 7 DAY+INTERVAL 1 MICROSECOND
                WHERE token_hash=UNHEX(?)', [$hash]);
            $absolute = $db->execute('SELECT expires_at FROM member_sessions WHERE token_hash=UNHEX(?)', [$hash])
                ->fetchColumn(0);
            self::assertSame(MemberAuthStatus::Authenticated, $service->authenticate($second)->status);
            $service->touch($second);
            self::assertSame(1, (int)$db->execute(
                'SELECT last_accessed_at=UTC_TIMESTAMP(6) FROM member_sessions WHERE token_hash=UNHEX(?)',
                [$hash],
            )->fetchColumn(0));
            self::assertSame($absolute, $db->execute(
                'SELECT expires_at FROM member_sessions WHERE token_hash=UNHEX(?)',
                [$hash],
            )->fetchColumn(0));
            $db->execute('UPDATE member_sessions SET last_accessed_at=UTC_TIMESTAMP()-INTERVAL 7 DAY
                WHERE token_hash=UNHEX(?)', [$hash]);
            $this->rejectAuth(MemberAuthStatus::ExpiredSession, fn() => $service->touch($second));
            $db->execute('UPDATE member_sessions SET authenticated_at=UTC_TIMESTAMP()-INTERVAL 30 DAY,
                expires_at=UTC_TIMESTAMP(), last_accessed_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND
                WHERE token_hash=UNHEX(?)', [$hash]);
            self::assertSame(MemberAuthStatus::ExpiredSession, $service->authenticate($second)->status);
            $this->rejectAuth(MemberAuthStatus::ExpiredSession, fn() => $service->touch($second));
        } finally {
            $db->execute('SET timestamp=DEFAULT');
            $db->execute('UPDATE member_sessions SET last_accessed_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND
                WHERE token_hash=UNHEX(?)', [$hash]);
        }
        $service->revokeAll($id, suspend: true);
        $this->rejectAuth(MemberAuthStatus::AccountDisabled, fn() => $service->signIn(self::PROFILE));
        $db->execute("UPDATE members SET status='ACTIVE' WHERE id=?", [$id]);
        self::assertSame(MemberAuthStatus::RevokedSession, $service->authenticate($third)->status);
        self::assertSame(MemberAuthStatus::RevokedSession, $service->authenticate($legacy)->status);
        $db->execute('DELETE FROM member_consents WHERE member_id=?', [$id]);
        $db->execute('DELETE FROM member_sessions WHERE member_id=?', [$id]);
        $db->execute('DELETE FROM members WHERE id=?', [$id]);
        self::assertIsString($service->signIn(self::PROFILE, $accepted));
        self::assertNotSame($uuid, $db->execute('SELECT incarnation_uuid FROM members')->fetchColumn(0));
    }

    public function testPolicyTimelineAndRegistrationRollback(): void
    {
        $db = $this->database();
        self::assertTrue((new Migrations())->migrate(['connection' => self::CONNECTION, 'target' => 20261203000002]));
        $service = new MemberSessions($db);
        $privacy = $this->policy('PRIVACY', 'v1', false);
        $this->rejectAuth(MemberAuthStatus::CorruptState, fn() => $service->signIn(self::PROFILE, [$privacy]));
        $terms = $this->policy('TERMS', 'v1', false);
        $initial = $service->policies();
        $snapshot = MemberSessions::policyFingerprint($initial);
        self::assertSame('TERMS v1', $service->policyDocument($terms, $initial['TERMS']['hash']));
        $db->execute('ALTER TABLE member_sessions ADD CONSTRAINT test_insert_failure CHECK (member_id=0)');
        try {
            $this->rejectAuth(
                MemberAuthStatus::StorageUnavailable,
                fn() => $service->signIn(self::PROFILE, [$privacy, $terms]),
            );
            self::assertSame([0, 0, 0], array_map($this->rowCount(...), ['members', 'member_consents', 'member_sessions']));
        } finally {
            $db->execute('ALTER TABLE member_sessions DROP CHECK test_insert_failure');
        }
        $token = $service->signIn(self::PROFILE, [$privacy, $terms], displayed: $snapshot);
        self::assertIsString($token);
        $minor = $this->policy('TERMS', 'v2', false);
        self::assertSame(MemberAuthStatus::Authenticated, $service->authenticate($token)->status);
        $important = $this->policy('TERMS', 'v3', true);
        self::assertSame(MemberAuthStatus::ReconsentRequired, $service->authenticate($token)->status);
        $latest = $this->policy('TERMS', 'v4', false);
        self::assertSame(MemberAuthStatus::ReconsentRequired, $service->authenticate($token)->status);
        self::assertNull($service->signIn(self::PROFILE));
        try {
            $service->signIn(self::PROFILE, [$privacy, $minor], displayed: $snapshot);
            self::fail('A stale consent form was accepted.');
        } catch (ConflictException) {
            self::assertSame(2, $this->rowCount('member_consents'));
        }
        self::assertIsString($service->signIn(self::PROFILE, [$privacy, $latest]));
        self::assertSame(MemberAuthStatus::Authenticated, $service->authenticate($token)->status);
        self::assertFalse($db->execute('SELECT 1 FROM member_consents WHERE policy_version_id=?', [$important])
            ->fetchColumn(0));
        $policies = $service->policies();
        $document = $this->root . '/' . $policies['TERMS']['hash'] . '.txt';
        file_put_contents($document, 'altered fixture');
        self::assertSame(MemberAuthStatus::CorruptState, $service->authenticate($token)->status);
        unlink($document);
        self::assertSame(MemberAuthStatus::StorageUnavailable, $service->authenticate($token)->status);
        file_put_contents($document, 'TERMS v4');
        self::assertSame(MemberAuthStatus::Authenticated, $service->authenticate($token)->status);
    }

    /** Resolve the guarded isolated connection. */
    private function database(): Connection
    {
        return $this->db ?? throw new RuntimeException('Isolated connection missing.');
    }

    /** @return array<string,array> */
    private function persistentRows(Connection $db): array
    {
        $tables = [];
        foreach (['member_consents', 'member_sessions', 'learning_sessions', 'policy_versions'] as $table) {
            $tables[$table] = $db->execute("SELECT * FROM $table ORDER BY id")->fetchAll('num');
        }
        $tables['members'] = $db->execute('SELECT id,google_sub,email,status,last_login_at,created,modified
            FROM members ORDER BY id')->fetchAll('num');

        return $tables;
    }

    /** Create an effective version and its matching fixture bytes. */
    private function policy(string $kind, string $version, bool $important): int
    {
        $bytes = "$kind $version";
        $hash = hash('sha256', $bytes);
        file_put_contents($this->root . '/' . $hash . '.txt', $bytes);
        $db = $this->database();
        $db->execute(
            'INSERT INTO policy_versions
            (policy_type,version_no,effective_from,requires_reconsent,content_hash,created,modified)
            VALUES (?,?,UTC_TIMESTAMP(6),?,UNHEX(?),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))',
            [$kind, $version, (int)$important, $hash],
        );

        return (int)$db->execute('SELECT id FROM policy_versions WHERE policy_type=? AND version_no=?', [$kind, $version])
            ->fetchColumn(0);
    }

    /** Count rows in the selected fixture table. */
    private function rowCount(string $table): int
    {
        return (int)$this->database()->execute("SELECT COUNT(*) FROM $table")->fetchColumn(0);
    }

    /** Check the exact authentication rejection category. */
    private function rejectAuth(MemberAuthStatus $status, callable $operation): void
    {
        try {
            $operation();
            self::fail('An authentication error was expected.');
        } catch (MemberAuthException $exception) {
            self::assertSame($status, $exception->status);
        }
    }

    /** Check the MySQL constraint error number. */
    private function rejectSql(string $sql, array $params, int $code): void
    {
        try {
            $this->database()->execute($sql, $params);
            self::fail('A MySQL constraint error was expected.');
        } catch (PDOException $exception) {
            $cause = $exception->getPrevious();
            self::assertSame($code, ($cause instanceof PDOException ? $cause : $exception)->errorInfo[1] ?? null);
        }
    }
}
