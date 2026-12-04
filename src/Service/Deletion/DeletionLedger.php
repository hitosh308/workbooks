<?php
declare(strict_types=1);

namespace App\Service\Deletion;

use Generator;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;

final class DeletionLedger
{
    private const FORMAT = 1;

    /**
     * @param \App\Service\Deletion\LedgerStorage $storage Independent witness and immutable storage.
     * @param string $environment Expected environment.
     * @param string $ledger Expected ledger identity.
     * @param int $activeKey Active signing key generation.
     * @param array<int,string> $keys Dedicated binary HMAC keys indexed by generation.
     */
    public function __construct(
        private readonly LedgerStorage $storage,
        private readonly string $environment,
        private readonly string $ledger,
        private readonly int $activeKey,
        #[SensitiveParameter] private readonly array $keys,
    ) {
        foreach ($keys as $generation => $key) {
            if ($generation < 1 || strlen($key) !== 32) {
                throw new InvalidArgumentException('Invalid deletion ledger keys');
            }
        }
        if (!isset($keys[$activeKey])) {
            throw new InvalidArgumentException('Missing deletion ledger signing key');
        }
    }

    /**
     * Prepare a signed empty root for explicit provisioning by the witness administrator.
     * Reads and writes never provision a witness.
     */
    public function genesis(): LedgerCommit
    {
        return $this->saveRoot(0, null, []);
    }

    /** Read and verify the committed generation and the entire index. */
    public function latest(): LedgerCommit
    {
        $commit = $this->storage->latest();
        $this->scanFrom($commit, $commit);

        return $commit;
    }

    /** Return an authenticated presence or absence from the latest complete index. */
    public function lookup(string $incarnation): ?DeletionRecord
    {
        DeletionRecord::validateUuid($incarnation);

        return $this->scan()[$incarnation] ?? null;
    }

    /** Resolve an operation from the latest committed state. */
    public function resolve(string $operation): ?DeletionRecord
    {
        DeletionRecord::validateUuid($operation);
        $result = null;
        foreach ($this->history($this->storage->latest()) as [, $records]) {
            foreach ($records as $record) {
                if ($record->operation === $operation) {
                    $result ??= $record;
                }
            }
        }

        return $result;
    }

    /**
     * Scan a fixed committed root. A supplied root must be reachable from the latest witness.
     *
     * @return array<string, \App\Service\Deletion\DeletionRecord>
     */
    public function scan(?LedgerCommit $fixed = null): array
    {
        $current = $this->storage->latest();

        return $this->scanFrom($current, $fixed ?? $current);
    }

    /** @return array<string, \App\Service\Deletion\DeletionRecord> Verified fixed snapshot. */
    private function scanFrom(LedgerCommit $current, LedgerCommit $fixed): array
    {
        $result = null;
        foreach ($this->history($current) as [$commit, $records]) {
            if ($commit->fields() === $fixed->fields()) {
                $result = $records;
            }
        }

        return $result ?? throw self::invalid();
    }

    /**
     * @return \Generator<int,array{\App\Service\Deletion\LedgerCommit,array<string,\App\Service\Deletion\DeletionRecord>,array<string,string>}>
     */
    private function history(LedgerCommit $commit): Generator
    {
        do {
            [$parent, $records, $index] = $this->readRoot($commit);
            yield [$commit, $records, $index];
            $commit = $parent;
        } while ($commit !== null);
    }

    /**
     * Publish one record against its original witness. Business transitions belong to the withdrawal service.
     * False means the caller must reread, and must not silently rebase the original request.
     */
    public function publish(LedgerCommit $expected, DeletionRecord $record): bool
    {
        $current = $this->storage->latest();
        $index = null;
        foreach ($this->history($current) as [, $records, $historicalIndex]) {
            $index ??= $historicalIndex;
            foreach ($records as $existing) {
                if ($existing->operation === $record->operation && $existing->incarnation !== $record->incarnation) {
                    throw self::invalid();
                }
            }
        }
        if ($current->fields() !== $expected->fields()) {
            return false;
        }
        if ($index === null || $current->generation === PHP_INT_MAX || $this->activeKey < $current->keyGeneration) {
            throw self::invalid();
        }
        $index[$record->incarnation] = $this->save('record', $record->fields());
        ksort($index, SORT_STRING);
        $next = $this->saveRoot($current->generation + 1, $current, $index);
        $this->readRoot($next);

        return $this->storage->compareAndSwap($current, $next);
    }

    /** @param array<string,string> $index Verified record references. */
    private function saveRoot(int $generation, ?LedgerCommit $parent, array $index): LedgerCommit
    {
        $root = $this->save('root', [$generation, $parent?->fields(), $index]);

        return new LedgerCommit($this->environment, $this->ledger, $generation, $root, $this->activeKey);
    }

    /** @return array{?\App\Service\Deletion\LedgerCommit,array<string,\App\Service\Deletion\DeletionRecord>,array<string,string>} Verified root. */
    private function readRoot(LedgerCommit $commit): array
    {
        if ($commit->environment !== $this->environment || $commit->ledger !== $this->ledger) {
            throw self::invalid();
        }
        [$key, $root] = $this->read('root', $commit->root);
        if (
            $key !== $commit->keyGeneration || count($root) !== 3
            || $root[0] !== $commit->generation || !is_array($root[2])
        ) {
            throw self::invalid();
        }
        $parent = $root[1] === null ? null : self::commit($root[1]);
        if (
            $commit->generation === 0 ? ($parent !== null || $root[2] !== []) :
                ($parent === null || $parent->generation !== $commit->generation - 1
                 || $parent->environment !== $commit->environment || $parent->ledger !== $commit->ledger
                 || $parent->keyGeneration > $commit->keyGeneration)
        ) {
            throw self::invalid();
        }
        $records = [];
        $index = [];
        $operations = [];
        foreach ($root[2] as $incarnation => $digest) {
            if (!is_string($incarnation) || !is_string($digest)) {
                throw self::invalid();
            }
            [$recordKey, $data] = $this->read('record', $digest);
            if (
                count($data) !== 5 || !is_string($data[0]) || $data[1] !== $incarnation
                || !is_string($data[2]) || ($data[3] !== null && !is_int($data[3]))
                || !is_int($data[4]) || isset($operations[$data[0]]) || $recordKey > $commit->keyGeneration
            ) {
                throw self::invalid();
            }
            $records[$incarnation] = new DeletionRecord($data[0], $incarnation, $data[2], $data[3], $data[4]);
            $operations[$data[0]] = true;
            $index[$incarnation] = $digest;
        }

        return [$parent, $records, $index];
    }

    /** Parse a typed witness. */
    public static function commit(mixed $fields): LedgerCommit
    {
        if (
            !is_array($fields) || !array_is_list($fields) || count($fields) !== 5
            || !is_string($fields[0]) || !is_string($fields[1]) || !is_int($fields[2])
            || !is_string($fields[3]) || !is_int($fields[4])
        ) {
            throw self::invalid();
        }

        return new LedgerCommit($fields[0], $fields[1], $fields[2], $fields[3], $fields[4]);
    }

    /** @param list<mixed> $fields Canonical record or root data. */
    private function save(string $type, array $fields): string
    {
        $body = json_encode([
            self::FORMAT, $this->environment, $this->ledger, $type, $this->activeKey, $fields,
        ], JSON_THROW_ON_ERROR);
        $bytes = json_encode([$body, hash_hmac('sha256', $body, $this->keys[$this->activeKey])], JSON_THROW_ON_ERROR);
        $digest = hash('sha256', $bytes);
        $this->storage->put($digest, $bytes);

        return $digest;
    }

    /** @return array{int,list<mixed>} Authenticated object. */
    private function read(string $type, string $digest): array
    {
        $bytes = $this->storage->object($digest);
        if (!hash_equals($digest, hash('sha256', $bytes))) {
            throw self::invalid();
        }
        $envelope = json_decode($bytes, true, 12, JSON_THROW_ON_ERROR);
        if (
            !is_array($envelope) || !array_is_list($envelope) || count($envelope) !== 2
            || !is_string($envelope[0]) || !is_string($envelope[1])
        ) {
            throw self::invalid();
        }
        $body = json_decode($envelope[0], true, 12, JSON_THROW_ON_ERROR);
        if (
            !is_array($body) || !array_is_list($body) || count($body) !== 6
            || $body[0] !== self::FORMAT || $body[1] !== $this->environment || $body[2] !== $this->ledger
            || $body[3] !== $type || !is_int($body[4]) || !isset($this->keys[$body[4]])
            || !is_array($body[5]) || !array_is_list($body[5])
            || !hash_equals(hash_hmac('sha256', $envelope[0], $this->keys[$body[4]]), $envelope[1])
        ) {
            throw self::invalid();
        }

        return [$body[4], $body[5]];
    }

    /** Return a content-free failure. */
    private static function invalid(): RuntimeException
    {
        return new RuntimeException('Deletion ledger integrity unavailable');
    }
}
