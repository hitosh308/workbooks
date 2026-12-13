<?php
declare(strict_types=1);

/**
 * Versioned staging backup container. The header and every frame position
 * are authenticated, including the empty final frame. See docs/aut-010-c-fix01.md.
 */
final class BackupArchive
{
    public const ID = '/\Awba1-[0-9]{8}T[0-9]{6}Z-[a-f0-9]{32}\z/';
    private const MAGIC = "WORKBOOKS-ARCHIVE-1\n";
    private const CIPHER = 'aes-256-gcm';
    private const CHUNK = 1048576;
    private const MAX_FRAMES = 65536;
    private const MAX_CONTENT = self::CHUNK * self::MAX_FRAMES;

    public function __construct(
        private readonly string $home,
        private readonly string $work,
        private readonly string $key,
        private readonly Closure $checkpoint,
    ) {
        self::need(strlen($key) === 32 && PHP_INT_SIZE >= 8 && extension_loaded('openssl') && extension_loaded('zlib'));
    }

    private static function need(bool $condition): void
    {
        if (!$condition) {
            throw new RuntimeException();
        }
    }

    private static function exact($handle, int $length): string
    {
        $data = $length === 0 ? '' : stream_get_contents($handle, $length);
        self::need(is_string($data) && strlen($data) === $length);

        return $data;
    }

    private static function write($handle, string $data): void
    {
        self::need(fwrite($handle, $data) === strlen($data));
    }

    private static function open(string $path, string $mode)
    {
        $handle = fopen($path, $mode);
        self::need(is_resource($handle));

        return $handle;
    }

    private static function relative(string $path): string
    {
        self::need($path !== '' && strlen($path) <= 256 && !preg_match('/[\x00-\x1f\x7f]/', $path)
            && !array_intersect(explode('/', $path), ['', '.', '..']));

        return $path;
    }

    /** Prefix the shared source list with a streaming SHA-256 inventory. */
    public function inventory(array $expectedImages = []): void
    {
        $paths = self::open($this->work . '/paths', 'rb');
        $tarList = self::open($this->work . '/tar-paths', 'xb');
        $inventory = self::open($this->work . '/files.sha256', 'xb');
        try {
            self::write($tarList, $this->inventoryPath() . "\0");
            $total = 0;
            while (($relative = stream_get_line($paths, 257, "\0")) !== false) {
                ($this->checkpoint)();
                $path = $this->home . '/' . self::relative($relative);
                clearstatcache(true, $path);
                $stat = lstat($path);
                self::need(realpath($path) === $path && $stat !== false && ($stat['mode'] & 0170000) === 0100000
                    && $stat['nlink'] === 1 && $stat['size'] < 8589934592);
                $total += $stat['size'];
                self::need($total <= self::MAX_CONTENT);
                $digest = self::digest($path);
                if (isset($expectedImages[$relative])) {
                    self::need(hash_equals($expectedImages[$relative], $digest));
                    unset($expectedImages[$relative]);
                }
                self::write($inventory, $digest . ' ' . base64_encode($relative) . "\n");
                self::write($tarList, $relative . "\0");
            }
            self::need(!$expectedImages && feof($paths) && fflush($inventory) && fflush($tarList));
        } finally {
            fclose($inventory);
            fclose($tarList);
            fclose($paths);
        }
    }

    private function inventoryPath(): string
    {
        return substr($this->work, strlen($this->home) + 1) . '/files.sha256';
    }

    public static function digest(string $path): string
    {
        $digest = hash_file('sha256', $path);
        self::need(is_string($digest));

        return $digest;
    }

    public function seal(array $metadata): void
    {
        $json = json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $salt = random_bytes(32);
        $header = self::MAGIC . $salt;
        $key = hash_hkdf('sha256', $this->key, 32, self::MAGIC, $salt);
        $input = self::open($this->work . '/bundle.tar.gz', 'rb');
        $output = self::open($this->work . '/sealed.wba', 'xb');
        try {
            self::write($output, $header);
            self::need(strlen($json) <= 2048);
            self::writeFrame($output, $json, $header, $key, 0);
            for ($index = 1; $index <= self::MAX_FRAMES + 1; $index++) {
                ($this->checkpoint)();
                $plain = fread($input, self::CHUNK);
                self::need(is_string($plain) && ($plain === '' ? feof($input) : $index <= self::MAX_FRAMES));
                self::writeFrame($output, $plain, $header, $key, $index);
                if ($plain === '') {
                    self::need(fflush($output) && fsync($output));

                    return;
                }
            }
        } finally {
            fclose($output);
            fclose($input);
        }
    }

    private static function writeFrame($output, string $plain, string $header, string $key, int $index): void
    {
        $length = pack('N', strlen($plain));
        $tag = '';
        $encrypted = openssl_encrypt(
            $plain, self::CIPHER, $key, OPENSSL_RAW_DATA, pack('NJ', 0, $index), $tag,
            $header . $length . pack('J', $index), 16,
        );
        self::need(is_string($encrypted) && strlen($tag) === 16);
        self::write($output, $length . $encrypted . $tag);
    }

    public function openBundle(string $path, string $id): array
    {
        $input = self::open($path, 'rb');
        $output = self::open($this->work . '/bundle.tar.gz', 'xb');
        try {
            $magic = self::exact($input, strlen(self::MAGIC));
            self::need($magic === self::MAGIC);
            $salt = self::exact($input, 32);
            $header = $magic . $salt;
            $key = hash_hkdf('sha256', $this->key, 32, self::MAGIC, $salt);
            $cipherHash = hash_init('sha256');
            $gzipHash = hash_init('sha256');
            hash_update($cipherHash, $header);
            $json = '';
            for ($index = 0; $index <= self::MAX_FRAMES + 1; $index++) {
                ($this->checkpoint)();
                $frameSize = self::exact($input, 4);
                $length = unpack('N', $frameSize)[1];
                self::need($index === 0 ? ($length > 0 && $length <= 2048)
                    : ($length === 0 || ($length <= self::CHUNK && $index <= self::MAX_FRAMES)));
                $encrypted = self::exact($input, $length);
                $tag = self::exact($input, 16);
                $plain = openssl_decrypt(
                    $encrypted, self::CIPHER, $key, OPENSSL_RAW_DATA, pack('NJ', 0, $index), $tag,
                    $header . $frameSize . pack('J', $index),
                );
                self::need(is_string($plain));
                hash_update($cipherHash, $frameSize . $encrypted . $tag);
                if ($length === 0) {
                    self::need(fread($input, 1) === '' && feof($input) && fflush($output));
                    break;
                }
                if ($index === 0) {
                    $json = $plain;
                    continue;
                }
                hash_update($gzipHash, $plain);
                self::write($output, $plain);
            }
            $metadata = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            self::need(is_array($metadata) && ($metadata['backup_id'] ?? null) === $id
                && ($metadata['environment'] ?? null) === 'staging'
                && ($metadata['method'] ?? null) === 'tar-gzip-openssl-v1'
                && in_array($metadata['mode'] ?? null, ['daily', 'manual', 'predeploy'], true)
                && preg_match('/\A[0-9a-f]{40}\z/', $metadata['deployed_sha'] ?? '') === 1
                && preg_match('/\A[0-9a-f]{64}\z/', $metadata['sql_sha256'] ?? '') === 1
                && hash_final($gzipHash) === ($metadata['gzip_sha256'] ?? null));
            $created = $metadata['created_at'] ?? '';
            $time = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $created, new DateTimeZone('UTC'));
            self::need($time !== false && $time->format('Y-m-d\TH:i:s\Z') === $created
                && str_starts_with($id, 'wba1-' . $time->format('Ymd\THis\Z') . '-'));
            $metadata['archive_sha256'] = hash_final($cipherHash);

            return $metadata;
        } finally {
            fclose($output);
            fclose($input);
        }
    }

    /** Read the regular-file subset of POSIX ustar. No general-purpose tar extraction. */
    private static function tarHeader($gzip): ?array
    {
        $block = self::readGzip($gzip, 512);
        if ($block === str_repeat("\0", 512)) {
            return null;
        }
        self::need(substr($block, 257, 8) === "ustar\0" . '00'
            && in_array($block[156], ['0', "\0"], true) && trim(substr($block, 157, 100), "\0") === '');
        $size = trim(substr($block, 124, 12), "\0 ");
        self::need(preg_match('/\A[0-7]{1,11}\z/', $size) === 1);
        $checksum = trim(substr($block, 148, 8), "\0 ");
        self::need(preg_match('/\A[0-7]{1,7}\z/', $checksum) === 1
            && octdec($checksum) === array_sum(unpack('C*', substr_replace($block, '        ', 148, 8))));
        $prefix = rtrim(substr($block, 345, 155), "\0");
        $name = rtrim(substr($block, 0, 100), "\0");

        return [self::relative(($prefix === '' ? '' : "$prefix/") . $name), octdec($size)];
    }

    private static function readGzip($gzip, int $length): string
    {
        $data = '';
        while (strlen($data) < $length) {
            $part = gzread($gzip, $length - strlen($data));
            self::need(is_string($part) && $part !== '');
            $data .= $part;
        }

        return $data;
    }

    private function tarData($gzip, int $size, $output = null): string
    {
        $hash = hash_init('sha256');
        for ($remaining = $size; $remaining > 0; $remaining -= strlen($data)) {
            ($this->checkpoint)();
            $data = self::readGzip($gzip, min(self::CHUNK, $remaining));
            hash_update($hash, $data);
            if (is_resource($output)) {
                self::write($output, $data);
            }
        }
        $padding = (512 - $size % 512) % 512;
        self::need(self::readGzip($gzip, $padding) === str_repeat("\0", $padding));

        return hash_final($hash);
    }

    /** Compare every archived file to the captured inventory and optionally materialize verified files. */
    public function verifyFiles(array $metadata, string $action): void
    {
        $gzip = gzopen($this->work . '/bundle.tar.gz', 'rb');
        self::need(is_resource($gzip));
        $inventory = self::open($this->work . '/verified-files', 'x+b');
        try {
            $header = self::tarHeader($gzip);
            self::need($header !== null && $header[0] === $this->inventoryPath());
            $this->tarData($gzip, $header[1], $inventory);
            self::need(rewind($inventory));
            $prefix = dirname($this->inventoryPath());
            $total = 0;
            $index = 0;
            while (($line = fgets($inventory, 416)) !== false) {
                self::need(preg_match('/\A([0-9a-f]{64}) ([A-Za-z0-9+\/=]+)\n\z/', $line, $match) === 1);
                $path = base64_decode($match[2], true);
                self::need(is_string($path) && base64_encode($path) === $match[2]);
                self::relative($path);
                $header = self::tarHeader($gzip);
                self::need($header !== null && $header[0] === $path);
                $total += $header[1];
                self::need($total <= self::MAX_CONTENT);
                if ($index === 0) {
                    self::need($path === "$prefix/database.sql" && $header[1] > 0
                        && $match[1] === $metadata['sql_sha256']);
                } elseif ($index === 1) {
                    self::need($path === "$prefix/manifest.json");
                }
                $this->verifyMember($gzip, $header, $match[1], $action, $index);
                $index++;
            }
            self::need($index >= 2 && feof($inventory) && self::tarHeader($gzip) === null
                && self::tarHeader($gzip) === null);
            while (!gzeof($gzip)) {
                $end = gzread($gzip, self::CHUNK);
                self::need(is_string($end) && ($end !== '' || gzeof($gzip)) && trim($end, "\0") === '');
            }
        } finally {
            fclose($inventory);
            gzclose($gzip);
        }
    }

    private function verifyMember($gzip, array $header, string $expected, string $action, int $index): void
    {
        [$path, $size] = $header;
        $output = null;
        try {
            if ($action === 'restore') {
                $destination = $this->work . '/restore/' . $path;
                $parent = dirname($destination);
                self::need(is_dir($parent) || mkdir($parent, 0700, true));
                $output = self::open($destination, 'xb');
            } elseif ($action === 'prepare-deploy' && $index === 0) {
                $output = self::open($this->work . '/deploy.sql', 'xb');
            }
            self::need(hash_equals($expected, $this->tarData($gzip, $size, $output)));
            if (is_resource($output)) {
                self::need(fflush($output) && fsync($output));
            }
        } finally {
            if (is_resource($output)) {
                fclose($output);
            }
        }
    }
}
