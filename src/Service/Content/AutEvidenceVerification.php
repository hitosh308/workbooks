<?php
declare(strict_types=1);

namespace App\Service\Content;

use App\Service\Admin\AdminDenied;
use App\Service\Content\Queue\QueueProfile;
use App\Service\Drive\SupportArchive;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Normalizer;
use ZipArchive;

/** A receipt produced after the receiver checks the configured evidence and preserved bytes. */
final readonly class AutEvidenceVerification
{
    /**
     * @param array<string,mixed> $binding
     * @param array<string,mixed> $record
     */
    private function __construct(private array $binding, public array $record)
    {
    }

    /**
     * The adapter supplies authenticated intake metadata and the trusted server policy.
     * The index is untrusted. The reader resolves opaque references in the run's preserved store.
     *
     * @param array<string,mixed> $intake Trusted binding, support metadata and observations from AUT-008.
     * @param \Closure(string,string,string):array{bytes:string,origin:string} $read Preserved bytes and source.
     * @param array<string,string> $policy Server-approved evidence policy. Empty selects the legacy contract.
     */
    public static function verify(
        AutContentPackage $package,
        array $intake,
        string $indexBytes,
        Closure $read,
        array $policy = [],
    ): self {
        $manifest = $package->manifest;
        AutQualityRule::requireScope($manifest);
        self::require($manifest['rule_version'] === AutQualityRule::VERSION);
        $binding = array_intersect_key($manifest, array_flip(AutContentPackage::IDENTITY)) + [
            'requested' => $manifest['counts']['requested'],
            'snapshot_id' => $manifest['support']['snapshot_id'],
            'zip_sha256' => $package->zipSha256, 'zip_size' => $package->zipSize,
            'drive_file_id' => $intake['binding']['drive_file_id'] ?? null,
            'drive_version' => $intake['binding']['drive_version'] ?? null,
        ];
        $index = self::document($indexBytes);
        $method = $intake['method'] ?? null;
        $work = ($policy['method'] ?? null) === QueueProfile::WORK_PROCESS;
        $public = ($policy['official_mode'] ?? null) === QueueProfile::PUBLIC_REFERENCE;
        $submittedBinding = array_diff_key($binding, array_flip(['drive_file_id', 'drive_version']));
        self::require(
            ($index['format'] ?? null) === 'aut-external-evidence-1'
            && self::same($binding, $intake['binding'] ?? null)
            && self::same($submittedBinding, $index['binding'] ?? null)
            && self::opaque($binding['drive_file_id']) && self::opaque($binding['drive_version'])
            && ($intake['mime_type'] ?? null) === 'application/zip'
            && self::opaque($intake['parent_id'] ?? null)
            && self::same($policy, $index['evidence_policy'] ?? [])
            && ($policy === [] || (($policy['rule'] ?? null) === QueueProfile::EVIDENCE_RULE
                && ($policy['method'] ?? null) === $method
                && in_array(
                    $policy['official_mode'] ?? null,
                    [QueueProfile::RETAINED_ORIGINAL, QueueProfile::PUBLIC_REFERENCE],
                    true,
                )))
            && ($work ? $method === QueueProfile::WORK_PROCESS && !isset($intake['observer'])
                : in_array($method, ['PLATFORM', 'INDEPENDENT_WITNESS'], true)
                    && self::opaque($intake['observer'] ?? null)),
        );
        $support = self::support($package, $intake, $index, $read);
        $populations = ['registered' => $support['authoring']['questions']];
        foreach (['work_in_progress', 'official_examples'] as $name) {
            $records = $index['populations'][$name] ?? null;
            self::require(
                is_array($records) && $records !== [] && self::same($records, $intake['populations'][$name] ?? null),
            );
            foreach ($records as $reference => $record) {
                $population = self::document(self::original($record, $read));
                self::require(
                    $reference === $record['reference']
                    && ($population['certification'] ?? null) === $manifest['certification']
                    && ($population['exam'] ?? null) === $manifest['exam']
                    && self::documented($population['basis'] ?? null),
                );
                if ($public && $name === 'official_examples') {
                    self::require(($population['format'] ?? null) === 'aut-official-public-reference-1'
                        && ImportPackage::digest($population) === ($policy['official_index_sha256'] ?? null));
                    $populations[$name][$reference] = ['public' => $population, 'sha256' => $record['sha256']];
                } else {
                    self::require(($population['format'] ?? null) === 'aut-comparison-population-1'
                        && ($population['population'] ?? null) === $name
                        && is_array($population['rows'] ?? null) && array_is_list($population['rows']));
                    $populations[$name][$reference] = [
                        'rows' => $population['rows'], 'acquired_at' => $population['acquired_at'] ?? null,
                        'sha256' => $record['sha256'],
                    ];
                }
            }
        }
        $created = AutContentPackage::instant($manifest['created_at']);
        self::require(
            is_string($intake['zip_fixed_at'] ?? null)
            && $created <= AutContentPackage::instant($intake['zip_fixed_at'])
            && AutContentPackage::instant($intake['zip_fixed_at']) <= new DateTimeImmutable(),
        );
        $questions = [];
        foreach ($package->content->data['questions'] as $question) {
            $questions[$question['local_id'] ?? $question['code']] = $question;
        }
        $inclusions = array_column($package->content->data['exam_questions'], null, 'question');
        $plan = $intake['plan'] ?? [];
        $produced = $index['produced_ids'] ?? [];
        $observedProduced = $intake['produced_ids'] ?? [];
        self::require(is_array($plan) && is_array($produced) && is_array($observedProduced));
        sort($produced, SORT_STRING);
        sort($observedProduced, SORT_STRING);
        self::require(
            count($plan) === $manifest['counts']['requested']
            && count(array_unique($produced)) === $manifest['counts']['produced']
            && $produced === $observedProduced && !array_diff($produced, array_keys($plan)),
        );
        $finals = self::finalRecords($package, $index, $intake, $produced, $created, $read);
        foreach ($package->evidence['items'] as $item) {
            $target = $item['target'];
            $question = $questions[$target['import_id']];
            $inclusion = $inclusions[$target['import_id']];
            self::masters($item, $question, $inclusion, $plan[$target['production_id']] ?? [], $support);

            $id = $target['production_id'];
            $latest = $item['history'][count($item['history']) - 1];
            self::require(
                isset($finals[$id]) && self::same($target, $finals[$id]['target'])
                && self::same($question, $finals[$id]['question']) && self::same($inclusion, $finals[$id]['inclusion'])
                && $latest['fixed_at'] === $finals[$id]['fixed_at'],
            );
            $eventRecords = [];
            foreach ($item['history'] as $history) {
                $revision = $history['revision'];
                $entry = $index['items'][$id][$revision] ?? [];
                $eventRecord = $intake['items'][$id][$revision] ?? [];
                self::require(is_array($entry) && is_array($eventRecord));
                if ($work) {
                    $eventRecord = self::workProcess($manifest['run_id'], $id, $revision, $entry, $read);
                }
                self::revision($item, $history, $entry, $eventRecord, $read, $work);
                $eventRecords[$revision] = $eventRecord;
            }
            self::comparisons(
                $item,
                $question,
                $index,
                $populations,
                $eventRecords[$target['production_revision']],
                $finals,
                $created,
                $read,
                $work,
            );
        }

        return new self($binding, [
            'format' => 'aut-evidence-verification-1',
            'binding' => $binding,
            'index_sha256' => hash('sha256', $indexBytes),
            'verified_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z'),
            'method' => $method,
        ] + ($work ? [] : ['observer' => $intake['observer']])
            + ($policy === [] ? [] : ['evidence_policy' => $policy]));
    }

    /** Match the verification to this trusted queue entry and the exact package just read. */
    public function matches(AutRegistrationRequest $request, AutContentPackage $package): bool
    {
        $identity = array_intersect_key($package->manifest, array_flip(AutContentPackage::IDENTITY));

        return self::same($this->binding, $identity + [
            'requested' => $request->requested, 'snapshot_id' => $request->snapshotId,
            'zip_sha256' => $request->zipSha256, 'zip_size' => $package->zipSize,
            'drive_file_id' => $request->driveFileId, 'drive_version' => $request->driveVersion,
        ]);
    }

    /**
     * @param array<string,mixed> $intake
     * @param array<string,mixed> $index
     * @param \Closure(string,string,string):array{bytes:string,origin:string} $read
     * @return array{authoring:array<string,mixed>,coverage:array<string,mixed>}
     */
    private static function support(AutContentPackage $package, array $intake, array $index, Closure $read): array
    {
        $support = $intake['support'] ?? [];
        $proof = $package->evidence['support'];
        $identity = $proof['identity'];
        $original = $index['support'] ?? null;
        $receipt = $support['issuance'] ?? [];
        $generated = AutContentPackage::instant($identity['generated_at']);
        $verified = AutContentPackage::instant($identity['verified_at']);
        self::require(
            self::same($original, $support['original'] ?? null)
            && self::opaque($support['file_id'] ?? null)
            && self::opaque($support['parent_id'] ?? null)
            && ($support['mime_type'] ?? null) === 'application/zip'
            && self::opaque($receipt['drive_version'] ?? null)
            && ($support['before_version'] ?? null) === $receipt['drive_version']
            && ($support['after_version'] ?? null) === $receipt['drive_version']
            && ($support['verified_at'] ?? null) === $identity['verified_at']
            && ($support['use_started_at'] ?? null) === $identity['use_started_at']
            && is_string($support['downloaded_at'] ?? null)
            && $generated <= AutContentPackage::instant($support['downloaded_at'])
            && AutContentPackage::instant($support['downloaded_at']) <= $verified,
        );
        self::require(
            ($receipt['drive_file_id'] ?? null) === $support['file_id']
            && ($receipt['drive_parent_id'] ?? null) === $support['parent_id']
            && ($receipt['mime_type'] ?? null) === $support['mime_type']
            && ($receipt['zip_sha256'] ?? null) === $original['sha256']
            && ($receipt['zip_size'] ?? null) === $original['size']
            && is_array($receipt['manifest'] ?? null),
        );
        $tmp = tmpfile();
        self::require($tmp !== false);
        try {
            $bytes = self::original($original, $read);
            self::require(fwrite($tmp, $bytes) === strlen($bytes) && fflush($tmp));
            unset($bytes);
            $path = stream_get_meta_data($tmp)['uri'] ?? null;
            if (!is_string($path)) {
                throw new AdminDenied('支援原本の検証用ファイルを開けません。', 422);
            }
            $manifest = SupportArchive::verify($path, $proof['environment'], 100 * 1024 * 1024);
            self::require(self::same($manifest, $receipt['manifest']));
            AutContentPackage::validateSupport($package->manifest, $proof, $manifest);
            $zip = new ZipArchive();
            self::require($zip->open($path, ZipArchive::RDONLY) === true);
            try {
                $support = [];
                $members = ['authoring' => SupportArchive::AUTHORING, 'coverage' => SupportArchive::COVERAGE];
                foreach ($members as $key => $name) {
                    $body = $zip->getFromName($name);
                    if ($body === false) {
                        throw new AdminDenied('支援原本の同梱ファイルを確認できません。', 422);
                    }
                    // Support documents may exceed the completion contract's token limit.
                    $support[$key] = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
                }
                $authoring = $support['authoring'];
                self::require(
                    ($authoring['format'] ?? null) === 'authoring-1'
                    && ($support['coverage']['format'] ?? null) === 'coverage-1'
                    && is_array($authoring['questions'] ?? null) && array_is_list($authoring['questions'])
                    && count($authoring['questions']) === $proof['registered_versions']
                    && ($support['coverage']['totals']['versions'] ?? null) === $proof['registered_versions'],
                );

                return ['authoring' => $authoring, 'coverage' => $support['coverage']];
            } finally {
                $zip->close();
            }
        } finally {
            fclose($tmp);
        }
    }

    /**
     * @param array<string,mixed> $item
     * @param array<string,mixed> $question
     * @param array<string,mixed> $inclusion
     * @param array<string,mixed> $plan
     * @param array{authoring:array<string,mixed>,coverage:array<string,mixed>} $support
     */
    public static function masters(array $item, array $question, array $inclusion, array $plan, array $support): void
    {
        $target = $item['target'];
        $cert = $target['certification'];
        $exam = $target['exam'];
        $knowledge = $target['knowledge'];
        $scope = static fn(array $row): bool => $row['certification'] === $cert && $row['exam'] === $exam;
        $active = static fn(array $row): bool => in_array($row['status'], ['DRAFT', 'PUBLISHED'], true);
        $coverage = $support['coverage'];
        $authoring = $support['authoring'];
        $domains = $plan['domains'] ?? [];
        sort($domains, SORT_STRING);
        $certifications = array_filter($coverage['certifications'], $active);
        $exams = array_filter($coverage['exam_versions'], static fn($row) => $scope($row) && $active($row));
        $knowledgeItems = array_filter($coverage['knowledge_items'], $active);
        self::require(
            ($plan['practice_only'] ?? null) === false && ($plan['knowledge'] ?? null) === $target['knowledge']
            && ($plan['sort_order'] ?? null) === $inclusion['sort_order'] && $domains === $target['domains']
            && ($plan['difficulty'] ?? null) === $question['difficulty']
            && ($plan['choice_count'] ?? null) === count($question['choices'])
            && self::documented($plan['learning_goal'] ?? null) && !empty($plan['syllabus_ids'])
            && in_array($cert, array_column($certifications, 'certification'), true)
            && $exams && in_array($knowledge, array_column($knowledgeItems, 'knowledge'), true),
        );
        $scoped = array_filter($authoring['domain_knowledge'], $scope);
        $relations = array_filter($scoped, static fn($row) => $row['knowledge'] === $knowledge);
        $liveDomains = array_filter($coverage['exam_domains'], static fn($row) => $scope($row) && $active($row));
        self::require(
            !array_diff($domains, array_column($relations, 'domain'))
                && !array_diff($domains, array_column($liveDomains, 'domain')),
        );
        $urls = array_column($authoring['sources'], 'url', 'code');
        foreach ($item['sources'] as $source) {
            self::require(($urls[$source['code']] ?? null) === $source['url']);
        }
        if (isset($question['code'])) {
            $code = $question['code'];
            $sameQuestion = array_filter(
                $authoring['questions'],
                static fn($row) => $row['certification'] === $cert && $row['code'] === $code,
            );
            $versions = array_column($sameQuestion, 'version_no');
            self::require($versions !== [] && max($versions) + 1 === $target['import_version_no']);
        }
    }

    /**
     * Read the local run record as Work provenance.
     *
     * @param array<string,mixed> $entry
     * @return array<string,mixed>
     */
    private static function workProcess(
        string $runId,
        string $id,
        int $revision,
        array $entry,
        Closure $read,
    ): array {
        $ref = $entry['work_process'] ?? null;
        $capture = self::document(self::original($ref, $read));
        self::require(
            $ref['origin'] === 'work' && ($capture['format'] ?? null) === 'aut-work-process-1'
            && ($capture['run_id'] ?? null) === $runId && ($capture['production_id'] ?? null) === $id
            && ($capture['revision'] ?? null) === $revision,
        );

        return $capture;
    }

    /**
     * @param array<string,mixed> $item
     * @param array<string,mixed> $history
     * @param array<string,mixed> $entry
     * @param array<string,mixed> $eventRecord
     * @param \Closure(string,string,string):array{bytes:string,origin:string} $read
     */
    private static function revision(
        array $item,
        array $history,
        array $entry,
        array $eventRecord,
        Closure $read,
        bool $work,
    ): void {
        $original = $entry['record'] ?? null;
        if (isset($history['archive'])) {
            self::require(self::referenceMatches($original, $history['archive']));
        }
        $record = self::document(self::original($original, $read));
        $target = $record['target'] ?? [];
        $answer = $record['fixed_answer'] ?? [];
        $question = $record['question'] ?? ['sources' => [], 'media' => []];
        self::require(
            ($target['production_id'] ?? null) === $item['target']['production_id']
            && ($target['production_revision'] ?? null) === $history['revision']
            && ($target['content_hash'] ?? null) === $history['content_hash']
            && ($target['scope_hash'] ?? null) === $history['scope_hash']
            && self::same($history, ($record['history'] ?? []) + array_intersect_key($history, ['archive' => true]))
            && ImportPackage::digest($record['blind'] ?? null) === $history['blind_sha256']
            && ImportPackage::digest($record['review'] ?? null) === $history['review_sha256']
            && QuestionContent::registrationDigest($question) === $history['content_hash']
            && ImportPackage::digest($record['disclosure'] ?? null) === $history['disclosure_sha256']
            && PreregistrationReview::answerDigest($record['review'], $record, $history) === $history['answer_sha256']
            && ($answer['reviewer_id'] ?? null) === $history['reviewer_id']
            && ($answer['reviewer_context_id'] ?? null) === $history['reviewer_context_id'],
        );
        $originals = $entry['originals'] ?? [];
        self::require(
            self::same($record['originals'] ?? null, $originals)
            && ($work || self::same($originals, $eventRecord['originals'] ?? null)),
        );
        $distributed = self::document(self::original($originals['distribution'] ?? null, $read));
        $response = self::document(self::original($originals['response'] ?? null, $read));
        $disclosure = self::document(self::original($originals['disclosure'] ?? null, $read));
        self::require(
            self::same($distributed, $record['blind'])
            && !array_diff_key($response, array_flip(['question_id', 'ids', 'concerns']))
            && ($response['question_id'] ?? null) === $distributed['question_id']
            && self::same($response['ids'] ?? null, $answer['ids'])
            && self::same($disclosure, $record['disclosure']),
        );
        $sentAt = $eventRecord['disclosure_sent_at'] ?? null;
        self::require(
            is_string($sentAt)
            && AutContentPackage::instant($history['disclosed_at']) <= AutContentPackage::instant($sentAt)
            && AutContentPackage::instant($sentAt) <= AutContentPackage::instant($history['reviewed_at']),
        );
        $events = [];
        foreach (
            [
            'target_fixed' => ['fixed_at', 'scope_hash'],
            'distributed' => ['distributed_at', 'blind_sha256'],
            'answer_received' => ['received_at', null],
            'answer_fixed' => ['answered_at', 'answer_sha256'],
            'disclosed' => ['disclosed_at', 'disclosure_sha256'],
            'reviewed' => ['reviewed_at', 'review_sha256'],
            ] as $event => [$at, $hash]
        ) {
            $events[] = [
                'event' => $event, 'at' => $event === 'disclosed' ? $sentAt : $history[$at],
                'sha256' => $hash === null ? ImportPackage::digest($answer['ids']) : $history[$hash],
            ];
        }
        $distributedAt = AutContentPackage::instant($history['distributed_at']);
        self::require(
            self::same($events, $eventRecord['events'] ?? null)
            && ($eventRecord['inherited_context'] ?? null) === 'NONE'
            && ($eventRecord['author_context_id'] ?? null) === $history['author_context_id']
            && ($eventRecord['reviewer_context_id'] ?? null) === $history['reviewer_context_id']
            && ($eventRecord['author_id'] ?? null) === $history['author_id']
            && ($eventRecord['reviewer_id'] ?? null) === $history['reviewer_id']
            && is_string($eventRecord['launched_at'] ?? null)
            && AutContentPackage::instant($eventRecord['launched_at']) <= $distributedAt,
        );
        if ($work) {
            self::workReview($history, $record, $eventRecord, $read);
        }
        $rights = $record['rights'] ?? [];
        $authority = $entry['authority_artifacts'] ?? [];
        $sources = $authority['sources'] ?? [];
        $expected = array_unique(array_column($question['sources'], 'code'));
        self::require(
            ImportPackage::digest($rights) === ($eventRecord['rights_sha256'] ?? null)
                && self::same($authority, $record['authority_artifacts'] ?? null)
                && ($work || self::same($authority, $eventRecord['authority_artifacts'] ?? null))
                && count($expected) === count($sources) && !array_diff($expected, array_keys($sources)),
        );
        self::original($authority['official_scope'] ?? null, $read);
        foreach ($sources as $originalSource) {
            self::original($originalSource, $read);
        }
        if ($history['revision'] === $item['target']['production_revision']) {
            $rightsFields = ['sources', 'authorship_rights', 'rights_checked_at'];
            $finalRights = array_intersect_key($item, array_flip($rightsFields));
            self::require(
                self::same($finalRights, $rights)
                    && self::same($item['target'], $target)
                    && self::same($item['blind'], $record['blind'])
                    && self::same($item['neutral_mapping'], $record['neutral_mapping'])
                    && self::same($item['fixed_answer'], $answer)
                    && !self::documented($response['concerns'] ?? null),
            );
            foreach ($item['execution'] as $kind => $capture) {
                if ($capture['status'] === 'CAPTURED') {
                    self::require(self::referenceMatches($entry['execution'][$kind] ?? null, $capture['artifact']));
                    self::original($entry['execution'][$kind], $read);
                }
            }
        }
    }

    /**
     * Verify the actual phase B output against the fixed quality review.
     *
     * @param array<string,mixed> $history
     * @param array<string,mixed> $record
     * @param array<string,mixed> $process
     */
    private static function workReview(array $history, array $record, array $process, Closure $read): void
    {
        $ref = $process['review_output'] ?? null;
        $output = self::document(self::original($ref, $read));
        $fields = array_flip(['suitability_evidence', 'ratings', 'major_defects', 'critical_findings', 'checks']);
        $review = $record['review'];
        self::require(
            $ref['origin'] === 'work' && ($output['format'] ?? null) === 'aut-independent-review-output-1'
                && ($output['reviewer_id'] ?? null) === $history['reviewer_id']
                && ($output['reviewer_context_id'] ?? null) === $history['reviewer_context_id']
                && ($output['question_id'] ?? null) === $record['blind']['question_id']
                && ($output['disclosure_sha256'] ?? null) === $history['disclosure_sha256']
                && self::same(array_intersect_key($output, $fields), array_intersect_key($review, $fields))
                && is_string($process['review_received_at'] ?? null)
                && AutContentPackage::instant($process['disclosure_sent_at'])
                    <= AutContentPackage::instant($process['review_received_at'])
                && AutContentPackage::instant($process['review_received_at'])
                    <= AutContentPackage::instant($history['reviewed_at']),
        );
    }

    /**
     * Read the recorded final batch, including questions outside the ZIP.
     *
     * @param array<string,mixed> $index
     * @param array<string,mixed> $intake
     * @param list<string> $produced
     * @param \Closure(string,string,string):array{bytes:string,origin:string} $read
     * @return array<string,array<string,mixed>>
     */
    private static function finalRecords(
        AutContentPackage $package,
        array $index,
        array $intake,
        array $produced,
        DateTimeImmutable $created,
        Closure $read,
    ): array {
        $records = $index['final_records'] ?? [];
        self::require(
            is_array($records) && count($records) === count($produced)
            && !array_diff($produced, array_keys($records)) && self::same($records, $intake['final_records'] ?? null),
        );
        $master = AutContentPackage::masterDigest($package->content->data);
        $started = AutContentPackage::instant($package->manifest['support']['use_started_at']);
        $finals = [];
        foreach ($records as $id => $reference) {
            $record = self::document(self::original($reference, $read));
            $target = $record['target'] ?? [];
            $revision = $target['production_revision'] ?? null;
            $question = $record['question'] ?? null;
            $inclusion = $record['inclusion'] ?? null;
            self::require(
                ($target['production_id'] ?? null) === (string)$id
                && is_int($revision) && $revision >= 1 && $revision <= 3
                && is_array($question) && is_array($inclusion)
                && is_string($record['fixed_at'] ?? null),
            );
            $fixed = AutContentPackage::instant($record['fixed_at']);
            self::require(
                $started <= $fixed && $fixed <= $created
                && ($target['content_hash'] ?? null) === QuestionContent::registrationDigest($question)
                && ($target['scope_hash'] ?? null) ===
                    AutContentPackage::scopeDigest($master, $question, $inclusion, $package->manifest),
            );
            $finals[$id] = $record;
        }

        return $finals;
    }

    /**
     * @param array<string,mixed> $item
     * @param array<string,mixed> $question
     * @param array<string,mixed> $index
     * @param array<string,mixed> $populations
     * @param array<string,mixed> $eventRecord
     * @param array<string,array<string,mixed>> $finals
     * @param \Closure(string,string,string):array{bytes:string,origin:string} $read
     */
    private static function comparisons(
        array $item,
        array $question,
        array $index,
        array $populations,
        array $eventRecord,
        array $finals,
        DateTimeImmutable $created,
        Closure $read,
        bool $work,
    ): void {
        $target = $item['target'];
        $entry = $index['items'][$target['production_id']][$target['production_revision']];
        $packageId = $index['binding']['package_id'];
        $wip = [];
        foreach ($item['duplicate_checks'] as $name => $check) {
            $ref = $entry['comparisons'][$name] ?? null;
            self::require($work || self::same($ref, $eventRecord['comparisons'][$name] ?? null));
            $population = $populations[$name][$check['source_reference']] ?? [];
            if ($name === 'official_examples' && isset($population['public'])) {
                self::publicReview($item, $check, $population, $eventRecord['disclosure_sent_at'], $ref, $read);
                continue;
            }
            self::require($check['method'] !== QueueProfile::PUBLIC_REFERENCE);
            if ($name === 'registered') {
                self::require($check['source_reference'] === $index['support']['reference']);
                $rows = $populations['registered'];
            } else {
                $rows = self::populationRows($populations[$name], $check);
            }
            self::comparison($target, $question, $packageId, $name, $check, $rows, $ref, $read);
            if ($name === 'work_in_progress') {
                $wip = ['rows' => $rows, 'acquired_at' => $check['acquired_at']];
            }
        }
        $recheckRef = $entry['wip_recheck'] ?? null;
        self::require($work || self::same($recheckRef, $eventRecord['wip_recheck'] ?? null));
        if ($recheckRef !== null) {
            $recheck = self::document(self::original($recheckRef, $read));
            $history = $item['history'][$target['production_revision'] - 1];
            $check = $recheck['check'] ?? [];
            $source = $check['source_reference'] ?? '';
            self::require(
                ($recheck['format'] ?? null) === 'aut-wip-recheck-1'
                && ($recheck['target_sha256'] ?? null) === $target['scope_hash']
                && ($recheck['review_sha256'] ?? null) === $history['review_sha256']
                && ($check['scope'] ?? null) === 'WORK_IN_PROGRESS'
                && is_string($recheck['checked_at'] ?? null)
                && self::same(
                    $recheck['population'] ?? null,
                    $index['populations']['work_in_progress'][$source] ?? null,
                ),
            );
            $rows = self::populationRows($populations['work_in_progress'], $check);
            $checked = AutContentPackage::instant($recheck['checked_at']);
            self::require(
                AutContentPackage::instant($history['reviewed_at']) < $checked
                && AutContentPackage::instant($check['acquired_at']) <= $checked && $checked <= $created,
            );
            self::comparison(
                $target,
                $question,
                $packageId,
                'work_in_progress',
                $check,
                $rows,
                $recheck['comparison'] ?? null,
                $read,
            );
            $wip = ['rows' => $rows, 'acquired_at' => $check['acquired_at']];
        }
        self::currentPopulation($packageId, $finals, $wip);
    }

    /**
     * Match a direct review to every approved source and example for this fixed target.
     *
     * @param array<string,mixed> $item
     * @param array<string,mixed> $check
     * @param array<string,mixed> $population
     */
    private static function publicReview(
        array $item,
        array $check,
        array $population,
        string $disclosed,
        mixed $ref,
        Closure $read,
    ): void {
        $inventory = $population['public'];
        $history = $item['history'][$item['target']['production_revision'] - 1];
        $review = self::document(self::original($ref, $read));
        self::require(
            $check['method'] === QueueProfile::PUBLIC_REFERENCE && $check['scope'] === 'OFFICIAL_EXAMPLES'
            && $check['result'] === 'CLEAR' && $check['count'] === $inventory['count']
            && $check['acquired_at'] === $inventory['acquired_at'] && $check['sha256'] === $population['sha256']
            && self::referenceMatches($ref, $check['comparison_log'])
            && count($review) === 8 && ($review['format'] ?? null) === 'aut-official-public-review-1'
            && ($review['source_sha256'] ?? null) === $population['sha256']
            && ($review['target_sha256'] ?? null) === $item['target']['scope_hash']
            && ($review['reviewer_id'] ?? null) === $history['reviewer_id']
            && ($review['reviewer_context_id'] ?? null) === $history['reviewer_context_id']
            && self::documented($review['basis'] ?? null) && $review['basis'] === $check['basis']
            && is_string($review['checked_at'] ?? null)
            && self::reviewTime($review['checked_at'], $inventory['acquired_at'], $disclosed, $history['reviewed_at'])
            && self::completePublicReview($review['sources'] ?? null, $inventory['sources']),
        );
    }

    /** Require the check to follow approval of the inventory and actual disclosure. */
    private static function reviewTime(string $checkedAt, string $acquiredAt, string $disclosed, string $reviewed): bool
    {
        $checked = AutContentPackage::instant($checkedAt);

        return AutContentPackage::instant($acquiredAt) <= $checked
            && AutContentPackage::instant($disclosed) <= $checked
            && $checked <= AutContentPackage::instant($reviewed);
    }

    /**
     * Check ordered coverage and the result, including a positive review record for each empty source.
     *
     * @param list<array<string,mixed>> $sources
     */
    public static function completePublicReview(mixed $reviews, array $sources): bool
    {
        if (!is_array($reviews) || !array_is_list($reviews) || count($reviews) !== count($sources)) {
            return false;
        }
        foreach ($sources as $i => $source) {
            $review = $reviews[$i];
            if (
                !self::clearPublicRow($review, $source['id']) || count($review) !== 4
                || !is_array($review['examples'] ?? null)
                || !array_is_list($review['examples']) || count($review['examples']) !== count($source['examples'])
            ) {
                return false;
            }
            foreach ($source['examples'] as $j => $example) {
                $finding = $review['examples'][$j];
                if (!self::clearPublicRow($finding, $example['id']) || count($finding) !== 3) {
                    return false;
                }
            }
        }

        return true;
    }

    /** Require an explicit comparison result with a concrete basis. */
    private static function clearPublicRow(mixed $row, string $id): bool
    {
        return is_array($row) && ($row['id'] ?? null) === $id
            && ($row['result'] ?? null) === 'CLEAR' && self::documented($row['basis'] ?? null);
    }

    /**
     * @param array<string,mixed> $populations
     * @param array<string,mixed> $check
     * @return list<array<string,mixed>>
     */
    private static function populationRows(array $populations, array $check): array
    {
        $population = $populations[$check['source_reference'] ?? ''] ?? [];
        self::require(
            isset($population['rows'], $check['sha256'], $check['acquired_at'])
            && $check['sha256'] === ($population['sha256'] ?? null)
            && $check['acquired_at'] === ($population['acquired_at'] ?? null),
        );

        return $population['rows'];
    }

    /**
     * @param array<string,mixed> $target
     * @param array<string,mixed> $question
     * @param array<string,mixed> $check
     * @param list<array<string,mixed>> $rows
     * @param \Closure(string,string,string):array{bytes:string,origin:string} $read
     */
    private static function comparison(
        array $target,
        array $question,
        string $packageId,
        string $name,
        array $check,
        array $rows,
        mixed $ref,
        Closure $read,
    ): void {
        self::require(
            ($check['result'] ?? null) === 'CLEAR' && ($check['count'] ?? null) === count($rows)
            && isset($check['comparison_log']) && self::referenceMatches($ref, $check['comparison_log']),
        );
        $key = self::duplicateKey($question);
        foreach ($rows as $row) {
            $same = match ($name) {
                'registered' => isset($question['code']) && $row['code'] === $question['code']
                    && $row['certification'] === $question['certification'],
                'work_in_progress' => ($row['package_id'] ?? null) === $packageId
                    && $row['id'] === $target['production_id'],
                default => false,
            };
            AutContentPackage::require(
                $same || ($question['body'] !== $row['body'] && $key !== self::duplicateKey($row)),
                '重複照合で一致する問題が見つかりました。',
            );
        }
        $log = self::document(self::original($ref, $read));
        self::require(
            ($log['format'] ?? null) === 'aut-duplicate-comparison-1'
            && ($log['population'] ?? null) === $name && ($log['source_sha256'] ?? null) === $check['sha256']
            && ($log['target_sha256'] ?? null) === $target['scope_hash']
            && ($log['count'] ?? null) === count($rows) && ($log['result'] ?? null) === 'CLEAR'
            && self::documented($log['semantic_basis'] ?? null)
            && ($log['matches'] ?? null) === [],
        );
    }

    /**
     * @param array<string,array<string,mixed>> $finals
     * @param array<string,mixed> $wip
     */
    private static function currentPopulation(string $packageId, array $finals, array $wip): void
    {
        $members = [];
        foreach ($wip['rows'] as $row) {
            if (($row['package_id'] ?? null) === $packageId) {
                self::require(!isset($members[$row['id']]));
                $members[$row['id']] = $row;
            }
        }
        $acquired = AutContentPackage::instant($wip['acquired_at']);
        AutContentPackage::require(
            count($members) === count($finals),
            '制作中の重複照合に同一バッチの最終改訂が不足しています。',
        );
        foreach ($finals as $id => $final) {
            $row = $members[$id] ?? [];
            AutContentPackage::require(
                ($row['revision'] ?? null) === $final['target']['production_revision']
                && ($row['sha256'] ?? null) === $final['target']['content_hash']
                && ($row['body'] ?? null) === $final['question']['body']
                && self::same($row['choices'] ?? null, $final['question']['choices'])
                && AutContentPackage::instant($final['fixed_at']) <= $acquired,
                '制作中の重複照合を同一バッチの最終改訂で再確認してください。',
            );
        }
    }

    /**
     * Compare exact and normalized text with the Work population review.
     *
     * @param array<string,mixed> $question
     * @return array{string,list<string>}
     */
    public static function duplicateKey(array $question): array
    {
        $choices = $question['choices'] ?? null;
        self::require(
            is_string($question['body'] ?? null) && trim($question['body']) !== ''
                && is_array($choices) && array_is_list($choices) && $choices !== []
                && !array_filter($choices, static fn($choice) => !is_array($choice)
                    || !is_string($choice['body'] ?? null) || trim($choice['body']) === ''),
        );
        $normalize = static function (string $text): string {
            $unicode = Normalizer::normalize($text, Normalizer::FORM_KC);
            if ($unicode === false) {
                throw new AdminDenied('重複照合対象を正規化できません。', 422);
            }

            $folded = mb_convert_case($unicode, MB_CASE_FOLD);

            return trim((string)preg_replace('/[\s\x{001C}-\x{001F}]+/u', ' ', $folded));
        };
        $choices = array_map($normalize, array_column($choices, 'body'));
        sort($choices, SORT_STRING);

        return [$normalize($question['body']), $choices];
    }

    /** @param \Closure(string,string,string):array{bytes:string,origin:string} $read */
    private static function original(mixed $record, Closure $read): string
    {
        self::require(is_array($record) && self::opaque($record['reference'] ?? null)
            && self::opaque($record['version'] ?? null) && self::opaque($record['origin'] ?? null)
            && is_int($record['size'] ?? null) && $record['size'] > 0 && $record['size'] <= 100 * 1024 * 1024
            && is_string($record['sha256'] ?? null) && preg_match('/\A[0-9a-f]{64}\z/', $record['sha256']) === 1);
        $original = $read($record['reference'], $record['version'], $record['origin']);
        $bytes = $original['bytes'];
        self::require(
            $original['origin'] === $record['origin']
                && strlen($bytes) === $record['size'] && hash('sha256', $bytes) === $record['sha256'],
        );

        return $bytes;
    }

    /** @param array<string,mixed> $claim */
    private static function referenceMatches(mixed $record, array $claim): bool
    {
        return ($record['reference'] ?? null) === $claim['reference']
            && ($record['sha256'] ?? null) === $claim['sha256'];
    }

    /** @return array<string,mixed> */
    private static function document(string $bytes): array
    {
        $document = AutContentArchive::decode($bytes, true);
        self::require(is_array($document) && !array_is_list($document));

        return $document;
    }

    /** Compare logical JSON independently of object key order. */
    private static function same(mixed $left, mixed $right): bool
    {
        return ImportPackage::digest($left) === ImportPackage::digest($right);
    }

    /** Accept reference tokens only. */
    private static function opaque(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $value) === 1;
    }

    /** Require a nonempty basis for observations and explicitly empty collections. */
    private static function documented(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }

    /** Keep original data out of error messages. */
    private static function require(bool $condition): void
    {
        AutContentPackage::require(
            $condition,
            '外部証跡の原本・出所・時系列または依頼への結び付けを確認できません。',
        );
    }
}
