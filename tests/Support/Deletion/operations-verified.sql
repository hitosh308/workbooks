SELECT
    (SELECT COUNT(*) FROM question_reports WHERE member_id IS NULL AND report_type='BODY' AND priority='HIGH'
      AND status='CHECKING' AND description IS NULL AND resolution IS NULL)=1
AND (SELECT COUNT(*) FROM question_reports WHERE member_id=@control AND description='fixture description'
      AND resolution='fixture resolution')=1
AND (SELECT COUNT(*) FROM certification_requests WHERE member_id=@target)=0
AND (SELECT COUNT(*) FROM certification_requests WHERE member_id=@control AND description='fixture note')=1
AND (SELECT COUNT(*) FROM notification_outbox o JOIN question_reports r ON r.id=JSON_EXTRACT(o.payload,'$.report_id')
      WHERE r.member_id IS NULL)=0
AND (SELECT COUNT(*) FROM notification_outbox o JOIN question_reports r ON r.id=JSON_EXTRACT(o.payload,'$.report_id')
      WHERE r.member_id=@control AND o.retry_count=1)=1
AND (SELECT COUNT(*) FROM rate_limit_counters WHERE subject_hash=UNHEX(SHA2(@generation,256)))=0
AND (SELECT COUNT(*) FROM rate_limit_counters c JOIN members m ON c.subject_hash=UNHEX(SHA2(m.incarnation_uuid,256))
      WHERE m.id=@control AND c.request_count=1)=1
AND (SELECT COUNT(*) FROM materials m JOIN material_exam_versions e ON e.material_id=m.id
      JOIN material_links l ON l.material_id=m.id WHERE m.code='fixture_shared' AND l.provider='fixture')=1
