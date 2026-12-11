<?php
declare(strict_types=1);

namespace App\Service\Drive;

use App\Service\Content\AutRegistration;
use App\Service\Content\AutRegistrationResults;
use App\Service\Content\Queue\QueueDocument;
use Cake\Database\Connection;
use Closure;

// Classify filesystem errors without printing private paths.
// phpcs:disable Generic.PHP.NoSilencedErrors
/** @phpstan-import-type DriveRecord from \App\Service\Drive\DriveClient */
final class RegistrationDrive
{
    /**
     * Run under DriveRun::exclusive. A trusted provider is required on both routes.
     *
     * @param \Closure():\Cake\Database\Connection $database Validated environment database.
     * @param \Closure():\App\Service\Drive\DriveClient $drive Drive client factory.
     * @param (\Closure(DriveRecord):?\App\Service\Content\AutRegistrationRequest)|null $request
     * @param \Closure(array<string,mixed>):void $recorded Record the DB result before trying Drive delivery.
     * @param DriveRecord|null $current Latest listing, separate from the adopted request metadata.
     * @param DriveRecord|null $expected
     * @param (\Closure(DriveRecord,string,\App\Service\Drive\DriveClient):\App\Service\Content\AutRegistrationRequest)|null $prepared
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
        ?QueueRegistrationAdmission $staging = null,
        ?array $expected = null,
        ?Closure $prepared = null,
        ?array $current = null,
        ?string $queueRun = null,
    ): array {
        $settings->requireRegistrationEnabled();
        if (($staging === null && $request === null) || ($staging !== null && $prepared === null)) {
            throw new DriveFailure('registration_disabled');
        }
        if ($staging !== null && ($expected === null || $current === null || $queueRun === null)) {
            throw new DriveFailure('queue_submission');
        }
        $db = $database();
        if ($staging === null) {
            AutRegistration::requireIsolatedDatabase($db);
        } else {
            $staging->verify($db);
        }
        $admit = $staging === null ? $run->admit(...) : $run->admitQueue(...);
        $admit();
        $client = $drive();
        $name = 'registration-' . bin2hex(random_bytes(16)) . '.zip';
        $path = $work . '/in-' . $name;
        try {
            QueueDocument::check(DriveSettings::validId($id), 'target');
            $baseline = $expected;
            if ($current !== null) {
                QueueDocument::check($expected !== null && DriveClient::matches($expected, $current), 'changed');
                $baseline = $current;
            }
            if ($baseline !== null) {
                $paths = glob($work . '/registration-observation-' . $id . '-*.json');
                QueueDocument::check($paths !== false, 'queue_storage');
                foreach ($paths as $priorPath) {
                    $prior = QueueDocument::read($priorPath);
                    QueueDocument::check(DriveClient::matches($expected ?? $baseline, $prior['observed']), 'changed');
                    if ($current !== null) {
                        QueueDocument::check(DriveClient::matches($prior['observed'], $current), 'changed');
                    }
                    if (QueuePublication::newer($prior['observed']['version'], $baseline['version'])) {
                        $baseline = $prior['observed'];
                    }
                }
            }
            $file = $client->download($id, $name, pendingOnly: true, expected: $baseline, queueRun: $queueRun);
            if ($expected !== null) {
                // The request and quality evidence bind the original observation, not a later Drive version.
                $audit = $work . '/registration-observation-' . $id . '-' . $file['version'] . '.json';
                if (!DriveSettings::exists($audit)) {
                    QueueDocument::save($audit, ['expected' => $expected, 'observed' => $file]);
                }
                $file = $expected;
            }
            AutRegistrationResults::requireCompatible($db, $client, $settings->environment, $settings->maxBytes());
            $provider = $staging === null ? $request : static fn() => $prepared($file, $path, $client);
            if ($provider === null) {
                throw new DriveFailure('registration_disabled');
            }
            $result = AutRegistration::process(
                $db,
                $work,
                $path,
                $settings->environment,
                $file,
                $settings->maxBytes(),
                $provider,
                $admit,
                $staging,
            );
        } finally {
            if (DriveSettings::exists($path) && !@unlink($path)) {
                throw new DriveFailure('local_io', retryable: true);
            }
        }
        $recorded($result);
        $admit();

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
