<?php
declare(strict_types=1);

namespace App\Service\Content;

use DomainException;

/** Scoring shared by the registered and preregistration review contracts. */
final class QualityScore
{
    private const WEIGHTS = ['accuracy' => 30, 'sources' => 20, 'scope' => 15, 'clarity' => 10, 'choices' => 10,
        'learning' => 10, 'difficulty' => 5];

    /**
     * @param array<string, array<string, mixed>> $ratings
     * @return array{unrounded: string, score: int}
     */
    public static function calculate(array $ratings): array
    {
        if (count($ratings) !== count(self::WEIGHTS)) {
            throw new DomainException('7項目の評価が必要です');
        }
        $tenths = 0;
        foreach (self::WEIGHTS as $name => $weight) {
            $rating = $ratings[$name] ?? [];
            if (!is_string($rating['reason'] ?? null) || trim($rating['reason']) === '') {
                throw new DomainException("$name 評価理由が必要です");
            }
            $factor = match ($rating['coefficient'] ?? null) {
                1, 1.0, '1.0' => 10, 0.8, '0.8' => 8, 0.5, '0.5' => 5, 0, 0.0, '0.0' => 0,
                default => throw new DomainException("$name 係数不正"),
            };
            $tenths += $weight * $factor;
        }

        return ['unrounded' => sprintf('%d.%d', intdiv($tenths, 10), $tenths % 10), 'score' => intdiv($tenths, 10)];
    }
}
