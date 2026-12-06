INSERT INTO question_reports
(member_id,exam_version_id,question_version_id,report_type,description,priority,status,resolution,created,modified)
SELECT m.id,i.exam_version_id,i.question_version_id,'BODY','fixture description','HIGH','CHECKING',
       'fixture resolution',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)
FROM members m CROSS JOIN (SELECT exam_version_id,question_version_id FROM exam_questions ORDER BY id LIMIT 1) i
WHERE m.id IN (@target,@control);
INSERT INTO certification_requests (member_id,certification_name,normalized_name,description,created,modified)
SELECT id,'Fixture','fixture','fixture note',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6) FROM members WHERE id IN (@target,@control);
INSERT INTO notification_outbox (notification_type,payload,status,retry_count,next_retry_at,created,modified)
SELECT 'QUESTION_REPORT',JSON_OBJECT('report_id',id),'PENDING',1,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)
FROM question_reports WHERE member_id IN (@target,@control) AND resolution='fixture resolution';
INSERT INTO rate_limit_counters (scope,subject_hash,window_start,request_count,expires_at,created,modified)
SELECT 'QUESTION_REPORT',UNHEX(SHA2(incarnation_uuid,256)),UTC_DATE(),1,UTC_DATE()+INTERVAL 1 DAY,
       UTC_TIMESTAMP(6),UTC_TIMESTAMP(6) FROM members WHERE id IN (@target,@control);
INSERT INTO materials (code,material_type,title,status,created,modified)
VALUES ('fixture_shared','REFERENCE','Shared book','PUBLISHED',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6));
INSERT INTO material_exam_versions (material_id,exam_version_id)
SELECT m.id,MIN(e.id) FROM materials m CROSS JOIN exam_versions e WHERE m.code='fixture_shared' GROUP BY m.id;
INSERT INTO material_links (material_id,provider,affiliate_url,status,created,modified)
SELECT id,'fixture','https://fixture.invalid/book','DRAFT',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)
FROM materials WHERE code='fixture_shared';
