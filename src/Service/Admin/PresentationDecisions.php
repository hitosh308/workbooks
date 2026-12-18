<?php
declare(strict_types=1);

namespace App\Service\Admin;

use Cake\Database\Connection;
use Cake\Database\Expression\QueryExpression;
use Cake\Utility\Text;
use DateTimeImmutable;
use DateTimeZone;
use PDOException;

/**
 * @phpstan-type ApprovalSelection array<int,array{revision:int,hash:string,republish:bool,videoConfirmed:bool}>
 */
final class PresentationDecisions
{
    public const STATES = ['DRAFT' => '下書き', 'APPLIED' => '承認・反映済み', 'CANCELLED' => '取消済み'];

    /** Use the audited catalog writer for the item decision and all publication writes. */
    public function __construct(private readonly Connection $db, private readonly PresentationCatalog $catalog)
    {
    }

    /**
     * History includes individual drafts from 003-B and supports dereferencing a replayed batch.
     *
     * @return list<array<string,mixed>>
     */
    public function history(
        int $batch,
        int $before,
        ?string $status,
        int $cert = 0,
        int $limit = 51,
    ): array {
        $sql = 'SELECT i.id,i.kind,i.status,i.revision,i.item_key,i.decided_at,b.id AS batch_id,b.request_uuid,
                b.created,b.format,c.name,c.code,a.login_id AS created_by,d.login_id AS decided_by,
                JSON_VALUE(i.draft_payload,\'$.fields.title\') AS title, e.name AS exam_name, e.code AS exam_code
            FROM catalog_import_items i JOIN catalog_import_batches b ON b.id=i.batch_id
            JOIN certifications c ON c.id=b.certification_id JOIN admins a ON a.id=b.created_by
            LEFT JOIN exam_versions e ON e.certification_id=c.id
                AND e.id=JSON_VALUE(i.draft_payload,\'$.exam_version_id\' RETURNING UNSIGNED)
            LEFT JOIN admins d ON d.id=i.decided_by WHERE 1=1';
        $params = [];
        $filters = ['b.id=?' => $batch, 'i.id<?' => $before, 'i.status=?' => $status, 'c.id=?' => $cert];
        foreach ($filters as $condition => $value) {
            if ($value !== null && $value !== 0) {
                $sql .= ' AND ' . $condition;
                $params[] = $value;
            }
        }

        return array_values($this->db->execute(
            $sql . ' ORDER BY i.id DESC LIMIT ' . $limit,
            $params,
        )->fetchAll('assoc'));
    }

    /** @return list<array<string,mixed>> Registration receipts, including batches without display drafts. */
    public function receipts(int $cert, int $before): array
    {
        return array_values($this->db->execute(
            'SELECT b.id,b.request_uuid,b.created,b.format,c.id AS cert_id,c.name,c.code,a.login_id AS created_by,
                (SELECT COUNT(*) FROM catalog_import_items i WHERE i.batch_id=b.id) AS item_count
             FROM catalog_import_batches b JOIN certifications c ON c.id=b.certification_id
             JOIN admins a ON a.id=b.created_by
             WHERE (?=0 OR c.id=?) AND (?=0 OR b.id<?) ORDER BY b.id DESC LIMIT 51',
            [$cert, $cert, $before, $before],
        )->fetchAll('assoc'));
    }

    /** @return list<array<string,mixed>> Certification choices for the history filter. */
    public function historyCertifications(): array
    {
        return array_values($this->db->execute(
            'SELECT id,code,name FROM certifications ORDER BY name,id',
        )->fetchAll('assoc'));
    }

    /** Resolve the qualification for existing batch bookmarks and post-save redirects. */
    public function receiptCertification(int $batch): int
    {
        return (int)$this->db->execute(
            'SELECT certification_id FROM catalog_import_batches WHERE id=?',
            [$batch],
        )->fetchColumn(0);
    }

    /**
     * Restrict receipt approval to the two integrated registration formats.
     *
     * @return array<string,mixed>
     */
    public function approvalReceipt(int $batch, bool $lock = false): array
    {
        $row = $this->db->execute(
            'SELECT id,certification_id,request_uuid FROM catalog_import_batches WHERE id=? AND format IN (?,?)'
                . ($lock ? ' FOR UPDATE' : ''),
            [$batch, CatalogImportInput::FORMAT, CatalogImportInput::AUT_FORMAT],
        )->fetch('assoc');
        if ($row === false) {
            throw new AdminDenied('一括承認の対象となる受付が見つかりません。', 404);
        }

        return $row;
    }

    /**
     * Decide in item ID order under the authenticated writer transaction.
     *
     * @param ApprovalSelection $selection Verified form entries.
     * @return array{id:int,count:int,reason:string,replayed:bool,decisions:list<array<string,mixed>>}
     */
    public function approveReceipt(
        int $batch,
        int $cert,
        int $actor,
        string $uuid,
        string $reason,
        array $selection,
    ): array {
        $receipt = $this->approvalReceipt($batch, true);
        if ((int)$receipt['certification_id'] !== $cert) {
            throw new AdminDenied('受付と対象資格が一致しません。', 409);
        }
        ksort($selection, SORT_NUMERIC);
        $count = count($selection);
        $decisions = [];
        $approval = ['id' => $batch, 'hash' => PresentationCatalog::digest([$batch, $cert, $reason, $selection])];
        $anchor = array_key_first($selection);
        foreach ($selection as $id => $entry) {
            try {
                // The first decision binds the UUID to the exact set. Its replay proves the transaction committed.
                $decision = $this->decide(
                    $id,
                    $actor,
                    'approve',
                    $id === $anchor ? $uuid : Text::uuid(),
                    $entry['revision'],
                    $entry['hash'],
                    $reason,
                    $entry['republish'],
                    $entry['videoConfirmed'],
                    $approval,
                );
            } catch (AdminDenied $error) {
                throw new AdminDenied('明細 #' . $id . '　' . $error->getMessage(), $error->getCode(), $error);
            } catch (PDOException $error) {
                throw new PresentationApprovalFailure($id, $error);
            }
            if (($decision['replayed'] ?? false) === true) {
                return ['id' => $batch, 'replayed' => true] + compact('count', 'reason', 'decisions');
            }
            $decisions[] = $decision;
        }

        return ['id' => $batch, 'replayed' => false] + compact('count', 'reason', 'decisions');
    }

    /** @return array<string,mixed> Review a saved draft and current publication conditions. */
    public function review(int $id): array
    {
        $item = $this->item($id);
        $plan = $conflict = null;
        if ($item['status'] === 'DRAFT') {
            try {
                $plan = $this->plan($item);
            } catch (AdminDenied $error) {
                $conflict = $error->getMessage();
            }
        }
        $certId = (int)$item['certification_id'];
        $examId = (int)$item['payload']['exam_version_id'];
        try {
            $scope = $plan['scope'] ?? $this->catalog->scope($item['kind'], $certId, $examId);
        } catch (AdminDenied) {
            // Preserve the record when its historical edition is missing.
            $scope = $this->catalog->scope('profile', $certId, 0);
        }

        return compact('item', 'plan', 'conflict') + $scope + ['cancelHash' => self::cancelHash($item)];
    }

    /**
     * Reconcile a retry or decide one item inside AdminAuth's audited writer transaction.
     *
     * @param array{id:int,hash:string}|null $approval Receipt and binding for a batch decision.
     * @return array<string,mixed>
     */
    public function decide(
        int $id,
        int $actor,
        string $operation,
        string $uuid,
        int $revision,
        string $expectedHash,
        string $reason,
        bool $republish,
        bool $videoConfirmed,
        ?array $approval = null,
    ): array {
        $item = $this->item($id, true);
        if ($approval !== null && (int)$item['batch_id'] !== $approval['id']) {
            throw new AdminDenied('この明細は対象の受付に属していません。', 409);
        }
        $decision = [$id, $revision, $operation, $expectedHash, $reason, $republish, $videoConfirmed];
        if ($approval !== null) {
            $decision[] = $approval['hash'];
        }
        $binding = PresentationCatalog::digest($decision);
        if ($item['status'] !== 'DRAFT') {
            if (
                $item['decision_uuid'] === $uuid && (int)$item['decided_by'] === $actor
                && hash_equals($item['result']['decision_hash'], $binding)
            ) {
                return ['id' => $id, 'status' => $item['status'], 'replayed' => true];
            }
            throw new AdminDenied('この明細はすでに確定されています。履歴を確認してください。', 409);
        }
        $used = $this->db->execute(
            'SELECT id FROM catalog_import_items WHERE decision_uuid=? FOR UPDATE',
            [$uuid],
        )->fetchColumn(0);
        if ($used !== false || (int)$item['revision'] !== $revision) {
            throw new AdminDenied('決定IDまたは下書きの改訂が変更されています。', 409);
        }

        $payload = $item['payload'];
        $version = (int)$payload['exam_version_id'];
        $target = null;
        $impact = $version === 0 ? [] : [$version];
        $status = 'CANCELLED';
        if ($operation === 'approve') {
            $plan = $this->plan($item, true);
            if (!hash_equals($plan['planHash'], $expectedHash)) {
                throw new AdminDenied('承認画面を開き直して最新の変更差分を確認してください。', 409);
            }
            if ($plan['holds']) {
                throw new AdminDenied('公開保留理由を解消してから承認してください。', 422);
            }
            if ($plan['requiresRepublish'] && !$republish) {
                throw new AdminDenied('停止済み情報を再公開する場合は明示的に確認してください。', 422);
            }
            if (($plan['data']['material_type'] ?? null) === 'YOUTUBE' && !$videoConfirmed) {
                throw new AdminDenied('YouTube動画が公開されていることを確認してください。', 422);
            }
            $target = $this->publish($plan);
            $impact = [...$impact, ...array_column($plan['impact'], 'exam_version_id')];
            $status = 'APPLIED';
        } elseif (!hash_equals(self::cancelHash($item), $expectedHash)) {
            throw new AdminDenied('取消する明細の改訂を確認してください。', 409);
        }
        $context = [
            'certification_id' => (int)$item['certification_id'], 'exam_version_id' => $version,
            'batch_id' => (int)$item['batch_id'], 'request_id' => $item['request_uuid'], 'decision_id' => $uuid,
            'revision' => $revision + 1, 'base_hash' => $item['base_hash'], 'plan_hash' => $expectedHash,
            'affected_exam_versions' => implode(',', array_unique($impact)),
        ];
        $result = [
            'decision_hash' => $binding, 'target_id' => $target, 'reason' => $reason, 'republish' => $republish,
            'video_visibility_confirmed' => $videoConfirmed, 'reviewed_revision' => $revision,
        ];
        $this->db->execute(
            'UPDATE catalog_import_items SET status=?,revision=revision+1,decision_uuid=?,decided_by=?,
                decided_at=UTC_TIMESTAMP(6),modified=UTC_TIMESTAMP(6),result=? WHERE id=?',
            [$status, $uuid, $actor, json_encode($result, JSON_THROW_ON_ERROR), $id],
        );

        return compact('id', 'status', 'reason', 'context');
    }

    /** @return array<string,mixed> Load only an item belonging to a known catalog format and kind. */
    private function item(int $id, bool $lock = false): array
    {
        $row = $this->db->execute(
            'SELECT i.*,LOWER(HEX(i.base_hash)) AS base_hex,b.request_uuid,b.certification_id,b.format,
                b.created,b.created_by,c.name AS certification_name,c.code AS certification_code,
                a.login_id AS submitter,d.login_id AS decider
             FROM catalog_import_items i JOIN catalog_import_batches b ON b.id=i.batch_id
             JOIN certifications c ON c.id=b.certification_id JOIN admins a ON a.id=b.created_by
             LEFT JOIN admins d ON d.id=i.decided_by WHERE i.id=?' . ($lock ? ' FOR UPDATE' : ''),
            [$id],
        )->fetch('assoc');
        if ($row === false) {
            throw new AdminDenied('指定された明細が見つかりません。', 404);
        }
        $kind = array_search($row['kind'], array_column(PresentationCatalog::KINDS, 0), true);
        if ($kind === false || $row['kind'] === null) {
            throw new AdminDenied('指定された明細の種類を確認してください。', 422);
        }
        $row['kind'] = array_keys(PresentationCatalog::KINDS)[$kind];
        $row['payload'] = json_decode($row['draft_payload'], true, 32, JSON_THROW_ON_ERROR);
        $row['result'] = $row['result'] === null ? null : json_decode($row['result'], true, 16, JSON_THROW_ON_ERROR);
        $row['base_hash'] = $row['base_hex'];

        return $row;
    }

    /**
     * @param array<string,mixed> $item Stored item.
     * @return array<string,mixed>
     */
    private function plan(array $item, bool $lock = false): array
    {
        $p = $item['payload'];
        $kind = $item['kind'];
        $scope = $this->catalog->scope($kind, (int)$item['certification_id'], $p['exam_version_id'], $lock);

        return $this->catalog->plan(
            $kind,
            $scope,
            $p['code'],
            [],
            $p['offer_input'] ?? null,
            draftId: (int)$item['id'],
            lock: $lock,
        );
    }

    /** @param array<string,mixed> $item Stored item. */
    private static function cancelHash(array $item): string
    {
        return PresentationCatalog::digest([
            (int)$item['id'], (int)$item['revision'], $item['base_hash'], $item['payload'],
        ]);
    }

    /**
     * Apply only the selected item using the authenticated writer transaction.
     *
     * @param array<string,mixed> $plan Latest locked plan.
     */
    private function publish(array $plan): int
    {
        $scope = $plan['scope'];
        [, , $table, $pk] = PresentationCatalog::KINDS[$plan['kind']];
        $fields = $plan['data'];
        $key = match ($plan['kind']) {
            'profile' => ['certification_id' => (int)$scope['cert']['id']],
            'metrics' => ['exam_version_id' => (int)$scope['exam']['id']],
            'schedule' => ['exam_version_id' => (int)$scope['exam']['id'], 'code' => $plan['payload']['code']],
            'materials' => ['code' => $plan['payload']['code']],
            default => throw new AdminDenied('対象を確認してください。', 422),
        };
        $id = (int)$plan['targetId'];
        if ($plan['classification'] === 'UNCHANGED') {
            return $id;
        }
        $now = new QueryExpression('UTC_TIMESTAMP(6)');
        if ($plan['kind'] === 'materials') {
            $image = $plan['image'];
            if ($image !== null && $image['status'] === 'DRAFT') {
                $this->db->update(
                    'material_images',
                    ['status' => 'PUBLISHED', 'modified' => $now],
                    ['id' => (int)$image['id'], 'status' => 'DRAFT'],
                );
            }
            $replaceImage = $id === 0 || isset($plan['changes']['image_code']);
            $clearLegacy = $fields['clear_legacy_image'] || ($replaceImage && $image !== null);
            $inputOnly = ['image_code', 'clear_legacy_image', 'sort_order', 'learning_purpose'];
            $fields = array_diff_key($fields, array_flip($inputOnly));
            if ($id !== 0) {
                $fields = array_intersect_key($fields, $plan['changes']);
            }
            if ($clearLegacy) {
                $fields['image_asset_id'] = null;
            }
            if ($replaceImage) {
                $fields['material_image_id'] = $image === null ? null : (int)$image['id'];
            }
            foreach (['publisher', 'edition', 'isbn', 'description'] as $field) {
                if (($fields[$field] ?? null) === '') {
                    $fields[$field] = null;
                }
            }
        }
        $fields += ['status' => 'PUBLISHED', 'modified' => $now];
        if ($id === 0) {
            $insert = $this->db->insert($table, $key + $fields + ['created' => $now]);
            $id = (int)($key[$pk] ?? $insert->lastInsertId());
        } else {
            $this->db->update($table, $fields, [$pk => $id]);
        }
        if ($plan['kind'] !== 'materials') {
            return $id;
        }

        foreach ($plan['editions'] as $edition) {
            if (!$edition['changed']) {
                continue;
            }
            $values = $edition['after'];
            $association = ['material_id' => $id, 'exam_version_id' => $edition['id']];
            if ($edition['before'] === null) {
                $this->db->insert('material_exam_versions', $association + $values);
            } else {
                $this->db->update('material_exam_versions', $values, $association);
            }
        }
        foreach ($plan['offerChanges'] as $offer) {
            $values = $offer['after'];
            $date = $values['checked_at'];
            $values['checked_at'] = $offer['existing_checked_at'] ?? ($date === null ? null :
                (new DateTimeImmutable($date . 'T00:00:00+09:00'))
                    ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
            $values['modified'] = $now;
            if ($offer['id'] === 0) {
                $this->db->insert('material_links', $values + ['material_id' => $id, 'created' => $now]);
            } else {
                $this->db->update('material_links', $values, ['id' => $offer['id'], 'material_id' => $id]);
            }
        }

        return $id;
    }
}
