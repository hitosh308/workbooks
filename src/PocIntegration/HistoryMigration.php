<?php
declare(strict_types=1);

namespace App\PocIntegration;

use App\Poc02\Sessions;
use App\Poc03\Learning;
use App\Poc03\Rejected;
use App\Poc03\Transfer;
use Cake\Http\Session;

/**
 * Isolated PoC service entry point for detailed guest exercises and migration.
 *
 * @phpstan-type GuestSource array{expires_at:int, revision:int, records:string, row_revisions:string}
 */
final class HistoryMigration
{
    private const DATA = 'TransferLearning';

    /** Use independent guest and member stores with the transfer service. */
    public function __construct(private Sessions $guests, private Sessions $members, private Transfer $transfer)
    {
    }

    /**
     * Store full records produced by the PoC exercise under the guest session lock.
     *
     * @param array<string, array<string, mixed>> $records
     * @return array<string, mixed>
     */
    public function saveGuest(mixed $guest, int $revision, array $records): array
    {
        Learning::validate($records);
        Learning::checkReferences($records);

        return $this->guest($guest, function (Session $session, array $source) use ($revision, $records): array {
            if ($source['revision'] !== $revision) {
                throw new Rejected('stale-revision', 409);
            }

            return ['revision' => $this->save($session, $source, $records)];
        });
    }

    /**
     * Resolve the member and capture the current version of the guest records.
     *
     * @return array<string, mixed>
     */
    public function preview(mixed $guest, mixed $member): array
    {
        $subject = $this->member($member);

        return $this->guest($guest, function (Session $session, array $source, string $key) use ($subject): array {
            if (Learning::decode($source['records']) === []) {
                throw new Rejected('empty-snapshot', 409);
            }

            return $this->transfer->preview($subject, $key, $source);
        });
    }

    /**
     * Apply the agreed snapshot and serialize selective cleanup after DB commit.
     *
     * @return array<string, mixed>
     */
    public function migrate(
        mixed $guest,
        mixed $member,
        string $id,
        string $digest,
        bool $consent,
    ): array {
        return $this->guest($guest, function (
            Session $session,
            array $source,
            string $key,
        ) use (
            $member,
            $id,
            $digest,
            $consent,
        ): array {
            return $this->transfer->migrate(
                $this->member($member),
                $key,
                $id,
                $digest,
                $consent,
                $source,
                fn(array $remaining): int => $this->save($session, $source, $remaining),
            );
        });
    }

    /** Require an active member session and derive the server-side fixture ID. */
    private function member(mixed $token): string
    {
        return $this->members->memberSubject($token) ?? throw new Rejected('authentication-required', 401);
    }

    /**
     * Open the transfer records associated with the active guest session.
     *
     * @param callable(\Cake\Http\Session, GuestSource, string): array<string, mixed> $work
     * @return array<string, mixed>
     */
    private function guest(mixed $token, callable $work): array
    {
        $response = $this->guests->withGuestLearning($token, static function (
            Session $session,
            int $expires,
            string $key,
        ) use ($work): array {
            $stored = $session->read(self::DATA) ?? ['revision' => 0, 'records' => '[]', 'row_revisions' => '[]'];
            if (
                !is_int($stored['revision'] ?? null) || !is_string($stored['records'] ?? null) ||
                !is_string($stored['row_revisions'] ?? null)
            ) {
                throw new Rejected('invalid-guest-data', 409);
            }
            $source = [
                'expires_at' => $expires,
                'revision' => $stored['revision'],
                'records' => $stored['records'],
                'row_revisions' => $stored['row_revisions'],
            ];
            $key = hash('sha256', 'poc02-transfer:' . $key);

            return ['transfer' => $work($session, $source, $key)];
        });

        return $response['transfer'] ?? throw new Rejected('guest-inactive', 409);
    }

    /**
     * Keep stable row revisions for unchanged records and advance changed rows.
     *
     * @param GuestSource $source
     * @param array<string, array<string, mixed>> $records
     */
    private function save(Session $session, array $source, array $records): int
    {
        $revision = $source['revision'] + 1;
        $revisions = Learning::rowRevisions(
            Learning::decode($source['records']),
            Learning::decode($source['row_revisions']),
            $records,
            $revision,
        );
        $session->write(self::DATA, [
            'revision' => $revision,
            'records' => Learning::encode($records),
            'row_revisions' => Learning::encode($revisions),
        ]);

        return $revision;
    }
}
