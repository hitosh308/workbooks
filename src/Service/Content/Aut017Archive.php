<?php
declare(strict_types=1);

namespace App\Service\Content;

use App\Service\Admin\AdminDenied;
use App\Service\Content\Queue\QueueDocument;
use App\Service\Drive\DriveFailure;
use Opis\JsonSchema\Validator;
use Throwable;
use ZipArchive;

final class Aut017Archive
{
    public const MIB = 1048576;
    public const RESULT = 'aut018-result-1';

    /**
     * Inspect bounded members in memory, with no extraction to paths supplied in the ZIP.
     *
     * @param callable(string):int $limit Maximum size, or zero for an unexpected member.
     * @return array<string,string>
     */
    public static function members(string $path, int $expanded, int $count, callable $limit): array
    {
        QueueDocument::check(file_get_contents($path, false, null, 0, 4) === "PK\x03\x04", 'aut017_zip');
        $zip = new ZipArchive();
        QueueDocument::check($zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true, 'aut017_zip');
        try {
            QueueDocument::check($zip->numFiles > 0 && $zip->numFiles <= $count, 'aut017_zip');
            $entries = $files = [];
            $size = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->statIndex($i);
                $os = $mode = 0;
                QueueDocument::check(
                    $entry !== false && $zip->getExternalAttributesIndex($i, $os, $mode),
                    'aut017_zip',
                );
                $name = $entry['name'];
                $size += $entry['size'];
                QueueDocument::check(
                    !isset($entries[$name]) && $entry['size'] > 0 && $entry['size'] <= $limit($name)
                    && $size <= $expanded && $entry['encryption_method'] === ZipArchive::EM_NONE
                    && in_array($entry['comp_method'], [ZipArchive::CM_STORE, ZipArchive::CM_DEFLATE], true)
                    && ($os !== ZipArchive::OPSYS_UNIX || in_array(($mode >> 16) & 0170000, [0, 0100000], true))
                    && ($os !== ZipArchive::OPSYS_DOS || ($mode & 0x18) === 0),
                    'aut017_zip',
                );
                $entries[$name] = $entry;
            }
            foreach ($entries as $name => $entry) {
                $bytes = $zip->getFromIndex($entry['index'], $entry['size'] + 1);
                QueueDocument::check(is_string($bytes) && strlen($bytes) === $entry['size']
                    && crc32($bytes) === $entry['crc'], 'aut017_zip');
                $files[$name] = $bytes;
            }

            return $files;
        } finally {
            $zip->close();
        }
    }

    /**
     * @return array{manifest:array<string,mixed>,files:array<string,string>}
     */
    public static function submission(string $path, bool $evidence): array
    {
        $limit = ($evidence ? 32 : 8) * self::MIB;
        QueueDocument::check(filesize($path) <= $limit, 'capacity');
        $files = self::members(
            $path,
            ($evidence ? 32 : 16) * self::MIB,
            $evidence ? 1003 : 102,
            static fn(string $name): int => match (true) {
                $name === 'manifest.json' => ($evidence ? 4 : 2) * self::MIB,
                !$evidence && $name === 'content.json' => 2 * self::MIB,
                $evidence && preg_match('~\A(?:result\.json|inputs\.json|slots/[1-9][0-9]{0,2}/[12]\.json)\z~', $name)
                    === 1 => 32 * self::MIB,
                Aut017Media::path($name) => 2 * self::MIB,
                default => 0,
            },
        );
        $raw = $files['manifest.json'] ?? '';
        $base = $evidence ? 'evidence' : 'completion';
        $version = match (self::document($raw)['format'] ?? null) {
            "aut017-$base-3" => 3,
            "aut017-$base-2" => 2,
            default => 1,
        };
        $manifest = self::document($raw, $base, version: $version);
        QueueDocument::check(
            $version === Aut017Groups::version($manifest['binding']['quality_rule']),
            'aut017_binding',
        );
        unset($files['manifest.json']);
        QueueDocument::check(count($files) === count($manifest['files']), 'aut017_zip_members');
        foreach ($manifest['files'] as $name => $reference) {
            self::match($files[$name] ?? '', $reference);
        }

        return compact('manifest', 'files');
    }

    /** @return array{manifest:array<string,mixed>,files:array<string,string>} */
    public static function result(string $path): array
    {
        QueueDocument::check(filesize($path) <= 32 * self::MIB, 'capacity');
        $files = self::members($path, 32 * self::MIB, 1002, static fn(string $name): int => match (true) {
            $name === 'manifest.json' => 4 * self::MIB,
            $name === 'inputs.json', preg_match('~\Aslots/[1-9][0-9]{0,2}/[12]\.json\z~', $name) === 1
                => 32 * self::MIB,
            Aut017Media::path($name) => 2 * self::MIB,
            default => 0,
        });
        $manifest = self::document($files['manifest.json'] ?? '', 'single-result');
        unset($files['manifest.json']);
        QueueDocument::check(count($files) === count($manifest['files']), 'aut017_zip_members');
        foreach ($manifest['files'] as $name => $reference) {
            self::match($files[$name] ?? '', $reference);
        }

        return compact('manifest', 'files');
    }

    /** @return array<string,mixed> */
    public static function document(
        string $bytes,
        ?string $schema = null,
        string $fragment = '',
        int $version = 1,
    ): array {
        try {
            $value = AutContentArchive::decode($bytes);
            if ($schema !== null) {
                $validator = new Validator();
                $resolver = $validator->resolver();
                QueueDocument::check($resolver !== null, 'aut017_schema');
                foreach (['completion', 'evidence', 'queue', 'day', 'request'] as $name) {
                    $resolver->registerFile(
                        "https://schemas.workbooks.invalid/content/aut017-$name-1.schema.json",
                        dirname(__DIR__, 3) . "/resources/content/aut017-$name-1.schema.json",
                    );
                }
                foreach (['completion', 'evidence'] as $name) {
                    $resolver->registerFile(
                        "https://schemas.workbooks.invalid/content/aut017-$name-2.schema.json",
                        dirname(__DIR__, 3) . "/resources/content/aut017-$name-2.schema.json",
                    );
                }
                foreach (['completion', 'evidence', 'request'] as $name) {
                    $resolver->registerFile(
                        "https://schemas.workbooks.invalid/content/aut017-$name-3.schema.json",
                        dirname(__DIR__, 3) . "/resources/content/aut017-$name-3.schema.json",
                    );
                }
                $resolver->registerFile(
                    'https://schemas.workbooks.invalid/content/aut018-request-1.schema.json',
                    dirname(__DIR__, 3) . '/resources/content/aut018-request-1.schema.json',
                );
                $resolver->registerFile(
                    'https://schemas.workbooks.invalid/content/aut018-result-1.schema.json',
                    dirname(__DIR__, 3) . '/resources/content/aut018-result-1.schema.json',
                );
                $resolver->registerFile(
                    'https://schemas.workbooks.invalid/content/import.schema.json',
                    dirname(__DIR__, 3) . '/resources/content/import.schema.json',
                );
                foreach ([1, 2] as $catalogVersion) {
                    $name = "certification-catalog-$catalogVersion.schema.json";
                    $resolver->registerFile(
                        "https://schemas.workbooks.invalid/catalog/$name",
                        dirname(__DIR__, 3) . "/resources/catalog/$name",
                    );
                }
                QueueDocument::check($validator->validate(
                    $value,
                    'https://schemas.workbooks.invalid/content/' . match ($schema) {
                        'single-request' => "aut018-request-1.schema.json$fragment",
                        'single-result' => "aut018-result-1.schema.json$fragment",
                        default => "aut017-$schema-$version.schema.json$fragment",
                    },
                )->isValid(), 'aut017_schema');
            }

            return QueueDocument::decode($bytes);
        } catch (DriveFailure $error) {
            throw $error;
        } catch (Throwable) {
            throw new DriveFailure('aut017_schema');
        }
    }

    /** @param array<string,mixed> $reference */
    public static function match(string $bytes, array $reference): void
    {
        QueueDocument::check($bytes !== '' && strlen($bytes) === $reference['size']
            && hash('sha256', $bytes) === $reference['sha256'], 'aut017_member_hash');
    }

    /** @param array<string,string> $images PNG members already read from a bounded archive. */
    public static function content(string $bytes, array $images = [], bool $groups = false): ImportPackage
    {
        self::document($bytes);
        try {
            return ImportPackage::validateFiles(['content.json' => $bytes] + $images, allowGroups: $groups);
        } catch (AdminDenied) {
            throw new DriveFailure('aut017_content');
        }
    }

    /**
     * Build the existing S050 document from slot originals.
     *
     * @param array<string,mixed> $binding
     * @param list<array<string,mixed>> $questions
     * @param list<array<string,mixed>> $inclusions
     * @param list<array<string,mixed>>|null $groups
     * @param list<array<string,mixed>> $assets
     * @param array<string,string> $images
     */
    public static function projectContent(
        array $binding,
        array $questions,
        array $inclusions,
        ?array $groups,
        array $assets,
        array $images,
    ): ImportPackage {
        $counts = ['questions' => count($questions), 'exam_questions' => count($inclusions)];
        if ($groups !== null) {
            $counts['question_groups'] = count($groups);
            $counts['group_members'] = array_sum(array_map(
                static fn(array $group): int => count($group['members']),
                $groups,
            ));
        }
        $document = [
            'manifest' => [
                'package_id' => $binding['attempt_id'], 'schema_version' => $groups === null ? '1.0' : '1.1',
                'created_at' => $binding['started_at'],
                'created_by' => 'shikakumo-preregistration', 'files' => ['content.json', ...array_keys($images)],
                'expected_counts' => $counts + ($assets === [] ? [] : ['media_assets' => count($assets)]),
            ],
            'questions' => $questions,
            'exam_questions' => $inclusions,
        ] + ($groups === null ? [] : ['question_groups' => $groups])
          + ($assets === [] ? [] : ['media_assets' => $assets]);

        return ImportPackage::validateFiles(
            ['content.json' => json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)] + $images,
            allowGroups: $groups !== null,
        );
    }
}
