<?php
declare(strict_types=1);

namespace App\Service\Content;

use App\Service\Question\QuestionGroups;
use App\Service\Question\QuestionMarkdown;
use Cake\Database\Connection;

/** Portable review target shared by bulk registration and individual draft editing. */
final class QuestionContent
{
    /**
     * Read the semantic fields in deterministic order, excluding review and workflow state.
     *
     * @return array<string,mixed>
     */
    public static function read(Connection $db, int $id, bool $lock = false): array
    {
        $suffix = $lock ? ' FOR SHARE' : '';
        $q = $db->execute('SELECT k.code AS knowledge,v.question_type,v.difficulty,v.required_selection_count,
            v.shuffle_enabled,v.body,v.explanation FROM question_versions v
            JOIN knowledge_items k ON k.id=v.knowledge_item_id WHERE v.id=?' . $suffix, [$id])->fetch('assoc');
        $q['shuffle_enabled'] = (bool)$q['shuffle_enabled'];
        $q['required_selection_count'] = isset($q['required_selection_count'])
            ? (int)$q['required_selection_count'] : null;
        $q['choices'] = $db->execute('SELECT code,body,is_correct,explanation FROM question_choices
            WHERE question_version_id=? ORDER BY sort_order' . $suffix, [$id])->fetchAll('assoc');
        foreach ($q['choices'] as &$choice) {
            $choice['is_correct'] = (bool)$choice['is_correct'];
        }
        $q['sources'] = $db->execute('SELECT s.code,r.reference_location,r.purpose FROM question_version_sources r
            JOIN sources s ON s.id=r.source_id WHERE r.question_version_id=? ORDER BY BINARY s.code,
            BINARY r.reference_location,BINARY r.purpose' . $suffix, [$id])->fetchAll('assoc');
        $q['media'] = $db->execute('SELECT m.code FROM question_version_media r JOIN media_assets m
            ON m.id=r.media_asset_id WHERE r.question_version_id=? ORDER BY BINARY m.code' . $suffix, [$id])
            ->fetchAll('num');
        $q['media'] = array_column($q['media'], 0);

        return $q;
    }

    /**
     * Compare registration fields from a package or read(), independently of question identity and stored reviews.
     *
     * @param array<string,mixed> $version Question version with resolved management codes.
     */
    public static function registrationDigest(array $version): string
    {
        $fields = array_intersect_key($version, array_flip([
            'knowledge', 'question_type', 'difficulty', 'required_selection_count', 'shuffle_enabled',
            'body', 'explanation', 'choices', 'sources', 'media',
        ]));
        usort($fields['sources'], static fn($a, $b) => strcmp($a['code'], $b['code'])
            ?: strcmp($a['reference_location'], $b['reference_location']) ?: strcmp($a['purpose'], $b['purpose']));
        sort($fields['media'], SORT_STRING);

        return ImportPackage::digest($fields);
    }

    /**
     * Compare the displayed material, including image bytes and alternative text, independently of registration IDs.
     *
     * @param string $body Shared Markdown.
     * @param array<array<string,mixed>> $assets Registered image rows with binary hashes.
     */
    public static function materialDigest(string $body, array $assets): string
    {
        $images = [];
        foreach ($assets as $asset) {
            $sha = bin2hex((string)$asset['content_hash']);
            $images[$asset['code']] = [
                'url' => '/questions/shared-material/media/' . $sha,
                'alt' => (string)$asset['alt_text'],
            ];
        }

        return ImportPackage::digest((new QuestionMarkdown($images))->render($body)['html']);
    }

    /** Read the shared part of a stored question for exact duplicate detection. */
    public static function storedMaterialDigest(Connection $db, int $version, bool $lock): ?string
    {
        $group = QuestionGroups::forVersion($db, $version, $lock);

        return $group === null ? null : self::materialDigest(
            $group['body'],
            QuestionGroups::media($db, (int)$group['id'], $lock),
        );
    }

    /** Keep independent question comparisons on the existing registration digest. */
    public static function exactDuplicateDigest(string $registration, ?string $material): string
    {
        return $material === null ? $registration : ImportPackage::digest([$registration, $material]);
    }

    /** Calculate version 1 of the digest under the caller's transaction without changing its approval target. */
    public static function hash(Connection $db, int $id, bool $lock = true): string
    {
        $content = self::read($db, $id, $lock);
        $content['media_metadata'] = $db->execute('SELECT m.code,HEX(m.content_hash) AS digest,m.alt_text,
            m.media_type,m.external_provider,m.external_media_id,m.rights_notes FROM question_version_media r
            JOIN media_assets m ON m.id=r.media_asset_id WHERE r.question_version_id=?
            ORDER BY BINARY m.code' . ($lock ? ' FOR SHARE' : ''), [$id])
            ->fetchAll('assoc');

        $group = QuestionGroups::forVersion($db, $id, $lock);
        if ($group === null) {
            return ImportPackage::digest(['version' => 1, 'content' => $content]);
        }

        $members = QuestionGroups::members($db, (int)$group['id'], $lock);
        $assets = QuestionGroups::media($db, (int)$group['id'], $lock);
        $content['group'] = [
            'definition' => array_intersect_key($group, array_flip([
                'id', 'exam_version_id', 'code', 'version_no', 'body', 'change_type', 'member_count',
            ])),
            'members' => array_map(static fn(array $row): array => array_intersect_key($row, array_flip([
                'position', 'exam_question_id', 'question_id', 'question_version_id',
            ])), $members),
            'media' => array_map(static function (array $row): array {
                return ['sha256' => bin2hex((string)$row['content_hash'])] + array_intersect_key($row, array_flip([
                    'id', 'code', 'media_type', 'mime_type', 'storage_path', 'file_size', 'alt_text', 'rights_notes',
                ]));
            }, $assets),
        ];

        return ImportPackage::digest(['version' => 2, 'content' => $content]);
    }

    /** Called only on a new or locked unapproved draft in the writer transaction. */
    public static function refresh(Connection $db, int $id): void
    {
        $hash = self::hash($db, $id);
        $db->execute("UPDATE question_versions SET content_hash=UNHEX(?) WHERE id=? AND status='DRAFT'
            AND approved_quality_review_id IS NULL", [$hash, $id]);
    }
}
