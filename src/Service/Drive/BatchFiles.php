<?php
declare(strict_types=1);

namespace App\Service\Drive;

use App\Service\Content\AutRegistrationResults;
use App\Service\Content\ImportPackage;
use App\Service\Content\QuestionContent;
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
     * Keep every final original, including mappings of already registered work. Never infer an empty
     * comparison set from a missing archive. Ignore only unissued inputs and the current competing run.
     *
     * @return array<string,mixed>
     */
    public function projection(BatchQueue $queue, Connection $db): array
    {
        $rows = $mapped = [];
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
                        $identity = [
                            'environment' => $request['environment'], 'request_id' => $id, 'run_id' => $run,
                            'attempt_id' => $entry['attempt_id'] ?? null, 'production_id' => $key,
                            'revision' => $target['production_revision'], 'sha256' => $target['content_hash'],
                            'state' => isset($registered[$key])
                                ? 'REGISTERED'
                                : ($state === 'PASS' ? 'PENDING' : $state),
                            'learning_goal' => $request['plan'][$key]['learning_goal'],
                            'original' => ['id' => $file['id'], 'version' => $file['version'],
                                'sha256' => $file['sha256Checksum'], 'object' => $ref['sha256']],
                        ];
                        if (isset($registered[$key])) {
                            QueueDocument::check($state === 'PASS', 'comparison_hash');
                            $mapped[] = $identity + $registered[$key];
                            unset($registered[$key]);
                        } else {
                            $fields = ['body', 'choices', 'knowledge', 'explanation', 'sources'];
                            $rows[] = $identity + array_intersect_key($question, array_flip($fields));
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
            'registered_originals' => $mapped, 'mapped_count' => count($mapped)];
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
