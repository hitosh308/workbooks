<?php
declare(strict_types=1);

namespace App\Poc07;

use RuntimeException;

// Convert expected I/O errors to exceptions without exposing storage paths.
// phpcs:disable Generic.PHP.NoSilencedErrors
final class AtomicFile
{
    /**
     * Flush the staged contents and publish the replacement atomically.
     */
    public static function replace(string $path, string $data): void
    {
        $directoryPath = dirname($path);
        $temp = @tempnam($directoryPath, '.pending-');
        if ($temp === false) {
            throw new RuntimeException('State file staging failed');
        }
        try {
            if (dirname($temp) !== $directoryPath) {
                throw new RuntimeException('State file staging fell back to another directory');
            }
            $file = @fopen($temp, 'wb');
            if ($file === false) {
                throw new RuntimeException('State file write unavailable');
            }
            try {
                if (@fwrite($file, $data) !== strlen($data) || !@fflush($file) || !@fsync($file)) {
                    throw new RuntimeException('State file write failed');
                }
            } finally {
                fclose($file);
            }
            if (!@rename($temp, $path)) {
                throw new RuntimeException('State file publish failed');
            }
            self::syncDirectory($directoryPath);
        } finally {
            if (is_file($temp)) {
                @unlink($temp);
            }
        }
    }

    /**
     * Confirm directory metadata is durable before relying on an ambiguous prior write.
     */
    public static function syncDirectory(string $path): void
    {
        $directory = @fopen($path, 'r');
        if ($directory === false) {
            throw new RuntimeException('State file directory unavailable');
        }
        try {
            if (!@fsync($directory)) {
                throw new RuntimeException('State file directory sync failed');
            }
        } finally {
            fclose($directory);
        }
    }
}
