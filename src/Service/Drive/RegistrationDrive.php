<?php
declare(strict_types=1);

namespace App\Service\Drive;

use App\Service\Content\AutRegistration;
use App\Service\Content\AutRegistrationResults;
use Cake\Database\Connection;
use Closure;

// Classify filesystem errors without printing private paths.
// phpcs:disable Generic.PHP.NoSilencedErrors
final class RegistrationDrive
{
    /**
     * Run under DriveRun::exclusive. The queue provider stays absent in deployed AUT-005.
     *
     * @param \Closure():\Cake\Database\Connection $database Validated environment database.
     * @param \Closure():\App\Service\Drive\DriveClient $drive Drive client factory.
     * @param \Closure(array{id:string,mimeType:string,size:int,sha256Checksum:string,version:string}):?\App\Service\Content\AutRegistrationRequest|null $request
     * @param \Closure(array<string,mixed>):void $recorded Record the DB result before trying Drive delivery.
     * @return array<string,mixed>
     */
    public static function register(
        DriveSettings $settings,
        DriveRun $run,
        string $work,
        string $id,
        Closure $database,
        Closure $drive,
        ?Closure $request,
        Closure $recorded,
    ): array {
        $settings->requireRegistrationEnabled();
        if ($request === null) {
            throw new DriveFailure('registration_disabled');
        }
        $db = $database();
        AutRegistration::requireIsolatedDatabase($db);
        $client = $drive();
        $name = 'registration-' . bin2hex(random_bytes(16)) . '.zip';
        $path = $work . '/in-' . $name;
        try {
            $file = $client->download($id, $name, pendingOnly: true);
            AutRegistrationResults::requireCompatible($db, $client, $settings->environment, $settings->maxBytes());
            $result = AutRegistration::process(
                $db,
                $work,
                $path,
                $settings->environment,
                $file,
                $settings->maxBytes(),
                $request,
                $run->admit(...),
            );
        } finally {
            if (DriveSettings::exists($path) && !@unlink($path)) {
                throw new DriveFailure('local_io', retryable: true);
            }
        }
        $recorded($result);
        $run->admit();

        return [
            'registration' => $result,
            'delivery' => AutRegistrationResults::publish(
                $db,
                $client,
                $work,
                $settings->environment,
                $settings->maxBytes(),
            )['result'],
        ];
    }

    /**
     * Rebuild and send confirmed results from the database.
     *
     * @return array<string,mixed>
     */
    public static function resend(
        DriveSettings $settings,
        Connection $db,
        DriveClient $drive,
        string $work,
    ): array {
        $settings->requireRegistrationEnabled();

        return AutRegistrationResults::publish($db, $drive, $work, $settings->environment, $settings->maxBytes());
    }
}
