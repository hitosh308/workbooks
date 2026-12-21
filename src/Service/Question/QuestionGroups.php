<?php
declare(strict_types=1);

namespace App\Service\Question;

use Cake\Database\Connection;
use Cake\ORM\Query\SelectQuery;
use WeakMap;

/** Shared material is tied to the original inclusion and question version for the lifetime of both. */
final class QuestionGroups
{
    /**
     * @var \WeakMap<\Cake\Database\Connection,bool>|null
     */
    private static ?WeakMap $installed = null;

    /** Some catalog tools and test fixtures open earlier schema generations. */
    public static function installed(Connection $db): bool
    {
        self::$installed ??= new WeakMap();

        return self::$installed[$db] ??= in_array('question_group_versions', $db->getSchemaCollection()->listTables());
    }

    /**
     * Filter public lookups, including lookups made by fixed sessions and history image endpoints.
     *
     * @param \Cake\ORM\Query\SelectQuery<\Cake\Datasource\EntityInterface> $query Catalog query.
     * @param bool $started Whether a superseded group can be read.
     */
    public static function constrain(SelectQuery $query, bool $started): void
    {
        if (!self::installed($query->getConnection())) {
            return;
        }
        $statuses = $started ? "('PUBLISHED','SUPERSEDED')" : "('PUBLISHED')";
        $query->leftJoin(['qgm' => 'question_group_members'], 'qgm.question_version_id = qv.id')
            ->leftJoin(['qgv' => 'question_group_versions'], 'qgv.id = qgm.question_group_version_id')
            ->where("(
                qgm.question_version_id IS NULL OR (
                    qgm.exam_question_id = ExamQuestions.id AND qgm.question_id = q.id
                    AND qgv.exam_version_id = ev.id AND qgv.status IN $statuses
                    AND NOT EXISTS (
                        SELECT 1 FROM question_group_media gm JOIN media_assets ga ON ga.id = gm.media_asset_id
                        WHERE gm.question_group_version_id = qgv.id AND (
                            ga.status <> 'PUBLISHED' OR ga.media_type <> 'IMAGE' OR TRIM(ga.rights_notes) = ''
                            OR ga.alt_text IS NULL OR TRIM(ga.alt_text) = '' OR ga.content_hash IS NULL
                        )
                    )
                )
            )");
    }

    /** @return array<string,mixed>|null */
    public static function forVersion(Connection $db, int $version, bool $lock = false): ?array
    {
        if (!self::installed($db)) {
            return null;
        }
        $share = $lock ? ' FOR SHARE' : '';
        $row = $db->execute('SELECT g.*, m.position, m.exam_question_id
            FROM question_group_members m JOIN question_group_versions g ON g.id=m.question_group_version_id
            WHERE m.question_version_id=?' . $share, [$version])->fetch('assoc');

        return $row ?: null;
    }

    /** @return list<array<string,mixed>> */
    public static function members(Connection $db, int $group, bool $lock = false): array
    {
        return array_values($db->execute('SELECT m.position,m.exam_question_id,m.question_id,m.question_version_id,
            v.version_no,v.status AS version_status,v.body,q.code,i.status AS inclusion_status,i.exam_version_id,
            v.content_hidden,v.score_invalidated_at
            FROM question_group_members m JOIN question_versions v ON v.id=m.question_version_id
            JOIN questions q ON q.id=m.question_id JOIN exam_questions i ON i.id=m.exam_question_id
            WHERE m.question_group_version_id=? ORDER BY m.position' . ($lock ? ' FOR SHARE' : ''), [$group])
            ->fetchAll('assoc'));
    }

    /** @return list<array<string,mixed>> */
    public static function media(Connection $db, int $group, bool $lock = false): array
    {
        return array_values($db->execute('SELECT a.* FROM question_group_media m
            JOIN media_assets a ON a.id=m.media_asset_id
            WHERE m.question_group_version_id=? ORDER BY a.code' . ($lock ? ' FOR SHARE' : ''), [$group])
            ->fetchAll('assoc'));
    }

    /**
     * Detect missing or mismatched private files before presenting or grading a group.
     *
     * @param array<int,int> $groups Candidate material versions.
     * @return array<int,true>
     */
    public static function brokenMedia(Connection $db, array $groups): array
    {
        $broken = $checked = [];
        foreach (array_chunk(array_values(array_unique($groups)), 500) as $batch) {
            $marks = implode(',', array_fill(0, count($batch), '?'));
            $rows = $db->execute("SELECT m.question_group_version_id,a.id,a.storage_path,a.mime_type,a.content_hash
                FROM question_group_media m JOIN media_assets a ON a.id=m.media_asset_id
                WHERE m.question_group_version_id IN ($marks)", $batch);
            foreach ($rows as $row) {
                $asset = (int)$row['id'];
                $checked[$asset] ??= QuestionMedia::imagePath(
                    $row['storage_path'],
                    $row['mime_type'],
                    $row['content_hash'],
                ) !== null;
                if (!$checked[$asset]) {
                    $broken[(int)$row['question_group_version_id']] = true;
                }
            }
        }

        return $broken;
    }

    /**
     * @param array<string,mixed> $group Group version and member position.
     * @return array{code:string,version_no:int,body:string,position:int,total:int}
     */
    public static function prompt(array $group): array
    {
        return [
            'code' => (string)$group['code'],
            'version_no' => (int)$group['version_no'],
            'body' => (string)$group['body'],
            'position' => (int)$group['position'],
            'total' => (int)$group['member_count'],
        ];
    }
}
