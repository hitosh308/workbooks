<?php
declare(strict_types=1);

namespace App\Service\Drive;

use App\Service\Content\Queue\QueueDocument;

/** @phpstan-import-type DriveRecord from \App\Service\Drive\DriveClient */
final class QueueSubmissions
{
    /**
     * Collapse only byte-identical objects. After selection, callers pin and check one exact Drive identity.
     *
     * @param list<DriveRecord> $files
     * @return DriveRecord|null
     */
    public static function select(array $files, ?string $requiredId = null): ?array
    {
        usort($files, static fn(array $left, array $right): int => strcmp($left['id'], $right['id']));
        if (!$files) {
            return null;
        }
        $first = $files[0];
        $selected = null;
        foreach ($files as $file) {
            QueueDocument::check(
                $file['sha256Checksum'] === $first['sha256Checksum']
                && $file['size'] === $first['size'] && $file['mimeType'] === $first['mimeType'],
                'queue_artifact_conflict',
            );
            if ($file['id'] === $requiredId) {
                $selected = $file;
            }
        }

        return $requiredId === null ? $first : $selected;
    }
}
