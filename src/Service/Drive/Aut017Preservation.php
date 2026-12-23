<?php
declare(strict_types=1);

namespace App\Service\Drive;

use App\Service\Content\Aut017Quality;
use App\Service\Content\Aut017Registration;
use App\Service\Content\Queue\QueueDocument;
use Cake\Database\Connection;
use RuntimeException;
use WorkbooksPrivateJson;

final class Aut017Preservation
{
    public const FILE = 'aut017-preservation.json';
    // The deployment snapshot can load this file with classes from the installed release.
    private const SINGLE = 'aut018-request-1';
    private const TABLES = [
        'aut_system_settings', 'aut_profiles', 'aut_profile_revisions', 'aut_jobs', 'aut_job_attempts',
    ];
    private const ORIGINAL = '/\A(?:aut017-[a-f0-9]{64}\.(?:json|zip)|in-aut017-[a-f0-9]{64}\.zip'
        . '|production-aut017-[a-f0-9]{64}\.json)\z/';

    /**
     * Collect under the existing backup writer lock. Run again after the SQL snapshot or on the dedicated restore DB.
     *
     * @return array<string,mixed>
     */
    public static function inspect(
        Connection $db,
        string $work,
        string $environment,
        bool $forDeployment = false,
    ): array {
        $placeholders = implode(',', array_fill(0, count(self::TABLES), '?'));
        $present = $db->execute(
            "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
             AND TABLE_NAME IN ($placeholders)",
            self::TABLES,
        )->fetchColumn(0);
        if ((int)$present === 0) {
            return [];
        }
        QueueDocument::check((int)$present === count(self::TABLES), 'aut017_backup_schema');
        $tables = [];
        foreach (self::TABLES as $table) {
            $tables[$table] = self::rows($db, "SELECT * FROM $table ORDER BY id");
        }
        $tables['aut_registration_results'] = self::rows($db, 'SELECT r.id,r.package_id,r.request_id,r.zip_sha256,
            r.status,r.actor,r.processed_at,r.duration_ms,SHA2(r.result,256) AS result,
            SHA2(r.reviews,256) AS reviews,SHA2(r.evidence,256) AS evidence
            FROM aut_registration_results r JOIN aut_jobs j ON j.registration_result_id=r.id ORDER BY r.id');
        $tables['aut_preregistration_reviews'] = self::rows($db, 'SELECT a.* FROM aut_preregistration_reviews a
            JOIN aut_jobs j ON j.registration_result_id=a.result_id ORDER BY a.result_id,a.production_id');
        $tables['admin_audit_logs'] = self::rows(
            $db,
            "SELECT * FROM admin_audit_logs WHERE action LIKE 'aut-production-%' ORDER BY id",
        );
        $originals = $unconfirmed = $leaders = $sequences = $positions = $submissions = [];
        $history = new Aut017History($work);
        $sql = 'SELECT j.*,r.result,r.request_id AS result_request,r.package_id AS result_attempt,
                LOWER(HEX(r.zip_sha256)) AS result_sha256,a.attempt_uuid,a.artifacts AS adopted_artifacts
            FROM aut_jobs j LEFT JOIN aut_registration_results r ON r.id=j.registration_result_id
            LEFT JOIN aut_job_attempts a ON a.id=j.adopted_attempt_id AND a.job_id=j.id ORDER BY j.id';
        $jobs = $db->execute($sql)->fetchAll('assoc');
        foreach ($jobs as $job) {
            $conditions = Aut017Jobs::conditions($job);
            if (isset($conditions['publication'])) {
                $date = $job['scheduled_on'];
                if (($conditions['production_date'] ?? null) !== $date) {
                    $unconfirmed[$job['request_uuid']][] = 'issue_binding';
                    continue;
                }
                $day = $conditions['day_sha256'] ?? '';
                $sequence = $conditions['publication_sequence'] ?? 1;
                if (isset($leaders[$date][$day]) || (is_int($sequence) && isset($sequences[$date][$sequence]))) {
                    $unconfirmed[$job['request_uuid']][] = 'duplicate_publication';
                } else {
                    $leaders[$date][$day] = $conditions;
                    if (is_int($sequence)) {
                        $sequences[$date][$sequence] = $day;
                    }
                }
            }
        }
        foreach ($jobs as $job) {
            if ($job['issued_revision_id'] === null) {
                continue;
            }
            $id = $job['request_uuid'];
            $conditions = Aut017Jobs::conditions($job);
            $leader = $leaders[$job['scheduled_on']][$conditions['day_sha256'] ?? ''] ?? [];
            $publication = $leader['publication'] ?? [];
            $format = $conditions['format'] ?? null;
            $single = $format === self::SINGLE;
            if (isset($conditions['publication_sequence']) || isset($leader['publication_sequence'])) {
                $sequence = $conditions['publication_sequence'] ?? null;
                $order = $single ? 1 : $conditions['entry']['order'] ?? null;
                $kind = $conditions['publication_kind'] ?? null;
                $date = $job['scheduled_on'];
                if (
                    !is_int($sequence) || $sequence < 1 || $sequence !== ($leader['publication_sequence'] ?? null)
                    || !is_int($order) || $order < 1 || isset($positions[$date][$sequence][$order])
                    || !in_array($kind, [Aut017Jobs::NIGHTLY, Aut017Jobs::AD_HOC], true)
                    || $kind !== ($leader['publication_kind'] ?? null)
                    || isset($conditions['publication']) !== ($order === 1)
                ) {
                    $unconfirmed[$id][] = 'publication_order';
                } else {
                    $positions[$date][$sequence][$order] = true;
                }
            }
            if (
                !in_array($format, [null, Aut017Package::DAY, self::SINGLE], true)
                || $format !== ($leader['format'] ?? null)
                || ($conditions['environment'] ?? null) !== $environment || $publication === []
                || ($conditions['day_sha256'] ?? null) !== ($publication['zip_original']['sha256Checksum'] ?? null)
            ) {
                $unconfirmed[$id][] = 'issue_binding';
            } else {
                self::reference($publication['zip_original'] ?? null, 'aut017-', 'zip', $id, $originals, $unconfirmed);
                if (
                    $single && (isset($conditions['queue_file']) || isset($publication['queue_base'])
                    || isset($publication['queue_original']) || !isset($conditions['publication'])
                    || isset($conditions['entry']['order'])
                    || (isset($conditions['confirmed_at']) && ($publication['zip_file']['sha256Checksum'] ?? null)
                        !== ($publication['zip_original']['sha256Checksum'] ?? null))
                    )
                ) {
                    $unconfirmed[$id][] = 'issue_binding';
                }
                if (!$single && (isset($publication['queue_original']) || isset($conditions['confirmed_at']))) {
                    self::reference(
                        $publication['queue_original'] ?? null,
                        'aut017-',
                        'json',
                        $id,
                        $originals,
                        $unconfirmed,
                    );
                }
                if (
                    !$single && isset($conditions['confirmed_at'])
                    && ($conditions['queue_file']['sha256Checksum'] ?? null)
                        !== ($publication['queue_original']['sha256Checksum'] ?? null)
                ) {
                    $unconfirmed[$id][] = 'queue_binding';
                }
            }
            $comparison = $conditions['comparison_recovery'] ?? [];
            $result = $job['result'] === null ? [] : QueueDocument::decode($job['result']);
            $receiptRole = $single ? 'result' : 'evidence';
            $recovered = null;
            $comparisonUnconfirmed = false;
            if (!$single && $forDeployment && $comparison !== []) {
                try {
                    QueueDocument::check(is_array($comparison), 'aut017_prior_unverified');
                    $recovered = self::reconciledComparison($db, $history, $job, $result, $comparison);
                } catch (DriveFailure) {
                    $comparisonUnconfirmed = true;
                }
            }
            $closureCheck = $conditions['recovery_check'] ?? $conditions['closed']['check'] ?? [];
            // The closure records what was known at the time. A complete 08F comparison can
            // resolve a receipt concern, while unknown issuance and other closure reasons still block.
            $receiptReconciled = $recovered !== null && isset($conditions['confirmed_at'])
                && ($closureCheck['state'] ?? null) === 'UNCONFIRMED'
                && in_array(
                    $closureCheck['reason'] ?? null,
                    ['aut017_receipt_present', 'aut017_receipt_missing'],
                    true,
                );
            if (
                in_array($job['status'], ['ISSUING', 'ISSUED', 'RECEIPT_PENDING'], true)
                || (!$single && $job['status'] === 'ABANDONED' && !$receiptReconciled
                    && !in_array($closureCheck['state'] ?? null, ['ABSENT', 'CONFIRMED'], true))
            ) {
                $unconfirmed[$id][] = $conditions['receipt_error'] ?? $conditions['delivery_error'] ?? $job['status'];
            }
            self::artifacts($conditions['receipt_waiting'] ?? [], $id, $originals, $unconfirmed);
            self::artifacts($comparison['artifacts'] ?? [], $id, $originals, $unconfirmed);
            if (isset($comparison['reason']) || isset($comparison['missing'])) {
                $unconfirmed[$id][] = $comparison['reason'] ?? 'comparison_' . $comparison['missing'];
            }
            if ($comparisonUnconfirmed) {
                $unconfirmed[$id][] = 'comparison_unconfirmed';
            }
            if ($job['result'] !== null) {
                if (
                    $job['result_request'] !== $id || ($result['aut017'] ?? null) !== Aut017Registration::FORMAT
                    || ($result['environment'] ?? null) !== $environment || ($result['request_id'] ?? null) !== $id
                    || $job['result_sha256'] !== ($result['artifacts'][$receiptRole]['sha256Checksum'] ?? null)
                    || ($job['adopted_attempt_id'] !== null && (
                        $job['attempt_uuid'] !== $job['result_attempt'] || $job['adopted_artifacts'] === null
                        || !Aut017Quality::same(
                            QueueDocument::decode($job['adopted_artifacts']),
                            $result['artifacts'] ?? [],
                        )
                    ))
                ) {
                    $unconfirmed[$id][] = 'receipt_binding';
                }
                if (!$single && !($result['artifacts']['verified'] ?? false) && $recovered === null) {
                    $unconfirmed[$id][] = $result['error'] ?? 'receipt_unverified';
                }
                self::artifacts($result['artifacts'] ?? [], $id, $originals, $unconfirmed);
            }
            if ($forDeployment) {
                $observed = ($result['artifacts']['verified'] ?? false) === true ? $result['artifacts'] : $recovered;
                foreach ($single ? ['result'] : ['completion', 'evidence'] as $role) {
                    if (isset($observed[$role]['id'])) {
                        $file = $observed[$role];
                        QueueDocument::check(!isset($submissions[$file['id']]), 'aut017_original_conflict');
                        $submissions[$file['id']] = $file;
                    }
                }
            }
        }
        $attempts = $db->execute('SELECT j.request_uuid,a.artifacts FROM aut_job_attempts a
            JOIN aut_jobs j ON j.id=a.job_id ORDER BY a.id');
        while ($attempt = $attempts->fetch('assoc')) {
            if ($attempt['artifacts'] !== null) {
                self::artifacts(
                    QueueDocument::decode($attempt['artifacts']),
                    $attempt['request_uuid'],
                    $originals,
                    $unconfirmed,
                );
            }
        }
        $files = self::files($work, $originals, $unconfirmed);
        foreach (glob($work . '/aut017-commit-*.json') ?: [] as $path) {
            $name = basename($path);
            if (preg_match(Aut017History::COMMIT_FILE, $name, $match) === 1) {
                try {
                    $handle = WorkbooksPrivateJson::open($path);
                    fclose($handle);
                    $digest = hash_file('sha256', $path);
                    QueueDocument::check(is_string($digest), 'aut017_backup_mismatch');
                    $files[$name] = $digest;
                    $history->requireCommit($db, $match[1], $environment);
                } catch (RuntimeException) {
                    $unconfirmed[$match[1]][] = 'aut017_restore_mismatch';
                }
            }
        }
        ksort($files);
        ksort($submissions);

        return ['format' => 'aut017-preservation-1', 'environment' => $environment, 'tables' => $tables,
            'files' => $files, 'unconfirmed' => $unconfirmed] + ($forDeployment ? ['submissions' => $submissions] : []);
    }

    /**
     * Verify the same full comparison original used for later requests. A failed receipt remains immutable.
     *
     * @param array<string,mixed> $job Issued execution.
     * @param array<string,mixed> $result Immutable receipt, if present.
     * @param array<string,mixed> $comparison Saved 08F reconciliation.
     * @return array<string,mixed>
     */
    private static function reconciledComparison(
        Connection $db,
        Aut017History $history,
        array $job,
        array $result,
        array $comparison,
    ): array {
        $failed = $job['status'] === 'FAILED' && ($result['aut017'] ?? null) === Aut017Registration::FORMAT
            && ($result['artifacts']['verified'] ?? null) === false
            && ($result['error'] ?? null) !== 'aut017_simulated';
        QueueDocument::check(
            ($failed || ($job['status'] === 'ABANDONED' && $job['registration_result_id'] === null))
            && $job['adopted_attempt_id'] === null && is_string($comparison['checked_at'] ?? null)
            && is_string($comparison['attempt'] ?? null)
            && (($result['package_id'] ?? null) === null || $result['package_id'] === $comparison['attempt'])
            && array_key_exists('missing', $comparison) && $comparison['missing'] === null
            && array_key_exists('reason', $comparison) && $comparison['reason'] === null
            && isset($comparison['artifacts']['evidence']['id'], $comparison['artifacts']['production']),
            'aut017_prior_unverified',
        );
        $artifacts = $comparison['artifacts'];
        $waiting = Aut017Jobs::conditions($job)['receipt_waiting'] ?? [];
        foreach (['completion', 'evidence'] as $role) {
            foreach ([$result['artifacts'][$role] ?? null, $waiting[$role] ?? null] as $original) {
                QueueDocument::check(
                    $original === null || Aut017Quality::same($original, $artifacts[$role] ?? null),
                    'aut017_original_conflict',
                );
            }
        }
        $history->earlier($db, [$job['request_uuid']]);

        return $artifacts;
    }

    /**
     * Verify the imported DB while the environment and Drive remain stopped.
     *
     * @return array<string,mixed>
     */
    public static function verifyRestored(Connection $db, string $private, string $manifest, string $environment): array
    {
        $current = self::inspect($db, $private . '/drive-work', $environment);
        if (!DriveSettings::exists($manifest)) {
            QueueDocument::check(
                ($current['tables']['aut_job_attempts']['count'] ?? 0) === 0
                && ($current['files'] ?? []) === [] && ($current['unconfirmed'] ?? []) === [],
                'aut017_backup_missing',
            );

            return [];
        }
        $saved = QueueDocument::read($manifest, 16777216);
        $fields = array_flip(['format', 'environment', 'tables', 'files']);
        QueueDocument::check(Aut017Quality::same(
            array_intersect_key($saved, $fields),
            array_intersect_key($current, $fields),
        ), 'aut017_backup_mismatch');

        return $saved;
    }

    /** @return array{count:int,sha256:string} */
    private static function rows(Connection $db, string $sql): array
    {
        $rows = $db->execute($sql);
        $context = hash_init('sha256');
        $count = 0;
        while ($row = $rows->fetch('assoc')) {
            hash_update($context, serialize($row));
            $count++;
        }

        return ['count' => $count, 'sha256' => hash_final($context)];
    }

    /**
     * @param array<string,mixed> $artifacts Receipt observations.
     * @param array<string,array<string,int>> $originals References by file and request.
     * @param array<string,list<string>> $unconfirmed Unconfirmed relations.
     */
    private static function artifacts(array $artifacts, string $id, array &$originals, array &$unconfirmed): void
    {
        $required = ['production', isset($artifacts['result']) ? 'result' : 'evidence'];
        foreach (
            ['completion' => ['in-aut017-', 'zip'], 'evidence' => ['in-aut017-', 'zip'],
            'result' => ['in-aut017-', 'zip'],
            'production' => ['production-aut017-', 'json']] as $role => [$prefix, $extension]
        ) {
            if (isset($artifacts[$role]) || (($artifacts['verified'] ?? false) && in_array($role, $required, true))) {
                self::reference($artifacts[$role] ?? null, $prefix, $extension, $id, $originals, $unconfirmed);
            }
        }
    }

    /**
     * @param array<string,array<string,int>> $originals References by file and request.
     * @param array<string,list<string>> $unconfirmed Unconfirmed relations.
     */
    private static function reference(
        mixed $record,
        string $prefix,
        string $extension,
        string $id,
        array &$originals,
        array &$unconfirmed,
    ): void {
        try {
            $ref = Aut017Package::descriptor($record);
            $originals[$prefix . $ref['sha256Checksum'] . '.' . $extension][$id] = $ref['size'];
        } catch (DriveFailure) {
            $unconfirmed[$id][] = 'original_reference';
        }
    }

    /**
     * @param array<string,array<string,int>> $originals References by file and request.
     * @param array<string,list<string>> $unconfirmed Unconfirmed relations.
     * @return array<string,string>
     */
    private static function files(string $work, array $originals, array &$unconfirmed): array
    {
        $files = [];
        foreach (glob($work . '/*') ?: [] as $path) {
            $name = basename($path);
            if (!preg_match(self::ORIGINAL, $name)) {
                continue;
            }
            try {
                $handle = WorkbooksPrivateJson::open($path);
            } catch (RuntimeException) {
                $unconfirmed['files'][] = $name;
                continue;
            }
            try {
                $context = hash_init('sha256');
                $size = hash_update_stream($context, $handle);
                $hash = hash_final($context);
            } finally {
                fclose($handle);
            }
            if (!str_contains($name, $hash)) {
                $unconfirmed['files'][] = $name;
                continue;
            }
            $files[$name] = $hash;
            foreach ($originals[$name] ?? [] as $id => $expected) {
                if ($expected !== $size) {
                    $unconfirmed[$id][] = $name;
                }
            }
            unset($originals[$name]);
        }
        foreach ($originals as $name => $requests) {
            foreach (array_keys($requests) as $id) {
                $unconfirmed[$id][] = $name;
            }
        }
        ksort($files);
        ksort($unconfirmed);

        return $files;
    }
}
