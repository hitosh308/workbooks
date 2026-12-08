<?php
declare(strict_types=1);

/** Read small, flat private records before Composer or application configuration is loaded. */
final class WorkbooksPrivateJson
{
    public static function directory(string $path, bool $writable = true): void
    {
        clearstatcache(true, $path);
        $info = @lstat($path);
        $modes = $writable ? [0040700] : [0040700, 0040500];
        if (realpath($path) !== $path || $info === false || !in_array($info['mode'] & 0177777, $modes, true)
            || $info['uid'] !== self::uid()) {
            throw new RuntimeException('Private application configuration unavailable.');
        }
    }

    /** @return resource */
    public static function open(string $path)
    {
        clearstatcache(true, $path);
        $info = @lstat($path);
        if (realpath($path) !== $path || $info === false || ($info['mode'] & 0177777) !== 0100600
            || $info['uid'] !== self::uid() || $info['nlink'] !== 1) {
            throw new RuntimeException('Private application configuration unavailable.');
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Private application configuration unavailable.');
        }
        $opened = fstat($handle);
        if ($opened === false || $opened['dev'] !== $info['dev'] || $opened['ino'] !== $info['ino']
            || $opened['mode'] !== $info['mode'] || $opened['uid'] !== $info['uid'] || $opened['nlink'] !== 1) {
            fclose($handle);
            throw new RuntimeException('Private application configuration unavailable.');
        }

        return $handle;
    }

    /** @return array{array<string,string>, string} Decoded fields and digest of the exact bytes. */
    public static function read(string $path): array
    {
        $handle = self::open($path);
        try {
            $bytes = stream_get_contents($handle, 65537);
        } finally {
            fclose($handle);
        }
        if (!is_string($bytes) || strlen($bytes) > 65536) {
            throw new RuntimeException('Private application configuration unavailable.');
        }

        return [self::decode($bytes), hash('sha256', $bytes)];
    }

    /** @return array<string,string> */
    public static function decode(string $bytes): array
    {
        $decoded = json_decode($bytes);
        if (!$decoded instanceof stdClass) {
            throw new RuntimeException('Private application configuration unavailable.');
        }
        // JSON decoding alone accepts duplicate keys, including escaped spellings of the same key.
        preg_match_all('/"(?:[^"\\\\]++|\\\\.)*+"\s*(:)?/s', $bytes, $tokens, PREG_SET_ORDER);
        $keys = [];
        foreach ($tokens as $token) {
            if (isset($token[1])) {
                $key = json_decode(rtrim(substr($token[0], 0, -1)));
                if (!is_string($key) || isset($keys[$key])) {
                    throw new RuntimeException('Private application configuration unavailable.');
                }
                $keys[$key] = true;
            }
        }
        $fields = (array)$decoded;
        foreach ($fields as $key => $value) {
            if (!is_string($key) || !is_string($value) || str_contains($value, "\0")
                || !isset($keys[$key])) {
                throw new RuntimeException('Private application configuration unavailable.');
            }
        }

        return $fields;
    }

    private static function uid(): int
    {
        // PHP on the target may omit POSIX. In that case use the owner of the installed application.
        $uid = function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();
        if ($uid === false) {
            throw new RuntimeException('Private application configuration unavailable.');
        }

        return $uid;
    }
}
