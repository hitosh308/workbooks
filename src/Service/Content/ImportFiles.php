<?php
declare(strict_types=1);

namespace App\Service\Content;

use Cake\Database\Connection;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;
use function Cake\Core\env;

/** Private staging and content-addressed image storage on the shared media filesystem. */
final class ImportFiles
{
    public readonly string $root;
    /**
     * @var resource|null
     */
    private $lock = null;

    /** Resolve the private media root and prepare its import-owned directories. */
    public function __construct(private Connection $db)
    {
        $path = (string)env('QUESTION_MEDIA_ROOT', ROOT . '/storage/question-media');
        foreach ([$path, "$path/images", "$path/imports"] as $dir) {
            if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
                throw new RuntimeException('Private media directory is unavailable.');
            }
            if (str_starts_with(realpath($dir) . '/', realpath(WWW_ROOT) . '/') || is_link($dir)) {
                throw new RuntimeException('Private media directory is required.');
            }
        }
        $this->root = realpath($path) ?: throw new RuntimeException('Cannot resolve media directory.');
    }

    /** Hold the lock through transaction completion, including ambiguous commit failures. */
    public function acquire(): void
    {
        $lock = fopen($this->root . '/imports/.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot lock import storage.');
        }
        $this->lock = $lock;
    }

    /** A disconnected writer releases flock automatically. Recover its files on the next authorized visit. */
    public function release(bool $collect = true): void
    {
        $lock = $this->lock;
        if ($lock === null) {
            return;
        }
        try {
            if ($collect) {
                $this->collect();
            }
        } finally {
            fclose($lock);
            $this->lock = null;
        }
    }

    /** Hand the transport file to the import-owned temporary directory for crash recovery. */
    public function receive(UploadedFileInterface $upload): string
    {
        $temp = tempnam($this->root . '/imports', '.import-tmp-');
        if ($temp === false) {
            throw new RuntimeException('Cannot create private upload.');
        }
        $upload->moveTo($temp);

        return $temp;
    }

    /** Place the validated S050 images in content-addressed private storage. */
    public function putImages(ImportPackage $package): void
    {
        foreach ($package->images as $name => $bytes) {
            $relative = 'images/import-' . hash('sha256', $bytes) . '.' . pathinfo($name, PATHINFO_EXTENSION);
            $this->put($relative, $bytes);
        }
    }

    /** Write completely before advertising the path. Interrupted writers leave only a private temporary file. */
    public function put(string $relative, string $bytes): void
    {
        $path = $this->root . '/' . $relative;
        if (is_file($path) && hash_file('sha256', $path) === hash('sha256', $bytes)) {
            return;
        }
        $temp = tempnam(dirname($path), '.import-tmp-');
        $file = $temp === false ? false : fopen($temp, 'wb');
        if (!$file) {
            throw new RuntimeException('Cannot create temporary media.');
        }
        try {
            if (fwrite($file, $bytes) !== strlen($bytes) || !fsync($file)) {
                throw new RuntimeException('Cannot persist import file.');
            }
        } finally {
            fclose($file);
        }
        if (!rename($temp, $path)) {
            throw new RuntimeException('Cannot publish import file.');
        }
        $directory = fopen(dirname($path), 'r');
        if (!$directory) {
            throw new RuntimeException('Cannot open media directory.');
        }
        try {
            if (!fsync($directory)) {
                throw new RuntimeException('Cannot persist media directory.');
            }
        } finally {
            fclose($directory);
        }
    }

    /** Sweep only files owned by this importer, after obtaining authoritative post-transaction DB state. */
    private function collect(): void
    {
        foreach (['imports', 'images'] as $dir) {
            foreach (glob("$this->root/$dir/.import-tmp-*") ?: [] as $file) {
                unlink($file);
            }
        }
        $images = glob($this->root . '/images/import-*') ?: [];
        if ($images) {
            $rows = $this->db->execute("SELECT DISTINCT storage_path FROM media_assets
                WHERE storage_path LIKE 'images/import-%'")->fetchAll('num');
            $referenced = array_fill_keys(array_column($rows, 0), true);
            foreach ($images as $file) {
                if (
                    preg_match('/\Aimport-[a-f0-9]{64}\.(?:png|jpe?g|webp)\z/', basename($file))
                    && !isset($referenced['images/' . basename($file)])
                ) {
                    unlink($file);
                }
            }
        }
        foreach (glob($this->root . '/imports/*.upload') ?: [] as $file) {
            $uuid = basename($file, '.upload');
            if (
                !$this->db->execute("SELECT 1 FROM import_batches WHERE package_uuid=? AND status='VALIDATED'
                AND modified > UTC_TIMESTAMP(6)-INTERVAL 1 DAY", [$uuid])->fetch()
            ) {
                unlink($file);
            }
        }
    }
}
