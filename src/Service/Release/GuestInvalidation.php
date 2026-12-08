<?php
declare(strict_types=1);

namespace App\Service\Release;

use App\Poc07\AtomicFile;
use Cake\Database\Connection;
use RuntimeException;
use WorkbooksPrivateJson;

final class GuestInvalidation
{
    /** Invalidate short-lived production state while preserving accounts and audit rows. */
    public static function rotate(Connection $db, string $snapshot): void
    {
        GuestMaintenance::run('invalidate', $db, ['snapshot' => $snapshot], static function (
            array $binding,
            array $approval,
        ) use (
            $db,
            $snapshot,
        ): void {
            [, $catalogue] = GuestBackupRecord::verify($snapshot);
            [$proof] = WorkbooksPrivateJson::read(ProductionGuest::DIRECTORY . "/snapshots/$snapshot.verified.json");
            if (
                ($approval['catalogue'] ?? '') !== $catalogue || ($proof['result'] ?? '') !== 'passed'
                || array_diff_assoc($binding + ['snapshot' => $snapshot, 'catalogue' => $catalogue], $proof)
            ) {
                throw new RuntimeException('Production invalidation lacks a current verified restore.');
            }
            $journal = ProductionGuest::DIRECTORY . '/invalidation-in-progress.json';
            if (file_exists($journal) || is_link($journal)) {
                throw new RuntimeException('Production invalidation is unfinished.');
            }
            AtomicFile::replace($journal, json_encode($binding + ['snapshot' => $snapshot], JSON_THROW_ON_ERROR));
            self::invalidate(
                $db,
                ProductionGuest::PRIVATE_ROOT,
                WORKBOOKS_PRODUCTION_ROOT . '/tmp',
                ProductionGuest::PRIVATE_ROOT . '/media',
                $binding['fence'],
            );
            if (!unlink($journal)) {
                throw new RuntimeException('Production invalidation record could not be cleared.');
            }
        });
    }

    /** Rotate the namespaces under an exclusive, drained window. */
    public static function invalidate(
        Connection $db,
        string $private,
        string $tmp,
        string $media,
        string $generation,
    ): void {
        $path = $private . '/environment.json';
        [$settings] = WorkbooksPrivateJson::read($path);
        $archive = $private . '/guest-release/invalidated-' . $generation;
        if (!mkdir($archive, 0700)) {
            throw new RuntimeException('Production invalidation has already started.');
        }
        $db->transactional(static function (Connection $db): void {
            $db->execute('DELETE FROM admin_sessions');
        });
        $sessions = $tmp . '/sessions';
        WorkbooksPrivateJson::directory($sessions);
        if (!rename($sessions, $archive . '/sessions') || !mkdir($sessions, 0700)) {
            throw new RuntimeException('Production session isolation failed.');
        }
        clearstatcache(true, $media . '/imports');
        if (file_exists($media . '/imports') || is_link($media . '/imports')) {
            WorkbooksPrivateJson::directory($media . '/imports');
            if (!rename($media . '/imports', $archive . '/imports')) {
                throw new RuntimeException('Production import isolation failed.');
            }
        }
        // Cake's CSRF cookies and the independent admin-token digests also use the security salt.
        $key = 'guest-' . bin2hex(random_bytes(8));
        $settings['LEARNING_SESSION_EPOCH'] = bin2hex(random_bytes(32));
        $settings['OPERATION_CONTEXT_EPOCH'] = bin2hex(random_bytes(32));
        $settings['OPERATION_CONTEXT_KEYS'] = json_encode([$key => bin2hex(random_bytes(32))], JSON_THROW_ON_ERROR);
        $settings['OPERATION_CONTEXT_ACTIVE_KEY'] = $key;
        $settings['SECURITY_SALT'] = bin2hex(random_bytes(32));
        AtomicFile::replace($path, json_encode($settings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}
