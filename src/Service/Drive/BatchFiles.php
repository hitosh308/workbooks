<?php
declare(strict_types=1);

namespace App\Service\Drive;

use App\Service\Admin\AdminDenied;
use App\Service\Content\AutContentArchive;
use App\Service\Content\AutContentPackage;
use App\Service\Content\AutQualityRule;
use App\Service\Content\AutRegistrationResults;
use App\Service\Content\ImportPackage;
use App\Service\Content\QuestionContent;
use App\Service\Content\Queue\BatchEvidence;
use App\Service\Content\Queue\BatchQueue;
use App\Service\Content\Queue\QueueDocument;
use App\Service\Content\Queue\QueueEvidenceArchive;
use Cake\Database\Connection;
use Psr\Http\Message\StreamInterface;
use ZipArchive;

/** Server-side private originals and the cutoff shared by all 50 slots. */
final readonly class BatchFiles
{
    /** Bind the private store to the environment-specific Drive client. */
    public function __construct(private string $work, private DriveClient $drive, private int $limit)
    {
    }

    /**
     * @param array{id:string,mimeType:string,size:int,sha256Checksum:string,version:string} $file
     */
    public function preserve(array $file, string $run, string $role, bool $refresh = true): string
    {
        $name = 'batch-' . $file['sha256Checksum'] . '.zip';
        $path = $this->work . '/in-' . $name;
        if ($refresh || !DriveSettings::exists($path)) {
            $this->drive->inspectQueueArtifact($file, $run, $role, function (StreamInterface $body) use ($name): void {
                $stream = $body->detach();
                QueueDocument::check(is_resource($stream), 'local_io');
                try {
                    (new DriveFiles($this->work))->publish($name, $stream);
                } finally {
                    fclose($stream);
                }
            });
        }
        QueueDocument::check(hash_file('sha256', $path) === $file['sha256Checksum']
            && filesize($path) === $file['size'], 'evidence_hash');

        return $path;
    }

    /**
     * @param array<string,array<string,mixed>>|null $history
     * @return array<string,mixed>
     */
    public function inventory(string $run, ?array $history = null): array
    {
        $observed = [];
        foreach (['completion', 'evidence'] as $role) {
            $known = $role === 'evidence' ? $history : null;
            foreach ($known ?? $this->drive->listQueueArtifacts($run, 'batch-' . $role) as $file) {
                QueueDocument::check(isset($file['attempt']), 'queue_submission');
                $observed[$file['attempt']][$role][$file['id']] = $file;
            }
        }

        return $observed;
    }

    /**
     * Inspect attempts in observation order. Never replace a previously selected submission.
     *
     * @param array<string,mixed> $entry
     * @param array{authoring:array<string,mixed>,coverage:array<string,mixed>,projection:array<string,mixed>} $support
     * @param array<string,mixed> $official
     * @return array{\App\Service\Content\Queue\BatchEvidence,array<string,mixed>,array<string,mixed>|null,string}|null
     */
    public function select(array &$entry, array $support, array $official): ?array
    {
        $request = $entry['request'];
        $run = $request['run_id'];
        foreach ($entry['attempts'] as $attempt => $files) {
            if (isset($entry['attempt_id']) && $attempt !== $entry['attempt_id']) {
                continue;
            }
            $available = QueueSubmissions::select(array_values($files['completion'] ?? []));
            if ($available !== null) {
                $this->preserve($available, $run, 'batch-completion', false);
            }
            $evidence = QueueSubmissions::select(
                array_values($files['evidence'] ?? []),
                $entry['evidence']['id'] ?? null,
            );
            if ($evidence === null) {
                QueueDocument::check(!isset($entry['attempt_id']), 'queue_artifact_changed');
                $entry['attempts'][$attempt]['error'] = 'evidence_pending';
                continue;
            }
            $path = $this->preserve($evidence, $run, 'batch-evidence', false);
            $zip = null;
            try {
                $zip = new QueueEvidenceArchive($path, $this->limit);
                $submission = QueueDocument::decode($zip->member('submission.json', 16384));
                QueueDocument::check(($submission['format'] ?? null) === 'aut-drive-submission-2'
                    && ($submission['attempt_id'] ?? null) === $attempt
                    && ($submission['request_sha256'] ?? null) === $request['request_sha256']
                    && ($submission['run_id'] ?? null) === $run
                    && ($submission['generation'] ?? null) === $request['generation']
                    && ($submission['request_id'] ?? null) === $request['request_id']
                    && is_array($submission['slots'] ?? null) && count($submission['slots']) === 50
                    && array_key_exists('completion', $submission)
                    && ($submission['completion'] === null
                        || (is_string($submission['completion']['id'] ?? null)
                            && DriveSettings::validId($submission['completion']['id'])
                            && QueueDocument::digest($submission['completion']['sha256'] ?? null)
                            && is_int($submission['completion']['size'] ?? null))), 'queue_submission');
            } catch (DriveFailure $failure) {
                $zip?->close();
                if (isset($entry['attempt_id'])) {
                    throw $failure;
                }
                $entry['attempts'][$attempt]['error'] = $failure->category;
                continue;
            }
            try {
                $completion = null;
                $package = null;
                if ($submission['completion'] !== null) {
                    $completion = QueueSubmissions::select(
                        array_values($files['completion'] ?? []),
                        $submission['completion']['id'],
                    );
                    if (!$completion) {
                        QueueDocument::check(!isset($entry['attempt_id']), 'queue_artifact_changed');
                        $entry['attempts'][$attempt]['error'] = 'completion_pending';
                        continue;
                    }
                    QueueDocument::check($completion['size'] === $submission['completion']['size']
                        && $completion['sha256Checksum'] === $submission['completion']['sha256'], 'evidence_hash');
                    $path = $this->preserve($completion, $run, 'batch-completion', false);
                    $package = self::completion($path, $request);
                }
                $proof = BatchEvidence::verify($zip, $request, $support, $official, $package);
                QueueDocument::check(
                    $completion !== null || empty($files['completion']),
                    $proof->report['batch_hold'] ? 'batch_major' : 'batch_completion',
                );
                QueueDocument::check(is_string($evidence['submitted_at'] ?? null), 'queue_submission');
                AutContentPackage::instant($evidence['submitted_at']);
            } catch (DriveFailure $error) {
                if (
                    isset($entry['attempt_id']) || !in_array($error->category, [
                    'attempt_counts', 'batch_completion', 'attempt_format', 'batch_reason',
                    ], true)
                ) {
                    throw $error;
                }
                $entry['attempts'][$attempt]['error'] = $error->category;
                continue;
            } finally {
                $zip->close();
            }
            unset($entry['attempts'][$attempt]['error']);

            return [$proof, $evidence, $completion, $path];
        }

        QueueDocument::check(!isset($entry['attempt_id']), 'queue_selection');

        return null;
    }

    /** @param array<string,mixed> $request */
    private static function completion(string $path, array $request): AutContentPackage
    {
        try {
            return AutContentPackage::verify(
                $path,
                $request['environment'],
                $request['certification'],
                $request['exam'],
                $request['support']['manifest'],
                rule: AutQualityRule::BATCH,
            );
        } catch (AdminDenied $failure) {
            // Only a malformed outer container or manifest is a format error. Never downgrade a
            // failed member hash, internal binding, quality check or independence check.
            try {
                $archive = AutContentArchive::read($path);
                AutContentArchive::document($archive['files']['manifest.json'], 'aut-content-2');
            } catch (AdminDenied $format) {
                if (in_array($format->getCode(), [413, 422], true)) {
                    throw new DriveFailure('attempt_format');
                }
            }
            throw $failure;
        }
    }

    /**
     * @param array<string,mixed> $entry
     * @param array<string,mixed> $target
     * @param array<string,mixed> $file
     * @return array<string,mixed>
     */
    private static function identity(array $entry, array $target, array $file, string $hash, string $state): array
    {
        $request = $entry['request'];
        $key = $target['production_id'];
        QueueDocument::check(isset($request['plan'][$key]), 'comparison_hash');

        return [
            'environment' => $request['environment'], 'request_id' => $request['request_id'],
            'run_id' => $request['run_id'], 'attempt_id' => $entry['attempt_id'] ?? null, 'production_id' => $key,
            'revision' => $target['production_revision'], 'sha256' => $target['content_hash'],
            'state' => $state === 'PASS' ? 'PENDING' : $state,
            'learning_goal' => $request['plan'][$key]['learning_goal'],
            'original' => ['id' => $file['id'], 'version' => $file['version'],
                'sha256' => $file['sha256Checksum'], 'object' => $hash],
        ];
    }

    /**
     * @param array<string,mixed> $question
     * @return array<string,mixed>
     */
    private static function fields(array $question): array
    {
        return array_intersect_key($question, array_flip(['body', 'choices', 'knowledge', 'explanation', 'sources']));
    }

    /**
     * Recover comparison material only. Never infer a review, registration or disposition from one ZIP.
     *
     * @param array<string,mixed> $entry
     * @param array<string,array<string,mixed>>|null $history
     * @return array{scope:list<array<string,mixed>>,rows:list<array<string,mixed>>}
     */
    public function partial(array &$entry, ?array $history = null): array
    {
        $request = $entry['request'];
        $run = $request['run_id'];
        $rows = $scope = [];
        QueueDocument::check(empty($entry['counts']['produced']) && !isset($entry['attempt_id'])
            && !isset($entry['result']) && !$entry['db_resolution_required'], 'comparison_missing');
        $previous = $entry['attempts'];
        BatchCommands::observe($entry, $this->inventory($run, $history));
        foreach ($entry['attempts'] as $attempt => $files) {
            $completion = QueueSubmissions::select(array_values($files['completion'] ?? []));
            $evidence = QueueSubmissions::select(array_values($files['evidence'] ?? []));
            QueueDocument::check(($completion === null) !== ($evidence === null), 'comparison_missing');
            $role = $completion ? 'completion' : 'evidence';
            $originals = $files[$role];
            ksort($originals, SORT_STRING);
            $file = $completion ?? $evidence ?? throw new DriveFailure('comparison_missing');
            $approved = $entry['partial']['scope'][count($scope)]['originals'] ?? [];
            if (isset($entry['partial']['approved_at'])) {
                // A newer version of the same bytes must not change the owner's frozen comparison scope.
                QueueDocument::check(array_keys($approved) === array_keys($originals), 'comparison_changed');
                foreach ($originals as $key => $current) {
                    QueueDocument::check(DriveClient::matches($approved[$key], $current), 'comparison_changed');
                    if ($current['version'] !== $previous[$attempt][$role][$key]['version']) {
                        $this->preserve($current, $run, 'batch-' . $role);
                    }
                }
                $originals = $approved;
                $file = $originals[$file['id']];
            }
            $path = $this->preserve($file, $run, 'batch-' . $role, false);
            $records = [];
            if ($completion) {
                $package = self::completion($path, $request);
                $binding = $package->manifest;
                $questions = [];
                foreach ($package->content->data['questions'] as $question) {
                    $questions[$question['local_id'] ?? $question['code']] = $question;
                }
                foreach ($package->reviews['reviews'] as $review) {
                    $target = $review['target'];
                    $records[$target['production_id']] = [$target, $questions[$target['import_id']],
                        $binding['files']['content.json']['sha256']];
                }
            } else {
                $zip = new QueueEvidenceArchive($path, $this->limit);
                try {
                    $submission = QueueDocument::decode($zip->member('submission.json', 16384));
                    $index = QueueDocument::decode($zip->member('external-evidence.json', 4194304));
                    $binding = $index['binding'];
                    $produced = array_filter($submission['slots'], static fn($s) => $s !== 'UNPRODUCED');
                    QueueDocument::check($submission['format'] === 'aut-drive-submission-2'
                        && $index['format'] === 'aut-external-evidence-2' && is_array($submission['completion'])
                        && ImportPackage::digest($binding)
                            === ImportPackage::digest(array_intersect_key($submission, $binding))
                        && count($submission['slots']) === 50 && !array_diff_key($request['plan'], $submission['slots'])
                        && count($index['items']) === count($produced)
                        && count($index['final_records']) === count($produced)
                        && !array_diff_key($produced, $index['final_records']), 'comparison_missing');
                    foreach ($index['final_records'] as $key => $ref) {
                        $revisions = $index['items'][$key] ?? [];
                        QueueDocument::check(array_is_list($revisions) && in_array(count($revisions), [1, 2], true)
                            && ImportPackage::digest($revisions[array_key_last($revisions)]['fixed'])
                                === ImportPackage::digest($ref), 'comparison_hash');
                        $record = $zip->original($ref);
                        QueueDocument::check(
                            $record['target']['production_revision'] === count($revisions),
                            'comparison_hash',
                        );
                        $records[$key] = [$record['target'], $record['question'], $ref['sha256']];
                    }
                } finally {
                    $zip->close();
                }
            }
            $keys = AutContentPackage::identityKeys(AutQualityRule::BATCH);
            $expected = array_intersect_key($request, array_flip($keys));
            $expected['attempt_id'] = $attempt;
            QueueDocument::check($records && ImportPackage::digest(array_intersect_key($binding, $expected))
                === ImportPackage::digest($expected), 'comparison_hash');
            foreach ($records as $key => [$target, $question, $hash]) {
                QueueDocument::check($key === $target['production_id']
                    && QuestionContent::registrationDigest($question) === $target['content_hash'], 'comparison_hash');
                $rows[] = self::identity(['attempt_id' => $attempt] + $entry, $target, $file, $hash, 'HELD')
                    + self::fields($question);
            }
            $scope[] = ['request_id' => $request['request_id'], 'run_id' => $run, 'attempt_id' => $attempt,
                'missing' => $completion ? 'evidence' : 'completion', 'originals' => $originals,
                'recovered' => array_keys($records),
                'unconfirmed' => array_keys(array_diff_key($request['plan'], $records))];
        }

        return ['scope' => $scope, 'rows' => $rows];
    }

    /**
     * Keep every final original, including mappings of already registered work. Never infer an empty
     * comparison set from a missing archive. Ignore only unissued inputs and the current competing run.
     *
     * @return array<string,mixed>
     */
    public function projection(BatchQueue $queue, Connection $db): array
    {
        $rows = $mapped = $incomplete = [];
        $cutoff = BatchQueue::now();
        $history = [];
        $runs = [];
        foreach ($queue->state()['entries'] as $entry) {
            $runs[$entry['request']['run_id']] = true;
        }
        foreach ($this->drive->listQueueArtifacts('run', 'history') as $file) {
            QueueDocument::check(isset($file['run'], $runs[$file['run']]), 'comparison_unknown_run');
            $run = $file['run'];
            unset($file['run']);
            $history[$run][$file['id']] = $file;
        }
        foreach ([$queue->legacy()['entries'], $queue->state()['entries']] as $entries) {
            foreach ($entries as $id => $entry) {
                if ($entry['state'] === 'WAITING' || $id === $queue->state()['active']) {
                    continue;
                }
                $request = $entry['request'];
                $run = $request['run_id'];
                $batch = isset($entry['attempts']);
                $file = $entry['evidence'] ?? null;
                if ($batch && !$file && $entry['state'] === 'HELD') {
                    $partial = $this->partial($entry, $history[$run] ?? []);
                    if ($partial['scope'] || isset($entry['partial'])) {
                        QueueDocument::check(
                            isset($entry['partial']['approved_at'])
                            && $entry['partial']['sha256'] === ImportPackage::digest($partial['scope']),
                            'comparison_missing',
                        );
                        $queue->observePartial($id, $entry['attempts']);
                        array_push($rows, ...$partial['rows']);
                        array_push($incomplete, ...$partial['scope']);
                    }
                    continue;
                }
                if ($batch) {
                    $known = $entry['attempts'];
                    QueueDocument::check(!$file || isset($history[$run][$file['id']]), 'comparison_missing');
                    foreach ($history[$run] ?? [] as $current) {
                        QueueDocument::check(isset($current['attempt']), 'queue_submission');
                        $attempt = $current['attempt'];
                        $previous = $known[$attempt]['evidence'][$current['id']] ?? null;
                        if ($previous === null) {
                            $queue->duplicate($id, $current);
                        } else {
                            QueueDocument::check(DriveClient::matches($previous, $current), 'queue_artifact_changed');
                            if ($previous['version'] !== $current['version']) {
                                $queue->duplicate($id, $current);
                            }
                        }
                    }
                }
                if (!$file) {
                    QueueDocument::check(empty($entry['counts']['produced']) && empty($entry['received'])
                        && empty($entry['grant']) && empty($entry['attempts']), 'comparison_missing');
                    continue;
                }
                $verified = $entry['result'] ?? null;
                if ($verified !== null) {
                    $saved = AutRegistrationResults::byId($db, $verified['result_id']);
                    QueueDocument::check(
                        ImportPackage::digest($verified) === ImportPackage::digest($saved),
                        'queue_generation',
                    );
                }
                $registered = [];
                if (($verified['status'] ?? null) === 'REGISTERED') {
                    $links = $db->execute('SELECT a.production_id, q.code, v.version_no
                        FROM aut_preregistration_reviews a JOIN question_versions v ON v.id=a.question_version_id
                        JOIN questions q ON q.id=v.question_id WHERE a.result_id=?', [$verified['result_id']])
                        ->fetchAll('assoc');
                    $registered = array_column($links, null, 'production_id');
                    QueueDocument::check(
                        count($registered) === $verified['counts']['registered'],
                        'comparison_missing',
                    );
                }
                $path = $this->work . '/in-' . $run . '-evidence.zip';
                if ($batch || !DriveSettings::exists($path)) {
                    $path = $this->preserve($file, $run, $batch ? 'batch-evidence' : 'evidence', false);
                }
                QueueDocument::check(hash_file('sha256', $path) === $file['sha256Checksum'], 'comparison_hash');
                $zip = new QueueEvidenceArchive($path, $this->limit);
                try {
                    $member = $zip->has('queue-hold.json') ? 'queue-hold.json' : 'external-evidence.json';
                    $index = QueueDocument::decode($zip->member($member, 4194304));
                    $finals = $index['final_records'];
                    $report = QueueDocument::decode($zip->member('result.json', 262144));
                    QueueDocument::check(count($finals) === $report['counts']['produced']
                        && $report['counts']['produced'] === $entry['counts']['produced'], 'comparison_missing');
                    $slots = $index['decisions'] ?? [];
                    if ($zip->has('dispositions.json')) {
                        $doc = QueueDocument::decode($zip->member('dispositions.json', 4194304));
                        $slots = $doc['slots'] ?? [];
                        foreach ($doc['items'] ?? [] as $item) {
                            $slots[$item['target']['production_id']] = $item['decision'];
                        }
                    }
                    foreach ($finals as $key => $ref) {
                        $record = $zip->original($ref);
                        $target = $record['target'];
                        $question = $record['question'];
                        QueueDocument::check(
                            $target['production_id'] === $key && isset($request['plan'][$key])
                            && $target['content_hash'] === QuestionContent::registrationDigest($question),
                            'comparison_hash',
                        );
                        $state = $slots[$key] ?? ($member === 'queue-hold.json' ? 'HELD' : 'PASS');
                        $identity = self::identity($entry, $target, $file, $ref['sha256'], $state);
                        if (isset($registered[$key])) {
                            QueueDocument::check($state === 'PASS', 'comparison_hash');
                            $mapped[] = ['state' => 'REGISTERED'] + $identity + $registered[$key];
                            unset($registered[$key]);
                        } else {
                            $rows[] = $identity + self::fields($question);
                        }
                    }
                    QueueDocument::check(!$registered, 'comparison_missing');
                } finally {
                    $zip->close();
                }
            }
        }

        return ['format' => 'aut-comparison-2', 'cutoff' => $cutoff,
            'counts' => array_count_values(array_column($rows, 'state')), 'rows' => $rows,
            'incomplete' => $incomplete, 'registered_originals' => $mapped, 'mapped_count' => count($mapped)];
    }

    /**
     * @param array<string,mixed> $receipt
     * @return array{authoring:array<string,mixed>,coverage:array<string,mixed>,projection:array<string,mixed>}
     */
    public function support(array $receipt): array
    {
        $path = $this->work . '/support.zip';
        QueueDocument::check(SupportArchive::verify($path, 'staging', $this->limit) === $receipt['manifest']
            && hash_file('sha256', $path) === $receipt['zip_sha256']
            && $receipt['manifest']['format'] === SupportArchive::BATCH, 'support_integrity');
        $zip = new ZipArchive();
        QueueDocument::check($zip->open($path, ZipArchive::RDONLY) === true, 'support_integrity');
        try {
            return [
                'authoring' => json_decode(
                    (string)$zip->getFromName(SupportArchive::AUTHORING),
                    true,
                    64,
                    JSON_THROW_ON_ERROR,
                ),
                'coverage' => QueueDocument::decode((string)$zip->getFromName(SupportArchive::COVERAGE)),
                'projection' => QueueDocument::decode((string)$zip->getFromName(SupportArchive::COMPARISON)),
            ];
        } finally {
            $zip->close();
        }
    }
}
