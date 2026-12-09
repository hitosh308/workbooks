<?php
declare(strict_types=1);

namespace App\Service\Content;

/** Owner-approved rule for one certification and exam version. */
final class Cnt122QualityRule
{
    public const VERSION = 'CNT122-1.0';
    public const CANDIDATE = 'CNT122-PENDING';
    public const CERTIFICATION = 'GENAI-PASSPORT';
    public const EXAM = '2027-02';
    public const CHECKS = [
        'ANSWER_ACCURACY', 'ANSWER_UNIQUENESS', 'EXPLANATION_ACCURACY', 'SOURCE_VALIDITY',
        'SYLLABUS_ALIGNMENT', 'QUESTION_CLARITY', 'CHOICE_QUALITY', 'LEARNING_EFFECT', 'DIFFICULTY',
        'KNOWLEDGE_ALIGNMENT', 'DUPLICATION', 'COPYRIGHT', 'CONTENT_CURRENCY', 'MEDIA_VALIDITY',
    ];

    /** @param list<string> $checks Configured mandatory check codes. */
    public static function matches(string $certification, string $exam, array $checks): bool
    {
        return $certification === self::CERTIFICATION && $exam === self::EXAM
            && count($checks) === count(self::CHECKS) && !array_diff(self::CHECKS, $checks);
    }

    /** Uploaded environment must agree with the trusted environment of the server. */
    public static function matchesWebEnvironment(mixed $environment): bool
    {
        return in_array($environment, ['staging', 'production'], true) && $environment === getenv('APP_ENV');
    }

    /** Apply N/A only when the applicability of a check can actually be established. */
    public static function allowsResult(string $code, string $result, bool $hasMedia): bool
    {
        if ($code === 'MEDIA_VALIDITY') {
            return ($result === 'N/A') === !$hasMedia;
        }

        return $result !== 'N/A' || !in_array($code, self::CHECKS, true);
    }
}
