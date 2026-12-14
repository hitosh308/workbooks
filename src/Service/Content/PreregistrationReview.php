<?php
declare(strict_types=1);

namespace App\Service\Content;

use App\Service\Question\QuestionMarkdown;
use DateTimeImmutable;
use DomainException;

/** Quality gates and evidence bindings for one current production revision. */
final class PreregistrationReview
{
    /**
     * @param array<string,mixed> $review Candidate review.
     * @param array<string,mixed> $item Matching evidence record.
     * @param array<string,mixed> $question S050 question.
     * @param array<array<string,mixed>> $catalog Supplied S050 source definitions.
     * @param array<string,mixed> $support Support identity and file hashes.
     */
    public static function verify(
        array $review,
        array $item,
        array $question,
        array $catalog,
        array $support,
        DateTimeImmutable $created,
        bool $formal = false,
        bool $batch = false,
    ): void {
        if ($batch) {
            $checks = array_column($review['checks'], 'result', 'check_code');
            AutContentPackage::require(
                count($checks) === 8 && !array_diff(AutQualityRule::REQUIRED, array_keys($checks))
                    && !array_diff($checks, ['PASS']) && $review['decision'] === 'PASS'
                    && $review['major_defects'] === [] && count($item['history']) <= 2
                    && !array_intersect(['ratings', 'score', 'unrounded'], array_keys($review)),
                '必須8項目・改訂・重大不備を確認してください。',
            );
        } else {
            self::verifyQuality($review, $formal);
        }
        AutContentPackage::require(
            strcasecmp($review['author']['id'], $review['reviewer']['id']) !== 0
                && strcasecmp($review['author']['context_id'], $review['reviewer']['context_id']) !== 0
                && $item['attestation']['separate_conversations'] && $item['attestation']['answer_hidden_until_fixed'],
            '作問・レビューの担当分離、会話分離、解答固定までの非開示を確認してください。',
        );
        $current = self::verifyHistory($review, $item['history'], $support['identity'], $created);
        $fixed = AutContentPackage::instant($current['fixed_at']);
        $reviewed = AutContentPackage::instant($review['reviewed_at']);
        self::verifyAnswer($review, $item, $question, $current);
        self::verifySources($item, $question, $catalog, $fixed, $reviewed);
        if (!$batch) {
            self::verifyDuplicateChecks($item['duplicate_checks'], $support, $reviewed);
        }
    }

    /**
     * Canonical digest of the fixed answer, bound to the current target and original distribution.
     *
     * @param array<string,mixed> $review Review being assembled.
     * @param array<string,mixed> $item Answer evidence being assembled.
     * @param array<string,mixed> $revision Current revision timeline.
     */
    public static function answerDigest(array $review, array $item, array $revision): string
    {
        return ImportPackage::digest([
            'target' => $review['target'],
            'blind_sha256' => $revision['blind_sha256'],
            'support_sha256' => $revision['support_sha256'],
            'neutral_mapping' => $item['neutral_mapping'],
            'fixed_answer' => $item['fixed_answer'],
            'fixed_at' => $revision['fixed_at'],
            'distributed_at' => $revision['distributed_at'],
            'received_at' => $revision['received_at'],
            'answered_at' => $review['answered_at'],
        ]);
    }

    /**
     * Canonical digest of the disclosure after the answer was fixed.
     *
     * @param array<string,mixed> $review Review being assembled.
     * @param array<string,mixed> $item Answer evidence being assembled.
     * @param array<string,mixed> $question S050 question.
     */
    public static function disclosureDigest(array $review, array $item, array $question): string
    {
        $choices = array_column($question['choices'], null, 'code');
        $disclosed = [];
        $mapping = array_column($item['neutral_mapping']['choices'], 'code', 'id');
        foreach ($item['blind']['choices'] as $entry) {
            $choice = $choices[$mapping[$entry['id']]];
            $disclosed[] = ['id' => $entry['id'], 'is_correct' => $choice['is_correct'],
                'explanation' => $choice['explanation']];
        }

        return ImportPackage::digest([
            'answer_sha256' => $review['answer_sha256'], 'disclosed_at' => $review['disclosed_at'],
            'explanation' => $question['explanation'], 'choices' => $disclosed,
        ]);
    }

    /** @param array<string,mixed> $review Candidate review. */
    public static function verifyQuality(array $review, bool $formal = false): void
    {
        try {
            $score = QualityScore::calculate($review['ratings']);
        } catch (DomainException) {
            $score = null;
        }
        AutContentPackage::require(
            $score !== null && $review['score'] === $score['score'] && $score['score'] >= 90
                && (!$formal || ($review['unrounded'] ?? null) === $score['unrounded'])
                && $review['decision'] === 'PASS'
                && $review['major_defects'] === [],
            '品質スコア・最終判定または重大不備が完成ZIPの条件を満たしません。',
        );
        foreach ($review['critical_findings'] as $finding) {
            AutContentPackage::require($finding['result'] === 'CLEAR', 'NG-01〜10に重大不備または未確認があります。');
        }
        $checks = array_column($review['checks'], null, 'check_code');
        AutContentPackage::require(
            count($review['checks']) === count(Cnt122QualityRule::CHECKS)
                && count($checks) === count(Cnt122QualityRule::CHECKS)
                && !array_diff(Cnt122QualityRule::CHECKS, array_keys($checks)),
            '正式14チェックの欠落・重複・予約コードを確認してください。',
        );
        foreach ($checks as $code => $check) {
            $pass = Cnt122QualityRule::allowsResult($code, $check['result'], false)
                && ($check['result'] === 'PASS' || ($check['result'] === 'N/A' && isset($check['reason'])));
            AutContentPackage::require($pass, '正式チェックに不合格・未解消WARN・未確認または理由欠落があります。');
        }
    }

    /**
     * @param array<string,mixed> $review Current review.
     * @param list<array<string,mixed>> $history All production revisions.
     * @param array<string,mixed> $support Original support identity and time of use.
     * @return array<string,mixed> Current revision record.
     */
    private static function verifyHistory(
        array $review,
        array $history,
        array $support,
        DateTimeImmutable $created,
    ): array {
        $target = $review['target'];
        $latest = count($history);
        AutContentPackage::require($latest === $target['production_revision'], '制作改訂と再レビューの履歴件数が一致しません。');
        $firstFixed = AutContentPackage::instant($history[0]['fixed_at']);
        AutContentPackage::require(
            AutContentPackage::instant($support['use_started_at']) <= $firstFixed,
            '制作支援データの利用開始より前に初回制作対象が固定されています。',
        );
        $supportDigest = ImportPackage::digest($support);
        $previousReviewTime = null;
        $distributions = [];
        $authorContexts = [];
        $reviewerContexts = [];
        foreach ($history as $index => $entry) {
            $revision = $index + 1;
            $fixed = AutContentPackage::instant($entry['fixed_at']);
            $distributed = AutContentPackage::instant($entry['distributed_at']);
            $received = AutContentPackage::instant($entry['received_at']);
            $answered = AutContentPackage::instant($entry['answered_at']);
            $disclosed = AutContentPackage::instant($entry['disclosed_at']);
            $reviewed = AutContentPackage::instant($entry['reviewed_at']);
            AutContentPackage::require(
                $entry['revision'] === $revision && ($revision === 1) === !isset($entry['reason'])
                    && ($revision < $latest) === isset($entry['archive'])
                    && !isset($distributions[$entry['blind_sha256']])
                    && ($previousReviewTime === null || $previousReviewTime < $fixed)
                    && $fixed <= $distributed && $distributed <= $received && $received <= $answered
                    && $answered < $disclosed && $disclosed <= $reviewed && $reviewed <= $created,
                '改訂の連番・理由・証跡の保全または制作・解答・開示・レビューの時系列が不正です。',
            );
            AutContentPackage::require(
                $entry['support_sha256'] === $supportDigest,
                '制作支援データの識別情報・利用開始日時が改訂の固定証跡と一致しません。',
            );
            AutContentPackage::require(
                strcasecmp($entry['author_id'], $entry['reviewer_id']) !== 0,
                '改訂履歴の作問・レビューの担当分離を確認してください。',
            );
            $reviewerContext = strtolower($entry['reviewer_context_id']);
            AutContentPackage::require(
                !isset($reviewerContexts[$reviewerContext]),
                '同一問題の再解答には正解開示済みのレビュー会話を再利用できません。',
            );
            $previousReviewTime = $reviewed;
            $distributions[$entry['blind_sha256']] = true;
            $authorContexts[strtolower($entry['author_context_id'])] = true;
            $reviewerContexts[$reviewerContext] = true;
        }
        AutContentPackage::require(
            !array_intersect_key($authorContexts, $reviewerContexts),
            '改訂履歴の作問・レビューの会話分離を確認してください。',
        );
        $current = $history[$latest - 1];
        AutContentPackage::require(
            $current['author_id'] === $review['author']['id']
                && $current['author_context_id'] === $review['author']['context_id']
                && $current['reviewer_id'] === $review['reviewer']['id']
                && $current['reviewer_context_id'] === $review['reviewer']['context_id'],
            '最新改訂の担当・会話識別子がレビュー原票と一致しません。',
        );
        AutContentPackage::require(
            $current['content_hash'] === $target['content_hash'] && $current['scope_hash'] === $target['scope_hash']
                && $current['answered_at'] === $review['answered_at']
                && $current['disclosed_at'] === $review['disclosed_at']
                && $current['reviewed_at'] === $review['reviewed_at'] && $current['decision'] === $review['decision']
                && $current['answer_sha256'] === $review['answer_sha256']
                && $current['review_sha256'] === ImportPackage::digest($review),
            '最新改訂の対象・独立解答・開示またはレビューの固定記録が一致しません。',
        );

        return $current;
    }

    /**
     * @param array<string,mixed> $review Current review.
     * @param array<string,mixed> $item Current evidence.
     * @param array<string,mixed> $question S050 question.
     * @param array<string,mixed> $current Current revision timeline.
     */
    private static function verifyAnswer(array $review, array $item, array $question, array $current): void
    {
        $blind = $item['blind'];
        $map = $item['neutral_mapping'];
        $target = $review['target'];
        $choices = array_column($question['choices'], null, 'code');
        $mapped = array_column($map['choices'], 'code', 'id');
        $blindChoices = array_column($blind['choices'], 'body', 'id');
        $ids = [$target['import_id'], $target['production_id'], ...array_column($question['choices'], 'code')];
        AutContentPackage::require(
            $map['production_id'] === $target['production_id'] && $map['question_id'] === $blind['question_id']
                && $blind['question_type'] === $question['question_type'] && $blind['body'] === $question['body']
                && $blind['required_selection_count'] === $question['required_selection_count']
                && count($choices) === count($map['choices']) && count($choices) === count($mapped)
                && count($choices) === count($blind['choices']) && count($choices) === count($blindChoices)
                && count(array_unique($mapped)) === count($choices)
                && !in_array($blind['question_id'], $ids, true) && !isset($mapped[$blind['question_id']])
                && $current['blind_sha256'] === ImportPackage::digest($blind),
            '正解非開示データ、問題・選択肢の中立IDまたは配布ダイジェストが一致しません。',
        );
        $correct = [];
        foreach ($mapped as $id => $code) {
            AutContentPackage::require(
                isset($choices[$code], $blindChoices[$id]) && !in_array((string)$id, $ids, true)
                    && $choices[$code]['body'] === $blindChoices[$id],
                '中立選択肢と固定した制作対象が一致しません。',
            );
            if ($choices[$code]['is_correct']) {
                $correct[] = (string)$id;
            }
        }
        $fixedAnswer = $item['fixed_answer'];
        AutContentPackage::require(
            $fixedAnswer['reviewer_id'] === $review['reviewer']['id']
                && $fixedAnswer['reviewer_context_id'] === $review['reviewer']['context_id']
                && $fixedAnswer['ids'] === $review['independent_answer_ids'],
            '独立解答の固定原票とレビューが一致しません。',
        );
        $answer = $fixedAnswer['ids'];
        sort($answer, SORT_STRING);
        sort($correct, SORT_STRING);
        AutContentPackage::require(
            $answer === $correct && $current['answer_sha256'] === self::answerDigest($review, $item, $current)
                && $current['disclosure_sha256'] === self::disclosureDigest($review, $item, $question),
            '独立解答の正解集合・固定ダイジェストまたは開示記録が一致しません。',
        );
    }

    /**
     * @param array<string,mixed> $item Evidence.
     * @param array<string,mixed> $question S050 question.
     * @param array<array<string,mixed>> $catalog Source definitions in S050.
     */
    private static function verifySources(
        array $item,
        array $question,
        array $catalog,
        DateTimeImmutable $fixed,
        DateTimeImmutable $reviewed,
    ): void {
        $references = $question['sources'];
        $rightsChecked = AutContentPackage::instant($item['rights_checked_at']);
        AutContentPackage::require(
            (bool)array_intersect(['ANSWER', 'EXPLANATION'], array_column($references, 'purpose'))
                && count($references) === count($item['sources'])
                && $item['authorship_rights']['status'] === 'PERMITTED'
                && $fixed <= $rightsChecked && $rightsChecked <= $reviewed,
            '正解・解説の資料または問題の権利・利用条件の確認証跡が不足しています。',
            'source_count_purpose_or_authorship_rights',
        );
        $expected = array_fill_keys(array_map(ImportPackage::digest(...), $references), true);
        foreach ($item['sources'] as $source) {
            $code = $source['code'];
            $reference = ImportPackage::digest(array_intersect_key($source, array_flip([
                'code', 'reference_location', 'purpose',
            ])));
            $message = '根拠資料・参照箇所・確認日時または資料の権利証跡が一致しません。';
            AutContentPackage::require(isset($expected[$reference]), $message, 'reference_tuple_missing_or_repeated');
            AutContentPackage::require(
                QuestionMarkdown::isAllowedLink($source['url'])
                    && (!isset($catalog[$code]) || $catalog[$code]['url'] === $source['url']),
                $message,
                'source_url',
            );
            AutContentPackage::require(
                AutContentPackage::instant($source['checked_at']) <= $reviewed,
                $message,
                'source_checked_at',
            );
            AutContentPackage::require($source['rights']['status'] === 'PERMITTED', $message, 'source_rights');
            unset($expected[$reference]);
        }
        AutContentPackage::require(!$expected, 'すべての根拠資料に確認証跡が必要です。', 'source_coverage');
    }

    /**
     * @param array<string,array<string,mixed>> $checks Recorded comparison populations.
     * @param array<string,mixed> $support Support evidence.
     */
    private static function verifyDuplicateChecks(array $checks, array $support, DateTimeImmutable $reviewed): void
    {
        $registered = $checks['registered'];
        AutContentPackage::require(
            $registered['scope'] === 'ALL_CERTIFICATIONS_ALL_VERSIONS'
                && $registered['acquired_at'] === $support['identity']['acquired_at']
                && $registered['count'] === $support['registered_versions']
                && $registered['sha256'] === $support['authoring_sha256'],
            '登録済み重複照合の範囲・日時・件数またはSHA-256が制作支援データと一致しません。',
        );
        foreach ($checks as $check) {
            AutContentPackage::require(
                $check['result'] === 'CLEAR' && AutContentPackage::instant($check['acquired_at']) <= $reviewed,
                '登録済み・制作中・公式例題の重複照合に未確認・不備または未解消WARNがあります。',
            );
        }
    }
}
