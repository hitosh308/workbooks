<?php
declare(strict_types=1);

namespace App\Service\Drive;

use App\Service\Content\Queue\ProductionConfig;
use App\Service\Content\Queue\ProductionConfigInput;
use App\Service\Content\Queue\ProductionConfigMaster;
use App\Service\Content\Queue\ProductionConfigStore;
use App\Service\Content\Queue\QueueDocument;
use App\Service\Content\Queue\QueueProfile;
use Cake\Database\Connection;
use Closure;

final readonly class ProductionConfigCommands
{
    /**
     * @param \Closure():\App\Service\Drive\DriveClient $drive
     * @param \Closure():\Cake\Database\Connection $database
     */
    public function __construct(
        private string $private,
        private string $root,
        private DriveSettings $settings,
        private Closure $drive,
        private Closure $database,
    ) {
    }

    /**
     * Run under the CLI's staging admission and deploy.lock.
     *
     * @param list<string> $args
     * @return array<string,mixed>
     */
    public function execute(string $command, array $args): array
    {
        $apply = $command === 'production-config-apply';
        $enqueue = $command === 'production-config-queue';
        $store = new ProductionConfigStore($this->private);
        if ($apply) {
            $store->requireStopped();
        } else {
            QueueDocument::check($store->pending() === null, 'config_recovery_pending');
        }
        $this->settings->requireQueue();
        $profile = QueueProfile::load($this->private, $this->settings);
        $operations = new ProductionConfig($this->private, $profile, $this->root, $this->settings->maxBytes());
        $path = realpath($args[0]);
        QueueDocument::check(is_string($path), 'config_input');
        $candidate = ProductionConfigInput::parse(self::inputFile($path, ProductionConfigInput::LIMIT));
        $originals = dirname($path);
        $drive = ($this->drive)();
        $queue = $enqueue ? $drive->queueSnapshot() : null;
        $sheets = $drive->productionRows($queue['version'] ?? null);
        $db = ($this->database)();

        return ProductionConfigMaster::transaction(
            $db,
            $apply,
            function () use ($args, $apply, $operations, $candidate, $originals, $drive, $queue, $sheets, $db): array {
                $master = ProductionConfigMaster::read($db, $candidate->pair());
                $report = $operations->inspect($candidate, $originals, $master, $sheets);
                if ($report['operation'] === 'ERROR') {
                    return $report;
                }
                if ($apply) {
                    // Check the actual readback again after master locking and file validation.
                    QueueDocument::check($drive->productionRows($sheets['version']) === $sheets, 'config_conflict');
                    $reviewed = QueueDocument::decode(self::inputFile($args[1], 8388608));
                    QueueDocument::check(is_array($reviewed['confirmation'] ?? null), 'config_confirmation');

                    return $operations->apply($candidate, $originals, $report, [
                        'certification' => $args[2], 'exam' => $args[3], 'approval_ref' => $args[4],
                        'skill_commit' => $args[7], 'starts_at' => $args[5],
                        'stops_at' => $args[6] === '-' ? null : $args[6],
                    ], $reviewed['confirmation']);
                }
                if ($queue !== null) {
                    QueueDocument::check($this->settings->approvedProductionEnabled(), 'approval_path_inactive');
                    QueueDocument::check(preg_match('/\A[0-9]{1,6}\z/', $args[2]) === 1, 'queue_sheet');

                    return $operations->queue($report, $queue['rows'], $args[1], (int)$args[2]);
                }

                return $report;
            },
        );
    }

    /**
     * The input can be copied from a local operator workspace. Retained originals use the stricter private-file reader.
     *
     * @param positive-int $limit
     */
    private static function inputFile(string $path, int $limit): string
    {
        $resolved = realpath($path);
        QueueDocument::check(is_string($resolved) && is_file($resolved) && is_readable($resolved), 'config_input');
        $bytes = file_get_contents($resolved, length: $limit + 1);
        QueueDocument::check(is_string($bytes) && strlen($bytes) <= $limit, 'config_capacity');

        return $bytes;
    }

    /** @return array<string,mixed> */
    public static function master(Connection $db, string $certification, string $exam): array
    {
        QueueDocument::check(QueueDocument::code($certification) && QueueDocument::examCode($exam), 'config_scope');
        $pair = ['certification' => $certification, 'exam' => $exam];
        $master = ProductionConfigMaster::transaction(
            $db,
            false,
            static fn(): array => ProductionConfigMaster::read($db, $pair),
        );
        if (!isset($master['exam'])) {
            return ['operation' => 'ERROR', 'pair' => $pair, 'issues' => [['reason' => 'master_pair']]];
        }
        $fields = array_flip(['code', 'name', 'title', 'url', 'edition', 'source_type', 'status', 'domain',
            'purpose', 'reference_location']);
        foreach (['certification', 'exam'] as $key) {
            $master[$key] = array_intersect_key($master[$key], $fields);
        }
        foreach (['domains', 'knowledge', 'sources'] as $key) {
            $master[$key] = array_map(
                static fn(array $row): array => array_intersect_key($row, $fields),
                $master[$key],
            );
        }

        return ['pair' => $pair, 'master' => $master];
    }
}
