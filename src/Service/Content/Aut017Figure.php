<?php
declare(strict_types=1);

namespace App\Service\Content;

use App\Service\Content\Queue\QueueDocument;
use App\Service\Drive\DriveFailure;
use GdImage;

/** Fixed GD renderer for bounded original diagrams. The source contains only labels, values and edges. */
final class Aut017Figure
{
    public const METHOD = 'gd-figure-1';
    private const WIDTH = 640;
    private const HEIGHT = 400;

    /** @param array<string,mixed> $source */
    public static function render(array $source): string
    {
        $image = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        QueueDocument::check($image instanceof GdImage, 'aut017_media_render');
        imagefill($image, 0, 0, 0xffffff);
        $title = self::label($source['title'] ?? null, 65);
        self::labelAt($image, 32, 20, $title);
        match ($source['kind'] ?? null) {
            'bar', 'scatter' => self::chart($image, $source),
            'diagram' => self::diagram($image, $source),
            default => throw new DriveFailure('aut017_media_source'),
        };

        return self::encode($image);
    }

    /** Check the PNG against a fresh rendering, independent of PNG compression. */
    public static function matches(string $expected, string $raw): bool
    {
        if (!self::plainPng($raw)) {
            return false;
        }
        $image = imagecreatefromstring($raw);
        if (!$image || imagesx($image) !== self::WIDTH || imagesy($image) !== self::HEIGHT) {
            return false;
        }
        $reference = imagecreatefromstring($expected);
        QueueDocument::check($reference instanceof GdImage, 'aut017_media_render');

        return self::encode($reference) === self::encode($image);
    }

    /** Accept only the PNG chunks written by the fixed renderer and an exact end of stream. */
    private static function plainPng(string $bytes): bool
    {
        $length = strlen($bytes);
        $offset = 8;
        while ($offset + 12 <= $length) {
            $size = unpack('Nsize', $bytes, $offset)['size'] ?? 0;
            $tag = substr($bytes, $offset + 4, 4);
            if (!in_array($tag, ['IHDR', 'pHYs', 'IDAT', 'IEND'], true) || $offset + 12 + $size > $length) {
                return false;
            }
            $offset += 12 + $size;
            if ($tag === 'IEND') {
                return $size === 0 && $offset === $length;
            }
        }

        return false;
    }

    /** Encode a metadata-free true-color PNG with fixed compression. */
    private static function encode(GdImage $image): string
    {
        ob_start();
        try {
            QueueDocument::check(imagepng($image, null, 6), 'aut017_media_render');

            return (string)ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    /** @param array<string,mixed> $source */
    private static function chart(GdImage $image, array $source): void
    {
        self::keys($source, ['kind', 'title', 'x_label', 'y_label', 'points']);
        $points = self::items($source['points'], $source['kind'] === 'bar' ? 8 : 40);
        $bar = $source['kind'] === 'bar';
        $xLabel = self::label($source['x_label'], 32);
        $yLabel = self::label($source['y_label'], 32);
        $x = $y = [];
        foreach ($points as $point) {
            QueueDocument::check(
                is_array($point) && array_is_list($point) && count($point) === 2,
                'aut017_media_source',
            );
            $x[] = $bar ? self::label($point[0], 7) : self::number($point[0]);
            $y[] = self::number($point[1]);
        }
        QueueDocument::check(!$bar || count(array_unique($x)) === count($x), 'aut017_media_source');
        $maxY = (int)ceil(max(4, ...$y) / 4) * 4;
        $maxX = $bar ? count($x) : (int)ceil(max(4, ...array_map(intval(...), $x)) / 4) * 4;
        for ($step = 0; $step <= 4; $step++) {
            $height = 324 - 61 * $step;
            imageline($image, 78, $height, 590, $height, 0xc6d3df);
            self::labelAt($image, 12, $height - 8, (string)($maxY * $step / 4));
            if (!$bar) {
                $position = 78 + 128 * $step;
                imageline($image, $position, 80, $position, 324, 0xc6d3df);
                self::labelAt($image, $position - 8, 332, (string)($maxX * $step / 4));
            }
        }
        imageline($image, 78, 80, 78, 324, 0x182a3a);
        imageline($image, 78, 324, 590, 324, 0x182a3a);
        self::labelAt($image, 78, 47, $yLabel);
        self::labelAt($image, 220, 365, $xLabel);
        foreach ($y as $i => $value) {
            $height = 324 - (int)round(244 * $value / $maxY);
            if ($bar) {
                $position = 78 + (int)round(512 * ($i + 0.5) / $maxX);
                imagefilledrectangle($image, $position - 18, $height, $position + 18, 324, 0x176a94);
                self::labelAt($image, $position - (int)(strlen((string)$x[$i]) * 4.5), 332, (string)$x[$i]);
            } else {
                $position = 78 + (int)round(512 * (int)$x[$i] / $maxX);
                imagefilledellipse($image, $position, $height, 11, 11, 0x176a94);
            }
        }
    }

    /** @param array<string,mixed> $source */
    private static function diagram(GdImage $image, array $source): void
    {
        self::keys($source, ['kind', 'title', 'nodes', 'edges']);
        $nodes = self::items($source['nodes'], 9);
        $edges = self::items($source['edges'], 18);
        $positions = $occupied = [];
        foreach ($nodes as $node) {
            QueueDocument::check(is_array($node), 'aut017_media_source');
            self::keys($node, ['id', 'label', 'column', 'row']);
            $column = self::number($node['column']);
            $row = self::number($node['row']);
            $id = self::label($node['id'], 8);
            $position = "$column/$row";
            QueueDocument::check($column < 3 && $row < 3
                && !isset($positions[$id]) && !isset($occupied[$position]), 'aut017_media_source');
            $occupied[$position] = true;
            $positions[$id] = [110 + 210 * $column, 102 + 110 * $row, self::label($node['label'], 17)];
        }
        foreach ($edges as $edge) {
            QueueDocument::check(is_array($edge) && array_is_list($edge) && count($edge) === 2
                && is_string($edge[0]) && is_string($edge[1]) && $edge[0] !== $edge[1]
                && isset($positions[$edge[0]], $positions[$edge[1]]), 'aut017_media_source');
            [$x1, $y1] = $positions[$edge[0]];
            [$x2, $y2] = $positions[$edge[1]];
            $dx = $x2 - $x1;
            $dy = $y2 - $y1;
            $clip = 1 / max(abs($dx) / 84, abs($dy) / 26);
            $angle = atan2($dy, $dx);
            $endX = (int)round($x2 - $clip * $dx);
            $endY = (int)round($y2 - $clip * $dy);
            imageline($image, $x1, $y1, $endX, $endY, 0x182a3a);
            imagefilledpolygon($image, [
                $endX, $endY,
                (int)round($endX - 16 * cos($angle - 0.42)), (int)round($endY - 16 * sin($angle - 0.42)),
                (int)round($endX - 16 * cos($angle + 0.42)), (int)round($endY - 16 * sin($angle + 0.42)),
            ], 0x182a3a);
        }
        foreach ($positions as [$x, $y, $label]) {
            imagefilledrectangle($image, $x - 83, $y - 25, $x + 83, $y + 25, 0xe5f3fb);
            imagerectangle($image, $x - 83, $y - 25, $x + 83, $y + 25, 0x176a94);
            self::labelAt($image, $x - (int)(strlen($label) * 4.5), $y - 8, $label);
        }
    }

    /** Draw a legible label with the fixed GD bitmap font. */
    private static function labelAt(GdImage $image, int $x, int $y, string $label): void
    {
        imagestring($image, 5, $x, $y, $label, 0x182a3a);
    }

    /** Limit labels to the glyphs in the fixed font. */
    private static function label(mixed $value, int $max): string
    {
        QueueDocument::check(is_string($value) && trim($value) !== '' && strlen($value) <= $max
            && preg_match('/\A[ -~]+\z/', $value) === 1, 'aut017_media_source');

        return $value;
    }

    /** Validate a bounded, nonnegative integer from the figure source. */
    private static function number(mixed $value): int
    {
        QueueDocument::check(is_int($value) && $value >= 0 && $value <= 10000, 'aut017_media_source');

        return $value;
    }

    /** @return list<mixed> */
    private static function items(mixed $value, int $max): array
    {
        QueueDocument::check(is_array($value) && array_is_list($value)
            && count($value) >= 1 && count($value) <= $max, 'aut017_media_source');

        return $value;
    }

    /**
     * @param array<mixed> $value
     * @param list<string> $keys
     */
    private static function keys(array $value, array $keys): void
    {
        QueueDocument::check(
            count($value) === count($keys) && !array_diff($keys, array_keys($value)),
            'aut017_media_source',
        );
    }
}
