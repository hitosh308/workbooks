<?php
declare(strict_types=1);

namespace App\Service\Release;

use App\Poc07\AtomicFile;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Closure;
use RuntimeException;
use WorkbooksPrivateJson;

final class GuestMaintenance
{
    /** Serialize with the existing deploy and backup commands. */
    public static function locked(Closure $work): mixed
    {
        $path = ProductionGuest::PRIVATE_ROOT . '/deploy.lock';
        $lock = WorkbooksPrivateJson::open($path);
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Production maintenance is busy.');
            }

            return $work($lock);
        } finally {
            fclose($lock);
        }
    }

    /** Pass a held deploy.lock followed by the exclusive guest permit to the operation.
     *
     * @param resource $lock Exclusive deploy lock.
     */
    public static function closed($lock, Closure $work): mixed
    {
        self::inherited($lock, ProductionGuest::PRIVATE_ROOT . '/deploy.lock');
        [$fence] = WorkbooksPrivateJson::read(ProductionGuest::DIRECTORY . '/fence.json');
        ProductionGuest::requireDigest($fence['fence'] ?? '');

        return GuestAdmission::drainProduction($fence, static fn($gate) => $work($fence, $gate));
    }

    /** Validate a real inherited lock descriptor, including ownership of the existing exclusive lock.
     *
     * @param resource|false $held Inherited lock descriptor.
     */
    public static function inherited($held, string $path): void
    {
        $probe = WorkbooksPrivateJson::open($path);
        try {
            $expected = fstat($probe);
            $actual = is_resource($held) ? fstat($held) : false;
            if (
                !$expected || !$actual || $expected['dev'] !== $actual['dev'] || $expected['ino'] !== $actual['ino']
                || flock($probe, LOCK_EX | LOCK_NB, $blocked) || $blocked !== 1 || !flock($held, LOCK_EX | LOCK_NB)
            ) {
                throw new RuntimeException('Production maintenance lock is unavailable.');
            }
        } finally {
            fclose($probe);
        }
    }

    /** Bind an operation to the latest external witness, the active configuration and the drained window.
     *
     * @param array<string,string> $fence Closed fence.
     * @return array<string,string>
     */
    public static function binding(array $fence): array
    {
        [$life, $digest] = ProductionGuest::lifecycle();

        return [
            'fence' => $fence['fence'], 'generation' => $life['generation'], 'lifecycle' => $digest,
            'sha' => ProductionGuest::deployedSha(), 'settings' => ProductionGuest::settings(),
            'database' => $life['database'],
        ];
    }

    /** Owner-side operations other than the deployment and backup entry points.
     *
     * @param array<string,string> $requested Operation-specific approval fields.
     */
    public static function run(string $operation, Connection $db, array $requested, Closure $work): mixed
    {
        if (PHP_SAPI !== 'cli' || !ReleaseMode::productionGuest()) {
            throw new RuntimeException('Production maintenance is unavailable.');
        }

        return self::locked(static function ($lock) use ($operation, $db, $requested, $work): mixed {
            $maintain = static function (array $fence, $gate) use ($operation, $db, $requested, $work, $lock): mixed {
                $binding = self::binding($fence);
                $approval = ProductionGuest::signed($operation, $binding + $requested);
                $baseline = $operation === 'restore' && $binding['sha'] === ProductionGuest::FIRST_SHA;
                ProductionGuest::validate($db, baseline: $baseline);
                self::consume($operation, $fence);

                return $work($binding, $approval, $lock, $gate);
            };

            return self::closed($lock, $maintain);
        });
    }

    /** Prevent re-running a possibly interrupted operation in the same window.
     *
     * @param array<string,string> $fence Current fence.
     */
    public static function consume(string $operation, array $fence): void
    {
        $path = ProductionGuest::DIRECTORY . '/' . $operation . '.used';
        clearstatcache(true, $path);
        if (file_exists($path) || is_link($path)) {
            [$used] = WorkbooksPrivateJson::read($path);
            if (($used['fence'] ?? '') === $fence['fence']) {
                throw new RuntimeException('Production maintenance has already started.');
            }
        }
        AtomicFile::replace($path, json_encode(['fence' => $fence['fence'], 'at' => gmdate('c')], JSON_THROW_ON_ERROR));
    }

    /** Stop admin DB/media work for a consistent daily capture while guest learning stays available. */
    public static function media(Closure $work, bool $exclusive = false): mixed
    {
        $lock = WorkbooksPrivateJson::open(ProductionGuest::DIRECTORY . '/media-gate');
        try {
            $deadline = hrtime(true) + 5_000_000_000;
            do {
                if (flock($lock, ($exclusive ? LOCK_EX : LOCK_SH) | LOCK_NB)) {
                    return $work($lock);
                }
                if (!$exclusive) {
                    break;
                }
                usleep(10000);
            } while (hrtime(true) < $deadline);
            throw new RuntimeException('Production media maintenance is busy.');
        } finally {
            fclose($lock);
        }
    }

    /** Initialize once using the recorded bootstrap and the owner-verified history of all media. */
    public static function initialize(Connection $db): void
    {
        self::locked(static function ($lock) use ($db): void {
            self::closed($lock, static function (array $fence) use ($db): void {
                $base = ProductionGuest::PRIVATE_ROOT;
                $dir = ProductionGuest::DIRECTORY;
                $records = [$dir . '/lifecycle.json', $dir . '/bootstrap-success.json', $base . '/service-in.json'];
                foreach ($records as $path) {
                    if (file_exists($path) || is_link($path)) {
                        throw new RuntimeException('Production guest lifecycle already initialized or site in use.');
                    }
                }
                [$success, $initial] = WorkbooksPrivateJson::read($base . '/success.json');
                [$started, $start] = WorkbooksPrivateJson::read($base . '/bootstrap-started.json');
                [$approved, $approvalHash] = WorkbooksPrivateJson::read($base . '/bootstrap-approval.json');
                if (
                    ($success['mode'] ?? '') !== 'bootstrap'
                    || ProductionGuest::deployedSha() !== ProductionGuest::FIRST_SHA
                    || ($started['target'] ?? '') !== ProductionGuest::FIRST_SHA
                    || ($approved['target'] ?? '') !== ProductionGuest::FIRST_SHA
                ) {
                    throw new RuntimeException('Production bootstrap provenance does not match.');
                }
                GuestAdmission::verifyMedia(WORKBOOKS_PRODUCTION_ROOT . '/tmp/');
                $profile = GuestDatabase::profile($dir);
                $version = GuestDatabase::verify($db, $profile);
                $writer = $db->getWriteDriver();
                if (!$writer instanceof Mysql) {
                    throw new RuntimeException('Production guest database is unavailable.');
                }
                GuestSchema::verify($writer, $version, baseline: true);
                GuestDataInventory::check($writer, history: false);
                $bootstrap = hash('sha256', $initial . $start . $approvalHash);
                $lineage = ProductionGuest::lineage();
                $identity = GuestDatabase::digest($profile);
                $approval = ProductionGuest::signed('initialize', [
                    'sha' => ProductionGuest::FIRST_SHA, 'bootstrap' => $bootstrap, 'lineage' => $lineage,
                    'settings' => ProductionGuest::settings(), 'database' => $identity, 'fence' => $fence['fence'],
                ]);
                $generation = $approval['generation'] ?? '';
                ProductionGuest::requireDigest($generation);
                $record = json_encode([
                    'environment' => 'production', 'state' => 'guest-only', 'generation' => $generation,
                    'first_sha' => ProductionGuest::FIRST_SHA, 'bootstrap' => $bootstrap,
                    'lineage' => $lineage, 'database' => $identity,
                ], JSON_THROW_ON_ERROR);
                ProductionGuest::signed('witness', [
                    'lifecycle' => hash('sha256', $record), 'generation' => $generation,
                ], false);
                self::consume('initialize', $fence);
                $source = WorkbooksPrivateJson::open($base . '/success.json');
                try {
                    AtomicFile::replace($dir . '/bootstrap-success.json', stream_get_contents($source));
                } finally {
                    fclose($source);
                }
                AtomicFile::replace($dir . '/lifecycle.json', $record);
            });
        });
    }

    /** Final public transition, after an independent acceptance and explicit signed approval. */
    public static function open(Connection $db): void
    {
        $open = static function (array $binding, array $approval, $deploy, $gate): void {
            [$inspection, $digest] = WorkbooksPrivateJson::read(ProductionGuest::DIRECTORY . '/inspection.json');
            $snapshot = $approval['snapshot'] ?? '';
            ProductionGuest::requireDigest($snapshot);
            [$record, $catalogue] = GuestBackupRecord::verify($snapshot);
            GuestBackupRecord::available($snapshot, $record, $deploy, $gate);
            [$verified] = WorkbooksPrivateJson::read(ProductionGuest::DIRECTORY . "/snapshots/$snapshot.verified.json");
            if (
                ($verified['result'] ?? '') !== 'passed' || ($verified['catalogue'] ?? '') !== $catalogue
                || ($verified['snapshot'] ?? '') !== $snapshot
                || ($approval['catalogue'] ?? '') !== $catalogue
                || is_file(ProductionGuest::DIRECTORY . '/invalidation-in-progress.json')
            ) {
                throw new RuntimeException('Production guest restore or invalidation proof is unavailable.');
            }
            if (
                ($approval['inspection'] ?? '') !== $digest || ($inspection['result'] ?? '') !== 'passed'
                || array_diff_assoc($binding + ['snapshot' => $snapshot], $inspection)
            ) {
                throw new RuntimeException('Production guest inspection is unavailable.');
            }
            ProductionGuest::transition(static function (array $fence) use ($binding): array {
                if (($fence['state'] ?? '') !== 'CLOSED' || ($fence['fence'] ?? '') !== $binding['fence']) {
                    throw new RuntimeException('Production guest fence changed.');
                }

                return $binding + ['state' => 'OPEN', 'environment' => 'production', 'mode' => 'guest'];
            });
        };
        self::run('open', $db, [], $open);
    }
}
