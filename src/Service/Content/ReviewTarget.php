<?php
declare(strict_types=1);

namespace App\Service\Content;

use App\Service\Admin\AdminDenied;
use App\Service\Question\QuestionGroups;
use App\Service\Question\QuestionMarkdown;
use App\Service\Question\QuestionMedia;
use Cake\Database\Connection;

/** Locked identity, external evidence and inclusion bound to one independent assessment. */
final class ReviewTarget
{
    /**
     * @param array<string,mixed> $review Submitted identity and registration receipt.
     * @return array<string,mixed> Current locked target and scope fingerprint.
     */
    public static function inspect(Connection $db, array $review): array
    {
        $row = self::target($db, $review);
        $id = (int)$row['id'];
        $receipt = $db->execute(
            "SELECT validation_result,completed_at FROM import_batches
            WHERE package_uuid=? AND schema_version IN ('1.0','1.1') AND status='COMMITTED' FOR SHARE",
            [$review['registration_package_id']],
        )->fetch('assoc');
        // An independent post-registration review can cite a genuine AUT-005 receipt.
        if (!$receipt) {
            $receipt = $db->execute(
                "SELECT r.processed_at AS completed_at,LOWER(HEX(a.registered_version_hash)) AS version_hash
                FROM aut_registration_results r JOIN aut_preregistration_reviews a ON a.result_id=r.id
                WHERE r.registered_package_id=? AND a.question_version_id=? AND a.exam_question_id=?
                AND r.result->>'$.environment'=? FOR SHARE",
                [$review['registration_package_id'], $id, $row['inclusion'], (string)getenv('APP_ENV')],
            )->fetch('assoc');
        }
        $key = $review['question_code'] . '/' . $review['version_no'];
        $registered = $receipt['version_hash']
            ?? json_decode($receipt['validation_result'] ?? '', true)['version_hashes'][$key] ?? null;
        if (
            $registered !== $row['digest'] || $registered !== $review['content_hash']
            || QuestionContent::hash($db, $id) !== $registered || $row['content_hidden'] || $row['score_invalidated_at']
        ) {
            throw new AdminDenied('登録時・レビュー対象・現在版の内容または表示・採点条件を確認してください。', 409);
        }
        $row['registered_at'] = $receipt['completed_at'];

        return self::scope($db, $row);
    }

    /**
     * Read a newly written draft before the AUT-005 receipt is committed.
     *
     * @param array<string,mixed> $identity Formal question and exam codes.
     * @return array<string,mixed>
     */
    public static function inspectDraft(Connection $db, array $identity): array
    {
        $row = self::target($db, $identity);
        if (
            $row['status'] !== 'DRAFT' || $row['inclusion_status'] !== 'DRAFT'
            || $row['approved_quality_review_id'] !== null || $row['content_hidden'] || $row['score_invalidated_at']
            || !in_array($row['cert_status'], ['DRAFT', 'PUBLISHED'], true)
            || !in_array($row['exam_status'], ['DRAFT', 'PUBLISHED'], true)
        ) {
            throw new AdminDenied('下書き・資格・試験版の状態を確認してください。', 409);
        }

        return self::scope($db, $row);
    }

    /**
     * Read the current target using the immutable AUT-005 mapping instead of a human import batch.
     *
     * @param array<string,mixed> $identity Formal question and exam codes.
     * @return array<string,mixed>
     */
    public static function inspectAut(Connection $db, array $identity, bool $lock, bool $groups = false): array
    {
        $row = self::target($db, $identity, $lock);
        if ($row['content_hidden'] || $row['score_invalidated_at']) {
            throw new AdminDenied('非表示または採点無効の問題は再レビューが必要です。', 409);
        }

        return self::scope($db, $row, $lock, aut: true, groups: $groups);
    }

    /**
     * @param array<string,mixed> $review Formal question and exam codes.
     * @return array<string,mixed>
     */
    private static function target(Connection $db, array $review, bool $lock = true): array
    {
        $rows = $db->execute(
            'SELECT v.id,v.question_id,v.version_no,v.status,v.modified,v.predecessor_version_id,
            v.change_type,v.change_reason,k.status AS knowledge_status,k.modified AS knowledge_modified,
            LOWER(HEX(v.content_hash)) AS digest,v.content_hidden,v.score_invalidated_at,v.approved_quality_review_id,
            q.status AS question_status,i.id AS inclusion,i.status AS inclusion_status,
            i.modified AS inclusion_modified,i.sort_order,e.id AS exam,
            e.name AS exam_name,e.valid_from,e.valid_to,e.certification_id,
            e.status AS exam_status,c.status AS cert_status FROM questions q
            JOIN question_versions v ON v.question_id=q.id JOIN certifications c ON c.id=q.certification_id
            JOIN knowledge_items k ON k.id=v.knowledge_item_id
            JOIN exam_versions e ON e.certification_id=c.id
            JOIN exam_questions i ON i.question_id=q.id AND i.question_version_id=v.id AND i.exam_version_id=e.id
            WHERE q.code=? AND v.version_no=? AND c.code=? AND e.code=?' . ($lock ? ' FOR UPDATE' : ''),
            [$review['question_code'], $review['version_no'], $review['certification'], $review['exam']],
        )->fetchAll('assoc');
        if (count($rows) !== 1) {
            throw new AdminDenied('問題コード・版・資格・収録先が一致しません。', 409);
        }

        return $rows[0];
    }

    /**
     * @param array<string,mixed> $row Locked registration target.
     * @return array<string,mixed>
     */
    private static function scope(
        Connection $db,
        array $row,
        bool $lock = true,
        bool $aut = false,
        bool $groups = false,
    ): array {
        $share = $lock ? ' FOR SHARE' : '';
        $id = (int)$row['id'];
        $content = QuestionContent::read($db, $id, $lock);
        $digest = QuestionContent::registrationDigest($content);
        $group = QuestionGroups::forVersion($db, $id, $lock);
        $sharedAssets = $group === null ? [] : QuestionGroups::media($db, (int)$group['id'], $lock);
        $material = $group === null ? null : QuestionContent::materialDigest($group['body'], $sharedAssets);
        $exact = QuestionContent::exactDuplicateDigest($digest, $material);
        $others = $db->execute(
            'SELECT v.id,q.code,v.version_no FROM question_versions v JOIN questions q ON q.id=v.question_id
            WHERE v.question_id<>? AND BINARY v.body=BINARY ? ORDER BY v.id' . $share,
            [$row['question_id'], $content['body']],
        )->fetchAll('assoc');
        $similar = [];
        foreach ($others as $other) {
            $otherId = (int)$other['id'];
            $otherDigest = QuestionContent::registrationDigest(QuestionContent::read($db, $otherId, $lock));
            $otherMaterial = QuestionContent::storedMaterialDigest($db, $otherId, $lock);
            if ($exact === QuestionContent::exactDuplicateDigest($otherDigest, $otherMaterial)) {
                throw new AdminDenied('完全重複 ' . $other['code'] . '/' . $other['version_no'], 409);
            }
            $similar[] = $other['code'] . '/' . $other['version_no'];
        }
        $sources = $db->execute('SELECT s.code,s.title,s.url,s.edition,s.publisher,s.source_type,s.status,
            s.published_at,r.reference_location,r.purpose
            FROM question_version_sources r JOIN sources s ON s.id=r.source_id
            WHERE r.question_version_id=? ORDER BY r.id' . $share, [$id])->fetchAll('assoc');
        $assets = $db->execute('SELECT m.* FROM question_version_media r JOIN media_assets m ON m.id=r.media_asset_id
            WHERE r.question_version_id=? ORDER BY m.id' . $share, [$id])->fetchAll('assoc');
        if ($group !== null) {
            if (
                ($aut && !$groups) || (int)$group['exam_question_id'] !== (int)$row['inclusion']
                || (int)$group['exam_version_id'] !== (int)$row['exam'] || $group['status'] === 'SUSPENDED'
            ) {
                throw new AdminDenied('大問の採用版・収録先・公開状態を確認してください。', 409);
            }
            $images = [];
            foreach ($sharedAssets as $asset) {
                if ($asset['media_type'] !== 'IMAGE') {
                    throw new AdminDenied('共通資料の画像を確認してください。', 409);
                }
                $images[$asset['code']] = ['url' => '/img/questions/preview.png', 'alt' => (string)$asset['alt_text']];
            }
            $markdown = new QuestionMarkdown($images);
            if (
                $markdown->render($group['body'])['violations']
                || array_diff(array_keys($images), $markdown->mediaCodes($group['body']))
            ) {
                throw new AdminDenied('共通資料のMarkdown・画像関係を確認してください。', 409);
            }
            array_push($assets, ...$sharedAssets);
            $row['group_id'] = (int)$group['id'];
            $row['group_position'] = (int)$group['position'];
            $row['group_claim'] = [
                'code' => $group['code'], 'position' => $row['group_position'], 'material_sha256' => $material,
            ];
        }
        $row['has_media'] = (bool)$assets;
        foreach ($assets as $asset) {
            if (!in_array($asset['status'], ['DRAFT', 'PUBLISHED'], true) || !trim($asset['rights_notes'])) {
                throw new AdminDenied('媒体の権利・状態を確認してください。', 409);
            }
            $valid = match ($asset['media_type']) {
                'IMAGE' => trim((string)$asset['alt_text']) !== '' && QuestionMedia::imagePath(
                    $asset['storage_path'],
                    $asset['mime_type'], $asset['content_hash'],
                ) !== null,
                'VIDEO' => (new QuestionMarkdown())->videoUrl(
                    (string)$asset['external_provider'],
                    (string)$asset['external_media_id'], getenv('QUESTION_YOUTUBE_ENABLED') === '1',
                ) !== null,
                default => false,
            };
            if (!$valid) {
                throw new AdminDenied('媒体の実体と登録情報が一致しません。', 409);
            }
            if ($asset['mime_type'] === 'image/png') {
                $row['media_hashes'][$asset['code']] = bin2hex($asset['content_hash']);
            }
        }
        $domains = $db->execute(
            'SELECT d.id,d.exam_version_id,d.parent_id,d.code,d.name,d.status,k.code AS knowledge
            FROM exam_question_domains l
            JOIN exam_domains d ON d.id=l.exam_domain_id
            LEFT JOIN exam_domain_knowledge_items m ON m.exam_domain_id=d.id
            LEFT JOIN knowledge_items k ON k.id=m.knowledge_item_id
            WHERE l.exam_question_id=? ORDER BY d.id,k.id' . $share,
            [$row['inclusion']],
        )->fetchAll('assoc');
        foreach ($domains as $domain) {
            if ($domain['exam_version_id'] !== $row['exam'] || $domain['status'] === 'SUSPENDED') {
                throw new AdminDenied('収録分野が対象試験版に適合しません。', 409);
            }
        }
        $active = $db->execute(
            "SELECT i.id,i.question_version_id,i.modified,v.status AS version_status,v.modified AS version_modified,
            LOWER(HEX(v.content_hash)) AS hash FROM exam_questions i
            JOIN question_versions v ON v.id=i.question_version_id
            WHERE i.question_id=? AND i.exam_version_id=? AND i.status='ACTIVE'" . ($lock ? ' FOR UPDATE' : ''),
            [$row['question_id'], $row['exam']],
        )->fetch('assoc');
        if ($active && QuestionContent::hash($db, (int)$active['question_version_id'], $lock) !== $active['hash']) {
            throw new AdminDenied('実際の置換前版と保存ハッシュが一致しません。', 409);
        }
        $previous = (int)($active['question_version_id'] ?? $row['predecessor_version_id'] ?? 0);
        if ($previous && $previous !== $id) {
            $priorGroup = QuestionGroups::forVersion($db, $previous, $lock);
            if (
                $priorGroup !== null && (int)$priorGroup['exam_version_id'] === (int)$row['exam']
                && ($group === null || $group['code'] !== $priorGroup['code']
                    || (int)$group['version_no'] <= (int)$priorGroup['version_no'])
            ) {
                throw new AdminDenied('同じ大問の新版と全小問を登録し直してください。', 409);
            }
        }
        $row['active'] = $active ?: null;
        $row['similar'] = $similar;
        $references = $db->execute('SELECT r.exam_domain_id,r.reference_location,r.purpose,r.verification_notes,
            r.verified_at,s.code,s.url,s.edition,s.status,s.title,s.publisher,s.source_type,s.published_at
            FROM exam_version_sources r JOIN sources s ON s.id=r.source_id
            WHERE r.exam_version_id=? AND (r.exam_domain_id IS NULL OR EXISTS
                (SELECT 1 FROM exam_question_domains d WHERE d.exam_question_id=?
                    AND d.exam_domain_id=r.exam_domain_id))
            ORDER BY r.id' . $share, [$row['exam'], $row['inclusion']])->fetchAll('assoc');
        foreach (array_merge($sources, $references) as $source) {
            if (
                !QuestionMarkdown::isAllowedLink($source['url']) || !trim($source['title'])
                || !trim($source['reference_location']) || !trim($source['purpose'])
                || !in_array($source['status'], ['DRAFT', 'PUBLISHED'], true)
            ) {
                throw new AdminDenied('根拠資料の状態・URL・参照箇所を確認してください。', 409);
            }
        }
        // A serious error requires a fresh examination of versions using the same source or approval set.
        $incident = $db->execute(
            "SELECT stop.id,stop.created FROM publication_events stop
            WHERE stop.target_type='question_versions' AND stop.action='stop-version' AND stop.reason='serious'
            AND (stop.target_id=? OR EXISTS (SELECT 1 FROM question_version_sources a JOIN question_version_sources b
                ON b.source_id=a.source_id WHERE a.question_version_id=stop.target_id AND b.question_version_id=?)
            OR EXISTS (SELECT 1 FROM publication_events a JOIN publication_events b
                ON b.approval_group_uuid=a.approval_group_uuid WHERE a.action='approve' AND b.action='approve'
                AND a.target_id=stop.target_id AND b.target_id=?)) ORDER BY stop.id DESC LIMIT 1" . $share,
            [$id, $id, $id],
        )->fetch('assoc');
        $row['recheck_after'] = $incident['created'] ?? null;
        $row['scope_hash'] = ImportPackage::digest([
            $row['certification_id'], $row['exam'], $row['exam_name'], $row['valid_from'], $row['valid_to'],
            $row['inclusion'], $row['sort_order'], $domains, $sources, $references, $similar, $incident['id'] ?? null,
        ]);
        $row['domains'] = $domains;
        if ($aut) {
            $row['content'] = $content;
            $row['scope_changed_at'] = self::scopeChangedAt($db, $row, $share);
        } else {
            unset($row['knowledge_modified']);
        }
        $row['sources'] = $sources;
        $row['registration_digest'] = $digest;
        $row['correct'] = array_column(array_filter($content['choices'], static fn($c) => $c['is_correct']), 'code');
        sort($row['correct'], SORT_STRING);

        return $row;
    }

    /**
     * Detect post-registration edits even when a field has been restored to its earlier value.
     *
     * @param array<string,mixed> $target The resolved AUT-005 target.
     */
    private static function scopeChangedAt(Connection $db, array $target, string $share): string
    {
        $changes = [$target['knowledge_modified']];
        foreach (
            [
            ['SELECT GREATEST(s.modified,r.modified) FROM question_version_sources r JOIN sources s ON s.id=r.source_id
                WHERE r.question_version_id=?', [$target['id']]],
            ['SELECT GREATEST(s.modified,r.modified) FROM exam_version_sources r JOIN sources s ON s.id=r.source_id
                WHERE r.exam_version_id=? AND (r.exam_domain_id IS NULL OR EXISTS (SELECT 1 FROM exam_question_domains d
                    WHERE d.exam_question_id=? AND d.exam_domain_id=r.exam_domain_id))',
                [$target['exam'], $target['inclusion']]],
            ['SELECT d.modified FROM exam_question_domains l JOIN exam_domains d ON d.id=l.exam_domain_id
                WHERE l.exam_question_id=?', [$target['inclusion']]],
            ] as [$sql, $params]
        ) {
            array_push($changes, ...array_column($db->execute($sql . $share, $params)->fetchAll('num'), 0));
        }

        return max($changes);
    }
}
