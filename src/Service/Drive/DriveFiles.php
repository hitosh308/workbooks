<?php
declare(strict_types=1);

namespace App\Service\Drive;

use App\Poc07\AtomicFile;
use Throwable;
use WorkbooksPrivateJson;

// Filesystem errors are classified without emitting private paths.
// phpcs:disable Generic.PHP.NoSilencedErrors
final class DriveFiles
{
    /** Use the existing private work directory for all file transfers. */
    public function __construct(private readonly string $work)
    {
        try {
            WorkbooksPrivateJson::directory($work);
        } catch (Throwable) {
            throw new DriveFailure('private_configuration');
        }
    }

    /** @return resource Open private spool, unlinked before any sensitive data is written. */
    public function scratch()
    {
        [$path, $file] = $this->temporary();
        if (!@unlink($path)) {
            fclose($file);
            throw new DriveFailure('local_io');
        }

        return $file;
    }

    /**
     * @param resource $source Verified response body.
     */
    public function publish(string $name, $source): void
    {
        $this->validateName($name);
        [$temp, $file] = $this->temporary();
        try {
            $size = fstat($source)['size'] ?? null;
            if (
                $size === null || @stream_copy_to_stream($source, $file) !== $size
                || !@fflush($file) || !@fsync($file)
            ) {
                throw new DriveFailure('local_io');
            }
            if (!@rename($temp, $this->work . '/in-' . $name)) {
                throw new DriveFailure('local_io');
            }
            AtomicFile::syncDirectory($this->work);
        } catch (Throwable) {
            throw new DriveFailure('local_io');
        } finally {
            fclose($file);
            if (DriveSettings::exists($temp)) {
                @unlink($temp);
            }
        }
    }

    /** Restrict download names to a single safe basename. */
    public function validateName(string $name): void
    {
        if (!preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,99}\z/', $name)) {
            throw new DriveFailure('local_name');
        }
    }

    /** @return resource */
    public function snapshot(string $name, int $limit)
    {
        try {
            $source = WorkbooksPrivateJson::open($this->work . '/' . $name);
        } catch (Throwable) {
            throw new DriveFailure('local_io');
        }
        try {
            $copy = $this->scratch();
            $size = @stream_copy_to_stream($source, $copy, $limit + 1);
            if ($size === false || $size > $limit || !rewind($copy)) {
                fclose($copy);
                throw new DriveFailure($size > $limit ? 'capacity' : 'local_io');
            }

            return $copy;
        } finally {
            fclose($source);
        }
    }

    /** @return array{string,resource} */
    private function temporary(): array
    {
        $path = $this->work . '/.drive-part-' . bin2hex(random_bytes(16));
        $mask = umask(0077);
        try {
            $file = @fopen($path, 'x+b');
        } finally {
            umask($mask);
        }
        if ($file === false) {
            throw new DriveFailure('local_io');
        }

        return [$path, $file];
    }
}
