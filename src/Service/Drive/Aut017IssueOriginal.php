<?php
declare(strict_types=1);

namespace App\Service\Drive;

use App\Service\Content\Aut017Archive;
use App\Service\Content\Aut017ComparisonMedia;
use App\Service\Content\Aut017Groups;
use App\Service\Content\Aut017Media;
use App\Service\Content\AutQualityRule;
use App\Service\Content\ImportPackage;
use App\Service\Content\Queue\Aut017Plan;
use App\Service\Content\Queue\QueueDocument;
use Cake\Database\Connection;
use DateTimeImmutable;
use DateTimeZone;

final class Aut017IssueOriginal
{
    /**
     * @param array<string,mixed> $job Issued job joined to its issued revision.
     * @param array<string,mixed> $binding Evidence identity.
     * @return array<string,mixed>
     */
    public static function read(
        string $work,
        DriveSettings $settings,
        Connection $db,
        array $job,
        array $binding,
    ): array {
        $conditions = Aut017Jobs::conditions($job);
        $entry = $conditions['entry'] ?? [];
        $single = ($conditions['format'] ?? null) === Aut017Package::SINGLE;
        $environment = $settings->environment;
        $date = $job['scheduled_on'];
        $approved = Aut017Plan::settings($job);
        QueueDocument::check(
            ($single ? ($binding['publication_format'] ?? null) === Aut017Package::SINGLE
                : (($conditions['format'] ?? null) === Aut017Package::DAY && !isset($binding['publication_format'])))
            && isset($conditions['confirmed_at'])
            && ($conditions['revision_id'] ?? null) === (int)$job['issued_revision_id']
            && $job['approval_status'] === 'APPROVED'
            && $conditions['environment'] === $environment && $conditions['production_date'] === $date
            && $binding['environment'] === $environment && $binding['production_date'] === $date
            && ($entry['request_uuid'] ?? null) === $job['request_uuid']
            && $entry['certification'] === $job['cert_code']
            && $entry['exam'] === $job['exam_code'] && $entry['question_count'] === (int)$job['question_count']
            && $entry['profile_revision'] === (int)$job['revision_no']
            && $entry['profile_sha256'] === $job['settings_hash']
            && in_array($entry['quality_rule'], [Aut017Media::rule($approved), Aut017Groups::RULE], true)
            && AutQualityRule::validSkillCommit($entry['skill_sha'])
            && $entry['submission']['folder_id'] === $settings->id('pending_folder_id')
            && ImportPackage::digest(array_intersect_key($binding, $entry))
                === ImportPackage::digest(array_diff_key($entry, ['request' => true])),
            'aut017_issue_mismatch',
        );
        $started = new DateTimeImmutable($binding['started_at']);
        $acquired = $single ? new DateTimeImmutable($binding['request_acquired_at']) : $started;
        $confirmedAt = new DateTimeImmutable($conditions['confirmed_at']);
        $readyAt = new DateTimeImmutable($conditions['issuance_not_before'] ?? $conditions['confirmed_at']);
        QueueDocument::check(
            $started->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y-m-d') === $date
            && $readyAt <= $confirmedAt
            && $started <= $acquired && $acquired >= $readyAt && $acquired <= new DateTimeImmutable()
            && $acquired->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y-m-d') === $date,
            'aut017_issue_mismatch',
        );
        $packages = new Aut017Package($work, $settings->maxBytes());
        if ($single) {
            [$request, $supportBytes, $supportLimit, $observations] = self::single(
                $work,
                $settings,
                $packages,
                $conditions,
                $binding,
                $acquired < $confirmedAt,
            );
        } else {
            [$request, $supportBytes, $observations] = self::legacy(
                $work,
                $settings,
                $db,
                $packages,
                $conditions,
                $binding,
                $started < $confirmedAt,
            );
            $supportLimit = $settings->maxBytes();
        }
        $groupContract = $entry['quality_rule'] === Aut017Groups::RULE;
        QueueDocument::check(
            ImportPackage::digest($request['settings']) === ImportPackage::digest($approved)
            && $request['settings']['exam_version_code'] === $entry['exam']
            && count($request['plan']) === $entry['question_count'],
            'aut017_issue_mismatch',
        );
        if ($groupContract) {
            Aut017Plan::verifyGroups($request);
            QueueDocument::check(
                ($conditions['has_question_groups'] ?? false) === (Aut017Groups::membership($request['plan']) !== []),
                'aut017_group_plan',
            );
        } else {
            QueueDocument::check(!isset($request['settings']['question_groups']), 'aut017_group_plan');
        }
        Aut017Media::verifyPlan($request);
        $support = self::nested($supportBytes, [
            'manifest.json', SupportArchive::AUTHORING, SupportArchive::COVERAGE, SupportArchive::COMPARISON,
        ], $supportLimit);
        $proof = Aut017Archive::document($support['manifest.json'] ?? '');
        QueueDocument::check(
            $proof['format'] === SupportArchive::BATCH && $proof['environment'] === $environment,
            'aut017_issue_mismatch',
        );
        foreach ([SupportArchive::AUTHORING, SupportArchive::COVERAGE, SupportArchive::COMPARISON] as $name) {
            Aut017Archive::match($support[$name] ?? '', $proof['files'][$name]);
        }
        $authoring = Aut017Archive::document($support[SupportArchive::AUTHORING]);
        QueueDocument::check($authoring['format'] === ($groupContract ? 'authoring-2' : 'authoring-1')
            && (!$groupContract || is_array($authoring['question_groups'] ?? null)), 'aut017_issue_mismatch');

        return [
            'request' => $request,
            'source_folder' => $settings->id('support_folder_id'),
            'support' => array_intersect_key($proof, array_flip([
                'snapshot_id', 'acquired_at', 'generated_at', 'files', 'counts', 'projection',
            ])),
            'authoring' => $authoring,
            'comparison' => Aut017Archive::document($support[SupportArchive::COMPARISON]),
        ] + $observations;
    }

    /**
     * @param array<string,mixed> $conditions Frozen single-ZIP issue.
     * @param array<string,mixed> $binding Evidence identity.
     * @return array{array<string,mixed>,string,int,array<string,mixed>}
     */
    private static function single(
        string $work,
        DriveSettings $settings,
        Aut017Package $packages,
        array $conditions,
        array $binding,
        bool $beforeConfirmation,
    ): array {
        $publication = $conditions['publication'] ?? [];
        $zip = Aut017Package::descriptor($publication['zip_original'] ?? null);
        $file = $publication['zip_file'] ?? [];
        $base = $publication['zip_base'] ?? [];
        $ref = $binding['originals']['request_zip'];
        $limit = min($settings->maxBytes(), Aut017Package::SINGLE_LIMIT);
        $id = $settings->id('aut017_requests_file_id');
        QueueDocument::check(
            !isset($conditions['queue_file']) && !isset($publication['queue_original'])
            && !isset($publication['queue_base']) && !isset($conditions['entry']['order'])
            && $id === $ref['file_id'] && $id === ($file['id'] ?? null) && $id === ($base['id'] ?? null)
            && ($file['mimeType'] ?? null) === DriveSettings::ZIP && ($base['mimeType'] ?? null) === DriveSettings::ZIP
            && Aut017Package::descriptor($file) === $zip && $zip['sha256Checksum'] === $conditions['day_sha256']
            && $ref['sha256'] === $zip['sha256Checksum'] && $ref['size'] === $zip['size'] && $zip['size'] <= $limit
            && is_string($base['version'] ?? null) && is_string($file['version'] ?? null)
            && QueuePublication::newer($file['version'], $base['version']),
            'aut017_issue_mismatch',
        );
        $version = $beforeConfirmation ? $base['version'] : $file['version'];
        $reported = $ref['version'] ?? null;
        QueueDocument::check(
            $reported === null || (QueuePublication::newer($reported, $base['version'])
                && ($reported === $version || QueuePublication::newer($reported, $version))),
            'aut017_issue_mismatch',
        );
        $path = $work . '/' . $packages->requireOriginal($zip, 'zip');
        $files = Aut017Archive::members(
            $path,
            $limit,
            3,
            static fn(string $name): int => match ($name) {
                'manifest.json', 'request.json' => 8 * Aut017Archive::MIB,
                'support.zip' => $limit,
                default => 0,
            },
        );
        $manifest = Aut017Archive::document($files['manifest.json'] ?? '', 'single-request');
        $payload = $files['request.json'] ?? '';
        $support = $files['support.zip'] ?? '';
        Aut017Archive::match($payload, $manifest['files']['request.json']);
        Aut017Archive::match($support, $manifest['files']['support.zip']);
        $identity = array_diff_key($manifest, ['format' => true, 'files' => true]);
        QueueDocument::check(
            ImportPackage::digest($identity) === ImportPackage::digest($conditions['entry'] + [
                'environment' => $conditions['environment'], 'production_date' => $conditions['production_date'],
            ]),
            'aut017_issue_mismatch',
        );
        $request = Aut017Archive::document($payload, 'single-request', '#/$defs/payload') + $identity;
        $comparison = match ($request['quality_rule']) {
            Aut017Groups::RULE => Aut017Groups::COMPARISON,
            Aut017Media::RULE => Aut017ComparisonMedia::VERSION,
            default => null,
        };
        QueueDocument::check(($request['media_comparison'] ?? null) === $comparison, 'aut017_issue_mismatch');

        return [$request, $support, $limit - strlen($files['manifest.json']) - strlen($payload), [
            'request_zip_version' => $version, 'request_zip_base_version' => $base['version'], 'earlier' => [],
        ]];
    }

    /**
     * @param array<string,mixed> $conditions Frozen AUT-017 issue.
     * @param array<string,mixed> $binding Evidence identity.
     * @return array{array<string,mixed>,string,array<string,mixed>}
     */
    private static function legacy(
        string $work,
        DriveSettings $settings,
        Connection $db,
        Aut017Package $packages,
        array $conditions,
        array $binding,
        bool $beforeConfirmation,
    ): array {
        $entry = $conditions['entry'];
        $queueFile = $conditions['queue_file'] ?? [];
        $environment = $conditions['environment'];
        $date = $conditions['production_date'];
        $mib = Aut017Archive::MIB;
        $queueRef = $binding['originals']['queue'];
        QueueDocument::check($queueFile['id'] === $settings->id('aut017_queue_file_id'), 'aut017_issue_mismatch');
        $queue = Aut017Archive::document(
            QueueDocument::readBytes($work . '/' . $packages->requireOriginal($queueFile, 'json'), 8 * $mib),
            'queue',
        );
        // The server may first read back the queue after production has already started.
        $publicationBase = self::queueBaseVersion($db, $queue, $queueFile, $conditions);
        QueueDocument::check(
            !isset($conditions['publication_sequence']) || $publicationBase !== null,
            'aut017_original',
        );
        $baseVersion = $beforeConfirmation && $queueRef['version'] !== null ? $publicationBase : null;
        if ($baseVersion !== null && $queueRef['version'] === $baseVersion) {
            Aut017DriveCheck::reject(
                'receipt-issued-original',
                'aut017-queue',
                $baseVersion,
                $queueRef['version'],
                ['version'],
                'aut017_issue_mismatch',
            );
        }
        Aut017DriveCheck::requireMatch('receipt-issued-original', 'aut017-queue', [
            'version' => $baseVersion ?? $queueFile['version'],
        ] + $queueFile, [
            'id' => $queueRef['file_id'], 'size' => $queueRef['size'], 'sha256Checksum' => $queueRef['sha256'],
            'version' => $queueRef['version'] ?? $queueFile['version'], 'mimeType' => DriveSettings::JSON,
        ], 'aut017_issue_mismatch');
        $dayRef = $queue['day_zip'];
        QueueDocument::check(
            $queue['environment'] === $environment && $queue['production_date'] === $date
            && ImportPackage::digest($queue['requests'][$entry['order'] - 1] ?? null) === ImportPackage::digest($entry)
            && $dayRef['file_id'] === $settings->id('aut017_requests_file_id')
            && $dayRef['sha256'] === $conditions['day_sha256']
            && ImportPackage::digest($dayRef) === ImportPackage::digest($binding['originals']['day_zip'])
            && ImportPackage::digest($queue['support']) === ImportPackage::digest($binding['originals']['support'])
            && $binding['request_zip_sha256'] === $entry['request']['sha256'],
            'aut017_issue_mismatch',
        );
        $dayPath = $packages->requireOriginal(
            ['size' => $dayRef['size'], 'sha256Checksum' => $dayRef['sha256']],
            'zip',
        );
        $allowed = array_column(array_column($queue['requests'], 'request'), 'size', 'path')
            + ['manifest.json' => 8 * $mib, 'support.zip' => $queue['support']['size']];
        $files = Aut017Archive::members(
            $work . '/' . $dayPath,
            $settings->maxBytes(),
            count($allowed),
            static fn(string $name): int => $allowed[$name] ?? 0,
        );
        $manifest = Aut017Archive::document($files['manifest.json'] ?? '', 'day');
        QueueDocument::check(count($files) === count($allowed)
            && ImportPackage::digest($manifest) === ImportPackage::digest(
                array_diff_key($queue, ['day_zip' => true, 'format' => true]) + ['format' => Aut017Package::DAY],
            ), 'aut017_issue_mismatch');
        $requestBytes = $files[$entry['request']['path']] ?? '';
        $supportBytes = $files['support.zip'] ?? '';
        unset($files);
        Aut017Archive::match($requestBytes, $entry['request']);
        Aut017Archive::match($supportBytes, $queue['support']);
        $requestFile = self::nested($requestBytes, ['request.json'], 8 * $mib);
        $groupContract = $entry['quality_rule'] === Aut017Groups::RULE;
        $request = Aut017Archive::document(
            $requestFile['request.json'] ?? '',
            'request',
            version: $groupContract ? 3 : 1,
        );
        QueueDocument::check(
            ImportPackage::digest(array_intersect_key($request, $binding))
                === ImportPackage::digest(array_intersect_key($binding, $request))
            && ImportPackage::digest($request['support']) === ImportPackage::digest($queue['support']),
            'aut017_issue_mismatch',
        );

        return [$request, $supportBytes, [
            'queue_version' => $queueFile['version'],
            'queue_base_version' => $baseVersion,
            'earlier' => array_column(array_slice($queue['requests'], 0, $entry['order'] - 1), 'request_uuid'),
        ]];
    }

    /**
     * The first request of each publication retains the pre-upload Drive record.
     *
     * @param array<string,mixed> $queue Retained queue.
     * @param array<string,mixed> $queueFile Confirmed Drive record.
     * @param array<string,mixed> $conditions Issue record for the UUID being received.
     */
    private static function queueBaseVersion(
        Connection $db,
        array $queue,
        array $queueFile,
        array $conditions,
    ): ?string {
        $row = $db->execute(
            'SELECT issued_conditions FROM aut_jobs WHERE request_uuid=? AND scheduled_on=?',
            [$queue['requests'][0]['request_uuid'], $queue['production_date']],
        )->fetch('assoc');
        if ($row === false) {
            return null;
        }
        $leader = Aut017Jobs::conditions($row);
        $publication = $leader['publication'] ?? [];
        $original = $publication['queue_original'] ?? [];
        $base = $publication['queue_base'] ?? [];
        $version = $base['version'] ?? null;
        if (
            ($leader['format'] ?? null) !== Aut017Package::DAY
            || ($leader['environment'] ?? null) !== $queue['environment']
            || ($leader['day_sha256'] ?? null) !== $queue['day_zip']['sha256']
            || Aut017Jobs::publicationSequence($leader) !== Aut017Jobs::publicationSequence($conditions)
            || ($leader['publication_kind'] ?? Aut017Jobs::NIGHTLY)
                !== ($conditions['publication_kind'] ?? Aut017Jobs::NIGHTLY)
            || ($original['size'] ?? null) !== $queueFile['size']
            || ($original['sha256Checksum'] ?? null) !== $queueFile['sha256Checksum']
            || ($base['id'] ?? null) !== $queueFile['id'] || ($base['mimeType'] ?? null) !== $queueFile['mimeType']
            || !is_string($version) || preg_match('/\A[1-9][0-9]{0,19}\z/', $version) !== 1
            || !QueuePublication::newer($queueFile['version'], $version)
        ) {
            return null;
        }

        return $version;
    }

    /**
     * @param list<string> $names
     * @return array<string,string>
     */
    private static function nested(string $bytes, array $names, int $limit): array
    {
        $file = tmpfile();
        QueueDocument::check(is_resource($file), 'local_io');
        try {
            QueueDocument::check(fwrite($file, $bytes) === strlen($bytes) && fflush($file), 'local_io');
            $path = stream_get_meta_data($file)['uri'] ?? null;
            QueueDocument::check(is_string($path), 'local_io');

            return Aut017Archive::members(
                $path,
                $limit,
                count($names),
                static fn(string $name): int => in_array($name, $names, true) ? $limit : 0,
            );
        } finally {
            fclose($file);
        }
    }
}
