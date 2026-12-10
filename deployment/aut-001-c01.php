<?php
declare(strict_types=1);

final class Aut001C01Rejection extends RuntimeException
{
}

final class Aut001C01
{
    private const MAX_ZIP = 1_048_576;
    private const MAX_UNCOMPRESSED = 4_194_304;
    private const MAX_ENTRIES = 32;
    private const MAX_RECEIPTS = 128;
    private const SHA256 = '/\A[0-9a-f]{64}\z/';

    private readonly string $directory;

    public function __construct(private readonly string $privateRoot)
    {
        $this->directory = "$privateRoot/aut-001-c01";
    }

    public function respond(): void
    {
        try {
            $this->admit();
            $method = $_SERVER['REQUEST_METHOD'] ?? '';
            [$status, $body] = match ($method) {
                'GET' => [200, ['poc' => 'AUT-001-C01', 'sample' => ['id' => 'fictional-001', 'title' => '架空の検証データ']]],
                'POST' => $this->receive(),
                default => throw new Aut001C01Rejection('method_not_allowed', 405),
            };
        } catch (Aut001C01Rejection $error) {
            $status = $error->getCode();
            $body = ['error' => $error->getMessage()];
        }
        if ($status === 405) {
            header('Allow: GET, POST');
        }
        http_response_code($status);
        echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function admit(): void
    {
        WorkbooksPrivateJson::directory($this->privateRoot);
        WorkbooksPrivateJson::directory($this->directory);
        // The parent Apache fence remains authoritative. Check again before committing a receipt.
        $window = "$this->privateRoot/write-window";
        clearstatcache(true, $window);
        if (file_exists($window) || is_link($window)) {
            throw new Aut001C01Rejection('write_window', 503);
        }
        [$approval] = WorkbooksPrivateJson::read("$this->directory/enabled.json");
        $expiry = $approval['expires_at'] ?? '';
        $now = time();
        if (count($approval) !== 1 || !preg_match('/\A[0-9]{10}\z/', $expiry)
            || (int)$expiry <= $now || (int)$expiry > $now + 86400
        ) {
            throw new Aut001C01Rejection('disabled', 404);
        }
    }

    private function receive(): array
    {
        if (($_SERVER['CONTENT_TYPE'] ?? '') !== 'application/zip'
            || isset($_SERVER['HTTP_CONTENT_ENCODING'])
        ) {
            throw new Aut001C01Rejection('unsupported_media_type', 415);
        }
        $id = $_SERVER['HTTP_X_REQUEST_ID'] ?? '';
        $expected = $_SERVER['HTTP_X_PACKAGE_SHA256'] ?? '';
        if (!preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $id)
            || !preg_match(self::SHA256, $expected)
        ) {
            throw new Aut001C01Rejection('invalid_metadata', 400);
        }
        $length = $_SERVER['CONTENT_LENGTH'] ?? null;
        if ($length !== null && !ctype_digit($length)) {
            throw new Aut001C01Rejection('invalid_length', 400);
        }
        if ((int)$length > self::MAX_ZIP) {
            throw new Aut001C01Rejection('zip_too_large', 413);
        }
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException();
        }

        $path = $this->temporary('.upload-');
        try {
            $bytes = $this->copyBody($path);
            if ($bytes > self::MAX_ZIP) {
                throw new Aut001C01Rejection('zip_too_large', 413);
            }
            if ($length !== null && (int)$length !== $bytes) {
                throw new Aut001C01Rejection('invalid_length', 400);
            }
            $sha256 = @hash_file('sha256', $path);
            if ($sha256 === false) {
                throw new RuntimeException();
            }
            if (!hash_equals($expected, $sha256)) {
                throw new Aut001C01Rejection('sha256_mismatch', 422);
            }
            $this->validateZip($path);
        } finally {
            if (!@unlink($path)) {
                throw new RuntimeException();
            }
        }

        return $this->record(hash('sha256', $id), $sha256, $bytes);
    }

    private function temporary(string $prefix): string
    {
        $path = @tempnam($this->directory, $prefix);
        if ($path === false) {
            throw new RuntimeException();
        }
        if (dirname($path) !== $this->directory) {
            @unlink($path);
            throw new RuntimeException();
        }

        return $path;
    }

    private function copyBody(string $path): int
    {
        $input = @fopen('php://input', 'rb');
        $output = @fopen($path, 'wb');
        try {
            if ($input === false || $output === false
                || ($size = @stream_copy_to_stream($input, $output, self::MAX_ZIP + 1)) === false
                || !@fflush($output)
            ) {
                throw new RuntimeException();
            }

            return $size;
        } finally {
            if (is_resource($input)) {
                fclose($input);
            }
            if (is_resource($output)) {
                fclose($output);
            }
        }
    }

    private function validateZip(string $path): void
    {
        $zip = new ZipArchive();
        if (@file_get_contents($path, false, null, 0, 4) !== "PK\x03\x04"
            || @$zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true
        ) {
            throw new Aut001C01Rejection('invalid_zip', 422);
        }
        try {
            if ($zip->numFiles > self::MAX_ENTRIES) {
                throw new Aut001C01Rejection('zip_limits', 413);
            }
            $total = 0;
            $paths = [];
            $files = 0;
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $entry = $zip->statIndex($index, ZipArchive::FL_ENC_RAW);
                if ($entry === false) {
                    throw new Aut001C01Rejection('invalid_zip', 422);
                }
                $directory = str_ends_with($entry['name'], '/');
                $name = $directory ? substr($entry['name'], 0, -1) : $entry['name'];
                $key = strtolower($name);
                if (strlen($name) > 240 || isset($paths[$key]) || !preg_match(
                    '/\A[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*(?:\/[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*)*\z/',
                    $name,
                )) {
                    throw new Aut001C01Rejection('invalid_zip_path', 422);
                }
                $paths[$key] = $directory;
                $files += (int)!$directory;
                $total += $entry['size'];
                if ($entry['size'] < 0 || $total > self::MAX_UNCOMPRESSED || ($directory && $entry['size'] !== 0)) {
                    throw new Aut001C01Rejection('zip_limits', 413);
                }
                $this->validateEntry($zip, $entry, $directory);
            }
            foreach (array_keys($paths) as $name) {
                while (($name = dirname((string)$name)) !== '.') {
                    if (($paths[$name] ?? true) === false) {
                        throw new Aut001C01Rejection('invalid_zip_path', 422);
                    }
                }
            }
            if ($files === 0) {
                throw new Aut001C01Rejection('invalid_zip', 422);
            }
        } finally {
            @$zip->close();
        }
    }

    private function validateEntry(ZipArchive $zip, array $entry, bool $directory): void
    {
        if (!$zip->getExternalAttributesIndex($entry['index'], $system, $attributes)) {
            throw new Aut001C01Rejection('invalid_zip', 422);
        }
        $type = ($attributes >> 16) & 0170000;
        if (($system === ZipArchive::OPSYS_UNIX && $type !== 0 && $type !== ($directory ? 0040000 : 0100000))
            || $entry['encryption_method'] !== ZipArchive::EM_NONE
            || !in_array($entry['comp_method'], [ZipArchive::CM_STORE, ZipArchive::CM_DEFLATE], true)
        ) {
            throw new Aut001C01Rejection('unsupported_zip_entry', 422);
        }
        $stream = @$zip->getStreamIndex($entry['index']);
        if ($stream === false) {
            throw new Aut001C01Rejection('invalid_zip_data', 422);
        }
        $crc = hash_init('crc32b');
        try {
            $bytes = @hash_update_stream($crc, $stream, $entry['size'] + 1);
        } finally {
            @fclose($stream);
        }
        if ($bytes !== $entry['size'] || hash_final($crc) !== sprintf('%08x', $entry['crc'])) {
            throw new Aut001C01Rejection('invalid_zip_data', 422);
        }
    }

    private function record(string $key, string $sha256, int $bytes): array
    {
        $lock = WorkbooksPrivateJson::open("$this->directory/receipts.lock");
        try {
            if (!@flock($lock, LOCK_EX)) {
                throw new RuntimeException();
            }
            $this->admit();
            $path = "$this->directory/receipt-$key.json";
            clearstatcache(true, $path);
            if (file_exists($path) || is_link($path)) {
                [$previous] = WorkbooksPrivateJson::read($path);
                if (!hash_equals($previous['sha256'] ?? '', $sha256)) {
                    throw new Aut001C01Rejection('request_id_conflict', 409);
                }

                return [200, ['outcome' => 'replayed', 'sha256' => $sha256, 'bytes' => $bytes,
                    'accepted_at' => $previous['accepted_at']]];
            }
            $receipts = glob("$this->directory/receipt-*.json", GLOB_NOSORT);
            if ($receipts === false || count($receipts) >= self::MAX_RECEIPTS) {
                throw new Aut001C01Rejection('receipt_capacity', 503);
            }
            $when = gmdate('Y-m-d\TH:i:s\Z');
            $record = ['outcome' => 'accepted', 'sha256' => $sha256, 'bytes' => (string)$bytes, 'accepted_at' => $when];
            $this->persist($path, json_encode($record, JSON_THROW_ON_ERROR) . "\n");

            return [201, ['outcome' => 'accepted', 'sha256' => $sha256, 'bytes' => $bytes, 'accepted_at' => $when]];
        } finally {
            fclose($lock);
        }
    }

    private function persist(string $path, string $record): void
    {
        $temp = $this->temporary('.receipt-');
        try {
            $handle = @fopen($temp, 'wb');
            if ($handle === false) {
                throw new RuntimeException();
            }
            try {
                if (@fwrite($handle, $record) !== strlen($record) || !@fflush($handle) || !@fsync($handle)) {
                    throw new RuntimeException();
                }
            } finally {
                fclose($handle);
            }
            if (!@rename($temp, $path)) {
                throw new RuntimeException();
            }
        } finally {
            if (is_file($temp)) {
                @unlink($temp);
            }
        }
    }
}
