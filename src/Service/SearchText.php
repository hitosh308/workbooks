<?php
declare(strict_types=1);

namespace App\Service;

final class SearchText
{
    /**
     * Normalize search text and alias values.
     *
     * @param string $value User or catalog text.
     * @return string
     */
    public static function normalize(string $value): string
    {
        $value = mb_convert_kana($value, 'rns', 'UTF-8');

        return trim(preg_replace('/[[:space:]]+/u', ' ', strtolower($value)) ?? '');
    }

    /**
     * Escape user characters in a LIKE pattern with ! as its escape character.
     *
     * @param string $value User or catalog text.
     * @return string
     */
    public static function like(string $value): string
    {
        return strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_']);
    }

    /**
     * Match the PHP normalization for names stored in their original form.
     *
     * @return string
     */
    public static function mysqlName(): string
    {
        $expression = "REPLACE(Certifications.name, '　', ' ')";
        foreach (str_split('abcdefghijklmnopqrstuvwxyz0123456789') as $ascii) {
            $wide = mb_convert_kana($ascii, 'RN', 'UTF-8');
            $expression = "REPLACE($expression, '$wide', '$ascii')";
            if ($ascii >= 'a' && $ascii <= 'z') {
                $upper = strtoupper($ascii);
                $wideUpper = mb_convert_kana($upper, 'R', 'UTF-8');
                $expression = "REPLACE(REPLACE($expression, '$upper', '$ascii'), '$wideUpper', '$ascii')";
            }
        }

        return "TRIM(REGEXP_REPLACE($expression, '[[:space:]]+', ' ')) COLLATE utf8mb4_0900_bin";
    }
}
