<?php
declare(strict_types=1);

namespace App\Service\Content;

use App\Service\Content\Queue\QueueDocument;

/** Resolve the rights policy from the retained issue, never from a submission. */
final class Aut017QualityContract
{
    private const FORMAT = 'aut018-rights-1';
    private const ERR02_SKILL = 'e5a317b242593eb3cf123571e6500f82bdc9ab57';
    private const ERR02_POLICY = 'rights-policy-chatgpt-consumer-2026-01-01.json';
    private const CURRENT_POLICY = self::ERR02_POLICY;

    /** @return array<string,mixed> */
    public static function issue(): array
    {
        return ['format' => self::FORMAT, 'policy' => self::read(self::CURRENT_POLICY)];
    }

    /**
     * @param array<string,mixed> $request Verified issue payload and identity.
     * @return array<string,mixed>|null
     */
    public static function policy(array $request): ?array
    {
        if (!array_key_exists('quality_contract', $request)) {
            return ($request['skill_sha'] ?? null) === self::ERR02_SKILL ? self::read(self::ERR02_POLICY) : null;
        }

        $contract = $request['quality_contract'];
        QueueDocument::check(is_array($contract) && ($contract['format'] ?? null) === self::FORMAT
            && is_array($contract['policy'] ?? null), 'aut017_issue_mismatch');

        return $contract['policy'];
    }

    /** @return array<string,mixed> */
    private static function read(string $name): array
    {
        $path = ROOT . '/tools/content/skills/shikakumo-preregistration/' . $name;

        return Aut017Archive::document((string)file_get_contents($path));
    }
}
