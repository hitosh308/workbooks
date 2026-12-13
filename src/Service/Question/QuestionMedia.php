<?php
declare(strict_types=1);

namespace App\Service\Question;

use Cake\Database\Connection;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Response;
use finfo;
use function Cake\Core\env;

/**
 * Resolves only Markdown references in the fields the learner may read.
 *
 * @phpstan-type Asset array{media_type:string,storage_path:?string,alt_text:?string,mime_type:?string,
 *     content_hash:?string,external_provider:?string,external_media_id:?string}
 */
final class QuestionMedia
{
    /** @param \Cake\Database\Connection $db Catalog connection. */
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * @param int $version Pinned problem version.
     * @param list<string> $questionFields Prompt and choice bodies.
     * @param list<string> $explanationFields Authorized explanation fields.
     * @return array<string,Asset>
     */
    public function visible(int $version, array $questionFields, array $explanationFields, bool $preview = false): array
    {
        $parser = new QuestionMarkdown();
        $public = array_merge(...array_map($parser->mediaCodes(...), $questionFields));
        $revealed = array_merge(...array_map($parser->mediaCodes(...), $explanationFields));
        $codes = array_values(array_unique(array_merge($public, $revealed)));
        if (!$codes) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($codes), '?'));
        $rows = $this->db->execute(
            "SELECT asset.code, asset.media_type, asset.storage_path, asset.alt_text, asset.mime_type,
                    asset.content_hash, asset.external_provider, asset.external_media_id
             FROM question_version_media link JOIN media_assets asset ON asset.id = link.media_asset_id
             WHERE link.question_version_id = ? AND asset.code IN ($marks)
                AND (asset.status = 'PUBLISHED' OR (?=1 AND asset.status = 'DRAFT'))
                AND TRIM(asset.rights_notes) <> ''",
            [$version, ...$codes, (int)$preview],
        )->fetchAll('assoc');
        $visible = [];
        foreach ($rows as $row) {
            $code = $row['code'];
            if ($row['media_type'] === 'IMAGE' && trim((string)$row['alt_text']) !== '') {
                $visible[$code] = $row;
            } elseif (
                $row['media_type'] === 'VIDEO' && in_array($code, $revealed, true) && $this->video($row) !== null
            ) {
                $visible[$code] = $row;
            }
        }

        return $visible;
    }

    /**
     * @param \Cake\Http\Response $response Current response.
     * @param Asset $asset Media authorized against the current slot and matching Markdown.
     * @return \Cake\Http\Response
     */
    public function respond(Response $response, array $asset): Response
    {
        if ($asset['media_type'] === 'VIDEO') {
            $url = $this->video($asset);
            if ($url === null) {
                throw new NotFoundException();
            }

            return $response->withStatus(302)->withLocation($url);
        }

        $file = self::imagePath($asset['storage_path'], $asset['mime_type'], $asset['content_hash']);
        if ($file === null) {
            throw new NotFoundException();
        }

        return $response->withFile($file)->withType((string)$asset['mime_type']);
    }

    /** Verify private path, real type and digest before serving or accepting a code reference. */
    public static function imagePath(?string $storage, ?string $mimeType, ?string $digest): ?string
    {
        $storage = (string)$storage;
        if (
            !preg_match('~\Aimages/[A-Za-z0-9_-]+\.(?:png|jpe?g|webp)\z~', $storage)
            || !in_array($mimeType, ['image/png', 'image/jpeg', 'image/webp'], true)
        ) {
            return null;
        }
        $root = realpath((string)env('QUESTION_MEDIA_ROOT', ROOT . DS . 'storage' . DS . 'question-media'));
        $file = $root === false ? false : realpath($root . DS . $storage);
        if (
            $file === false || !str_starts_with($file, $root . DS)
            || str_starts_with($file, WWW_ROOT) || !is_file($file) || !is_readable($file)
        ) {
            return null;
        }

        return self::matchesImage($file, $mimeType, $digest) ? $file : null;
    }

    /** Verify the on-disk bytes using the recorded MIME, SHA-256 and optional size. */
    public static function matchesImage(string $file, ?string $mimeType, ?string $digest, ?int $size = null): bool
    {
        if ($digest === null || ($size !== null && filesize($file) !== $size)) {
            return false;
        }

        return $mimeType === (new finfo(FILEINFO_MIME_TYPE))->file($file)
            && $digest === hash_file('sha256', $file, true);
    }

    /** @param Asset $asset Video metadata. */
    private function video(array $asset): ?string
    {
        return (new QuestionMarkdown())->videoUrl(
            (string)$asset['external_provider'],
            (string)$asset['external_media_id'],
            env('QUESTION_YOUTUBE_ENABLED') === '1',
        );
    }
}
