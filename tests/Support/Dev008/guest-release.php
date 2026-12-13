<?php
declare(strict_types=1);

use App\Service\Account\MemberSessions;
use App\Service\Deletion\MemberAdmission;
use App\Service\Operations\ContactIntake;
use App\Service\Operations\ReportNotifications;
use App\Service\Practice\GuestStore;
use App\Service\Practice\OperationContext;
use App\Service\Release\GuestAdmission;
use App\Service\Release\GuestDataInventory;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\Datasource\ConnectionManager;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Exception\ServiceUnavailableException;

require dirname(__DIR__, 3) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/config/bootstrap.php';
$db = ConnectionManager::get('default');
if (PHP_SAPI !== 'cli' || !$db instanceof Connection || !MemberAdmission::isolatedDatabase($db)) {
    exit(1);
}
$writer = $db->getWriteDriver();
if (!$writer instanceof Mysql || GuestAdmission::fixtureIdentity($writer) === '') {
    exit(1);
}
$socketRoot = dirname(dirname((string)getenv('DEV004_MYSQL_SOCKET')));
$directory = $socketRoot . '/socket/guest-release';
$target = ['sample-ai', '2026', 'NORMAL', null, null, null];
if ($argv[1] === 'legacy-proof') {
    $proof = (new OperationContext($db))->issue(['member', '1', 'synthetic-incarnation'], 'start', $target);
    file_put_contents($socketRoot . '/legacy-proof.json', json_encode($proof, JSON_THROW_ON_ERROR));

    exit(0);
}
umask(0077);
if ($argv[1] === 'open') {
    // These are test-only content seeds. Populate without creating a seed-history table.
    foreach (
        ['DevelopmentMastersSeed', 'DevelopmentCatalogSeed', 'DevelopmentPracticeSeed',
        'DevelopmentQuestionMetadataSeed'] as $seed
    ) {
        require CONFIG . "Seeds/$seed.php";
        (new $seed())->populate($db);
    }
    GuestDataInventory::check($writer);
    $settings = GuestAdmission::fixtureSettings();
    $database = GuestAdmission::fixtureIdentity($writer);
    $generation = bin2hex(random_bytes(32));
    $lifecycle = json_encode([
        'environment' => 'dev004-isolated', 'state' => 'guest-only', 'generation' => $generation,
        'bootstrap' => hash('sha256', 'synthetic-bootstrap'), 'lineage' => hash('sha256', 'synthetic-lineage'),
        'database' => $database, 'schema' => GuestDataInventory::schema($writer),
    ], JSON_THROW_ON_ERROR);
    $digest = hash('sha256', $lifecycle);
    if (!mkdir($directory, 0700)) {
        exit(1);
    }
    touch($directory . '/gate');
    file_put_contents($directory . '/lifecycle.json', $lifecycle);
    file_put_contents($directory . '/lifecycle-witness.json', json_encode([
        'environment' => 'dev004-isolated', 'generation' => $generation, 'lifecycle' => $digest,
    ], JSON_THROW_ON_ERROR));
    file_put_contents($directory . '/fence.json', json_encode([
        'state' => 'OPEN', 'environment' => 'dev004-isolated', 'mode' => 'guest', 'generation' => $generation,
        'sha' => $settings['sha'], 'settings' => $settings['digest'], 'database' => $database, 'lifecycle' => $digest,
    ], JSON_THROW_ON_ERROR));

    exit(0);
}

// All remaining operations exercise only the disposable fixture after its browser run.
$open = file_get_contents($directory . '/fence.json');
$lifecycle = file_get_contents($directory . '/lifecycle.json');
$deny = static function (string $case) use ($db, $directory): void {
    $ran = false;
    try {
        GuestAdmission::run($db, static function () use (&$ran): void {
            $ran = true;
        });
    } catch (ServiceUnavailableException) {
        if (!$ran && WorkbooksPrivateJson::read($directory . '/fence.json')[0]['state'] === 'CLOSED') {
            return;
        }
    }
    throw new RuntimeException("Guest admission failure: $case");
};
$restore = static function () use ($open, $directory): void {
    // Reset synthetic evidence between test cases. No equivalent production operation exists.
    file_put_contents($directory . '/fence.json', $open);
};
GuestAdmission::run($db, static function () use ($db, $directory): void {
    GuestAdmission::requirePermit($db);
    $competing = WorkbooksPrivateJson::open($directory . '/gate');
    try {
        if (flock($competing, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Shared request did not exclude maintenance.');
        }
    } finally {
        fclose($competing);
    }
});
$legacy = json_decode(file_get_contents($socketRoot . '/legacy-proof.json'), true, flags: JSON_THROW_ON_ERROR);
$reject = static function (Closure $attempt, string $exceptionType): void {
    try {
        $attempt();
    } catch (Throwable $error) {
        if ($error instanceof $exceptionType) {
            return;
        }
        throw $error;
    }
    throw new RuntimeException('A closed service was reachable.');
};
$reject(static fn() => (new OperationContext($db))->authorize(
    $legacy['operation_context'],
    $legacy['operation_id'],
    ['guest', 'synthetic-guest', null],
    'start',
    $target,
), ForbiddenException::class);
$reject(static fn() => new MemberSessions($db), NotFoundException::class);
$reject(static fn() => (new ContactIntake($db, static function (): never {
    throw new RuntimeException('Disabled inbox callback ran.');
}))->accept('127.0.0.1', 'synthetic@example.invalid', 'service', 'synthetic'), NotFoundException::class);
$reject(static fn() => (new ReportNotifications($db))->next(static function (): never {
    throw new RuntimeException('Disabled notification callback ran.');
}), NotFoundException::class);
foreach (['generation', 'settings', 'database', 'sha'] as $field) {
    $invalid = WorkbooksPrivateJson::decode($open);
    $invalid[$field] = str_repeat('0', strlen($invalid[$field]));
    file_put_contents($directory . '/fence.json', json_encode($invalid, JSON_THROW_ON_ERROR));
    $deny($field);
    $restore();
}
$member = WorkbooksPrivateJson::decode($lifecycle);
$member['state'] = 'member-enabled';
$promoted = json_encode($member, JSON_THROW_ON_ERROR);
$witnessPath = $directory . '/lifecycle-witness.json';
$oldWitness = file_get_contents($witnessPath);
$witness = WorkbooksPrivateJson::decode($oldWitness);
$witness['lifecycle'] = hash('sha256', $promoted);
$memberFence = WorkbooksPrivateJson::decode($open);
$memberFence['lifecycle'] = $witness['lifecycle'];
file_put_contents($directory . '/lifecycle.json', $promoted);
file_put_contents($directory . '/fence.json', json_encode($memberFence, JSON_THROW_ON_ERROR));
file_put_contents($witnessPath, json_encode($witness, JSON_THROW_ON_ERROR));
$deny('member-enabled even with empty member tables');
file_put_contents($witnessPath, $oldWitness);
file_put_contents($directory . '/lifecycle.json', $lifecycle);
$restore();
$writer->execute('CREATE TABLE unknown_guest_data (id INT PRIMARY KEY)');
$deny('unknown table');
$writer->execute('DROP TABLE unknown_guest_data');
$restore();
$writer->execute("INSERT INTO cake_migrations (version,migration_name) VALUES (20261231000001,'Unknown')");
$deny('unknown migration');
$writer->execute('DELETE FROM cake_migrations WHERE version=20261231000001');
$restore();

$writer->execute("INSERT INTO admin_audit_logs (action,target_type,target_id,result,created)
    VALUES ('catalog-image-store','questions',1,'OK',UTC_TIMESTAMP(6))");
$deny('unclassified catalog audit target');
$writer->execute("DELETE FROM admin_audit_logs WHERE action='catalog-image-store' AND target_type='questions'");
$restore();

$writer->execute('SET FOREIGN_KEY_CHECKS=0');
foreach (
    [
    'members', 'member_sessions', 'member_consents', 'learning_sessions', 'learning_session_items',
    'answers', 'bookmarks', 'learning_preferences', 'history_migrations', 'test_draft_answers',
    'test_results', 'test_domain_results', 'withdrawal_deletion_receipts', 'question_reports',
    'certification_requests', 'notification_outbox', 'rate_limit_counters',
    ] as $table
) {
    // Replace column values with type-appropriate synthetic values, leaving table definitions intact.
    $columns = $writer->execute('SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND IS_NULLABLE=\'NO\'
        AND EXTRA NOT LIKE \'%GENERATED%\' ORDER BY ORDINAL_POSITION', [$table])->fetchAll('num');
    $data = [];
    foreach ($columns as [$column, $type]) {
        $data[$column] = match ($type) {
            'bigint', 'int', 'smallint', 'tinyint', 'decimal' => 1,
            'binary', 'varbinary' => str_repeat('x', 32),
            'datetime', 'timestamp' => '2026-12-08 00:00:00',
            'json' => '{}',
            default => 'synthetic',
        };
    }
    // MySQL definitions still enforce their domain CHECK constraints.
    if (isset($data['expires_at'])) {
        $data['expires_at'] = '2026-12-09 00:00:00';
    }
    $overrides = match ($table) {
        'withdrawal_deletion_receipts' => ['operation_uuid' => '21000000-0000-4000-8000-000000000000',
            'incarnation_uuid' => '31000000-0000-4000-8000-000000000000'],
        'members' => ['status' => 'ACTIVE', 'incarnation_uuid' => '11000000-0000-4000-8000-000000000000'],
        'member_sessions' => ['expires_at' => '2027-01-07 00:00:00'],
        'learning_sessions' => ['mode' => 'NORMAL', 'status' => 'IN_PROGRESS',
            'id' => '41000000-0000-4000-8000-000000000000'],
        'learning_session_items' => ['status' => 'UNANSWERED'],
        'answers' => ['status' => 'CORRECT'],
        'test_results', 'test_domain_results' => ['unanswered_count' => 0, 'excluded_count' => 0],
        'history_migrations' => ['status' => 'COMPLETED'],
        'question_reports' => ['status' => 'OPEN', 'priority' => 'NORMAL'],
        'notification_outbox' => ['status' => 'PENDING', 'notification_type' => 'CONTACT'],
        default => [],
    };
    try {
        $db->insert($table, array_intersect_key($overrides, $data) + $data);
    } catch (Throwable $error) {
        fwrite(STDERR, 'Cannot populate synthetic ' . $table . ': ' . $error::class . PHP_EOL);
        exit(1);
    }
    $deny($table);
    $writer->execute("DELETE FROM $table");
    $restore();
}
$writer->execute('SET FOREIGN_KEY_CHECKS=1');

$writer->execute('SET FOREIGN_KEY_CHECKS=0');
foreach (
    [
    "INSERT INTO admin_audit_logs (action,result,created) VALUES ('member-suspend','OK',UTC_TIMESTAMP(6))"
        => "DELETE FROM admin_audit_logs WHERE action='member-suspend'",
    "INSERT INTO operation_receipts (admin_id,operation_uuid,operation_type,request_hash,result_reference,expires_at,created,modified)
        VALUES (1,UUID(),'MEMBER_MANAGEMENT',UNHEX(SHA2('synthetic',256)),JSON_OBJECT(),NOW(),NOW(),NOW())"
        => "DELETE FROM operation_receipts WHERE operation_type='MEMBER_MANAGEMENT'",
    "INSERT INTO import_batches (package_uuid,admin_id,schema_version,package_hash,status,created,modified)
        VALUES (UUID(),1,'unknown',UNHEX(SHA2('synthetic',256)),'VALIDATED',NOW(),NOW())"
        => "DELETE FROM import_batches WHERE schema_version='unknown'",
    "INSERT INTO publication_events (target_type,target_id,action,new_status,admin_id,created)
        VALUES ('members',1,'publish','PUBLISHED',1,NOW())"
        => "DELETE FROM publication_events WHERE target_type='members'",
    "INSERT INTO policy_versions (policy_type,version_no,effective_from,requires_reconsent,content_hash,created,modified)
        VALUES ('UNKNOWN','synthetic',NOW(),0,UNHEX(SHA2('synthetic',256)),NOW(),NOW())"
        => "DELETE FROM policy_versions WHERE policy_type='UNKNOWN'",
    ] as $insert => $delete
) {
    $writer->execute($insert);
    $deny('shared data');
    $writer->execute($delete);
    $deny('fence remains closed after data changes');
    $restore();
}
$writer->execute('SET FOREIGN_KEY_CHECKS=1');

$guestDir = TMP . 'sessions/guest-practice';
if (!is_dir($guestDir)) {
    mkdir($guestDir, 0700);
}
$legacySession = $guestDir . '/sess_' . bin2hex(random_bytes(32));
$payload = 'GuestMigration|a:0:{}';
file_put_contents($legacySession, $payload);
try {
    $purge = GuestAdmission::run($db, static fn(): array => GuestStore::purgeExpired(false));
    if ($purge['failed'] !== 1 || file_get_contents($legacySession) !== $payload) {
        throw new RuntimeException('Legacy session evidence must be preserved.');
    }
    $deny('legacy guest migration state');
} finally {
    unlink($legacySession);
}
$restore();
GuestAdmission::closeAndDrain($directory, static function () use ($directory): void {
    if (WorkbooksPrivateJson::read($directory . '/fence.json')[0]['state'] !== 'CLOSED') {
        throw new RuntimeException('Maintenance started before closure.');
    }
});
$deny('closed');
fwrite(STDOUT, "Guest release admission and data inventory passed.\n");
