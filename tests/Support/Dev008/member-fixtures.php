<?php
declare(strict_types=1);

use App\Service\Account\MemberAuthException;
use App\Service\Account\MemberAuthStatus;
use App\Service\Account\MemberSessions;
use App\Service\Deletion\MemberAdmission;
use App\Service\Operations\ReportNotifications;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\Datasource\ConnectionManager;

require dirname(__DIR__, 3) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/config/bootstrap.php';

$db = ConnectionManager::get('default');
if (
    getenv('APP_ENV') !== 'dev004-isolated' || !$db instanceof Connection || !$db->getDriver() instanceof Mysql
    || $db->config()['database'] !== 'dev004_sandbox' || $db->config()['unix_socket'] !== getenv('DEV004_MYSQL_SOCKET')
) {
    throw new RuntimeException('Member fixtures require the isolated practice database.');
}
$command = $argv[1] ?? '';
if ($command === 'operations-login') {
    $sessions = new MemberSessions($db);
    try {
        $token = $sessions->signIn(
            ['subject' => 'operations-control', 'email' => 'operations@example.invalid'],
            array_column($sessions->policies(), 'id'),
        );
        exit($token !== null ? 0 : 1);
    } catch (MemberAuthException $error) {
        exit($error->status === MemberAuthStatus::AccountDisabled && str_contains($error->getMessage(), '運営窓口')
            ? 3 : 1);
    }
}
if ($command === 'deliver-fixture-notification') {
    $delivered = false;
    (new ReportNotifications($db))->next(static function (int $report) use (&$delivered): void {
        $delivered = $report > 0;
    });
    exit($delivered ? 0 : 1);
}
if (in_array($command, ['operation-owner', 'operation-other'], true)) {
    $name = substr($command, strlen('operation-'));
    $members = new MemberSessions($db);
    $profile = ['subject' => 'rev02-member-' . $name, 'email' => $name . '@example.invalid'];
    $token = $members->signIn($profile, array_column($members->policies(), 'id'));
    if ($token === null) {
        throw new RuntimeException('The operation fixture could not sign in.');
    }
    echo json_encode(['token' => $token], JSON_THROW_ON_ERROR);
    exit(0);
}

if ($command === 'admission-matrix' && PHP_SAPI === 'cli' && getenv('WITHDRAWAL_ADMISSION') === 'isolated') {
    $count = (int)($argv[2] ?? 0);
    if ($count < 1 || $count > 124) {
        throw new RuntimeException('Invalid isolated matrix size.');
    }
    $actors = [];
    for ($index = 0; $index < $count; $index++) {
        $email = 'admission-matrix-' . $index . '@example.invalid';
        $actors[] = MemberAdmission::run($db, static fn(): array => MemberAdmission::oauthFinalization(
            static function () use ($db, $email): array {
                $members = new MemberSessions($db);
                $cookie = $members->signIn(
                    ['subject' => $email, 'email' => $email],
                    array_column($members->policies(), 'id'),
                    oauth: ['generation' => null, 'browserGeneration' => null,
                        'flow' => MemberAdmission::oauthFlowGeneration()],
                );
                if ($cookie === null) {
                    throw new RuntimeException('Could not provision a synthetic actor.');
                }

                return ['email' => $email, 'cookie' => $cookie];
            },
        ));
    }
    echo json_encode($actors, JSON_THROW_ON_ERROR);
    exit(0);
}

if ($command === 'register') {
    $members = new MemberSessions($db);
    $profile = ['subject' => 'rev0304-racing', 'email' => 'racing@example.invalid'];
    if ($members->signIn($profile, array_column($members->policies(), 'id')) === null) {
        throw new RuntimeException('Concurrent fixture registration failed.');
    }
    exit(0);
}
if ($command === 'suspend') {
    $id = $db->execute("SELECT id FROM members WHERE google_sub='rev02-member-owner'")->fetchColumn(0);
    (new MemberSessions($db))->revokeAll((int)$id, suspend: true);
    exit(0);
}
if ($command === 'important-policy') {
    $db->execute(
        "INSERT INTO policy_versions
            (policy_type,version_no,effective_from,requires_reconsent,content_hash,created,modified)
         VALUES ('TERMS','fixture-2',UTC_TIMESTAMP(6),1,UNHEX(SHA2('terms-fixture-2',256)),
            UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))",
    );
    exit(0);
}

$db->execute(
    "INSERT INTO policy_versions (policy_type,version_no,effective_from,requires_reconsent,content_hash,created,modified)
     VALUES ('TERMS','fixture-1',UTC_TIMESTAMP(6),1,UNHEX(SHA2('terms-fixture',256)),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)),
        ('PRIVACY','fixture-1',UTC_TIMESTAMP(6),1,UNHEX(SHA2('privacy-fixture',256)),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))",
);
if ($command === 'policies') {
    exit(0);
}
$members = new MemberSessions($db);
$owner = ['subject' => 'rev02-member-owner', 'email' => 'owner@example.invalid'];
$other = ['subject' => 'rev02-member-other', 'email' => 'other@example.invalid'];
if ($members->signIn($owner) !== null || (int)$db->execute('SELECT COUNT(*) FROM members')->fetchColumn(0) !== 0) {
    throw new RuntimeException('Registration before consent.');
}
$policies = array_column($members->policies(), 'id');
$token = $members->signIn($owner, $policies);
$device = $members->signIn(['subject' => $owner['subject'], 'email' => 'changed@example.invalid']);
$otherToken = $members->signIn($other, $policies);
if (
    $token === null || $device === null || $otherToken === null || $members->authenticate($token)->memberId === null
    || $members->authenticate($token)->memberId !== $members->authenticate($device)->memberId
    || $members->authenticate($token)->memberId === $members->authenticate($otherToken)->memberId
    || $db->execute('SELECT email FROM members WHERE google_sub=?', [$owner['subject']])->fetchColumn(0)
        !== 'changed@example.invalid'
    || (int)$db->execute('SELECT COUNT(*) FROM member_consents')->fetchColumn(0) !== 4
) {
    throw new RuntimeException('Fixture login, consent, or stable Google identity failed.');
}

echo json_encode(['owner' => $token, 'device' => $device, 'other' => $otherToken], JSON_THROW_ON_ERROR);
