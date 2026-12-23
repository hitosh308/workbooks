<?php
declare(strict_types=1);

namespace App\Service\Drive;

use App\Poc07\AtomicFile;
use App\Service\Content\Aut017Archive;
use App\Service\Content\Aut017Comparison;
use App\Service\Content\Aut017Quality;
use App\Service\Content\Aut017Registration;
use App\Service\Content\ImportPackage;
use App\Service\Content\ImportPlan;
use App\Service\Content\QuestionContent;
use App\Service\Content\Queue\QueueDocument;
use Cake\Database\Connection;
use Throwable;

final readonly class Aut017History
{
    public const COMMIT_FILE = '/\Aaut017-commit-([a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12})\.json\z/';

    /** Use the environment private area. */
    public function __construct(private string $work)
    {
    }

    /** @param array<string,mixed> $file */
    public static function path(string $work, array $file): string
    {
        return $work . '/in-' . Aut017Package::name($file, 'zip');
    }

    /** @param array<string,mixed> $file */
    public function requireBytes(array $file): string
    {
        $path = self::path($this->work, $file);
        $actual = (new Aut017Package($this->work, 32 * Aut017Archive::MIB))->record($path);
        QueueDocument::check($actual === Aut017Package::descriptor($file), 'aut017_original');

        return $path;
    }

    /**
     * Keep a durable witness independent of the SQL snapshot.
     *
     * @param array<string,mixed> $result Read-back of the committed registration result.
     */
    public function rememberCommit(array $result): void
    {
        $uuid = $result['request_id'];
        $path = $this->work . '/aut017-commit-' . $uuid . '.json';
        QueueDocument::check(preg_match(self::COMMIT_FILE, basename($path)) === 1, 'aut017_original');
        $record = ['request_id' => $uuid, 'environment' => $result['environment'],
            'result_sha256' => ImportPackage::digest($result)];
        if (DriveSettings::exists($path)) {
            QueueDocument::check(
                Aut017Quality::same(QueueDocument::read($path, 4096), $record),
                'aut017_restore_mismatch',
            );

            return;
        }
        try {
            AtomicFile::replace($path, json_encode($record, JSON_THROW_ON_ERROR));
        } catch (Throwable) {
            throw new DriveFailure('local_io', retryable: true);
        }
    }

    /** Refuse a replay when the local commit witness is newer than the DB. */
    public function requireCommit(Connection $db, string $uuid, string $environment): void
    {
        $path = $this->work . '/aut017-commit-' . $uuid . '.json';
        if (!DriveSettings::exists($path)) {
            return;
        }
        $row = $db->execute('SELECT r.id,r.result FROM aut_jobs j JOIN aut_registration_results r
            ON r.id=j.registration_result_id WHERE j.request_uuid=?', [$uuid])->fetch('assoc');
        $witness = QueueDocument::read($path, 4096);
        QueueDocument::check(
            $row !== false && ($witness['request_id'] ?? null) === $uuid
            && ($witness['environment'] ?? null) === $environment
            && ($witness['result_sha256'] ?? null) === ImportPackage::digest(
                ['result_id' => (string)$row['id']] + QueueDocument::decode($row['result']),
            ),
            'aut017_restore_mismatch',
        );
    }

    /**
     * @param array<int,array<string,mixed>> $produced
     * @param array<int,int> $revisions
     * @param list<array<string,mixed>> $slots
     * @return array<string,mixed>
     */
    public function retain(array $produced, array $revisions, array $slots): array
    {
        $bytes = json_encode(
            ['rows' => $produced, 'revisions' => $revisions, 'states' => array_column($slots, 'state', 'number')],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
        );
        $record = ['size' => strlen($bytes), 'sha256Checksum' => hash('sha256', $bytes)];
        try {
            AtomicFile::replace($this->work . '/production-' . Aut017Package::name($record, 'json'), $bytes);
        } catch (Throwable) {
            throw new DriveFailure('local_io', retryable: true);
        }

        return $record;
    }

    /**
     * @param array<string,mixed> $artifacts
     * @return array<string,mixed>
     */
    private function originals(array $artifacts, bool $requireCompletion = true): array
    {
        $file = $artifacts['result'] ?? $artifacts['evidence'];
        $this->requireBytes($file);
        if ($requireCompletion && isset($artifacts['completion'])) {
            $this->requireBytes($artifacts['completion']);
        }
        $original = Aut017Package::descriptor($artifacts['production']);
        $path = $this->work . '/production-' . Aut017Package::name($original, 'json');
        $bytes = QueueDocument::readBytes($path, 32 * Aut017Archive::MIB);
        Aut017Archive::match($bytes, ['size' => $original['size'], 'sha256' => $original['sha256Checksum']]);

        return QueueDocument::decode($bytes);
    }

    /**
     * @param list<string> $requests Earlier requests in the same publication.
     * @return array{rows:array<string,array<string,mixed>>,registered:array<string,string>}
     */
    public function earlier(Connection $db, array $requests): array
    {
        $rows = $registered = [];
        foreach ($requests as $request) {
            $row = $db->execute(
                'SELECT j.status,j.question_count,j.issued_conditions,r.result FROM aut_jobs j
                LEFT JOIN aut_registration_results r ON r.id=j.registration_result_id WHERE j.request_uuid=?',
                [$request],
            )->fetch('assoc');
            if ($row === false) {
                throw new DriveFailure('aut017_prior_pending', retryable: true);
            }
            $result = is_string($row['result']) ? QueueDocument::decode($row['result']) : [];
            if (!$result && $row['status'] !== 'ABANDONED') {
                throw new DriveFailure('aut017_prior_pending', retryable: true);
            }
            try {
                if (self::terminal($row, $result)) {
                    $recovery = Aut017Jobs::conditions($row)['comparison_recovery'] ?? [];
                    QueueDocument::check(isset($recovery['artifacts']['production'])
                        && $recovery['missing'] === null && $recovery['reason'] === null, 'aut017_prior_unverified');
                    $originals = $this->originals($recovery['artifacts']);
                    QueueDocument::check(
                        count($originals['rows']) === (int)$row['question_count'],
                        'aut017_prior_unverified',
                    );
                } else {
                    QueueDocument::check(($result['aut017'] ?? null) === Aut017Registration::FORMAT
                        && ($result['artifacts']['verified'] ?? false), 'aut017_prior_unverified');
                    $originals = $this->originals($result['artifacts']);
                }
            } catch (DriveFailure) {
                throw new DriveFailure('aut017_prior_unverified', retryable: true);
            }
            foreach ($originals['rows'] as $number => $row) {
                $rows["same-day/$request/$number"] = $row;
                $local = sprintf('P%04d', $number);
                foreach ($result['registered'] ?? [] as $version) {
                    $code = ImportPlan::codeForLocalQuestion($result['package_id'], $local);
                    if ($version['question_code'] === $code) {
                        $registered[$code . '/1'] = ImportPackage::digest(
                            Aut017Comparison::projection(array_diff_key($row, ['learning_goal' => true])),
                        );
                    }
                }
            }
        }

        return compact('rows', 'registered');
    }

    /**
     * @param array<string,mixed> $projection
     * @return array<string,mixed>
     */
    public function append(
        Connection $db,
        array $projection,
        string $date,
        string $environment,
        bool $includeToday = false,
    ): array {
        $lastDate = $includeToday ? '<=' : '<';
        $jobs = $db->execute("SELECT j.request_uuid,j.scheduled_on,j.question_count,j.status,
                j.issued_conditions,r.id,r.result
            FROM aut_jobs j LEFT JOIN aut_registration_results r ON r.id=j.registration_result_id
            WHERE j.scheduled_on $lastDate ? AND j.issued_revision_id IS NOT NULL
                AND (j.status='ABANDONED' OR r.id IS NOT NULL OR j.scheduled_on=?)
            ORDER BY j.scheduled_on," . Aut017Jobs::SEQUENCE_SQL . ",
                CAST(j.issued_conditions->>'$.entry.order' AS UNSIGNED),j.id", [$date, $date]);
        while ($job = $jobs->fetch('assoc')) {
            $result = is_string($job['result']) ? QueueDocument::decode($job['result']) : [];
            $sameDay = $job['scheduled_on'] === $date;
            $raw = Aut017Jobs::conditions($job);
            if (($result['error'] ?? null) === 'aut017_simulated') {
                QueueDocument::check(
                    !$sameDay || ($raw['format'] ?? null) === Aut017Package::SINGLE,
                    'aut017_prior_unverified',
                );
                continue;
            }
            $terminal = self::terminal($job, $result);
            if ($terminal && ($raw['format'] ?? null) === Aut017Package::SINGLE) {
                continue;
            }
            QueueDocument::check(($raw['environment'] ?? null) === $environment, 'environment');
            $scope = 'aut017-' . $job['request_uuid'];
            $mapped = [];
            if ($terminal) {
                $record = $raw['comparison_recovery'] ?? [];
                $file = $record['artifacts']['evidence'] ?? null;
                $attempt = isset($record['attempt']) ? 'aut017-' . $record['attempt'] : 'NO-VERIFIED-EVIDENCE';
                $originals = ['rows' => []];
                $missing = 'evidence';
                if ($file !== null && isset($record['artifacts']['production'])) {
                    try {
                        $originals = $this->originals($record['artifacts'], requireCompletion: false);
                        $missing = $record['missing'];
                    } catch (DriveFailure) {
                        // Keep these slots unconfirmed until the retained files can be read again.
                    }
                }
                $count = (int)$job['question_count'];
                QueueDocument::check($count >= 1 && $count <= 500, 'aut017_original');
                $codes = static fn(array $numbers): array => array_map(
                    static fn(int $n): string => sprintf('P%04d', $n),
                    array_values($numbers),
                );
                $recovered = $codes(array_keys($originals['rows']));
                $unconfirmed = $codes(array_diff(range(1, $count), array_keys($originals['rows'])));
                if ($missing !== null || $unconfirmed !== [] || isset($record['reason'])) {
                    QueueDocument::check(!$sameDay, 'aut017_prior_unverified');
                    $projection['incomplete'][] = [
                        'request_id' => $scope, 'run_id' => $scope, 'attempt_id' => $attempt,
                        'missing' => $missing, 'recovered' => $recovered, 'unconfirmed' => $unconfirmed,
                    ];
                }
            } else {
                QueueDocument::check(($result['aut017'] ?? null) === Aut017Registration::FORMAT
                    && ($result['artifacts']['verified'] ?? false), 'aut017_prior_unverified');
                QueueDocument::check($result['environment'] === $environment, 'environment');
                $registered = $db->execute('SELECT a.production_id,q.code,v.version_no,v.id
                    FROM aut_preregistration_reviews a
                    JOIN question_versions v ON v.id=a.question_version_id JOIN questions q ON q.id=v.question_id
                    WHERE a.result_id=?', [$job['id']])->fetchAll('assoc');
                $mapped = array_column($registered, null, 'production_id');
                $file = $result['artifacts']['result'] ?? $result['artifacts']['evidence'];
                $attempt = 'aut017-' . $result['package_id'];
                $originals = $this->originals($result['artifacts']);
            }
            foreach ($originals['rows'] as $number => $row) {
                $local = sprintf('P%04d', $number);
                $identity = [
                    'environment' => $environment, 'request_id' => $scope,
                    'run_id' => $scope, 'attempt_id' => $attempt,
                    'production_id' => $local, 'revision' => $originals['revisions'][$number],
                    'sha256' => ImportPackage::digest($row), 'learning_goal' => $row['learning_goal'],
                    'original' => ['id' => $file['id'], 'version' => $file['version'],
                        'sha256' => $file['sha256Checksum'],
                        'object' => ImportPackage::digest($row)],
                ];
                $link = $mapped[$local] ?? null;
                if ($link !== null) {
                    $content = QuestionContent::read($db, (int)$link['id']);
                    $described = QuestionContent::registrationDigest($row);
                    if ($described === QuestionContent::registrationDigest($content)) {
                        $projection['registered_originals'][] = [
                            'state' => 'REGISTERED', 'sha256' => $described,
                            'code' => $link['code'], 'version_no' => (int)$link['version_no'],
                        ] + $identity;
                        continue;
                    }
                }
                $state = !$terminal && $originals['states'][$number] === 'FAIL' ? 'FAIL' : 'HELD';
                $projection['rows'][] = ['state' => $state] + $identity + $row;
            }
        }
        $projection['counts'] = array_count_values(array_column($projection['rows'], 'state'));
        $projection['mapped_count'] = count($projection['registered_originals']);

        return $projection;
    }

    /**
     * @param array<string,mixed> $job Current execution.
     * @param array<string,mixed> $result Immutable registration result.
     */
    private static function terminal(array $job, array $result): bool
    {
        return $job['status'] === 'ABANDONED' || ($job['status'] === 'FAILED'
            && ($result['aut017'] ?? null) === Aut017Registration::FORMAT
            && !($result['artifacts']['verified'] ?? false));
    }
}
