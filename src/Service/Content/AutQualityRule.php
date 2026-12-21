<?php
declare(strict_types=1);

namespace App\Service\Content;

use App\Service\Admin\AdminDenied;
use DateTimeImmutable;

final class AutQualityRule
{
    public const BATCH = 'AUT012-PRE-1.0';
    public const BATCH_APPROVAL = 'AUT010-J18';
    public const REQUIRED = [
        'REQUIRED_ANSWER_ACCURACY',
        'REQUIRED_ANSWER_UNIQUENESS',
        'REQUIRED_EXPLANATION_ACCURACY',
        'REQUIRED_CLARITY',
        'REQUIRED_SOURCE_VALIDITY',
        'REQUIRED_SYLLABUS_ALIGNMENT',
        'REQUIRED_DUPLICATION_COPYRIGHT',
        'REQUIRED_DATA_REGISTRATION',
    ];
    public const VERSION = 'CNT122-PRE-1.0';
    public const APPROVAL = 'AUT007-J01';
    public const ENVIRONMENT = 'staging';
    public const CERTIFICATION = 'GENAI-PASSPORT';
    public const EXAM = '2027-02';
    public const NON_MANUAL_VERSIONS = [
        Cnt122QualityRule::CANDIDATE, AutContentPackage::RULE_VERSION, self::VERSION, self::BATCH, Aut017Media::RULE,
        Aut017Groups::RULE,
    ];

    /** @param array<string,mixed> $identity Completion or committed receipt identity. */
    public static function requireScope(array $identity): void
    {
        AutContentPackage::require(
            (($identity['rule_version'] === self::VERSION && $identity['approval_ref'] === self::APPROVAL)
                || ($identity['rule_version'] === self::BATCH && $identity['approval_ref'] === self::BATCH_APPROVAL))
                && $identity['environment'] === self::ENVIRONMENT
                && $identity['certification'] === self::CERTIFICATION && $identity['exam'] === self::EXAM,
            '正式ルールの承認・環境・資格・試験版が一致しません。',
        );
    }

    /** @param array<string,mixed> $identity Completion or committed receipt identity. */
    public static function requireActive(
        array $identity,
        DateTimeImmutable $created,
        ?string $verifiedEnvironment = null,
        bool $stored = false,
    ): void {
        self::requireScope($identity);
        $batch = $identity['rule_version'] === self::BATCH;
        $required = $batch ? self::REQUIRED : Cnt122QualityRule::CHECKS;
        $key = $batch ? 'AUT_QUALITY_APPROVED_RULE_V2' : 'AUT_QUALITY_APPROVED_RULE';
        $config = json_decode((string)getenv($key), true);
        $reading = $batch && $stored;
        if ($batch) {
            $holds = $config['publication_holds'] ?? null;
            if ($reading && ($config['skill_commit'] ?? null) !== $identity['skill_commit']) {
                // Historical approvals only supply a bounded creation window for this same rule and scope.
                $history = $config['previous_skills'] ?? [];
                AutContentPackage::require(is_array($history) && array_is_list($history), '旧スキル設定が不正です。');
                $matches = array_values(array_filter($history, static fn($row) => is_array($row)
                    && ($row['skill_commit'] ?? null) === $identity['skill_commit']));
                $old = $matches[0] ?? [];
                AutContentPackage::require(
                    count($matches) === 1 && is_string($old['starts_at'] ?? null)
                    && is_string($old['stops_at'] ?? null) && is_string($config['starts_at'] ?? null)
                    && self::validSkillCommit($config['skill_commit'] ?? null)
                    && AutContentPackage::instant($old['stops_at']) <= AutContentPackage::instant($config['starts_at']),
                    '旧スキルの承認期間を確認してください。',
                );
                $config = array_replace($config, array_intersect_key($old, array_flip([
                    'skill_commit', 'starts_at', 'stops_at',
                ])));
            }
            AutContentPackage::require(
                is_array($holds) && array_is_list($holds)
                && (!$reading || !in_array($identity['package_id'], $holds, true))
                && self::validSkillCommit($config['skill_commit'] ?? null)
                && $config['skill_commit'] === $identity['skill_commit'],
                '固定スキル・公開前抽出結果または全体保留を確認してください。',
            );
        }
        $now = new DateTimeImmutable();
        if (
            ($verifiedEnvironment ?? getenv('APP_ENV')) !== self::ENVIRONMENT
                || (!$reading && ($config['enabled'] ?? null) !== true)
            || ($config['version'] ?? null) !== $identity['rule_version']
            || ($config['approval_ref'] ?? null) !== $identity['approval_ref']
            || ($config['environment'] ?? null) !== self::ENVIRONMENT
            || ($config['certification'] ?? null) !== self::CERTIFICATION || ($config['exam'] ?? null) !== self::EXAM
            || !self::matchesPolicy($config, $required)
            || !is_string($config['starts_at'] ?? null)
            || $created > $now || $created < AutContentPackage::instant($config['starts_at'])
            || (array_key_exists('stops_at', $config) && (!is_string($config['stops_at'])
                || ($reading ? $created : $now) >= AutContentPackage::instant($config['stops_at'])))
        ) {
            throw new AdminDenied('登録前品質ルールの適用が停止中か、承認済みの設定と一致しません。', 409);
        }
    }

    /**
     * Require the complete check set and the existing limits on media and master data.
     *
     * @param array<string,mixed> $config
     * @param list<string> $required
     */
    public static function matchesPolicy(array $config, array $required): bool
    {
        $checks = $config['required_checks'] ?? null;

        return ($config['media'] ?? null) === 'NONE' && ($config['masters'] ?? null) === 'EXISTING_ONLY'
            && is_array($checks) && array_is_list($checks) && count($checks) === count($required)
            && !array_filter($checks, static fn($code) => !is_string($code)) && !array_diff($required, $checks);
    }

    /** Accept only full commit identifiers from the approved profile. */
    public static function validSkillCommit(mixed $sha): bool
    {
        return is_string($sha) && preg_match('/\A[0-9a-f]{40}\z/', $sha) === 1;
    }

    /** @param array<string,mixed> $question S050 question. */
    public static function allowsQuestion(array $question): bool
    {
        return $question['question_type'] === 'SINGLE' && empty($question['media']);
    }
}
