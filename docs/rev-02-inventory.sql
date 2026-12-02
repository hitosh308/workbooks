-- Read-only inventory for MySQL 8.4 after the REV-02 migration.
-- Review results are diagnostics. Adopted-at-approval provenance requires separate audit evidence.
START TRANSACTION READ ONLY;

WITH source_counts AS (
    SELECT question_version_id, COUNT(*) AS registered_sources,
        SUM(purpose IN ('ANSWER', 'EXPLANATION')) AS evidence_links
    FROM question_version_sources GROUP BY question_version_id
), review_counts AS (
    SELECT r.question_version_id,
        SUM(r.review_type = 'INDEPENDENT_AI') AS independent_reviews,
        SUM(r.review_type = 'INDEPENDENT_AI' AND r.content_hash = v.content_hash) AS hash_matching_reviews
    FROM quality_reviews r JOIN question_versions v ON v.id = r.question_version_id
    GROUP BY r.question_version_id
), item_counts AS (
    SELECT quality_review_id, COUNT(*) AS recorded_checks,
        SUM(CASE
            WHEN result = 'PASS' THEN 0
            WHEN result = 'N/A' AND NULLIF(TRIM(resolution), '') IS NOT NULL THEN 0
            WHEN result = 'WARN' AND NULLIF(TRIM(resolution), '') IS NOT NULL
                AND resolved_by IS NOT NULL AND resolved_at IS NOT NULL THEN 0
            ELSE 1 END) AS unsatisfied_checks
    FROM quality_review_items GROUP BY quality_review_id
), media_counts AS (
    SELECT link.question_version_id, COUNT(*) AS registered_media,
        SUM(m.status = 'PUBLISHED' AND NULLIF(TRIM(m.rights_notes), '') IS NOT NULL) AS usable_status_media
    FROM question_version_media link JOIN media_assets m ON m.id = link.media_asset_id
    GROUP BY link.question_version_id
)
SELECT q.code, v.id AS version_id, v.version_no, q.status AS question_status, v.status AS version_status,
    v.content_hidden, v.score_invalidated_at,
    COALESCE(s.registered_sources, 0) AS registered_sources, COALESCE(s.evidence_links, 0) AS evidence_links,
    COALESCE(r.independent_reviews, 0) AS independent_reviews,
    COALESCE(r.hash_matching_reviews, 0) AS hash_matching_reviews,
    v.approved_quality_review_id AS adopted_id,
    CASE
        WHEN pr.id IS NULL THEN 'ADOPTION_UNPROVEN'
        WHEN pr.question_version_id <> v.id OR pr.content_hash <> v.content_hash
            OR pr.review_type <> 'INDEPENDENT_AI' THEN 'ADOPTION_MISMATCH'
        WHEN pr.result NOT IN ('PASS', 'WARN') OR COALESCE(i.recorded_checks, 0) = 0
            OR i.unsatisfied_checks > 0 THEN 'CHECK_ITEMS_INVALID'
        ELSE 'RECORDED_CHECKS_OK'
    END AS adoption_diagnostic,
    COALESCE(m.registered_media, 0) AS registered_media,
    COALESCE(m.usable_status_media, 0) AS usable_status_media,
    (v.body LIKE '%media:%' OR v.explanation LIKE '%media:%' OR EXISTS (
        SELECT 1 FROM question_choices c WHERE c.question_version_id = v.id
            AND (c.body LIKE '%media:%' OR c.explanation LIKE '%media:%')
    )) AS media_syntax_present,
    (SELECT COUNT(*) FROM exam_questions eq WHERE eq.question_version_id = v.id AND eq.status = 'ACTIVE') AS active_inclusions,
    (SELECT COUNT(*) FROM exam_questions eq WHERE eq.question_version_id = v.id AND eq.status = 'SUPERSEDED') AS superseded_inclusions
FROM question_versions v
JOIN questions q ON q.id = v.question_id
LEFT JOIN source_counts s ON s.question_version_id = v.id
LEFT JOIN review_counts r ON r.question_version_id = v.id
LEFT JOIN quality_reviews pr ON pr.id = v.approved_quality_review_id
LEFT JOIN item_counts i ON i.quality_review_id = pr.id
LEFT JOIN media_counts m ON m.question_version_id = v.id
ORDER BY q.code, v.version_no;

SELECT COUNT(DISTINCT TABLE_NAME) AS application_tables, COUNT(*) AS application_columns
FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME NOT IN ('cake_migrations', 'cake_seeds', 'phinxlog');

ROLLBACK;
