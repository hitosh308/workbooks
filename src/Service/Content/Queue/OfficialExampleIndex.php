<?php
declare(strict_types=1);

namespace App\Service\Content\Queue;

use App\Poc07\AtomicFile;
use App\Service\Content\AutContentPackage;
use App\Service\Content\ImportPackage;
use App\Service\Drive\DriveFailure;
use App\Service\Drive\DriveSettings;
use DateTimeImmutable;
use RuntimeException;
use WorkbooksPrivateJson;

/** Verify the independently approved inventory and bind the matching comparison projection. */
final readonly class OfficialExampleIndex
{
    /**
     * @var array<string,mixed>
     */
    private array $population;
    /**
     * @var array<string,mixed>
     */
    private array $index;
    private string $home;

    /**
     * Read the legacy index, a pair-specific index, or the original already sealed at issuance.
     *
     * @param \App\Service\Content\Queue\QueueProfile|array<string,mixed> $profile
     * @param array<string,mixed>|null $frozen
     */
    public function __construct(
        string $private,
        QueueProfile|array $profile,
        ?array $frozen = null,
        ?string $candidateOriginals = null,
    ) {
        $home = $private . '/aut-official';
        $identity = $profile instanceof QueueProfile ? $profile->identity() : $profile;
        $mode = $profile instanceof QueueProfile ? $profile->officialMode : ($profile['official_mode'] ?? null);
        $sha = $profile instanceof QueueProfile ? $profile->officialIndex : ($profile['official_index_sha256'] ?? null);
        QueueDocument::check(
            QueueDocument::code($identity['certification'] ?? null)
            && QueueDocument::examCode($identity['exam'] ?? null) && QueueDocument::digest($sha)
            && in_array($mode, [QueueProfile::PUBLIC_REFERENCE, QueueProfile::RETAINED_ORIGINAL], true),
            'official_index',
        );
        if (is_array($profile)) {
            $home .= '/' . $identity['certification'] . '/' . $identity['exam'];
        }
        $this->home = $home;
        if ($frozen === null) {
            try {
                WorkbooksPrivateJson::directory($home, writable: false);
                $index = QueueDocument::read($home . '/index.json');
            } catch (RuntimeException) {
                throw new DriveFailure('official_index');
            }
        } else {
            $index = $frozen;
        }
        $public = $mode === QueueProfile::PUBLIC_REFERENCE;
        QueueDocument::check(ImportPackage::digest($index) === $sha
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
        $this->index = $index;

        if ($public) {
            self::checkPublicIndex($index);
            $this->population = $index;

            return;
        }

        $rows = [];
        foreach ($index['sources'] as $source) {
            QueueDocument::check(is_array($source), 'official_index');
            self::checkSource($source);
            $path = match (true) {
                $candidateOriginals !== null => $candidateOriginals . '/' . $source['original'],
                $frozen === null => $home . '/' . $source['original'],
                default => $private . '/aut-official-original-' . $source['sha256'],
            };
            self::original($source, $path);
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

    /** @return array<string,mixed> The verified index whose logical digest was approved. */
    public function preserve(string $private): array
    {
        if ($this->index['format'] === 'aut-official-example-index-1') {
            foreach ($this->index['sources'] as $source) {
                $path = $private . '/aut-official-original-' . $source['sha256'];
                if (DriveSettings::exists($path)) {
                    self::original($source, $path);
                } else {
                    $bytes = self::original($source, $this->home . '/' . $source['original']);
                    try {
                        AtomicFile::replace($path, $bytes);
                    } catch (RuntimeException) {
                        throw new DriveFailure('queue_storage', retryable: true);
                    }
                }
            }
        }

        return $this->index;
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
    private static function checkSource(array $source): void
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
    }

    /** @param array<string,mixed> $source */
    public static function original(array $source, string $path): string
    {
        try {
            $bytes = QueueDocument::readBytes($path, $source['size']);
        } catch (RuntimeException) {
            throw new DriveFailure('official_original');
        }
        QueueDocument::check(
            strlen($bytes) === $source['size'] && hash('sha256', $bytes) === $source['sha256'],
            'official_original',
        );

        return $bytes;
    }
}
