<?php
declare(strict_types=1);

namespace App\Service\Release;

use Cake\Database\Driver\Mysql;
use RuntimeException;

final class GuestDataInventory
{
    private const SCHEMA = '3efc5a8d34809a287942be0275150480f8f12d046dc54538f88a738c0da693e4';
    public const CATALOG_MIGRATION = '20261213000001';
    public const CATALOG_RECEIPT_MIGRATION = '20261215000001';
    public const CATEGORY_ICON_MIGRATION = '20261216000001';
    public const AUT_PRODUCTION_MIGRATION = '20261217000001';
    public const ANNOUNCEMENTS_MIGRATION = '20261217000002';
    public const QUESTION_GROUPS_MIGRATION = '20261221000001';
    public const SOURCE_PUBLIC_LINKS_MIGRATION = '20261222000001';
    public const QUESTION_GROUP_TABLES = ['question_group_versions', 'question_group_members', 'question_group_media'];
    public const LATEST_GENERATION = 25;
    public const CATALOG_COLUMNS = [
        'catalog_import_batches' => 8, 'catalog_import_items' => 13, 'certification_profiles' => 8,
        'exam_occurrences' => 19, 'exam_version_profiles' => 25, 'material_images' => 11,
    ];
    public const REGISTRATION_TABLES = ['aut_registration_results', 'aut_preregistration_reviews'];
    public const AUT_PRODUCTION_COLUMNS = [
        'aut_system_settings' => 5, 'aut_profiles' => 4, 'aut_profile_revisions' => 9,
        'aut_jobs' => 11, 'aut_job_attempts' => 9,
    ];

    private const EMPTY_TABLES = [
        'members', 'member_sessions', 'member_consents', 'learning_sessions', 'learning_session_items',
        'answers', 'bookmarks', 'learning_preferences', 'history_migrations', 'test_draft_answers',
        'test_results', 'test_domain_results', 'withdrawal_deletion_receipts', 'question_reports',
        'certification_requests', 'notification_outbox', 'rate_limit_counters',
    ];

    private const OTHER_TABLES = [
        'admins', 'admin_sessions', 'admin_audit_logs', 'operation_receipts', 'policy_versions',
        'categories', 'sources', 'knowledge_items', 'certifications', 'certification_categories',
        'certification_aliases', 'exam_versions', 'exam_domains', 'questions', 'question_versions',
        'question_choices', 'exam_questions', 'exam_question_domains', 'question_version_sources',
        'quality_reviews', 'quality_review_items', 'media_assets', 'question_version_media',
        'exam_domain_knowledge_items', 'exam_version_sources', 'import_batches', 'publication_events',
        'materials', 'material_exam_versions', 'material_links', 'cake_migrations',
    ];

    private const MIGRATIONS = [
        '20261130000001' => 'CreateCategories',
        '20261130000002' => 'CreateSources',
        '20261130000003' => 'CreateKnowledgeItems',
        '20261201000001' => 'CreateCertificationCatalog',
        '20261201000002' => 'CreateQuestionVersionMetadata',
        '20261201000003' => 'CreateMemberPractice',
        '20261202000001' => 'AlignMemberAuthentication',
        '20261203000001' => 'AlignPracticePhysicalDesign',
        '20261203000002' => 'CreateMigrationAndTestTables',
        '20261205000001' => 'CreateWithdrawalDeletionReceipts',
        '20261206000001' => 'CreateAdminAuthentication',
        '20261206000002' => 'CreateContentReferences',
        '20261206000003' => 'CreateImportBatches',
        '20261206000004' => 'CreatePublicationEvents',
        '20261206000005' => 'CreateOperations',
        '20261206000006' => 'CreateMaterials',
        '20261208000001' => 'AddMaterialAffiliateHtml',
        '20261211000001' => 'CreateAutRegistration',
        self::CATALOG_MIGRATION => 'ExtendPresentationCatalog',
        self::CATALOG_RECEIPT_MIGRATION => 'EnableCatalogImportReceipts',
        self::CATEGORY_ICON_MIGRATION => 'AddCategoryIcon',
        self::AUT_PRODUCTION_MIGRATION => 'CreateAutProduction',
        self::ANNOUNCEMENTS_MIGRATION => 'CreateAnnouncements',
        self::QUESTION_GROUPS_MIGRATION => 'CreateQuestionGroups',
        self::SOURCE_PUBLIC_LINKS_MIGRATION => 'AddSourcePublicLinks',
    ];

    /** Hash schema metadata only. View replacement, unknown tables and column drift fail closed. */
    public static function schema(Mysql $writer): string
    {
        $tables = $writer->execute('SELECT /*+ MAX_EXECUTION_TIME(2000) */ TABLE_NAME, TABLE_TYPE, ENGINE
            FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() ORDER BY BINARY TABLE_NAME')->fetchAll('num');
        $expected = self::tables(count(self::MIGRATIONS));
        sort($expected, SORT_STRING);
        if (
            array_column($tables, 0) !== $expected
            || array_unique(array_column($tables, 1)) !== ['BASE TABLE']
            || array_unique(array_column($tables, 2)) !== ['InnoDB']
        ) {
            throw new RuntimeException('Guest database inventory mismatch.');
        }

        $columns = $writer->execute('SELECT /*+ MAX_EXECUTION_TIME(2000) */ TABLE_NAME, COLUMN_NAME, COLUMN_TYPE,
            IS_NULLABLE, COLUMN_KEY, EXTRA, COLLATION_NAME FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() ORDER BY BINARY TABLE_NAME, ORDINAL_POSITION')->fetchAll('num');
        $digest = hash('sha256', serialize($columns));
        if (count($columns) !== 591 + 7 || $digest !== self::SCHEMA) {
            throw new RuntimeException('Guest database column inventory mismatch.');
        }

        return $digest;
    }

    /**
     * Check the exact migration prefix and return its approved generation.
     *
     * @return list<string>
     */
    public static function history(Mysql $writer, bool $baseline = false, ?int $expectedGeneration = null): array
    {
        $rows = $writer->execute('SELECT /*+ MAX_EXECUTION_TIME(2000) */ version,migration_name,plugin,breakpoint
            FROM cake_migrations ORDER BY version LIMIT ' . (self::LATEST_GENERATION + 1))->fetchAll('num');
        $count = count($rows);
        $generation = $expectedGeneration ?? ($baseline ? $count : self::LATEST_GENERATION);
        $expected = $generation >= 16 && $generation <= self::LATEST_GENERATION
            ? array_slice(self::MIGRATIONS, 0, $generation, true) : [];
        if (
            $count !== $generation || array_column($rows, 1, 0) !== $expected || count($rows) !== count($expected)
            || array_filter($rows, static fn(array $row): bool => $row[2] !== null
                || !in_array($row[3], [false, 0, '0'], true))
        ) {
            throw new RuntimeException('Guest migration inventory mismatch.');
        }

        return array_map('strval', array_keys($expected));
    }

    /** Tables that must have no rows in a guest generation.
     *
     * @return list<string>
     */
    public static function emptyTables(): array
    {
        return self::EMPTY_TABLES;
    }

    /** Known tables, including the migration ledger.
     *
     * @return list<string>
     */
    public static function tables(int $generation = self::LATEST_GENERATION): array
    {
        $base = [...self::EMPTY_TABLES, ...self::OTHER_TABLES];

        return match ($generation) {
            16, 17 => $base,
            18 => [...$base, ...self::REGISTRATION_TABLES],
            19, 20, 21 => [
                ...$base, ...self::REGISTRATION_TABLES, ...array_keys(self::CATALOG_COLUMNS),
            ],
            22 => [...self::tables(21), ...array_keys(self::AUT_PRODUCTION_COLUMNS)],
            23 => [...self::tables(22), 'announcements'],
            24, 25 => [...self::tables(23), ...self::QUESTION_GROUP_TABLES],
            default => throw new RuntimeException('Guest migration generation is unapproved.'),
        };
    }

    /** Check whether the catalog migration is recorded; callers separately verify the physical schema. */
    public static function catalogInstalled(Mysql $db): bool
    {
        return $db->execute('SELECT 1 FROM cake_migrations WHERE version=?', [self::CATALOG_MIGRATION])
            ->fetchColumn(0) !== false;
    }

    /** Check whether the AUT production migration is recorded. */
    public static function autProductionInstalled(Mysql $db): bool
    {
        return $db->execute('SELECT 1 FROM cake_migrations WHERE version=?', [self::AUT_PRODUCTION_MIGRATION])
            ->fetchColumn(0) !== false;
    }

    /** Check whether the announcements migration is recorded. */
    public static function announcementsInstalled(Mysql $db): bool
    {
        return $db->execute('SELECT 1 FROM cake_migrations WHERE version=?', [self::ANNOUNCEMENTS_MIGRATION])
            ->fetchColumn(0) !== false;
    }

    /** Check whether the grouping migration is recorded. */
    public static function questionGroupsInstalled(Mysql $db): bool
    {
        return $db->execute('SELECT 1 FROM cake_migrations WHERE version=?', [self::QUESTION_GROUPS_MIGRATION])
            ->fetchColumn(0) !== false;
    }

    /** Check whether the source link migration is recorded. */
    public static function sourcePublicLinksInstalled(Mysql $db): bool
    {
        return $db->execute('SELECT 1 FROM cake_migrations WHERE version=?', [self::SOURCE_PUBLIC_LINKS_MIGRATION])
            ->fetchColumn(0) !== false;
    }

    /** Inspect member and unclassified rows without returning identifiers. */
    public static function check(Mysql $writer, bool $history = true): void
    {
        if ($history) {
            self::history($writer);
        }
        $checks = array_map(static fn(string $table): string => "EXISTS (SELECT 1 FROM $table)", self::EMPTY_TABLES);
        $checks[] = "EXISTS (SELECT 1 FROM operation_receipts r WHERE r.member_id IS NOT NULL OR r.admin_id IS NULL
            OR BINARY r.operation_type NOT IN ('content-import','review-import')
            OR COALESCE(JSON_TYPE(r.result_reference) <> 'OBJECT'
                OR JSON_LENGTH(r.result_reference) <> 1
                OR JSON_TYPE(JSON_EXTRACT(r.result_reference, '$.package_id')) <> 'STRING'
                OR JSON_UNQUOTE(JSON_EXTRACT(r.result_reference, '$.package_id')) NOT REGEXP
                    '^[0-9a-fA-F]{8}(-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12}$', 1)
            OR NOT EXISTS (SELECT 1 FROM import_batches b WHERE b.admin_id=r.admin_id
                AND b.package_uuid=JSON_UNQUOTE(JSON_EXTRACT(r.result_reference, '$.package_id'))
                AND (BINARY b.schema_version='review-1.0')=(BINARY r.operation_type='review-import')))";
        $checks[] = "EXISTS (SELECT 1 FROM admin_audit_logs WHERE
            BINARY result NOT IN ('OK','DENIED','FAILED') OR NOT COALESCE(
                (target_type IS NULL AND target_id IS NULL OR BINARY target_type='admin' AND target_id IS NOT NULL)
                    AND BINARY action IN ('init','recover','provision','login','logout','view','list','change',
                        'password_failure','add','reset','disable','content-view')
                OR (target_type IS NULL AND target_id IS NULL
                    OR BINARY target_type='import_batch' AND target_id IS NOT NULL)
                    AND BINARY action IN ('import-history','import-validate','import-commit','import-view',
                        'review-history','review-validate','review-commit','review-view','content-export')
                OR (target_type IS NULL AND target_id IS NULL
                    OR BINARY target_type='publication_event' AND target_id IS NOT NULL)
                    AND BINARY action IN ('quality-verify','quality-resolve','quality-accept-warn','quality-approve',
                        'quality-publish','quality-draft','quality-archive','quality-republish',
                        'quality-aut-publish','quality-aut-republish','quality-aut-archive','quality-stop-group',
                        'quality-stop-shared-material','quality-stop-shared-image')
                OR (target_type IS NULL AND target_id IS NULL
                    OR BINARY target_type IN ('certifications','exam_versions',
                    'questions','question_versions','exam_questions','materials','material_links')
                    AND target_id IS NOT NULL)
                    AND BINARY action IN ('default-exam','test-settings','new-version','edit-draft','stop-exam',
                        'stop-question','stop-version','stop-inclusion','stop-certification','save-material',
                        'attach-material','detach-material','save-link')
                OR (target_type IS NULL AND target_id IS NULL
                    OR BINARY target_type='exam_versions' AND target_id IS NOT NULL)
                    AND BINARY action='edit-exam'
                OR (target_type IS NULL AND target_id IS NULL AND BINARY result='DENIED'
                    AND BINARY action IN ('catalog-draft-save','catalog-image-store',
                        'catalog-stop','catalog-stop-offer','catalog-batch-save',
                        'catalog-draft-approve','catalog-draft-cancel',
                        'catalog-certification-create','catalog-certification-edit',
                        'catalog-category-create','catalog-category-edit','catalog-category-delete',
                        'catalog-source-public-link'))
                OR (target_type IS NULL AND target_id IS NULL AND BINARY result='DENIED'
                    AND BINARY action IN ('aut-production-reserve','aut-production-change','aut-production-cancel',
                        'aut-production-retry','aut-production-stop','aut-production-resume',
                        'aut-production-disable','aut-production-enable','aut-production-limit'))
                OR (BINARY action IN ('announcement-draft','announcement-publish','announcement-stop') AND (
                    target_type IS NULL AND target_id IS NULL AND BINARY result='DENIED'
                    OR BINARY target_type='announcements' AND target_id IS NOT NULL AND BINARY result='OK'
                ))
                OR (target_id IS NOT NULL AND BINARY result='OK' AND (
                    BINARY target_type='aut_jobs' AND BINARY action IN ('aut-production-reserve',
                        'aut-production-change','aut-production-cancel','aut-production-retry')
                    OR BINARY target_type='aut_profiles' AND BINARY action IN ('aut-production-disable',
                        'aut-production-enable')
                    OR BINARY target_type='aut_system_settings' AND target_id=1
                        AND BINARY action IN ('aut-production-stop','aut-production-resume','aut-production-limit')
                ))
                OR (target_id IS NOT NULL AND BINARY result='OK' AND (
                    BINARY action IN ('catalog-draft-save','catalog-draft-approve','catalog-draft-cancel')
                        AND BINARY target_type='catalog_import_items'
                    OR BINARY action IN ('catalog-category-create','catalog-category-edit','catalog-category-delete')
                        AND BINARY target_type='categories'
                    OR BINARY action IN ('catalog-certification-create','catalog-certification-edit')
                        AND BINARY target_type='certifications'
                    OR BINARY action='catalog-source-public-link' AND BINARY target_type='sources'
                    OR BINARY action='catalog-batch-save' AND BINARY target_type='catalog_import_batches'
                    OR BINARY action='catalog-image-store' AND BINARY target_type='material_images'
                    OR BINARY action='catalog-stop-offer' AND BINARY target_type='material_links'
                    OR BINARY action='catalog-stop' AND BINARY target_type IN
                        ('certification_profiles','exam_version_profiles','exam_occurrences',
                         'materials','material_images')
                )), 0))";
        $checks[] = "EXISTS (SELECT 1 FROM import_batches WHERE admin_id IS NULL
            OR BINARY schema_version NOT IN ('1.0','1.1','review-1.0'))";
        $checks[] = "EXISTS (SELECT 1 FROM publication_events WHERE
            NOT (BINARY target_type IN
                    ('certifications','exam_versions','questions','question_versions','exam_questions')
                AND BINARY action IN ('publish','verify','resolve','accept-warn','approve','draft','archive',
                    'adopt-preregistration',
                    'republish','switch-inclusion','verify-scope','resolve-scope','accept-warn-scope','approve-scope',
                    'publish-scope','draft-scope','archive-scope','republish-scope',
                    'stop-certification','stop-exam','stop-question','stop-version','stop-inclusion')
                OR BINARY target_type='question_group_versions' AND BINARY action IN
                    ('approve-group','publish-group','supersede-group','stop-group','stop-shared-material')
                OR BINARY target_type='media_assets' AND BINARY action='stop-shared-image'))";
        $checks[] = "EXISTS (SELECT 1 FROM policy_versions WHERE BINARY policy_type NOT IN ('TERMS','PRIVACY'))";
        $checks[] = 'EXISTS (SELECT 1 FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE())';
        $checks[] = 'EXISTS (SELECT 1 FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE())';
        $checks[] = 'EXISTS (SELECT 1 FROM information_schema.EVENTS WHERE EVENT_SCHEMA=DATABASE())';
        $present = $writer->execute('SELECT /*+ MAX_EXECUTION_TIME(2000) */ ' . implode(',', $checks))->fetch('num');
        if (
            !$present || count($present) !== count($checks)
            || array_filter($present, static fn(mixed $value): bool => !in_array($value, [0, '0'], true))
        ) {
            throw new RuntimeException('Guest data inventory mismatch.');
        }
    }
}
