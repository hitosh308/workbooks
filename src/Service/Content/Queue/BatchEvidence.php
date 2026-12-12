<?php
declare(strict_types=1);

namespace App\Service\Content\Queue;

use App\Service\Content\AutContentPackage;
use App\Service\Content\AutEvidenceVerification;
use App\Service\Content\AutQualityRule;
use App\Service\Content\AutRegistrationRequest;
use App\Service\Content\ImportPackage;
use App\Service\Content\PreregistrationReview;
use App\Service\Content\QuestionContent;
use App\Service\Drive\DriveClient;
use DateTimeImmutable;

/** Only a fully checked submission can create the receipt passed into AUT-005. */
final readonly class BatchEvidence
{
    /**
     * @param array<string,mixed> $submission
     * @param array<string,mixed> $report
     * @param list<string> $issueIds
     */
    private function __construct(
        public array $submission,
        public array $report,
        public array $issueIds,
        public ?string $supportVersion,
    ) {
    }

    /** Bind the later transaction to the selected bytes. */
    public function matches(AutRegistrationRequest $request, AutContentPackage $package): bool
    {
        return $package->manifest['rule_version'] === AutQualityRule::BATCH
            && $this->submission['completion']['id'] === $request->driveFileId
            && $this->submission['completion']['sha256'] === $package->zipSha256
            && $this->submission['package_id'] === $package->manifest['package_id'];
    }

    /**
     * @param array<string,mixed> $request Trusted fixed request.
     * @param array{authoring:array<string,mixed>,coverage:array<string,mixed>,projection:array<string,mixed>} $support Verified server-side support contents.
     * @param array<string,mixed> $official Approved comparison population.
     */
    public static function verify(
        QueueEvidenceArchive $zip,
        array $request,
        array $support,
        array $official,
        ?AutContentPackage $package,
    ): self {
        $submission = QueueDocument::decode($zip->member('submission.json', 16384));
        $report = QueueDocument::decode($zip->member('result.json', 262144));
        $index = QueueDocument::decode($zip->member('external-evidence.json', 4194304));
        $dispositions = QueueDocument::decode($zip->member('dispositions.json', 4194304));
        $binding = array_intersect_key($request, array_flip(AutContentPackage::identityKeys(AutQualityRule::BATCH)));
        $binding += ['attempt_id' => $submission['attempt_id'], 'package_id' => $submission['package_id']];
        $slots = $submission['slots'];
        $fixedAt = AutContentPackage::instant($submission['fixed_at']);
        QueueDocument::check($request['format'] === 'aut-production-request-2'
            && $request['rule_version'] === AutQualityRule::BATCH
            && $request['evidence_policy']['method'] === QueueProfile::WORK_PROCESS
            && $request['official_sha256'] === ImportPackage::digest($official)
            && $request['request_sha256'] === ImportPackage::digest(array_diff_key($request, ['request_sha256' => 1]))
            && $submission['format'] === 'aut-drive-submission-2'
            && count($submission) === count($binding) + 4
            && self::same(array_intersect_key($submission, $binding), $binding)
            && preg_match(
                '/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/',
                $binding['package_id'],
            )
            && $fixedAt <= new DateTimeImmutable() && $fixedAt >= AutContentPackage::instant($request['prepared_at'])
            && $index['format'] === 'aut-external-evidence-2' && $index['method'] === QueueProfile::WORK_PROCESS
            && self::same($index['binding'], $binding) && $dispositions['format'] === 'aut-dispositions-2'
            && count($slots) === 50 && !array_diff_key($request['plan'], $slots)
            && self::same($dispositions['slots'], $slots), 'batch_binding');
        $counts = array_count_values($slots);
        $totals = ['requested' => 50, 'produced' => 50 - ($counts['UNPRODUCED'] ?? 0),
            'passed' => $counts['PASS'] ?? 0, 'held' => $counts['HELD'] ?? 0, 'failed' => $counts['FAIL'] ?? 0];
        QueueDocument::check($totals['produced'] === $totals['passed'] + $totals['held'] + $totals['failed']
            && ($package === null) === ($totals['passed'] === 0)
            && ($submission['completion'] === null) === ($package === null)
            && $report['zip_sha256'] === $package?->zipSha256
            && count($index['items']) === $totals['produced']
            && count($index['final_records']) === $totals['produced'], 'batch_counts');
        $items = $reviews = $questions = $inclusions = [];
        $observation = $index['observation'];
        $issued = $request['support'];
        $version = null;
        foreach (['version', 'after_version'] as $key) {
            $value = $observation[$key] ?? null;
            if ($value !== null) {
                QueueDocument::check(DriveClient::matches(
                    ['version' => $version ?? $issued['drive_version'], 'id' => $issued['drive_file_id']],
                    ['version' => $value, 'id' => $observation['file_id']],
                ), 'batch_support');
                $version = $value;
            }
        }
        $started = AutContentPackage::instant($observation['started_at']);
        $downloaded = AutContentPackage::instant($observation['downloaded_at']);
        QueueDocument::check($observation['generation'] === $request['generation']
            && AutContentPackage::instant($request['prepared_at']) <= $started && $started <= $downloaded
            && $downloaded <= AutContentPackage::instant($index['support']['verified_at'])
            && $issued['drive_file_id'] === $observation['file_id']
            && $issued['drive_parent_id'] === $observation['parent_id']
            && ($observation['worker'] ?? null) === $request['created_by']
            && ($observation['zip_size'] ?? null) === $issued['zip_size']
            && ($observation['zip_sha256'] ?? null) === $issued['zip_sha256']
            && $issued['manifest']['files']['comparison-content.json']['sha256']
                === $index['support']['projection_sha256']
            && $issued['manifest']['snapshot_id'] === $index['support']['snapshot_id'], 'batch_support');
        if ($package !== null) {
            QueueDocument::check(self::same($package->manifest['counts'], $totals)
                && self::same(array_intersect_key($package->manifest, $binding), $binding)
                && $package->zipSha256 === $submission['completion']['sha256']
                && $package->zipSize === $submission['completion']['size']
                && self::same($package->manifest['support'], $index['support'])
                && AutContentPackage::instant($package->manifest['created_at']) <= $fixedAt, 'batch_support');
            foreach ($package->reviews['reviews'] as $review) {
                $reviews[$review['target']['production_id']] = $review;
            }
            foreach ($package->evidence['items'] as $item) {
                $items[$item['target']['production_id']] = $item;
            }
            foreach ($package->content->data['questions'] as $question) {
                $questions[$question['local_id'] ?? $question['code']] = $question;
            }
            $inclusions = array_column($package->content->data['exam_questions'], null, 'question');
        }

        $finals = $defects = $contexts = $authors = $timeline = $bundles = [];
        foreach ($slots as $id => $decision) {
            QueueDocument::check(isset($reviews[$id]) === ($decision === 'PASS'), 'batch_selection');
            if ($decision === 'UNPRODUCED') {
                continue;
            }
            $revisions = $index['items'][$id];
            QueueDocument::check(array_is_list($revisions)
                && in_array(count($revisions), [1, 2], true), 'batch_revision');
            $entry = null;
            $history = [];
            foreach ($revisions as $n => $refs) {
                $fixed = $zip->original($refs['fixed']);
                $target = $fixed['target'];
                $authors[strtolower($fixed['history']['author_context_id'])] = true;
                QueueDocument::check($target['production_id'] === $id && $target['production_revision'] === $n + 1
                    && QuestionContent::registrationDigest($fixed['question']) === $target['content_hash']
                    && (!$n || (isset($history[0]) && $history[0]['decision'] !== 'PASS'
                        && $history[0]['content_hash'] !== $target['content_hash']
                        && AutContentPackage::instant($history[0]['reviewed_at'])
                            < AutContentPackage::instant($fixed['history']['fixed_at']))), 'batch_target');
                $group = 'delivery-' . ($n + 1) . '-' . intdiv((int)substr($id, 1) - 1, 10);
                $blind = $fixed['blind'];
                QueueDocument::check(
                    count($blind) === 5 && count($blind['choices']) === 4
                    && $blind['body'] === $fixed['question']['body']
                    && $blind['question_type'] === 'SINGLE'
                    && in_array($blind['required_selection_count'], [null, 1], true)
                    && array_column($blind['choices'], 'body') === array_column($fixed['question']['choices'], 'body')
                    && !array_filter($blind['choices'], static fn($c) => count($c) !== 2 || !isset($c['id'])),
                    'batch_process',
                );
                $bundles[$group][$id] = $blind;
                if (!isset($refs['review'])) {
                    QueueDocument::check($decision === 'HELD' && $n + 1 === count($revisions), 'batch_missing_review');
                    if (isset($refs['answer']) || isset($refs['disclosure'])) {
                        $answer = $zip->original($refs['answer']);
                        $release = $zip->original($refs['disclosure']);
                        $delivery = $zip->original($index['deliveries'][$group]);
                        $response = $zip->original($answer['originals']['response']);
                        $answers = array_column($delivery['responses'], null, 'question_id');
                        QueueDocument::check(self::same($answers[$blind['question_id']] ?? null, $response)
                            && self::same($zip->original($answer['originals']['distribution']), $blind)
                            && $delivery['work_launch']['inherited_context'] === 'NONE'
                            && $response['ids'] === $answer['fixed_answer']['ids'], 'batch_missing_review');
                        $timeline[$group]['answers'][] = AutContentPackage::instant($answer['history']['answered_at']);
                        $timeline[$group]['releases'][] = AutContentPackage::instant($release['disclosed_at']);
                    }
                    continue;
                }
                $entry = $zip->original($refs['review']);
                $h = $entry['history'];
                $review = $entry['review'];
                $delivery = $zip->original($index['deliveries'][$group]);
                $context = strtolower($h['reviewer_context_id']);
                QueueDocument::check(($contexts[$context] ?? $group) === $group, 'batch_independence');
                $contexts[$context] = $group;
                self::process($zip, $refs, $delivery, $fixed, $entry);
                $timeline[$group]['answers'][] = AutContentPackage::instant($h['answered_at']);
                $timeline[$group]['releases'][] = AutContentPackage::instant($h['disclosed_at']);
                foreach ($review['major_defects'] as $issue) {
                    QueueDocument::check(in_array($issue['scope'], ['ITEM', 'BATCH'], true)
                        && QueueDocument::code($issue['id'])
                        && trim($issue['reason']) !== '' && in_array($issue['stage'], ['AUTHOR', 'A', 'B'], true)
                        && AutContentPackage::instant($issue['at']) <= AutContentPackage::instant($h['reviewed_at'])
                        && $review['decision'] !== 'PASS', 'batch_major');
                    $original = $defects[$issue['id']] ?? null;
                    QueueDocument::check(count($issue) === 5 && (!$original || ($original['production_id'] === $id
                        && $original['scope'] === $issue['scope'])), 'batch_major');
                    $defects[$issue['id']] ??= $issue + ['production_id' => $id, 'revision' => $n + 1];
                }
                if ($n + 1 < count($revisions)) {
                    $h['archive'] = array_intersect_key($refs['review'], ['sha256' => 1, 'reference' => 1]);
                }
                $history[] = $h;
            }
            QueueDocument::check(self::same($refs['fixed'], $index['final_records'][$id]), 'batch_original');
            $finals[$id] = $fixed;
            if ($decision !== 'PASS') {
                continue;
            }
            QueueDocument::check($entry !== null, 'batch_missing_review');
            $item = $items[$id];
            $import = $target['import_id'];
            QueueDocument::check(self::same($reviews[$id], $entry['review']) && self::same($item['history'], $history)
                && self::same($questions[$import], $fixed['question'])
                && self::same($inclusions[$import], $fixed['inclusion'])
                && self::same($item['blind'], $fixed['blind'])
                && self::same($item['neutral_mapping'], $fixed['neutral_mapping'])
                && $item['comparison_sha256'] === $index['comparison']['sha256']
                && self::same(
                    array_intersect_key($item, array_flip(['sources', 'authorship_rights', 'rights_checked_at'])),
                    $entry['b']['output']['rights'],
                ), 'batch_original');
            AutEvidenceVerification::masters(
                $item,
                $questions[$import],
                $inclusions[$import],
                $request['plan'][$id],
                $support,
            );
        }
        foreach ($index['deliveries'] as $group => $reference) {
            $delivery = $zip->original($reference);
            $bundle = $bundles[$group] ?? [];
            ksort($bundle);
            $keys = array_column($bundle, 'question_id');
            $answers = array_column($delivery['responses'], 'question_id');
            QueueDocument::check($bundle && self::same(array_values($bundle), $delivery['distribution'])
                && count(array_unique($keys)) === count($bundle)
                && count(array_unique($answers)) === count($delivery['responses'])
                && !array_diff($answers, $keys), 'batch_process');
        }
        foreach ($timeline as $times) {
            QueueDocument::check(max($times['answers']) < min($times['releases']), 'batch_disclosure');
        }
        $common = false;
        foreach ($defects as $id => $issue) {
            $defects[$id]['disposition'] = $slots[$issue['production_id']];
            if ($issue['scope'] === 'BATCH') {
                $common = true;
                $affected = array_keys($finals);
                sort($affected, SORT_STRING);
                $defects[$id]['affected'] = $affected;
            }
        }
        QueueDocument::check($report['batch_hold'] === $common && (!$common || $package === null), 'batch_major');
        $quality = ['detected_major_defects' => count($defects), 'residual_major_defects' => [
            'passed' => $package === null ? null : 0, 'registration' => null, 'publication' => null,
        ]];
        QueueDocument::check(!array_intersect_key($contexts, $authors)
            && self::same($dispositions['defects'], $defects)
            && ($package === null || self::same($package->evidence['quality_summary'], $quality))
            && self::same($report['quality_summary'], $quality), 'batch_quality');
        BatchComparison::verify(
            $support,
            $official,
            $finals,
            $request['plan'],
            $zip->original($index['comparison']),
            $reviews,
        );

        foreach ($slots as $id => $decision) {
            $reason = $dispositions['reasons'][$id] ?? null;
            QueueDocument::check(
                $decision === 'PASS' || (is_string($reason) && trim($reason) !== ''),
                $common ? 'batch_major' : 'batch_reason',
            );
        }
        // A bad summary is local to an attempt only after originals, independence and quality are verified.
        QueueDocument::check(
            self::same($report['counts'] ?? null, $totals)
            && ($report['unproduced'] ?? null) === 50 - $totals['produced'],
            $common ? 'batch_major' : 'attempt_counts',
        );

        return new self($submission, $report, array_keys($defects), $version);
    }

    /**
     * @param array<string,mixed> $refs
     * @param array<string,mixed> $delivery
     * @param array<string,mixed> $fixed
     * @param array<string,mixed> $entry
     */
    private static function process(
        QueueEvidenceArchive $zip,
        array $refs,
        array $delivery,
        array $fixed,
        array $entry,
    ): void {
        $a = $zip->original($refs['answer']);
        $sent = $zip->original($refs['disclosure']);
        $b = $entry['b'];
        $output = $b['output'];
        $review = $entry['review'];
        $h = $entry['history'];
        $launch = $delivery['work_launch'];
        $context = $h['reviewer_context_id'];
        $blind = $fixed['blind'];
        $key = $blind['question_id'];
        $response = $zip->original($a['originals']['response']);
        $answer = AutContentPackage::instant($h['answered_at']);
        $release = AutContentPackage::instant($h['disclosed_at']);
        $actual = AutContentPackage::instant($b['sent_at']);
        $received = AutContentPackage::instant($h['received_at']);
        QueueDocument::check(
            $context === $launch['reviewer_context_id'] && $launch['inherited_context'] === 'NONE'
            && $context === $b['reviewer_context_id'] && $context === $delivery['reviewer']['context_id']
            && strcasecmp($h['author_id'], $h['reviewer_id']) !== 0
            && self::same($fixed['input']['author'], $review['author'])
            && self::same($delivery['reviewer'], $review['reviewer'])
            && $delivery['distributed_at'] === $h['distributed_at'] && $delivery['received_at'] === $h['received_at']
            && AutContentPackage::instant($launch['launched_at']) <= AutContentPackage::instant($h['distributed_at'])
            && AutContentPackage::instant($h['fixed_at']) <= AutContentPackage::instant($h['distributed_at'])
            && AutContentPackage::instant($h['distributed_at']) <= $received && $received <= $answer
            && $answer < $release && $release <= $actual && $actual <= AutContentPackage::instant($b['received_at'])
            && $b['received_at'] === $h['reviewed_at'] && $h['decision'] === $review['decision']
            && self::same($zip->original($a['originals']['distribution']), $blind)
            && self::same(array_column($delivery['distribution'], null, 'question_id')[$key], $blind)
            && self::same(array_column($delivery['responses'], null, 'question_id')[$key], $response)
            && $response['ids'] === $review['independent_answer_ids'] && $response['question_id'] === $key
            && ($review['decision'] !== 'PASS' || trim($response['concerns'] ?? '') === '')
            && self::same($sent, $b['sent']) && ImportPackage::digest($sent) === $h['disclosure_sha256']
            && PreregistrationReview::disclosureDigest($review, $fixed, $fixed['question']) === $h['disclosure_sha256']
            && PreregistrationReview::answerDigest($review, $a, $h) === $h['answer_sha256']
            && self::same($a['history'], array_intersect_key($h, $a['history']))
            && self::same($fixed['history'], array_intersect_key($h, $fixed['history']))
            && self::same($a['neutral_mapping'], $fixed['neutral_mapping'])
            && self::same($a['review'], array_intersect_key($review, array_flip([
                'target', 'independent_answer_ids', 'answered_at', 'author', 'reviewer', 'answer_sha256',
            ])))
            && self::same($a['observation'], [
                'reviewer' => $delivery['reviewer'], 'work_launch' => $launch,
                'distributed_at' => $delivery['distributed_at'], 'received_at' => $delivery['received_at'],
                'question_id' => $key, 'ids' => $response['ids'], 'distributed_sha256' => ImportPackage::digest($blind),
            ] + $a['originals'])
            && self::same($review['target'], $fixed['target']) && ImportPackage::digest($review) === $h['review_sha256']
            && self::same(array_diff_key($output, ['rights' => 1]), array_intersect_key($review, array_flip([
                'checks', 'recommendations', 'major_defects', 'suitability_evidence',
            ]))),
            'batch_process',
        );
    }

    /** Compare normalized JSON structures including lists, independently of object key order. */
    private static function same(mixed $a, mixed $b): bool
    {
        return ImportPackage::digest($a) === ImportPackage::digest($b);
    }
}
