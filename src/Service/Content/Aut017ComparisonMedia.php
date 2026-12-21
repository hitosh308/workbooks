<?php
declare(strict_types=1);

namespace App\Service\Content;

use App\Service\Admin\AdminDenied;
use App\Service\Content\Queue\QueueDocument;
use App\Service\Question\QuestionMedia;
use Cake\Database\Connection;

final class Aut017ComparisonMedia
{
    public const VERSION = 'visual-1';
    public const METHOD = 'nfkc-casefold-bigram-jaccard-55-media-v2';
    public const SNAPSHOT_LIMIT = 2097152;
    private const IMAGE_LIMIT = 1048576;
    private const EXTENSIONS = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];

    /**
     * Read images referenced by the planned knowledge items in the same read view as authoring-1.
     *
     * @param list<string> $knowledge
     * @return array<string,array{mime:string,size:int,base64:string,codes:list<string>}>
     */
    public static function capture(Connection $db, array $knowledge, bool $groups = false): array
    {
        if ($knowledge === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($knowledge), '?'));
        $scope = $groups ? " OR EXISTS (SELECT 1 FROM question_group_media gm
            WHERE gm.media_asset_id=m.id)" : '';
        $knowledgeFilter = $groups ? '' : " AND k.code IN ($marks)";
        $cursor = $db->execute("SELECT m.id,m.code,m.storage_path,m.mime_type,m.content_hash,m.file_size
            FROM media_assets m WHERE (EXISTS (SELECT 1 FROM question_version_media link
            JOIN question_versions v ON v.id=link.question_version_id
            JOIN knowledge_items k ON k.id=v.knowledge_item_id
            WHERE link.media_asset_id=m.id AND v.content_hidden=0$knowledgeFilter)$scope)
                AND m.media_type='IMAGE' AND m.status IN ('DRAFT','PUBLISHED')
                AND TRIM(m.rights_notes)<>'' AND m.file_size BETWEEN 1 AND ?
            ORDER BY m.id DESC", [...($groups ? [] : $knowledge), self::IMAGE_LIMIT]);
        $remaining = self::SNAPSHOT_LIMIT;
        $images = [];
        while ($remaining > 128 && ($asset = $cursor->fetch('assoc'))) {
            $digest = bin2hex($asset['content_hash'] ?? '');
            $mime = $asset['mime_type'];
            $size = (int)$asset['file_size'];
            $code = $asset['code'];
            $codeCost = strlen($code) + 3;
            if (isset($images[$digest])) {
                if (
                    $images[$digest]['mime'] === $mime && $images[$digest]['size'] === $size && $codeCost <= $remaining
                ) {
                    $images[$digest]['codes'][] = $code;
                    $remaining -= $codeCost;
                }
                continue;
            }
            $cost = 4 * (int)ceil($size / 3) + 128 + $codeCost;
            if ($size < 1 || $cost > $remaining || !isset(self::EXTENSIONS[$mime])) {
                continue;
            }
            $path = QuestionMedia::imagePath($asset['storage_path'], $mime, $asset['content_hash']);
            if ($path === null) {
                continue;
            }
            // Recheck the bytes actually read, including changes since the path was resolved.
            // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged
            $bytes = @file_get_contents($path, false, null, 0, $size + 1);
            if ($bytes === false || strlen($bytes) !== $size || hash('sha256', $bytes) !== $digest) {
                continue;
            }
            try {
                ImportPackage::checkImage('image.' . self::EXTENSIONS[$mime], $bytes);
            } catch (AdminDenied) {
                continue;
            }
            $images[$digest] = [
                'mime' => $mime, 'size' => $size, 'base64' => base64_encode($bytes), 'codes' => [$code],
            ];
            $remaining -= $cost;
        }
        $cursor->closeCursor();

        return $images;
    }

    /**
     * Verify the registry inside the already hashed support original.
     *
     * @param array<string,array<string,mixed>> $rows
     * @return array<string,array{mime:string,size:int,file:string,codes:list<string>}>
     */
    public static function registry(array $rows): array
    {
        $result = [];
        $budget = self::SNAPSHOT_LIMIT;
        foreach ($rows as $digest => $row) {
            $mime = $row['mime'] ?? '';
            $size = $row['size'] ?? 0;
            $encoded = $row['base64'] ?? null;
            $codes = $row['codes'] ?? null;
            QueueDocument::check(
                QueueDocument::digest($digest) && isset(self::EXTENSIONS[$mime])
                && is_int($size) && $size > 0 && $size <= self::IMAGE_LIMIT && is_string($encoded)
                && strlen($encoded) === 4 * (int)ceil($size / 3)
                && is_array($codes) && array_is_list($codes) && $codes !== [],
                'aut017_comparison_media',
            );
            $budget -= self::snapshotCost($row);
            $bytes = base64_decode($encoded, true);
            QueueDocument::check(
                $budget >= 0 && $bytes !== false && strlen($bytes) === $size && hash('sha256', $bytes) === $digest,
                'aut017_comparison_media',
            );
            $file = 'comparison/' . $digest . '.' . self::EXTENSIONS[$mime];
            ImportPackage::checkImage($file, $bytes);
            $result[$digest] = compact('mime', 'size', 'file', 'codes');
        }

        return $result;
    }

    /** @param array<string,mixed> $row */
    public static function snapshotCost(array $row): int
    {
        return strlen($row['base64']) + 128 + array_sum(array_map(
            static fn(string $code): int => strlen($code) + 3,
            $row['codes'],
        ));
    }

    /**
     * Bind each registered asset to its fixed question version and authoring SHA.
     *
     * @param array<string,mixed> $row
     * @param array<string,array<string,mixed>> $catalog
     * @param array<string,array{mime:string,size:int,file:string,codes:list<string>}> $registry
     * @return array<string,mixed>
     */
    public static function registered(array $row, array $catalog, array $registry): array
    {
        $media = [];
        foreach ([...($row['media'] ?? []), ...($row['shared_material']['media'] ?? [])] as $code) {
            $asset = $catalog[$code] ?? [];
            $sha = $asset['sha256'] ?? null;
            $image = $sha === null ? [] : ($registry[$sha] ?? []);
            if (!in_array($code, $image['codes'] ?? [], true) || $image['mime'] !== ($asset['mime_type'] ?? null)) {
                $image = [];
            }
            $media[] = ['code' => $code, 'sha256' => $sha] + array_diff_key($image, ['codes' => true]);
        }

        return $row + ($media === [] ? [] : [
            'comparison_media' => $media,
            'comparison_version' => array_intersect_key($row, array_flip(['code', 'version_no', 'content_hash'])),
        ]);
    }

    /**
     * Projects a produced version, using only structured data from its verified slot evidence.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function produced(array $row): array
    {
        $media = [];
        $figures = $row['comparison_media'] ?? [];
        foreach ([...($row['media'] ?? []), ...($row['shared_material']['media'] ?? [])] as $i => $code) {
            $figure = $figures[$i] ?? [];
            $image = ['code' => $code, 'sha256' => $figure['sha256'] ?? null];
            if (isset($row['comparison_version'], $figure['data'])) {
                $image['data'] = $figure['data'];
            }
            $media[] = $image;
        }
        if ($media === []) {
            return $row;
        }
        $row['comparison_media'] = $media;
        $row['comparison_version'] ??= array_intersect_key(
            $row,
            array_flip(['local_id', 'production_id', 'version_no', 'revision', 'sha256']),
        );

        return $row;
    }

    /**
     * A null value requires holding a semantic comparison for lack of media. Non-media pairs are absent.
     *
     * @param array<int|string,string> $matches
     * @param array<string,mixed> $target
     * @param array<int|string,array<string,mixed>> $pool
     * @return array<int|string,string|null>
     */
    public static function proofs(array $matches, array $target, array $pool): array
    {
        $proofs = [];
        $first = self::material($target);
        foreach ($matches as $id => $_) {
            $second = self::material($pool[$id]);
            if ($first === [] && $second === []) {
                continue;
            }
            $proofs[$id] = $first === null || $second === null ? null : ImportPackage::digest([$first, $second]);
        }

        return $proofs;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>|array<never,never>|null
     */
    private static function material(array $row): ?array
    {
        $images = $row['comparison_media'] ?? [];
        $shared = $row['shared_material'] ?? null;
        if ($shared !== null && !QueueDocument::digest($shared['material_sha256'] ?? null)) {
            return null;
        }
        if ($images === []) {
            if ($shared !== null) {
                return ['shared_material' => $shared];
            }

            return [];
        }

        $version = $row['comparison_version'] ?? [];
        if (!QueueDocument::digest($version['content_hash'] ?? $version['sha256'] ?? null)) {
            return null;
        }
        foreach ($images as $image) {
            if (!QueueDocument::digest($image['sha256'] ?? null) || !isset($image['data']) && !isset($image['file'])) {
                return null;
            }
        }

        return ['version' => $version, 'images' => $images]
            + ($shared === null ? [] : ['shared_material' => $shared]);
    }
}
