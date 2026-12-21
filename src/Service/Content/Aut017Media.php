<?php
declare(strict_types=1);

namespace App\Service\Content;

use App\Service\Admin\AdminDenied;
use App\Service\Content\Queue\QueueDocument;
use App\Service\Drive\DriveFailure;
use App\Service\Question\QuestionMarkdown;

final class Aut017Media
{
    public const RULE = 'AUT012-PRE-MEDIA-1.0';
    public const NONE = 'NONE';
    public const REQUIRED = 'PNG_REQUIRED';
    public const PILOT_LIMIT = 5;
    public const IMAGE_PATH = 'images/m-[a-f0-9]{32}\.png';
    public const CHECKS = [
        'MEDIA_QUESTION_ALIGNMENT', 'MEDIA_DATA_ACCURACY', 'MEDIA_SOLUTION_ALIGNMENT',
        'MEDIA_READABILITY', 'MEDIA_ALT_TEXT', 'MEDIA_ANSWER_LEAK', 'MEDIA_RIGHTS', 'MEDIA_DUPLICATE',
    ];

    /** @param array<string,mixed> $settings */
    public static function rule(array $settings): string
    {
        return in_array(self::REQUIRED, array_column($settings['formats'], 'media'), true)
            ? self::RULE : AutQualityRule::BATCH;
    }

    /** @param array<string,mixed> $request */
    public static function verifyPlan(array $request): void
    {
        $groupContract = $request['quality_rule'] === Aut017Groups::RULE;
        $mediaRule = $groupContract ? self::rule($request['settings']) : $request['quality_rule'];
        $extended = $mediaRule === self::RULE;
        QueueDocument::check(
            $groupContract ? ($request['media_comparison'] ?? null) === Aut017Groups::COMPARISON
                : (!isset($request['media_comparison'])
                    || ($extended && $request['media_comparison'] === Aut017ComparisonMedia::VERSION)),
            'aut017_media_plan',
        );
        $formats = array_column($request['settings']['formats'], null, 'code');
        foreach ($request['plan'] as $slot) {
            QueueDocument::check(
                isset($formats[$slot['format_code']]) && ($extended
                    ? ($slot['media'] ?? null) === ($formats[$slot['format_code']]['media'] ?? self::NONE)
                    : !isset($slot['media'])),
                'aut017_media_plan',
            );
        }
    }

    /** @return list<string> */
    public static function checks(bool $hasImages): array
    {
        return $hasImages ? [...AutQualityRule::REQUIRED, ...self::CHECKS] : AutQualityRule::REQUIRED;
    }

    /** Identify an opaque PNG member in the image ZIP namespace. */
    public static function path(string $name): bool
    {
        return preg_match('~\A' . self::IMAGE_PATH . '\z~', $name) === 1;
    }

    /**
     * @param array<string,mixed> $question
     * @param array<string,string> $codes
     * @return array<string,mixed>
     */
    public static function replaceCodes(array $question, array $codes): array
    {
        foreach (['body', 'explanation'] as $field) {
            $question[$field] = strtr($question[$field], $codes);
            foreach ($question['choices'] as &$choice) {
                $choice[$field] = strtr($choice[$field], $codes);
            }
            unset($choice);
        }

        return $question;
    }

    /**
     * @param array<string,mixed> $question
     * @param list<array<string,mixed>> $figures
     * @return array{visible:list<array<string,mixed>>,hidden:list<array<string,mixed>>}
     */
    public static function presentation(array $question, array $figures, bool $sharedVisible = false): array
    {
        $images = [];
        foreach ($figures as $figure) {
            $asset = $figure['asset'];
            $images[$asset['code']] = ['url' => '/img/questions/preview.png', 'alt' => $asset['alt_text']];
        }
        $parser = new QuestionMarkdown($images);
        $withoutImages = new QuestionMarkdown();
        $visible = $hidden = [];
        foreach (['body', 'explanation'] as $field) {
            $codes = [];
            foreach ([$question[$field], ...array_column($question['choices'], $field)] as $value) {
                $plain = preg_replace('~!\[\]\(media:m-[a-f0-9]{32}\)~', '画像', $value) ?? $value;
                QueueDocument::check(
                    !str_contains($value, "\0") && $parser->render($value)['violations'] === []
                    && $withoutImages->render($plain)['violations'] === [],
                    'aut017_question',
                );
                $codes = [...$codes, ...$parser->mediaCodes($value)];
            }
            if ($field === 'body') {
                $visible = $codes;
            } else {
                $hidden = $codes;
            }
        }
        QueueDocument::check(($visible !== [] || $sharedVisible)
            && !array_diff(array_keys($images), [...$visible, ...$hidden]), 'aut017_media_reference');
        $present = ['visible' => [], 'hidden' => []];
        foreach ($figures as $figure) {
            $asset = $figure['asset'];
            $code = $asset['code'];
            $side = in_array($code, $visible, true) ? 'visible' : 'hidden';
            $present[$side][] = ['code' => $code, 'file' => $asset['file']] + $figure['bytes'];
        }

        return $present;
    }

    /**
     * Rebuild generated media codes from the fixed attempt and match every recorded original.
     *
     * @param array<string,mixed> $row
     * @param array<string,mixed> $draft
     * @param array<string,mixed> $binding
     * @param array<string,string> $files
     * @return list<string> Evidence image paths owned by this slot revision.
     */
    public static function verifyFigures(
        array $row,
        array $draft,
        array $binding,
        int|string $number,
        array $files,
    ): array {
        $figures = $row['figures'] ?? null;
        $sources = $draft['figures'] ?? null;
        QueueDocument::check(is_array($figures) && array_is_list($figures) && is_array($sources)
            && array_is_list($sources) && count($figures) >= 1 && count($figures) <= 4
            && count($figures) === count($sources), 'aut017_media_reference');
        $paths = [];
        foreach ($figures as $i => $figure) {
            $source = $sources[$i];
            $suffix = $number . '/' . $row['revision'] . '/' . ($i + 1);
            $code = 'm-' . substr(hash('sha256', $binding['attempt_id'] . '/' . $suffix), 0, 32);
            $file = 'images/' . $code . '.png';
            QueueDocument::check(is_array($source) && count($source) === 4 && ($source['origin'] ?? null) === 'ORIGINAL'
                && is_array($source['data'] ?? null) && isset($draft['media'][$i])
                && $draft['media'][$i] === 'figure-' . ($i + 1)
                && Aut017Quality::texts($source, ['alt_text', 'rights_notes'])
                && mb_strlen($source['alt_text']) <= 200, 'aut017_media_rights');
            $asset = ['code' => $code, 'file' => $file,
                'alt_text' => $source['alt_text'], 'rights_notes' => $source['rights_notes']];
            $bytes = $files[$file] ?? '';
            QueueDocument::check(Aut017Quality::same($figure, [
                'asset' => $asset, 'method' => Aut017Figure::METHOD,
                'bytes' => ['size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)],
            ]) && $bytes !== '', 'aut017_media_reference');
            try {
                ImportPackage::checkImage($file, $bytes);
            } catch (AdminDenied) {
                throw new DriveFailure('aut017_media_image');
            }
            QueueDocument::check(
                Aut017Figure::matches(Aut017Figure::render($source['data']), $bytes),
                'aut017_media_image',
            );
            $paths[] = $file;
        }

        return $paths;
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,mixed> $draft
     * @param array<string,mixed> $binding
     * @param array<string,string> $files
     * @return list<string>
     */
    public static function verify(array $row, array $draft, array $binding, int $number, array $files): array
    {
        $paths = self::verifyFigures($row, $draft, $binding, $number, $files);
        $question = $row['question'];
        [$shared, $images] = Aut017Groups::blindMaterial($row);
        $present = self::presentation($question, $row['figures'], $images !== []);
        $present['visible'] = [...$present['visible'], ...$images];
        if (($row['state'] ?? null) === 'FAIL' && ($row['reason'] ?? null) === 'revision did not change the question') {
            QueueDocument::check(
                !isset($row['blind']) && !isset($row['answer']) && !isset($row['disclosure']),
                'aut017_media_evidence',
            );

            return $paths;
        }
        $mapping = $row['mapping'] ?? [];
        $blind = $row['blind'] ?? [];
        QueueDocument::check(
            array_is_list($mapping) && count($mapping) === count($question['choices'])
            && preg_match('/\AQ-[a-f0-9]{32}\z/', $blind['question_id'] ?? '') === 1,
            'aut017_media_evidence',
        );
        $expected = array_intersect_key($question, array_flip(['body', 'question_type', 'required_selection_count']))
            + ['question_id' => $blind['question_id'], 'choices' => [], 'images' => $present['visible']] + $shared;
        $ids = [];
        foreach ($question['choices'] as $index => $choice) {
            $id = $mapping[$index]['id'] ?? '';
            QueueDocument::check(preg_match('/\AC-[a-f0-9]{32}\z/', $id) === 1 && !isset($ids[$id])
                && ($mapping[$index]['code'] ?? null) === $choice['code'], 'aut017_media_evidence');
            $ids[$id] = true;
            $expected['choices'][] = ['id' => $id, 'body' => $choice['body']];
        }
        $answer = $row['answer'] ?? null;
        QueueDocument::check(
            Aut017Quality::same($blind, $expected)
            && (!isset($row['unavailable_answer']) || $answer === null)
            && ($answer === null || Aut017Quality::same($answer['input'] ?? null, $expected)
                && self::seen($present['visible'], $answer['response']['output']))
            && (!isset($row['disclosure']) || $answer !== null
                && Aut017Quality::same($row['disclosure']['images'] ?? null, $present['hidden'])),
            'aut017_media_evidence',
        );
        if (($row['state'] ?? null) === 'PASS' && $shared === []) {
            QueueDocument::check(self::seen(
                [...$present['visible'], ...$present['hidden']],
                $row['review']['output'] ?? [],
            ), 'aut017_media_evidence');
        }

        return $paths;
    }

    /**
     * @param list<array<string,mixed>> $images
     * @param array<string,mixed> $output
     */
    public static function seen(array $images, array $output): bool
    {
        return Aut017Quality::same($output['images_seen'] ?? null, array_column($images, 'sha256', 'code'));
    }
}
