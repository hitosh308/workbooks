<?php
declare(strict_types=1);

namespace App\Service\Content\Queue;

use App\Poc07\AtomicFile;
use App\Service\Content\ImportPackage;
use App\Service\Drive\DriveSettings;
use stdClass;
use WorkbooksPrivateJson;

// A failed filesystem operation keeps the existing owner stop and the recovery journal in place.
// phpcs:disable Generic.PHP.NoSilencedErrors
final readonly class ProductionConfigStore
{
    public const PENDING = 'aut-production-config.pending.json';
    private const JOURNAL_LIMIT = 4194304;

    /** Use the server-selected private root supplied by the staging admission gate. */
    public function __construct(private string $private)
    {
    }

    /** @return array<string,mixed>|null */
    public function pending(): ?array
    {
        $path = $this->private . '/' . self::PENDING;

        return DriveSettings::exists($path) ? QueueDocument::read($path, self::JOURNAL_LIMIT) : null;
    }

    /** Require the operator-owned queue stop while applying or recovering a change. */
    public function requireStopped(): void
    {
        $path = $this->private . '/aut-queue.stop';
        QueueDocument::check(DriveSettings::exists($path), 'queue_stop_required');
        $handle = WorkbooksPrivateJson::open($path);
        fclose($handle);
    }

    /**
     * @param array{certification:string,exam:string} $pair
     * @return array{document:\stdClass,had_approvals:bool,approval:?array<string,mixed>,index:?string,index_sha256:?string}
     */
    public function state(array $pair): array
    {
        $hasApprovals = DriveSettings::exists($this->private . '/' . ProductionApprovals::FILE);
        $document = $hasApprovals ? ProductionApprovals::document($this->private) :
            (object)['format' => 'aut-production-approvals-1', 'environment' => 'staging', 'approvals' => []];
        $row = ProductionApprovals::fromDocument($this->private, $document)
            ->configured($pair['certification'], $pair['exam']);
        unset($row['environment']);
        $path = $this->indexDirectory($pair) . '/index.json';
        $index = DriveSettings::exists($path) ? QueueDocument::readBytes($path, ProductionConfigInput::LIMIT) : null;

        return ['document' => $document, 'had_approvals' => $hasApprovals, 'approval' => $row, 'index' => $index,
            'index_sha256' => $index === null ? null : ImportPackage::digest(QueueDocument::decode($index))];
    }

    /**
     * @param array{certification:string,exam:string} $pair
     * @param array<string,mixed> $approval
     * @param array<string,mixed> $index
     * @param array<string,mixed> $confirmation
     */
    public function apply(array $pair, array $approval, array $index, string $originals, array $confirmation): string
    {
        $this->requireStopped();
        $state = $this->state($pair);
        $pending = $this->pending();
        $after = self::fingerprint($approval, $approval['official_index_sha256']);
        $current = self::fingerprint($state['approval'], $state['index_sha256']);
        if ($pending === null && $current === $after) {
            new OfficialExampleIndex($this->private, $approval);

            return 'UNCHANGED';
        }
        if ($pending === null) {
            QueueDocument::check($current === $confirmation['private_before'], 'config_conflict');
            $this->replaceApproval($state['document'], $pair, $approval);
            $pending = ['pair' => $pair, 'confirmation' => $confirmation, 'after' => $after,
                'had_approvals' => $state['had_approvals'], 'before_approval' => $state['approval'],
                'before_index' => $state['index'] === null ? null : base64_encode($state['index'])];
            QueueDocument::save($this->private . '/' . self::PENDING, $pending, self::JOURNAL_LIMIT);
        } else {
            QueueDocument::check($pending['pair'] === $pair && $pending['confirmation'] === $confirmation
                && $pending['after'] === $after, 'config_recovery_pending');
            self::requireJournalState($current, $pending);
        }

        $home = $this->indexDirectory($pair, create: true);
        if ($approval['official_mode'] === QueueProfile::RETAINED_ORIGINAL) {
            foreach ($index['sources'] as $source) {
                $path = $home . '/' . $source['original'];
                if (!DriveSettings::exists($path)) {
                    AtomicFile::replace($path, OfficialExampleIndex::original(
                        $source,
                        $originals . '/' . $source['original'],
                    ));
                }
                OfficialExampleIndex::original($source, $path);
            }
        }
        if ($state['index_sha256'] !== $after['index_sha256']) {
            QueueDocument::save($home . '/index.json', $index);
        }
        new OfficialExampleIndex($this->private, $approval);
        AtomicFile::syncDirectory($home);
        if ($current['approval_sha256'] !== $after['approval_sha256']) {
            $this->saveApproval($this->replaceApproval($state['document'], $pair, $approval), true);
        }
        AtomicFile::syncDirectory($this->private);
        $this->remove($this->private . '/' . self::PENDING);

        return 'APPLIED';
    }

    /** Restore the pre-update target row and original index. Retain newly copied content-addressed files. */
    public function rollback(): void
    {
        $this->requireStopped();
        $pending = $this->pending();
        QueueDocument::check($pending !== null, 'config_no_recovery');
        $pair = $pending['pair'];
        $state = $this->state($pair);
        $current = self::fingerprint($state['approval'], $state['index_sha256']);
        self::requireJournalState($current, $pending);
        $before = $pending['confirmation']['private_before'];
        $document = $this->replaceApproval($state['document'], $pair, $pending['before_approval']);
        if ($current['index_sha256'] !== $before['index_sha256']) {
            $path = $this->indexDirectory($pair, create: true) . '/index.json';
            if ($pending['before_index'] === null) {
                $this->remove($path);
            } else {
                $bytes = base64_decode($pending['before_index'], true);
                QueueDocument::check(
                    is_string($bytes)
                    && ImportPackage::digest(QueueDocument::decode($bytes)) === $before['index_sha256'],
                    'config_recovery_pending',
                );
                AtomicFile::replace($path, $bytes);
            }
        }
        $this->saveApproval($document, $pending['had_approvals']);
        $this->remove($this->private . '/' . self::PENDING);
    }

    /**
     * @param array<string,mixed>|null $approval
     * @return array{approval_sha256:?string,index_sha256:?string}
     */
    public static function fingerprint(?array $approval, ?string $indexSha): array
    {
        return ['approval_sha256' => $approval === null ? null : ImportPackage::digest($approval),
            'index_sha256' => $indexSha];
    }

    /**
     * @param array<string,mixed> $current
     * @param array<string,mixed> $journal
     */
    private static function requireJournalState(array $current, array $journal): void
    {
        foreach ($current as $key => $value) {
            QueueDocument::check($value === $journal['confirmation']['private_before'][$key]
                || $value === $journal['after'][$key], 'config_conflict');
        }
    }

    /**
     * Validate a scoped edit and its serialized size before any files are published.
     *
     * @param array{certification:string,exam:string} $pair
     * @param array<string,mixed>|null $approval
     */
    public function replaceApproval(stdClass $document, array $pair, ?array $approval): stdClass
    {
        $copy = clone $document;
        $copy->approvals = [];
        foreach ($document->approvals as $item) {
            if ($item->certification === $pair['certification'] && $item->exam === $pair['exam']) {
                if ($approval !== null) {
                    $copy->approvals[] = (object)$approval;
                    $approval = null;
                }
            } else {
                $copy->approvals[] = $item;
            }
        }
        if ($approval !== null) {
            $copy->approvals[] = (object)$approval;
        }
        ProductionApprovals::fromDocument($this->private, $copy);
        $bytes = json_encode($copy, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        QueueDocument::check(strlen($bytes) + 1 <= ProductionConfigInput::LIMIT, 'config_capacity');

        return $copy;
    }

    /** Restore absence for an initial install if there are no other approvals to preserve. */
    private function saveApproval(stdClass $document, bool $keepEmpty): void
    {
        $path = $this->private . '/' . ProductionApprovals::FILE;
        if ($keepEmpty || $document->approvals !== []) {
            QueueDocument::save($path, (array)$document);
        } elseif (DriveSettings::exists($path)) {
            $this->remove($path);
        }
    }

    /** @param array{certification:string,exam:string} $pair */
    private function indexDirectory(array $pair, bool $create = false): string
    {
        QueueDocument::check(
            QueueDocument::code($pair['certification']) && QueueDocument::examCode($pair['exam']),
            'config_scope',
        );
        $path = $this->private;
        foreach (['aut-official', $pair['certification'], $pair['exam']] as $directory) {
            $parent = $path;
            $path .= '/' . $directory;
            if ($create && !DriveSettings::exists($path)) {
                QueueDocument::check(@mkdir($path, 0700), 'queue_storage');
            }
            if ($create || DriveSettings::exists($path)) {
                WorkbooksPrivateJson::directory($path, writable: $create);
            }
            if ($create) {
                AtomicFile::syncDirectory($parent);
            }
        }

        return $path;
    }

    /** Record the removal durably before allowing the next operation. */
    private function remove(string $path): void
    {
        QueueDocument::check(@unlink($path), 'queue_storage');
        AtomicFile::syncDirectory(dirname($path));
    }
}
