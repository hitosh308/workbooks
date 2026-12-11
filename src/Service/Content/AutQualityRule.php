<?php
declare(strict_types=1);

namespace App\Service\Content;

use App\Service\Admin\AdminDenied;
use DateTimeImmutable;

final class AutQualityRule
{
    public const VERSION = 'CNT122-PRE-1.0';
    public const APPROVAL = 'AUT007-J01';
    public const ENVIRONMENT = 'staging';
    public const CERTIFICATION = 'GENAI-PASSPORT';
    public const EXAM = '2027-02';
    public const NON_MANUAL_VERSIONS = [
        Cnt122QualityRule::CANDIDATE, AutContentPackage::RULE_VERSION, self::VERSION,
    ];

    /** @param array<string,mixed> $identity Completion or committed receipt identity. */
    public static function requireScope(array $identity): void
    {
        AutContentPackage::require(
            $identity['rule_version'] === self::VERSION && $identity['approval_ref'] === self::APPROVAL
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
    ): void {
        self::requireScope($identity);
        $config = json_decode((string)getenv('AUT_QUALITY_APPROVED_RULE'), true);
        $checks = $config['required_checks'] ?? null;
        $now = new DateTimeImmutable();
        if (
            ($verifiedEnvironment ?? getenv('APP_ENV')) !== self::ENVIRONMENT || ($config['enabled'] ?? null) !== true
            || ($config['version'] ?? null) !== self::VERSION || ($config['approval_ref'] ?? null) !== self::APPROVAL
            || ($config['environment'] ?? null) !== self::ENVIRONMENT
            || ($config['certification'] ?? null) !== self::CERTIFICATION || ($config['exam'] ?? null) !== self::EXAM
            || ($config['media'] ?? null) !== 'NONE' || ($config['masters'] ?? null) !== 'EXISTING_ONLY'
            || !is_array($checks) || !array_is_list($checks) || count($checks) !== count(Cnt122QualityRule::CHECKS)
            || array_filter($checks, static fn($code) => !is_string($code))
            || array_diff(Cnt122QualityRule::CHECKS, $checks)
            || !is_string($config['starts_at'] ?? null)
            || $created > $now || $created < AutContentPackage::instant($config['starts_at'])
            || (array_key_exists('stops_at', $config) && (!is_string($config['stops_at'])
                || $now >= AutContentPackage::instant($config['stops_at'])))
        ) {
            throw new AdminDenied('登録前品質ルールの適用が停止中か、承認済みの設定と一致しません。', 409);
        }
    }

    /** @param array<string,mixed> $question S050 question. */
    public static function allowsQuestion(array $question): bool
    {
        return $question['question_type'] === 'SINGLE' && empty($question['media']);
    }
}
