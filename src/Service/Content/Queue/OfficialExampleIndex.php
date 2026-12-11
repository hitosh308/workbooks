<?php
declare(strict_types=1);

namespace App\Service\Content\Queue;

use App\Service\Content\AutContentPackage;
use App\Service\Content\ImportPackage;
use DateTimeImmutable;
use WorkbooksPrivateJson;

/** Verify the independently approved inventory and bind the matching comparison projection. */
final readonly class OfficialExampleIndex
{
    /**
     * @var array<string,mixed>
     */
    private array $population;

    /** Read only the approved local inventory and the original bytes it identifies. */
    public function __construct(string $private, QueueProfile $profile)
    {
        $home = $private . '/aut-official';
        WorkbooksPrivateJson::directory($home, writable: false);
        $index = QueueDocument::read($home . '/index.json');
        $identity = $profile->identity();
        $public = $profile->officialMode === QueueProfile::PUBLIC_REFERENCE;
        QueueDocument::check(ImportPackage::digest($index) === $profile->officialIndex
            && ($index['format'] ?? null) === ($public
                ? 'aut-official-public-reference-1' : 'aut-official-example-index-1')
            && ($index['status'] ?? null) === 'VERIFIED'
            && ($index['certification'] ?? null) === $identity['certification']
            && ($index['exam'] ?? null) === $identity['exam']
            && is_string($index['basis'] ?? null) && trim($index['basis']) !== ''
            && is_string($index['acquired_at'] ?? null)
            && AutContentPackage::instant($index['acquired_at']) <= new DateTimeImmutable()
            && is_array($index['sources'] ?? null) && array_is_list($index['sources']) && $index['sources'] !== []
            && is_int($index['count'] ?? null) && $index['count'] >= 0 && $index['count'] <= 500, 'official_index');

        if ($public) {
            self::checkPublicIndex($index);
            $this->population = $index;

            return;
        }

        $rows = [];
        foreach ($index['sources'] as $source) {
            QueueDocument::check(is_array($source), 'official_index');
            $this->checkSource($home, $source);
            foreach ($source['examples'] as $entry) {
                QueueDocument::check(is_array($entry) && QueueDocument::code($entry['id'] ?? null)
                    && !isset($rows[$entry['id']])
                    && is_string($entry['example_number'] ?? null) && trim($entry['example_number']) !== ''
                    && is_string($entry['location'] ?? null) && trim($entry['location']) !== ''
                    && is_int($entry['revision'] ?? null) && $entry['revision'] >= 1
                    && is_string($entry['body'] ?? null) && trim($entry['body']) !== ''
                    && is_array($entry['choices'] ?? null) && array_is_list($entry['choices']) && $entry['choices']
                    && !array_filter($entry['choices'], static fn($choice) => !is_string($choice)
                        || trim($choice) === ''), 'official_index');
                $projection = array_intersect_key($entry, array_flip(['id', 'revision', 'body', 'choices']));
                $projection['choices'] = array_map(
                    static fn(string $choice): array => ['body' => $choice],
                    $projection['choices'],
                );
                $rows[$entry['id']] = $projection + ['sha256' => ImportPackage::digest($projection)];
            }
        }
        QueueDocument::check(count($rows) === $index['count'], 'official_index');
        ksort($rows, SORT_STRING);
        $this->population = [
            'format' => 'aut-comparison-population-1', 'population' => 'official_examples',
            'certification' => $index['certification'], 'exam' => $index['exam'], 'basis' => $index['basis'],
            'acquired_at' => $index['acquired_at'], 'rows' => array_values($rows),
        ];
    }

    /** @return array<string,mixed> */
    public function population(): array
    {
        return $this->population;
    }

    /**
     * Accept only a complete inventory of identifiers and permission to consult the public sources.
     *
     * @param array<string,mixed> $index
     */
    private static function checkPublicIndex(array $index): void
    {
        $sources = $examples = [];
        $acquired = AutContentPackage::instant($index['acquired_at']);
        QueueDocument::check(!array_diff_key($index, array_flip([
            'format', 'status', 'certification', 'exam', 'basis', 'acquired_at', 'count', 'sources',
        ])), 'official_index');
        foreach ($index['sources'] as $source) {
            QueueDocument::check(is_array($source) && !array_diff_key($source, array_flip([
                'id', 'url', 'scope', 'edition', 'terms', 'checked_at', 'checked_by',
                'result', 'count', 'examples',
            ])) && QueueDocument::code($source['id'] ?? null) && !isset($sources[$source['id']])
                && self::publicUrl($source['url'] ?? null)
                && self::text($source['scope'] ?? null) && self::text($source['edition'] ?? null)
                && self::text($source['terms'] ?? null) && self::text($source['checked_by'] ?? null)
                && ($source['result'] ?? null) === 'REFERENCE_PERMITTED'
                && is_string($source['checked_at'] ?? null)
                && AutContentPackage::instant($source['checked_at']) <= $acquired
                && is_array($source['examples'] ?? null) && array_is_list($source['examples'])
                && ($source['count'] ?? null) === count($source['examples']), 'official_index');
            $sources[$source['id']] = true;
            foreach ($source['examples'] as $example) {
                QueueDocument::check(is_array($example) && !array_diff_key($example, array_flip([
                    'id', 'example_number', 'location',
                ])) && QueueDocument::code($example['id'] ?? null) && !isset($examples[$example['id']])
                    && self::text($example['example_number'] ?? null)
                    && self::text($example['location'] ?? null), 'official_index');
                $examples[$example['id']] = true;
            }
        }
        QueueDocument::check(count($examples) === $index['count'], 'official_index');
    }

    /** Check the recorded URL without contacting it. */
    private static function publicUrl(mixed $value): bool
    {
        $url = is_string($value) ? parse_url($value) : false;

        return is_array($url) && ($url['scheme'] ?? null) === 'https' && !empty($url['host'])
            && !isset($url['user']) && !isset($url['pass']);
    }

    /** Require a reason or identifier with visible content. */
    private static function text(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }

    /** @param array<string,mixed> $source */
    private function checkSource(string $home, array $source): void
    {
        $url = is_string($source['url'] ?? null) ? parse_url($source['url']) : false;
        QueueDocument::check(is_array($url) && ($url['scheme'] ?? null) === 'https' && !empty($url['host'])
            && !isset($url['user']) && !isset($url['pass'])
            && is_string($source['edition'] ?? null) && trim($source['edition']) !== ''
            && is_string($source['terms'] ?? null) && trim($source['terms']) !== ''
            && is_string($source['acquired_at'] ?? null)
            && AutContentPackage::instant($source['acquired_at']) <= new DateTimeImmutable()
            && QueueDocument::digest($source['sha256'] ?? null)
            && ($source['original'] ?? null) === 'sha-' . $source['sha256']
            && is_int($source['size'] ?? null) && $source['size'] > 0 && $source['size'] <= 33554432
            && is_array($source['examples'] ?? null) && array_is_list($source['examples'])
            && ($source['count'] ?? null) === count($source['examples']), 'official_index');
        $original = WorkbooksPrivateJson::open($home . '/' . $source['original']);
        try {
            $hash = hash_init('sha256');
            $size = hash_update_stream($hash, $original, $source['size'] + 1);
            QueueDocument::check(
                $size === $source['size'] && hash_final($hash) === $source['sha256'],
                'official_original',
            );
        } finally {
            fclose($original);
        }
    }
}
