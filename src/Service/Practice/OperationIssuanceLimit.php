<?php
declare(strict_types=1);

namespace App\Service\Practice;

use App\Service\Release\ReleaseMode;
use Cake\Http\Exception\ServiceUnavailableException;
use Cake\Http\Exception\TooManyRequestsException;
use Cake\Utility\Security;

final class OperationIssuanceLimit
{
    /** Keep a bounded per-actor counter on the same shared storage as guest sessions. */
    public static function check(string $subject, int $now): void
    {
        $key = hash_hmac('sha256', 'issuance:' . $subject, Security::getSalt());
        $namespace = ReleaseMode::guest() ? 'guest-operation-issuance' : 'operation-issuance';
        $directory = TMP . 'sessions' . DIRECTORY_SEPARATOR . $namespace;
        $failure = new ServiceUnavailableException('操作文脈の発行状況を確認できません。');
        set_error_handler(static fn(): bool => true, E_WARNING);
        try {
            if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
                throw $failure;
            }
            $file = fopen($directory . DIRECTORY_SEPARATOR . substr($key, 0, 2), 'c+b');
        } finally {
            restore_error_handler();
        }
        if ($file === false) {
            throw $failure;
        }
        try {
            if (!flock($file, LOCK_EX)) {
                throw $failure;
            }
            $minute = intdiv($now, 60);
            $text = stream_get_contents($file, 200000);
            $saved = $text === '' ? [] : json_decode((string)$text, true);
            if (!is_array($saved)) {
                throw $failure;
            }
            $counts = ($saved['minute'] ?? null) === $minute ? ($saved['counts'] ?? null) : [];
            if (!is_array($counts) || count($counts) >= 2048 || ($counts[$key] ?? 0) >= 120) {
                throw new TooManyRequestsException('しばらく待ってからもう一度お試しください。');
            }
            $counts[$key] = ($counts[$key] ?? 0) + 1;
            $updated = json_encode(['minute' => $minute, 'counts' => $counts], JSON_THROW_ON_ERROR);
            if (
                !rewind($file) || !ftruncate($file, 0) || fwrite($file, $updated) !== strlen($updated) || !fflush($file)
            ) {
                throw $failure;
            }
        } finally {
            fclose($file);
        }
    }
}
