<?php
declare(strict_types=1);

// Only a real inherited open-file description of the existing lock is accepted.
// An independent descriptor must be blocked; a pathname or env flag alone is not a permit.
function workbooksDeployLock(string $path)
{
    $fd = getenv('WORKBOOKS_DEPLOY_LOCK_FD');
    if ($fd === false) {
        $file = fopen($path, 'r+b');
        if (!is_resource($file) || !flock($file, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('deployment busy');
        }
        return $file;
    }
    if ($fd !== '3') {
        throw new RuntimeException('invalid inherited lock');
    }
    $file = fopen('php://fd/3', 'r+b');
    $probe = fopen($path, 'r+b');
    $expected = stat($path);
    $actual = fstat($file);
    try {
        if ($actual['dev'] !== $expected['dev'] || $actual['ino'] !== $expected['ino']
            || flock($probe, LOCK_EX | LOCK_NB) || !flock($file, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('invalid inherited lock');
        }
    } finally {
        fclose($probe);
    }
    return $file;
}
