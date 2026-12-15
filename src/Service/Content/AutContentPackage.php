<?php
declare(strict_types=1);

namespace App\Service\Content;

use App\Service\Admin\AdminDenied;
use App\Service\Drive\SupportArchive;
use App\Service\Question\Question;
use App\Service\Question\QuestionMarkdown;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;

/** An internally consistent completion package under the preregistration contract. */
final readonly class AutContentPackage
{
    public const RULE_VERSION = 'CNT122-PRE-1-CANDIDATE';

    private const SUPPORT_FRESHNESS = 'PT36H';
    public const BATCH_FIELDS = ['attempt_id', 'generation', 'request_sha256'];
    public const IDENTITY = [
        'package_id', 'request_id', 'run_id', 'environment', 'certification', 'exam', 'rule_version',
        'approval_ref', 'skill_commit',
    ];
    private const MASTER_SECTIONS = [
        'categories', 'certifications', 'sources', 'knowledge_items', 'exam_versions', 'exam_domains',
    ];

    /**
     * @param array<string,mixed> $manifest Validated completion manifest.
     * @param \App\Service\Content\ImportPackage $content Unmodified S050 package.
     * @param array<string,mixed> $reviews Preregistration reviews.
     * @param array<string,mixed> $evidence Supporting records.
     * @param array{reviews:string,evidence:string} $evidenceBytes Original document bytes.
     * @param string $zipSha256 SHA-256 of the exact received ZIP bytes.
     */
    private function __construct(
        public array $manifest,
        public ImportPackage $content,
        public array $reviews,
        public array $evidence,
        public array $evidenceBytes,
        public string $zipSha256,
        public int $zipSize,
    ) {
    }

    /**
     * Offline validation of the explicitly requested rule. The expected scope comes from the caller's request.
     * A supplied support manifest must have been verified independently with SupportArchive::verify().
     * Production admission and rule approval are outside this API.
     *
     * @param array<string,mixed>|null $trustedSupport Verified original support manifest, when available.
     */
    public static function verify(
        string $path,
        string $environment,
        string $certification,
        string $exam,
        ?array $trustedSupport = null,
        ?DateTimeImmutable $now = null,
        string $rule = self::RULE_VERSION,
        ?string $issuedFormat = null,
    ): self {
        $approved = $issuedFormat === Queue\ApprovedProduction::FORMAT;
        $v = $approved ? 3 : ($rule === AutQualityRule::BATCH ? 2 : 1);
        $archive = AutContentArchive::read($path);
        $files = $archive['files'];
        $manifest = AutContentArchive::document($files['manifest.json'], "aut-content-$v");
        self::require(
            $manifest['environment'] === $environment && $manifest['certification'] === $certification
                && $manifest['exam'] === $exam && $manifest['rule_version'] === $rule,
            '依頼の環境・資格・試験版または品質ルールが一致しません。',
        );
        if ($rule !== self::RULE_VERSION) {
            if (!$approved) {
                AutQualityRule::requireScope($manifest);
            }
            self::require($trustedSupport !== null, '正式ルールの検証には元のsupport.zipが必要です。');
        }
        foreach ($manifest['files'] as $name => $entry) {
            self::require(
                strlen($files[$name]) === $entry['size'] && hash('sha256', $files[$name]) === $entry['sha256'],
                "$name のサイズまたはSHA-256が一致しません。",
            );
        }
        AutContentArchive::decode($files['content.json']);
        $content = ImportPackage::readJson($files['content.json']);
        $reviews = AutContentArchive::document($files['reviews.json'], "aut-reviews-$v");
        $evidence = AutContentArchive::document($files['evidence.json'], "aut-evidence-$v");
        foreach (self::identityKeys($rule, $approved) as $key) {
            self::require(
                ($reviews[$key] ?? null) === ($manifest[$key] ?? null)
                    && ($evidence[$key] ?? null) === ($manifest[$key] ?? null),
                "$key が同梱ファイル間で一致しません。",
            );
        }
        if ($rule !== self::RULE_VERSION) {
            self::require(
                $reviews['created_at'] === $manifest['created_at']
                    && $evidence['created_at'] === $manifest['created_at'],
                '正式版の作成日時が同梱ファイル間で一致しません。',
            );
        }
        $now ??= new DateTimeImmutable();
        $created = self::instant($manifest['created_at']);
        $importManifest = $content->data['manifest'];
        self::require(
            $created <= $now && self::instant($importManifest['created_at']) <= $created
                && $importManifest['package_id'] === $manifest['package_id']
                && (!$approved || ($importManifest['schema_version'] === '1.0'
                    && $importManifest['created_by'] === $manifest['created_by'])),
            '作成日時またはS050のpackage_idが一致しません。',
        );
        self::validateSupport($manifest, $evidence['support'], $trustedSupport);
        self::validateItems($manifest, $content->data, $reviews['reviews'], $evidence, $created);

        return new self(
            $manifest,
            $content,
            $reviews,
            $evidence,
            ['reviews' => $files['reviews.json'], 'evidence' => $files['evidence.json']],
            $archive['sha256'],
            $archive['size'],
        );
    }

    /**
     * Hash the S050 master sections once per package. Retain the registration plan's row order.
     *
     * @param array<string,mixed> $content S050 JSON.
     */
    public static function masterDigest(array $content): string
    {
        $masters = [];
        foreach (self::MASTER_SECTIONS as $section) {
            $masters[$section] = $content[$section] ?? [];
        }

        return ImportPackage::digest($masters);
    }

    /**
     * Bind a portable preregistration target to its registration fields and references.
     *
     * @param array<string,mixed> $question S050 question.
     * @param array<string,mixed> $inclusion S050 inclusion for the question.
     * @param array<string,mixed> $manifest Completion manifest including original support identity.
     */
    public static function scopeDigest(string $masterDigest, array $question, array $inclusion, array $manifest): string
    {
        sort($inclusion['domains'], SORT_STRING);
        $registration = array_intersect_key($question, array_flip([
            'local_id', 'code', 'version_no', 'knowledge', 'update', 'change_type', 'change_reason',
        ]));

        return ImportPackage::digest([
            'inclusion' => $inclusion, 'registration' => $registration,
            'master_sha256' => $masterDigest, 'support' => $manifest['support'],
            'identity' => array_intersect_key($manifest, array_flip(self::identityKeys(
                $manifest['rule_version'],
                ($manifest['format'] ?? null) === 'aut-content-3',
            ))),
        ]);
    }

    /** A UTC instant with up to six fractional digits, with no calendar rollover. */
    public static function instant(string $value): DateTimeImmutable
    {
        $matched = preg_match('/\A(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.(\d{1,6}))?Z\z/', $value, $parts);
        if ($matched !== 1) {
            throw new AdminDenied('内部日時はUTCのISO 8601形式で指定してください。', 422);
        }
        $normalized = $parts[1] . '.' . str_pad($parts[2] ?? '', 6, '0') . 'Z';
        $format = 'Y-m-d\TH:i:s.u\Z';
        $time = DateTimeImmutable::createFromFormat('!' . $format, $normalized, new DateTimeZone('UTC'));
        if ($time === false || $time->format($format) !== $normalized || str_starts_with($normalized, '0000-')) {
            throw new AdminDenied('存在するUTC日時を指定してください。', 422);
        }

        return $time;
    }

    /** @return list<string> */
    public static function identityKeys(string $rule, bool $approved = false): array
    {
        if ($approved) {
            return [...self::IDENTITY, ...self::BATCH_FIELDS, 'approval_sha256', 'created_by'];
        }

        return $rule === AutQualityRule::BATCH ? [...self::IDENTITY, ...self::BATCH_FIELDS] : self::IDENTITY;
    }

    /** @internal */
    public static function require(bool $condition, string $message, ?string $conditionCode = null): void
    {
        if (!$condition) {
            throw new AdminDenied($message, 422, validationCondition: $conditionCode);
        }
    }

    /**
     * @param array<string,mixed> $manifest Completion manifest.
     * @param array<string,mixed> $proof Claimed support metadata.
     * @param array<string,mixed>|null $trusted Independently verified AUT-003 manifest.
     */
    public static function validateSupport(array $manifest, array $proof, ?array $trusted): void
    {
        $support = $manifest['support'];
        self::require(
            $manifest['environment'] === $proof['environment']
                && ImportPackage::digest($support) === ImportPackage::digest($proof['identity'])
                && $support['comparison_digest'] === SupportArchive::comparisonDigest(
                    $proof['authoring_sha256'],
                    $proof['coverage_sha256'],
                ),
            '制作支援データの識別情報またはcomparison_digestが一致しません。',
        );
        $acquired = self::instant($support['acquired_at']);
        $generated = self::instant($support['generated_at']);
        $verified = self::instant($support['verified_at']);
        $started = self::instant($support['use_started_at']);
        self::require(
            $acquired <= $generated && $generated <= $verified && $verified <= $started,
            '制作支援データの取得・生成・検証・利用開始の時系列が不正です。',
        );
        self::require(
            $started <= $acquired->add(new DateInterval(self::SUPPORT_FRESHNESS)),
            '制作支援データの取得から利用開始までが36時間を超えています。',
        );
        if ($trusted !== null) {
            $batch = $manifest['rule_version'] === AutQualityRule::BATCH;
            self::require(
                ($trusted['format'] ?? null) === ($batch ? SupportArchive::BATCH : SupportArchive::FORMAT)
                    && (!$batch || ($trusted['files'][SupportArchive::COMPARISON]['sha256'] ?? null)
                        === $support['projection_sha256'])
                    && ($trusted['environment'] ?? null) === $proof['environment']
                    && ($trusted['snapshot_id'] ?? null) === $support['snapshot_id']
                    && ($trusted['acquired_at'] ?? null) === $support['acquired_at']
                    && ($trusted['generated_at'] ?? null) === $support['generated_at']
                    && ($trusted['comparison_digest'] ?? null) === $support['comparison_digest']
                    && ($trusted['files'][SupportArchive::AUTHORING]['sha256'] ?? null) === $proof['authoring_sha256']
                    && ($trusted['files'][SupportArchive::COVERAGE]['sha256'] ?? null) === $proof['coverage_sha256']
                    && ($trusted['counts']['questions'] ?? null) === $proof['registered_versions'],
                '使用した制作支援データが検証済みsupport.zipと一致しません。',
            );
        }
    }

    /**
     * @param array<string,mixed> $manifest Completion manifest.
     * @param array<string,mixed> $content Complete S050 data.
     * @param list<array<string,mixed>> $reviews Review records.
     * @param array<string,mixed> $evidence Complete evidence data.
     */
    private static function validateItems(
        array $manifest,
        array $content,
        array $reviews,
        array $evidence,
        DateTimeImmutable $created,
    ): void {
        $counts = $manifest['counts'];
        self::require(
            $counts['produced'] === $counts['passed'] + $counts['held'] + $counts['failed']
                && $counts['produced'] <= $counts['requested']
                && $counts['passed'] === count($content['questions'] ?? [])
                && $counts['passed'] === count($content['exam_questions'] ?? [])
                && $counts['passed'] === count($reviews) && $counts['passed'] === count($evidence['items']),
            '制作件数・合格件数・問題・収録・レビュー・証跡の件数が一致しません。',
        );
        self::require(empty($content['media_assets']), '完成ZIPは媒体なしの問題を対象とします。');
        $questions = self::index($content['questions'], static fn($q) => $q['local_id'] ?? $q['code']);
        $inclusions = self::index($content['exam_questions'], static fn($i) => $i['question']);
        $records = self::index($evidence['items'], static fn($i) => $i['target']['production_id']);
        self::index($reviews, static fn($r) => $r['target']['production_id']);
        self::index($reviews, static fn($r) => $r['target']['import_id']);
        self::index($evidence['items'], static fn($i) => $i['blind']['question_id']);
        self::validateMasters($manifest, $content);
        if ($manifest['rule_version'] !== self::RULE_VERSION) {
            foreach (self::MASTER_SECTIONS as $section) {
                self::require(empty($content[$section]), '正式版では既存マスターのコードだけを参照してください。');
            }
        }
        $sources = self::index($content['sources'] ?? [], static fn($s) => $s['code']);
        $masterDigest = self::masterDigest($content);
        $bodies = [];
        foreach ($reviews as $review) {
            $target = $review['target'];
            $id = $target['import_id'];
            $question = $questions[$id] ?? null;
            $inclusion = $inclusions[$id] ?? null;
            $item = $records[$target['production_id']] ?? null;
            if ($question === null || $inclusion === null || $item === null) {
                throw new AdminDenied('レビュー対象が完備していません。', 422);
            }
            self::validateTarget($manifest, $masterDigest, $target, $question, $inclusion);
            self::require(
                ImportPackage::digest($target) === ImportPackage::digest($item['target']),
                '証跡とレビューの対象が一致しません。',
            );
            $body = $question['body'];
            self::require(!isset($bodies[$body]), '同じパッケージ内に本文が一致する問題があります。');
            $bodies[$body] = true;
            PreregistrationReview::verify(
                $review,
                $item,
                $question,
                $sources,
                $evidence['support'],
                $created,
                $manifest['rule_version'] === AutQualityRule::VERSION,
                $manifest['rule_version'] === AutQualityRule::BATCH,
            );
        }
    }

    /**
     * @param list<array<string,mixed>> $rows Submitted records.
     * @param callable(array<string,mixed>):string $key Record identity.
     * @return array<array<string,mixed>>
     */
    private static function index(array $rows, callable $key): array
    {
        $index = [];
        foreach ($rows as $row) {
            $id = $key($row);
            self::require(!isset($index[$id]), '同じ識別子の行が重複しています。');
            $index[$id] = $row;
        }

        return $index;
    }

    /**
     * @param array<string,mixed> $manifest Completion manifest.
     * @param array<string,mixed> $content S050 input.
     */
    private static function validateMasters(array $manifest, array $content): void
    {
        foreach (self::MASTER_SECTIONS as $section) {
            $rows = self::index($content[$section] ?? [], static fn($r) => $r['code']);
            foreach ($rows as $row) {
                $cert = $row['certification']
                    ?? ($section === 'certifications' ? $row['code'] : $manifest['certification']);
                $exam = $row['exam'] ?? ($section === 'exam_versions' ? $row['code'] : $manifest['exam']);
                self::require(
                    $cert === $manifest['certification'] && $exam === $manifest['exam'],
                    "$section の資格・試験版が依頼範囲と一致しません。",
                );
            }
        }
    }

    /**
     * @param array<string,mixed> $manifest Completion manifest.
     * @param array<string,mixed> $target Review target.
     * @param array<string,mixed> $question S050 question.
     * @param array<string,mixed> $inclusion S050 inclusion.
     */
    private static function validateTarget(
        array $manifest,
        string $masterDigest,
        array $target,
        array $question,
        array $inclusion,
    ): void {
        $domains = $inclusion['domains'];
        sort($domains, SORT_STRING);
        $scope = self::scopeDigest($masterDigest, $question, $inclusion, $manifest);
        self::require(
            $target['environment'] === $manifest['environment']
                && $target['certification'] === $manifest['certification']
                && $question['certification'] === $target['certification']
                && $inclusion['certification'] === $target['certification']
                && $target['exam'] === $manifest['exam'] && $inclusion['exam'] === $target['exam']
                && is_int($question['version_no']) && $target['import_version_no'] === $question['version_no']
                && $target['import_version_no'] === $inclusion['version_no']
                && $target['knowledge'] === $question['knowledge'] && $target['domains'] === $domains
                && $target['scope_hash'] === $scope
                && $target['content_hash'] === QuestionContent::registrationDigest($question),
            '資格・試験版・収録範囲・対象版または内容ハッシュが一致しません。',
        );
        $new = isset($question['local_id']);
        self::require(
            $new ? $question['version_no'] === 1 && !($question['update'] ?? false)
                && !isset($question['change_type']) && !isset($question['change_reason'])
                : $question['version_no'] > 1 && ($question['update'] ?? false)
                && isset($question['change_type'], $question['change_reason']),
            '新規用local_idまたは既存問題の新版指定を確認してください。',
        );
        if ($manifest['rule_version'] !== self::RULE_VERSION) {
            self::require(AutQualityRule::allowsQuestion($question), '初期の自動制作は媒体なしの単一選択が対象です。');
        }
        $choices = $question['choices'];
        if ($manifest['rule_version'] === AutQualityRule::BATCH) {
            self::require(count($choices) === 4, '新方式は4択限定です。');
        }
        self::index($choices, static fn($c) => $c['code']);
        $selection = $question['required_selection_count'];
        self::require(
            $question['media'] === [] && ($selection === null || is_int($selection)) && Question::validSelection(
                $question['question_type'],
                count(array_filter(array_column($choices, 'is_correct'))),
                $selection,
            ),
            '媒体・正解数または指定選択数が不正です。',
        );
        $parser = new QuestionMarkdown();
        foreach (
            [$question['body'], $question['explanation'], ...array_column($choices, 'body'),
            ...array_column($choices, 'explanation')] as $field
        ) {
            self::require(!$parser->render($field)['violations'], '許可されていないMarkdownまたは媒体です。');
        }
    }
}
