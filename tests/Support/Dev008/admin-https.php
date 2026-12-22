<?php
declare(strict_types=1);

use App\Service\Admin\AutAdHocProcess;
use App\Service\Admin\AutProduction;
use App\Service\Content\AutContentPackage;
use App\Service\Content\AutPublication;
use App\Service\Deletion\MemberAdmission;
use App\Service\Drive\Aut017Jobs;
use App\Service\Drive\Aut017Package;
use App\Service\Drive\DriveFailure;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use Cake\Event\EventManager;

// Simulate revocation of a synthetic campaign on an individual result or image request.
if (
    PHP_SAPI === 'cli-server' && getenv('APP_ENV') === 'dev004-isolated' && getenv('IMP_AD005_RESULTS') === '1'
    && ($_SERVER['HTTP_HOST'] ?? '') === '127.0.0.1:' . (getenv('DEV008_HTTP_PORT') ?: '8769')
    && in_array($_SERVER['HTTP_X_RESULT_FIXTURE_REVOKE'] ?? '', ['fixture-courses', 'all'], true)
) {
    $campaigns = json_decode((string)getenv('MATERIAL_CAMPAIGNS'), true, flags: JSON_THROW_ON_ERROR);
    unset($campaigns['fixture-courses']);
    if ($_SERVER['HTTP_X_RESULT_FIXTURE_REVOKE'] === 'all') {
        $campaigns = [];
    }
    putenv('MATERIAL_CAMPAIGNS=' . json_encode($campaigns, JSON_THROW_ON_ERROR));
}

/** @param list<string> $args Authorized arguments from the Web process adapter. */
function aut017BrowserProcess(array $args): ?string
{
    $db = ConnectionManager::get('default');
    if (!$db instanceof Connection || !MemberAdmission::isolatedDatabase($db)) {
        throw new RuntimeException('AUT-017 fixture requires the isolated DB.');
    }
    $lock = fopen((string)getenv('MEMBER_LOGIN_SESSION_BASE') . '/aut017-web.lock', 'c');
    if ($lock === false) {
        throw new RuntimeException('Missing AUT-017 fixture lock.');
    }
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            throw new DriveFailure('busy');
        }
        $result = $db->transactional(static function () use ($db, $args): ?array {
            [$command, $uuid] = $args;
            $date = end($args);
            $aut = new AutProduction($db);
            $system = $aut->system(lock: true);
            $row = $db->execute('SELECT * FROM aut_jobs WHERE request_uuid=? FOR UPDATE', [$uuid])->fetch('assoc');
            if ($row === false) {
                if ($command === 'aut017-issue-recover') {
                    throw new DriveFailure('aut017_unissued');
                }
                $extra = $command === 'aut017-issue-extra';
                $aut->reserveAdHoc(
                    $system,
                    $date,
                    $uuid,
                    $extra ? (int)$args[2] : null,
                    $extra ? (int)$args[3] : null,
                    $extra ? null : $args[2],
                );
                $row = $db->execute('SELECT * FROM aut_jobs WHERE request_uuid=? FOR UPDATE', [$uuid])->fetch('assoc');
            }
            if ($row === false) {
                throw new RuntimeException('Missing AUT-017 fixture reservation.');
            }
            $conditions = Aut017Jobs::conditions($row);
            $outcome = ['state' => 'ALREADY_ISSUED', 'request_uuid' => $uuid, 'production_date' => $date];
            if (!in_array($row['status'], ['RESERVED', 'ISSUING'], true)) {
                return $outcome;
            }
            $job = new Aut017Jobs($db);
            if ($row['status'] === 'RESERVED') {
                $revision = $db->execute(
                    'SELECT active_revision_id FROM aut_profiles WHERE id=?',
                    [$row['profile_id']],
                )->fetchColumn(0);
                $sequence = (int)$db->execute(
                    'SELECT MAX(' . Aut017Jobs::SEQUENCE_SQL . ') FROM aut_jobs WHERE scheduled_on=?
                        AND issued_revision_id IS NOT NULL',
                    [$date],
                )->fetchColumn(0) + 1;
                $conditions += [
                    'format' => Aut017Package::DAY, 'day_sha256' => hash('sha256', $uuid),
                    'publication_sequence' => $sequence, 'environment' => 'staging',
                ];
                $job->save((int)$row['id'], $conditions, ['issued_revision_id' => $revision, 'status' => 'ISSUING']);
                if ($command === 'aut017-issue-extra' && (int)$args[3] === 2) {
                    // The CLI exits before returning JSON, after fixing the request identity.
                    return null;
                }
            }
            $job->save((int)$row['id'], $conditions + ['confirmed_at' => Aut017Jobs::utcTimestamp()], ['status' => 'ISSUED']);

            return ['state' => 'ISSUED'] + $outcome;
        });

        return $result === null ? null : json_encode($result, JSON_THROW_ON_ERROR);
    } catch (DriveFailure $failure) {
        return json_encode(['state' => 'BLOCKED', 'reason' => $failure->category], JSON_THROW_ON_ERROR);
    } finally {
        fclose($lock);
    }
}

// Only this loopback TLS test backend is started with the fixture as auto_prepend_file.
if (
    PHP_SAPI === 'cli-server' && getenv('APP_ENV') === 'dev004-isolated' && (getenv('DEV014_SETTINGS') === '1' || getenv('DEV021_GUEST_RELEASE') === '1' || getenv('AUT006_PUBLICATION') === '1')
    && str_starts_with($_SERVER['HTTP_HOST'] ?? '', '127.0.0.1:')
    && ($_SERVER['HTTP_HOST'] ?? '') !== '127.0.0.1:' . (getenv('DEV008_HTTP_PORT') ?: '8769')
) {
    $_SERVER['HTTPS'] = 'on';
    if (getenv('AUT006_PUBLICATION') === '1') {
        if (($_SERVER['HTTP_X_AUT006_FIXTURE'] ?? '') === '1') {
            require_once dirname(__DIR__, 3) . '/vendor/autoload.php';
            EventManager::instance()->on('Application.buildContainer', static function ($event, $container): void {
                /** @var \Cake\Database\Connection $db */
                $db = ConnectionManager::get('default');
                $container->add(AutPublication::class, static fn() => new AutPublication(
                    $db,
                    static fn(array $r): bool => $db instanceof Connection
                        && in_array([$r['certification'], $r['exam']], [
                            ['FIXTURE-CERT', 'FIXTURE-EXAM'], ['FIXTURE-BATCH-CERT', 'FIXTURE-BATCH-EXAM'],
                        ], true)
                        && $r['rule_version'] === AutContentPackage::RULE_VERSION,
                ));
            });
        }

        return;
    }
    if (getenv('DEV021_GUEST_RELEASE') === '1') {
        return;
    }
    require_once dirname(__DIR__, 3) . '/vendor/autoload.php';
    EventManager::instance()->on('Application.buildContainer', static function ($event, $container): void {
        $container->add(AutAdHocProcess::class, static fn() => new AutAdHocProcess(aut017BrowserProcess(...)));
    });
    if (preg_match('~\A/certifications/sample-ai(?:/2026)?(?:\?|\z)~', $_SERVER['REQUEST_URI'] ?? '')) {
        header("Content-Security-Policy: style-src 'self'");
    }
    putenv('GA4_MEASUREMENT_ID=G-FIXTURE20');
    if (($_SERVER['HTTP_X_CATALOG_FIXTURE_REVOKED'] ?? '') === 'all') {
        putenv('MATERIAL_CAMPAIGNS=[]');

        return;
    }
    $code = 'fixture-book';
    $screens = ['S005', 'S006', 'S011', 'S014'];
    $rakuten = 'https://hb.afl.rakuten.co.jp/ichiba/dev-021-aff01.fixture/'
        . '?pc=https%3A%2F%2Fshop.invalid%2Fbook&link_type=text&ut=fixture';
    $bulk = ($_SERVER['HTTP_X_CATALOG_FIXTURE_REVOKED'] ?? '') === '1' ? [] : [
        ['url' => 'https://shop.invalid/bulk-book', 'material_code' => 'bulk-book', 'screens' => $screens],
    ];
    putenv('MATERIAL_CAMPAIGNS=' . json_encode([
        'fixture' => ['hosts' => ['shop.invalid'], 'placements' => [
            ['url' => 'https://shop.invalid/book', 'material_code' => $code, 'screens' => $screens],
            ...$bulk,
        ]],
        'second' => ['hosts' => ['seller.invalid'], 'placements' => [
            ['url' => 'https://seller.invalid/book', 'material_code' => $code, 'screens' => ['S005']],
            ['url' => 'https://seller.invalid/bulk-book', 'material_code' => 'bulk-book', 'screens' => ['S005', 'S006']],
        ]],
        'rakuten' => ['hosts' => ['hb.afl.rakuten.co.jp'], 'placements' => [
            ['url' => $rakuten, 'material_code' => $code, 'screens' => $screens],
        ]],
    ], JSON_THROW_ON_ERROR));
}
