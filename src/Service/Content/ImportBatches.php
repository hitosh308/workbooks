<?php
declare(strict_types=1);

namespace App\Service\Content;

use App\Service\Admin\AdminDenied;
use Cake\Database\Connection;
use Cake\Utility\Text;
use Cake\Validation\Validation;
use PDOException;

final class ImportBatches
{
    /** Share the authenticated writer connection and private filesystem. */
    public function __construct(private Connection $db, private ImportFiles $files, private bool $reviews = false)
    {
    }

    /**
     * Record the preview and retain a copy for revalidation.
     *
     * @return array<string,mixed>
     */
    public function validate(string $file, int $admin): array
    {
        $package = $this->read($file);
        $manifest = $package->data['manifest'] ?? $package->data;
        $uuid = $manifest['package_id'];
        $batch = $this->db->execute('SELECT * FROM import_batches WHERE package_uuid=? FOR UPDATE', [$uuid])
            ->fetch('assoc');
        if ($batch && (int)$batch['admin_id'] !== $admin) {
            throw new AdminDenied('対象のパッケージは利用できません。', 409);
        }
        if ($batch && !hash_equals(bin2hex($batch['package_hash']), $package->hash)) {
            throw new AdminDenied('このパッケージIDには別の内容が登録されています。', 409);
        }
        if (($batch['status'] ?? null) === 'COMMITTED') {
            return self::result($batch);
        }
        $plan = $this->plan($package);
        $status = $plan->counts['errors'] ? 'INVALID' : 'VALIDATED';
        if ($status === 'VALIDATED') {
            $bytes = file_get_contents($file);
            if ($bytes === false) {
                throw new AdminDenied('ファイルを読み取れません。', 422);
            }
            $this->files->put("imports/$uuid.upload", $bytes);
        }
        $previous = $batch ? json_decode($batch['validation_result'], true, flags: JSON_THROW_ON_ERROR) : [];
        $revision = $plan->revision();
        $preview = ($previous['revision'] ?? null) === $revision && $batch['status'] === $status
            ? $previous['batch_id'] : Text::uuid();
        $validation = json_encode(['batch_id' => $preview, 'revision' => $revision,
            'issues' => $plan->issues, 'diff' => $plan->diff], JSON_THROW_ON_ERROR);
        $counts = json_encode($plan->counts, JSON_THROW_ON_ERROR);
        $this->db->execute(
            'INSERT INTO import_batches
            (package_uuid,admin_id,package_hash,schema_version,status,imported_counts,validation_result,
             created,modified)
            VALUES (?,?,UNHEX(?),?,?,?,?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))
            ON DUPLICATE KEY UPDATE status=?,imported_counts=?,validation_result=?,completed_at=NULL,
            modified=UTC_TIMESTAMP(6)',
            [$uuid, $admin, $package->hash, $manifest['schema_version'], $status, $counts, $validation,
                $status, $counts, $validation],
        );

        return $this->detail($preview, $admin);
    }

    /**
     * Apply a confirmed preview or reproduce its committed result.
     *
     * @return array<string,mixed>
     */
    public function commit(string $preview, int $admin, mixed $hash, mixed $operation): array
    {
        $batch = $this->row($preview, $admin);
        $uuid = $batch['package_uuid'];
        if (
            !is_string($operation) || !Validation::uuid($operation) || !is_string($hash)
            || !hash_equals(bin2hex($batch['package_hash']), $hash)
        ) {
            throw new AdminDenied('操作IDまたは検証済みハッシュが一致しません。', 409);
        }
        $receipt = $this->db->execute('SELECT operation_type,request_hash FROM operation_receipts
            WHERE admin_id=? AND operation_uuid=? FOR UPDATE', [$admin, $operation])->fetch('assoc');
        $type = $this->reviews ? 'review-import' : 'content-import';
        $requestHash = ImportPackage::digest([$this->reviews ? 'review' : 'import', $uuid, $hash]);
        if (
            $receipt && ($receipt['operation_type'] !== $type
            || bin2hex($receipt['request_hash']) !== $requestHash)
        ) {
            throw new AdminDenied('操作IDの対象が異なります。', 409);
        }
        if ($batch['status'] !== 'COMMITTED') {
            $path = $this->files->root . "/imports/$uuid.upload";
            if (
                $batch['status'] !== 'VALIDATED' || !is_file($path)
                || strtotime($batch['modified'] . ' UTC') <= time() - 86400
            ) {
                throw new AdminDenied('再度Dry Runを実行してください。', 409);
            }
            $package = $this->read($path);
            $plan = $this->plan($package);
            $stored = json_decode($batch['validation_result'], true, flags: JSON_THROW_ON_ERROR);
            if (
                $package->hash !== $hash || ($package->data['manifest'] ?? $package->data)['package_id'] !== $uuid
                || $plan->counts['errors'] || $plan->revision() !== $stored['revision']
            ) {
                throw new AdminDenied('対象または内容が変更されました。再度Dry Runを実行してください。', 409);
            }
            $this->db->createSavePoint('write_package');
            try {
                foreach ($package->images as $name => $bytes) {
                    $relative = 'images/import-' . hash('sha256', $bytes) . '.' . pathinfo($name, PATHINFO_EXTENSION);
                    $this->files->put($relative, $bytes);
                }
                if ($plan instanceof ReviewPlan) {
                    $stored['reviews'] = $plan->apply((int)$batch['id']);
                } else {
                    $stored['version_hashes'] = $plan->apply();
                }
            } catch (PDOException $failure) {
                // If the server rolled back the whole transaction this rollback also fails and propagates.
                $this->db->rollbackSavepoint('write_package');
                $stored['issues'][] = ['severity' => 'ERROR', 'path' => '', 'code' => 'WRITE_FAILED',
                    'message' => '登録を取り消しました。再度Dry Runを実行してください。'];
                $counts = ['created' => 0, 'updated' => 0, 'skipped' => 0,
                    'warnings' => $plan->counts['warnings'], 'errors' => 1];
                $this->db->execute("UPDATE import_batches SET status='FAILED',validation_result=?,imported_counts=?,
                    completed_at=UTC_TIMESTAMP(6),modified=UTC_TIMESTAMP(6) WHERE id=?", [
                    json_encode($stored, JSON_THROW_ON_ERROR), json_encode($counts, JSON_THROW_ON_ERROR), $batch['id'],
                ]);

                return $this->detail($preview, $admin);
            }
            $snapshot = json_encode($stored, JSON_THROW_ON_ERROR);
            $this->db->execute("UPDATE import_batches SET status='COMMITTED',validation_result=?,
                completed_at=UTC_TIMESTAMP(6),modified=UTC_TIMESTAMP(6) WHERE id=?", [$snapshot, $batch['id']]);
        }
        if (!$receipt) {
            $this->db->execute("INSERT INTO operation_receipts
                (operation_uuid,admin_id,operation_type,request_hash,result_reference,expires_at,created,modified)
                VALUES (?,?,?,UNHEX(?),JSON_OBJECT('package_id',?),UTC_TIMESTAMP(6)+INTERVAL 30 DAY,
                UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))", [$operation, $admin, $type, $requestHash, $uuid]);
        }

        return $this->detail($preview, $admin);
    }

    /**
     * Restrict batch reads to the submitting administrator.
     *
     * @return array<string,mixed>
     */
    private function row(string $preview, int $admin): array
    {
        $row = $this->db->execute(
            "SELECT * FROM import_batches WHERE admin_id=? AND (schema_version='review-1.0')=?
            AND validation_result->>'$.batch_id'=? FOR UPDATE",
            [$admin, (int)$this->reviews, $preview],
        )->fetch('assoc');
        if (!$row) {
            throw new AdminDenied('対象の登録履歴を参照できません。', 404);
        }

        return $row;
    }

    /**
     * Load a single scoped result.
     *
     * @return array<string,mixed>
     */
    public function detail(string $uuid, int $admin): array
    {
        return self::result($this->row($uuid, $admin));
    }

    /**
     * List recent submissions for the active administrator.
     *
     * @return array<int,array<string,mixed>>
     */
    public function history(int $admin): array
    {
        return $this->db->execute("SELECT package_uuid,status,modified,validation_result->>'$.batch_id' AS batch_id
            FROM import_batches WHERE admin_id=? AND (schema_version='review-1.0')=?
            ORDER BY id DESC LIMIT 100", [$admin, (int)$this->reviews])->fetchAll('assoc');
    }

    /** Select format by the authenticated route. */
    private function read(string $path): ImportPackage
    {
        return $this->reviews ? ImportPackage::readReview($path) : ImportPackage::read($path);
    }

    /** Rebuild the same plan at validation and commit. */
    private function plan(ImportPackage $package): ReviewPlan|ImportPlan
    {
        return $this->reviews ? new ReviewPlan($this->db, $package) : new ImportPlan($this->db, $package);
    }

    /**
     * Project the persisted counts and issues.
     *
     * @param array<string,mixed> $row Batch row.
     * @return array<string,mixed>
     */
    private static function result(array $row): array
    {
        $validation = json_decode($row['validation_result'], true, flags: JSON_THROW_ON_ERROR);

        return ['batch_id' => $validation['batch_id'], 'package_id' => $row['package_uuid'],
            'status' => $row['status'], 'package_hash' => bin2hex($row['package_hash']),
            'counts' => json_decode($row['imported_counts'], true, flags: JSON_THROW_ON_ERROR),
            'version_hashes' => $validation['version_hashes'] ?? [],
            'issues' => $validation['issues'], 'diff' => $validation['diff'], 'id' => (int)$row['id']];
    }
}
