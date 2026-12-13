<?php
declare(strict_types=1);

namespace App\Service;

use App\Poc07\AtomicFile;
use App\Service\Content\ImportPackage;
use App\Service\Question\QuestionMedia;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Closure;
use finfo;
use RuntimeException;
use Throwable;
use function Cake\Core\env;

// Missing paths are normal on generations that have no teaching material images.
// phpcs:disable Generic.PHP.NoSilencedErrors
final class MaterialImages
{
    public const DIRECTORY = 'material-images';

    private const EXTENSIONS = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];

    /** Bind image registration and lookup to the configured catalog writer. */
    public function __construct(private readonly Connection $db)
    {
    }

    /** Use the same private root as the existing image backup without sharing its question-image paths. */
    public static function root(): string
    {
        return (string)env('QUESTION_MEDIA_ROOT', ROOT . '/storage/question-media');
    }

    /**
     * Store a privately supplied, explicitly authorized image as a new draft.
     * A replacement uses a new code and becomes visible only after a separate approval and reference change.
     *
     * @param \Closure(\Closure():array{id:int,replayed:bool}):int|null $transaction Authorized transaction runner.
     */
    public function store(
        string $code,
        string $bytes,
        string $alt,
        string $rights,
        bool $rightsConfirmed,
        ?Closure $transaction = null,
    ): int {
        $size = strlen($bytes);
        if (
            !$rightsConfirmed || trim($rights) === '' || trim($alt) === '' || mb_strlen($alt) > 255
            || !preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $code)
            || $size < 1 || $size > ImportPackage::MAX_UPLOAD || $this->db->inTransaction()
        ) {
            throw new RuntimeException('Material image is not eligible for storage.');
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (!is_string($mime) || !isset(self::EXTENSIONS[$mime])) {
            throw new RuntimeException('Material image MIME is unapproved.');
        }
        $hash = hash('sha256', $bytes, true);
        $relative = self::relative($code, $mime, $hash);
        ImportPackage::checkImage($relative, $bytes);
        $root = self::root();
        $directory = "$root/" . self::DIRECTORY;
        if ((!is_dir($root) && !mkdir($root, 0700, true)) || !self::privateDirectory($root)) {
            throw new RuntimeException('Material media root is unavailable.');
        }
        if (
            (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory))
            || !self::privateDirectory($directory)
        ) {
            throw new RuntimeException('Material image directory is unavailable.');
        }

        $driver = $this->standaloneWriter();
        $lock = self::lock($root);
        $file = "$root/$relative";
        $newFile = false;
        $committing = false;
        $write = function () use (
            $driver,
            $code,
            $relative,
            $mime,
            $hash,
            $size,
            $alt,
            $rights,
            $file,
            &$newFile,
            $bytes,
            $root,
            $directory,
): array {
            if (!$driver->inTransaction()) {
                throw new RuntimeException('Material image transaction is unavailable.');
            }
            // A locking read on the writer resolves any still-running commit for this code.
            $stored = $driver->execute(
                'SELECT id, storage_path, mime_type, content_hash, file_size, alt_text, rights_notes
                FROM material_images WHERE code=? FOR UPDATE',
                [$code],
            )->fetch('num');
            if ($stored === false) {
                $statement = $this->db->execute(
                    "INSERT INTO material_images
                    (code, storage_path, mime_type, content_hash, file_size, alt_text, rights_notes, status,
                        created, modified)
                    VALUES (?, ?, ?, ?, ?, ?, ?, 'DRAFT', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))",
                    [$code, $relative, $mime, $hash, $size, $alt, $rights],
                    [3 => 'binary'],
                );
                $id = (int)$statement->lastInsertId();
                clearstatcache(true, $file);
                $newFile = @lstat($file) === false;
                if ($newFile) {
                    AtomicFile::replace($file, $bytes);
                }
            } else {
                [$id, $storedPath, $storedMime, $storedHash, $storedSize, $storedAlt, $storedRights] = $stored;
                if (
                    [$storedPath, $storedMime, $storedHash, (int)$storedSize, $storedAlt, $storedRights]
                    !== [$relative, $mime, $hash, $size, $alt, $rights]
                ) {
                    throw new RuntimeException('Material image code already has different content or metadata.');
                }
            }
            if (self::verifiedPath($root, $code, $relative, $mime, $hash, $size) === null) {
                throw new RuntimeException('Material image bytes do not match.');
            }
            if (!$newFile && $stored === false) {
                // Confirm durability before adopting a file from an interrupted writer.
                AtomicFile::syncDirectory($directory);
            }

            return ['id' => (int)$id, 'replayed' => $stored !== false];
        };
        try {
            if ($transaction !== null) {
                $id = $transaction($write);
                // Read back on the writer while the file lock still excludes retries.
                if (
                    $driver->inTransaction()
                    || (int)$driver->execute(
                        'SELECT id FROM material_images WHERE code=? AND storage_path=?',
                        [$code, $relative],
                    )->fetchColumn(0) !== $id
                ) {
                    throw new RuntimeException('Material image commit is unconfirmed. Retry with the same input.');
                }

                return $id;
            }
            $this->db->begin();
            $saved = $write();
            $committing = true;
            if (!$this->db->commit()) {
                throw new RuntimeException('Material image commit was not acknowledged.');
            }

            return $saved['id'];
        } catch (Throwable $error) {
            try {
                if (
                    $transaction === null && $this->rollback($driver) && !$driver->inTransaction() && $newFile
                    && self::verifiedPath($root, $code, $relative, $mime, $hash, $size) !== null
                    && $driver->execute('SELECT 1 FROM material_images WHERE storage_path=?', [$relative])
                        ->fetchColumn(0) === false
                ) {
                    if (!@unlink($file)) {
                        throw new RuntimeException('Material image cleanup failed.');
                    }
                    AtomicFile::syncDirectory($directory);
                }
            } catch (Throwable) {
                throw new RuntimeException(
                    'Material image recovery is unconfirmed. Retry with the same input.',
                    0,
                    $error,
                );
            }
            if ($committing) {
                throw new RuntimeException('Material image commit failed. Retry with the same input.', 0, $error);
            }

            throw $error;
        } finally {
            fclose($lock);
        }
    }

    /** Use the catalog writer and preserve any caller-owned transaction. */
    private function standaloneWriter(): Mysql
    {
        $writer = $this->db->getWriteDriver();
        if (!$writer instanceof Mysql || $writer->inTransaction()) {
            throw new RuntimeException('Material image requires a standalone MySQL writer.');
        }

        return $writer;
    }

    /** A closed transaction alone cannot tell us whether COMMIT succeeded. */
    private function rollback(Mysql $writer): bool
    {
        $active = $writer->inTransaction();
        if ($this->db->inTransaction()) {
            return $this->db->rollback(false) && $active;
        }

        // Cake clears its flag before it sends COMMIT to PDO.
        return $active && $writer->rollbackTransaction();
    }

    /**
     * Serialize registration and compensation independently of the database connection.
     *
     * @return resource
     */
    private static function lock(string $root)
    {
        // The existing backup rules exclude transient files in imports.
        $directory = "$root/imports";
        if (
            (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory))
            || !self::privateDirectory($directory)
        ) {
            throw new RuntimeException('Material image lock directory is unavailable.');
        }
        $path = "$directory/.material-images.lock";
        $mask = umask(0077);
        try {
            $lock = @fopen($path, 'c+b');
        } finally {
            umask($mask);
        }
        if ($lock === false) {
            throw new RuntimeException('Material image lock is unavailable.');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            throw new RuntimeException('Material image registration is busy. Retry with the same input.');
        }
        clearstatcache(true, $path);
        $named = @lstat($path);
        $opened = fstat($lock);
        if (
            $named === false || $opened === false || realpath($path) !== $path
            || ($named['mode'] & 0177777) !== 0100600 || $named['nlink'] !== 1
            || [$named['dev'], $named['ino']] !== [$opened['dev'], $opened['ino']]
        ) {
            fclose($lock);
            throw new RuntimeException('Material image lock is unsafe.');
        }

        return $lock;
    }

    /** Resolve a candidate file only for the attached, published material and image. */
    public function publishedPath(int $materialId): ?string
    {
        $row = $this->db->execute("SELECT i.code, i.storage_path, i.mime_type, i.content_hash, i.file_size
            FROM materials m JOIN material_images i ON i.id=m.material_image_id
            WHERE m.id=? AND m.status='PUBLISHED' AND i.status='PUBLISHED'
            AND TRIM(i.rights_notes) <> '' AND TRIM(i.alt_text) <> ''", [$materialId])->fetch('num');

        return $row === false ? null : self::verifiedPath(
            self::root(),
            $row[0],
            $row[1],
            $row[2],
            $row[3],
            (int)$row[4],
        );
    }

    /**
     * Verify every new image row and each file in the dedicated namespace, including drafts and stopped images.
     *
     * @return array<string,string> Relative paths and hexadecimal SHA-256 values.
     */
    public static function inventory(Mysql $db, string $root, bool $installed): array
    {
        $directory = "$root/" . self::DIRECTORY;
        if (@lstat($directory) === false) {
            if (!$installed || $db->execute('SELECT 1 FROM material_images LIMIT 1')->fetchColumn(0) === false) {
                return [];
            }
            throw new RuntimeException('Material image directory is missing.');
        }
        if (!$installed || !self::privateDirectory($directory)) {
            throw new RuntimeException('Unexpected material image directory.');
        }
        $images = [];
        $rows = $db->execute('SELECT code, storage_path, mime_type, content_hash, file_size, alt_text, rights_notes
            FROM material_images ORDER BY BINARY storage_path');
        while ($row = $rows->fetch('num')) {
            [$code, $path, $mime, $hash, $size, $alt, $rights] = $row;
            if (
                trim($alt) === '' || trim($rights) === ''
                || self::verifiedPath($root, $code, $path, $mime, $hash, (int)$size) === null
            ) {
                throw new RuntimeException('Material image inventory does not match the database.');
            }
            $images[$path] = bin2hex($hash);
        }
        $files = scandir($directory);
        if ($files === false || array_diff($files, ['.', '..', ...array_map('basename', array_keys($images))])) {
            throw new RuntimeException('Material image directory contains unclassified entries.');
        }

        return $images;
    }

    /** Test the file identity before it can enter any response or backup. */
    public static function verifiedPath(
        string $root,
        string $code,
        string $relative,
        string $mime,
        string $hash,
        int $size,
    ): ?string {
        if (
            !isset(self::EXTENSIONS[$mime]) || !preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $code)
            || strlen($hash) !== 32 || $relative !== self::relative($code, $mime, $hash)
            || $size < 1 || $size > ImportPackage::MAX_UPLOAD
        ) {
            return null;
        }
        $file = "$root/$relative";
        clearstatcache(true, $file);
        $stat = @lstat($file);
        if (
            $stat === false || $stat['nlink'] !== 1 || ($stat['mode'] & 0170000) !== 0100000
            || realpath($file) !== $file || !self::privateDirectory(dirname($file)) || !is_readable($file)
        ) {
            return null;
        }

        return QuestionMedia::matchesImage($file, $mime, $hash, $size) ? $file : null;
    }

    /** Name a file from both its immutable code and content digest. */
    private static function relative(string $code, string $mime, string $hash): string
    {
        return self::DIRECTORY . '/material-' . hash('sha256', $code . "\0" . $hash) . '.' . self::EXTENSIONS[$mime];
    }

    /** Require the canonical private directory rather than a symlink or public document root. */
    private static function privateDirectory(string $directory): bool
    {
        $public = realpath(WWW_ROOT) ?: rtrim(WWW_ROOT, '/');

        return realpath($directory) === $directory && is_dir($directory)
            && !str_starts_with("$directory/", "$public/");
    }
}
