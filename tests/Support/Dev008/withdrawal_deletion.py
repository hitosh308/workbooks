"""Exercise one authorized physical deletion on the real isolated MySQL schema."""
from base64 import b64encode
from concurrent.futures import ThreadPoolExecutor
from http.client import RemoteDisconnected
from datetime import datetime, timezone
from hashlib import sha256
import json
import os
import select
import signal
from pathlib import Path
import subprocess
import sys
from tempfile import TemporaryDirectory
from threading import Barrier
from time import monotonic, sleep
from urllib.error import HTTPError
from urllib.request import Request, build_opener, urlopen
from urllib.parse import parse_qs, unquote, urlencode, urlparse
from uuid import uuid4

from playwright.sync_api import sync_playwright

from browser import api_request, signed_update, sql
from withdrawal_admission import PreserveRedirect, complete_fixture, withdrawal_form


def run(origin, container, executable, fixtures):
    def query(statement):
        return sql(container, statement).strip()

    schema_size = query("SELECT COUNT(DISTINCT table_name), COUNT(*) FROM information_schema.columns "
                        "WHERE table_schema=DATABASE() AND table_name NOT IN ('cake_migrations','cake_seeds')")
    assert schema_size == "64\t588", schema_size
    member, generation = query(
        "SELECT id, incarnation_uuid FROM members WHERE email='changed@example.invalid'"
    ).split("\t")
    control = query("SELECT id FROM members WHERE email='other@example.invalid'")
    now = int(query("SELECT UNIX_TIMESTAMP()"))
    operation = str(uuid4())
    tokens = json.loads(Path(fixtures).read_text())
    env = os.environ
    scripts = Path(__file__).resolve().parents[1] / "Deletion"
    tables = "members,member_sessions,learning_sessions,learning_session_items,answers,test_draft_answers," \
             "test_results,test_domain_results,bookmarks,learning_preferences,history_migrations," \
             "operation_receipts,member_consents,question_reports,certification_requests,notification_outbox,rate_limit_counters"
    checksums = f"CHECKSUM TABLE {tables} EXTENDED"
    shared = ("CHECKSUM TABLE categories,knowledge_items,sources,certifications,certification_categories,"
              "certification_aliases,exam_versions,exam_domains,questions,question_versions,question_choices,"
              "exam_questions,exam_question_domains,question_version_sources,quality_reviews,quality_review_items,"
              "exam_domain_knowledge_items,exam_version_sources,media_assets,question_version_media,policy_versions,admins,admin_sessions,import_batches,publication_events,"
              "materials,material_exam_versions,material_links,"
              "aut_system_settings,aut_profiles,aut_profile_revisions,aut_jobs,aut_job_attempts,announcements,question_group_versions,question_group_members,question_group_media EXTENDED")

    # A member and an administrator may have the same numeric ID in separate identity domains.
    query(f"""
        INSERT INTO exam_domain_knowledge_items SELECT d.id,k.id FROM exam_domains d CROSS JOIN knowledge_items k LIMIT 1;
        INSERT INTO exam_version_sources (exam_version_id,exam_domain_id,source_id,reference_location,purpose,created,modified)
        SELECT d.exam_version_id,d.id,s.id,'section 1','SCOPE',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)
        FROM exam_domains d CROSS JOIN sources s LIMIT 1;
        INSERT INTO admins (id,login_id,password_hash,role,status,password_changed_at,created,modified)
        VALUES ({member},'withdrawal-control','unusable','ADMIN','ACTIVE',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6));
        INSERT INTO publication_events (target_type,target_id,action,previous_status,new_status,admin_id,reason,created)
        SELECT 'question_versions',MIN(id),'stop-version','PUBLISHED','SUSPENDED',{member},'fixture',UTC_TIMESTAMP(6)
        FROM question_versions;
        INSERT INTO import_batches (package_uuid,schema_version,package_hash,admin_id,status,created,modified)
        VALUES (UUID(),'1.0',RANDOM_BYTES(32),{member},'VALIDATED',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6));
        INSERT INTO admin_sessions (admin_id,token_hash,authenticated_at,last_accessed_at,expires_at,created,modified)
        VALUES ({member},RANDOM_BYTES(32),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)+INTERVAL 8 HOUR,
                UTC_TIMESTAMP(6),UTC_TIMESTAMP(6));
        INSERT INTO admin_audit_logs (admin_id,action,target_type,target_id,result,created)
        VALUES ({member},'login','admin',{member},'OK',UTC_TIMESTAMP(6));
        INSERT INTO announcements (id,category,title,body,starts_at,status,modified)
        VALUES ({member},'other','Shared announcement','Withdrawal fixture',UTC_TIMESTAMP(),'PUBLISHED',UTC_TIMESTAMP(6));
        INSERT INTO admin_audit_logs (admin_id,action,target_type,target_id,result,created)
        VALUES ({member},'announcement-publish','announcements',{member},'OK',UTC_TIMESTAMP(6));
    """)

    # Populate every AUT table and give its independent records the member's numeric ID.
    assert query("SELECT id,enabled,daily_question_limit FROM aut_system_settings") == "1\t0\t50"
    query(f"""
        INSERT INTO aut_profiles (id,exam_version_id)
        SELECT {member},MIN(id) FROM exam_versions;
        INSERT INTO aut_profile_revisions
            (id,profile_id,revision_no,settings,settings_hash,approval_status,approved_by,approved_at,created)
        VALUES ({member},{member},1,JSON_OBJECT(),UNHEX(SHA2('{{}}',256)),'APPROVED',
                {member},UTC_TIMESTAMP(6),UTC_TIMESTAMP(6));
        UPDATE aut_profiles SET active_revision_id={member} WHERE id={member};
        INSERT INTO aut_jobs
            (id,request_uuid,reservation_group_uuid,profile_id,scheduled_on,question_count,
             issued_revision_id,issued_conditions,status)
        VALUES ({member},UUID(),UUID(),{member},UTC_DATE(),1,{member},JSON_OBJECT(),'ISSUED');
        INSERT INTO aut_job_attempts (id,job_id,attempt_uuid,attempt_no,status,artifacts)
        VALUES ({member},{member},UUID(),1,'COMPLETED',JSON_ARRAY());
        UPDATE aut_jobs SET adopted_attempt_id={member} WHERE id={member};
    """)

    fixture_vars = f"SET @target={member}, @control={control}, @generation='{generation}';"
    query(fixture_vars + (scripts / 'operations-fixture.sql').read_text())

    query(f"""
        INSERT INTO admin_audit_logs (admin_id,action,target_type,target_id,result,details,created)
        SELECT {member},'member-suspend','member',id,'OK',JSON_OBJECT('reason','fixture reason'),UTC_TIMESTAMP(6)
        FROM members WHERE id IN ({member},{control});
        INSERT INTO operation_receipts
        (admin_id,operation_uuid,operation_type,request_hash,result_reference,expires_at,created,modified)
        SELECT {member},UUID(),'MEMBER_MANAGEMENT',RANDOM_BYTES(32),JSON_OBJECT('target',id),
        UTC_TIMESTAMP(6)+INTERVAL 30 DAY,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6) FROM members WHERE id IN ({member},{control});
    """)

    def control_data():
        return [
            query("SELECT * FROM admin_audit_logs WHERE target_type<>'member' OR target_type IS NULL ORDER BY id"),
            query(f"SELECT * FROM admin_audit_logs WHERE target_type='member' AND target_id={control} ORDER BY id"),
            query(f"SELECT * FROM members WHERE id={control}"),
            query(f"SELECT * FROM member_consents WHERE member_id={control} ORDER BY id"),
            query(f"SELECT * FROM learning_sessions WHERE member_id={control} ORDER BY id"),
            query(f"SELECT i.* FROM learning_session_items i JOIN learning_sessions s "
                  f"ON s.id=i.learning_session_id WHERE s.member_id={control} ORDER BY i.id"),
            query(f"SELECT * FROM answers WHERE member_id={control} ORDER BY id"),
            query(f"SELECT operation_uuid,operation_type,HEX(request_hash),result_reference,expires_at,created,modified "
                  f"FROM operation_receipts WHERE member_id={control} ORDER BY id"),
            query(f"SELECT id, member_id, HEX(token_hash), authenticated_at, last_accessed_at, expires_at, "
                  f"revoked_at, created, modified FROM member_sessions WHERE member_id={control} ORDER BY id"),
        ]

    def ledger(action, **fields):
        payload = {"action": action, "operation": operation, "generation": generation,
                   "authenticated": now - 1, "expires": now + 298, "now": now} | fields
        result = subprocess.run(
            ["php", str(scripts / "transition.php"), env["WITHDRAWAL_ADMISSION_OBJECTS"],
             env["WITHDRAWAL_ADMISSION_WITNESS"]], input=json.dumps(payload) + "\n",
            check=True, text=True, capture_output=True, timeout=15,
        )
        return json.loads(result.stdout)

    with sync_playwright() as playwright, TemporaryDirectory() as proof, \
         TemporaryDirectory(dir="/dev/shm") as proof_witness:
        browser = playwright.chromium.launch(executable_path=executable, args=["--no-sandbox"])

        def page(token=None):
            context = browser.new_context()
            if token:
                context.add_cookies([{"name": "cw_member", "value": token, "url": origin}])
            return context.new_page()

        owner, device, other, guest = (page(tokens["owner"]), page(tokens["device"]), page(tokens["other"]), page())
        guest_dir = Path("tmp/sessions/guest-practice")
        old_guest_files = set(guest_dir.glob("sess_*"))
        assert guest.goto(origin + "/questions/practice-example-1").ok
        guest.get_by_role("button", name="ブックマーク登録").click()
        [source_file] = set(guest_dir.glob("sess_*")) - old_guest_files
        source = json.loads(subprocess.check_output(
            ["php", str(Path(__file__).with_name("guest-state.php")), str(source_file)], text=True,
        ))
        absolute = datetime.fromtimestamp(source["created_at"] + 604800, timezone.utc)
        expiry = absolute.strftime("%Y-%m-%d %H:%M:%S.000000")
        source_hash = sha256(source["source_id"].encode()).hexdigest()
        guest_digest = sha256(source_file.read_bytes()).hexdigest()
        independent_guest = guest.context.cookies()
        assert owner.goto(origin + "/practice/setup?certification_code=sample-ai&exam_version_code=2026").ok
        actor = owner.locator("input[name=actor]").input_value()
        intent = {"certification_code": "sample-ai", "exam_version_code": "2026", "mode": "SINGLE_QUESTION",
                  "question_code": "practice-example-1", "question_count": 1, "operation_id": str(uuid4())}
        result = api_request(owner.context, origin, "/learning-sessions", "POST", intent, actor)
        assert result.ok, result.status
        sid = result.json()["data"]["session_id"]
        item = api_request(owner.context, origin, f"/learning-sessions/{sid}/items/1", actor=actor).json()["data"]["item"]
        answer = {"position": 1, "revision": result.json()["data"]["revision"], "answer_id": str(uuid4()),
                  "confidence": "HIGH",
                  "selected_choice_ids": [item["choices"][0]["id"]]}
        response = api_request(owner.context, origin, f"/learning-sessions/{sid}/answers", "POST", answer, actor)
        assert response.ok, (response.status, response.text())
        assert other.goto(origin + "/practice/setup?certification_code=sample-ai&exam_version_code=2026").ok
        control_actor = other.locator("input[name=actor]").input_value()
        control_intent = intent | {"operation_id": str(uuid4())}
        control_started = api_request(other.context, origin, "/learning-sessions", "POST", control_intent, control_actor)
        assert control_started.ok
        control_session = control_started.json()["data"]
        control_path = f"/learning-sessions/{control_session['session_id']}"
        control_item = api_request(other.context, origin, control_path + "/items/1", actor=control_actor).json()["data"]["item"]
        control_answer = answer | {"answer_id": str(uuid4()), "revision": control_session["revision"],
                                   "selected_choice_ids": [control_item["choices"][0]["id"]]}
        assert api_request(other.context, origin, control_path + "/answers", "POST", control_answer, control_actor).ok
        migration = str(uuid4())
        snapshot = str(uuid4())
        expired_migration = str(uuid4())
        expired_source = str(uuid4())
        expired_meta = json.dumps({
            "guest_absolute_expires_at": datetime.fromtimestamp(now - 60, timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"),
            "member_incarnation_uuid": generation, "counts": {"sessions": 1},
        })
        result_id = str(uuid4())
        second_session = str(uuid4())
        review_session = str(uuid4())
        draft_session = str(uuid4())
        metadata = json.dumps({"guest_absolute_expires_at": absolute.strftime("%Y-%m-%dT%H:%M:%SZ"),
                               "member_incarnation_uuid": generation, "counts": {"sessions": 1}})
        query(f"""
            INSERT INTO bookmarks (member_id,question_id,created,modified)
            SELECT {member},question_id,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6) FROM answers WHERE learning_session_id='{sid}';
            INSERT INTO learning_preferences (member_id,exam_version_id,settings,created,modified)
            SELECT {member},exam_version_id,JSON_OBJECT(),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)
            FROM learning_sessions WHERE id='{sid}';
            INSERT INTO learning_sessions (id,member_id,exam_version_id,mode,settings,status,started_at,created,modified)
            SELECT '{second_session}',member_id,exam_version_id,'MOCK_TEST',settings,'COMPLETED',started_at,created,modified
            FROM learning_sessions WHERE id='{sid}';
            INSERT INTO learning_sessions (id,member_id,exam_version_id,mode,settings,status,started_at,created,modified)
            SELECT '{review_session}',member_id,exam_version_id,'INCORRECT_REVIEW',settings,'PAUSED',started_at,created,modified
            FROM learning_sessions WHERE id='{sid}';
            INSERT INTO learning_session_items
            (learning_session_id,exam_question_id,question_version_id,position,choice_order,status,created,modified)
            SELECT '{second_session}',exam_question_id,question_version_id,position,choice_order,status,created,modified
            FROM learning_session_items WHERE learning_session_id='{sid}';
            INSERT INTO learning_sessions (id,member_id,exam_version_id,mode,settings,status,started_at,created,modified)
            SELECT '{draft_session}',member_id,exam_version_id,'MOCK_TEST',settings,'IN_PROGRESS',started_at,created,modified
            FROM learning_sessions WHERE id='{sid}';
            INSERT INTO learning_session_items
            (learning_session_id,exam_question_id,question_version_id,position,choice_order,status,created,modified)
            SELECT '{draft_session}',exam_question_id,question_version_id,position,choice_order,status,created,modified
            FROM learning_session_items WHERE learning_session_id='{sid}';
            INSERT INTO test_draft_answers (learning_session_item_id,selected_choices,created,modified)
            SELECT id,JSON_ARRAY(),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)
            FROM learning_session_items WHERE learning_session_id='{draft_session}';
            INSERT INTO test_results VALUES ('{result_id}','{second_session}',1,0,0,1,0,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6));
            INSERT INTO test_domain_results
            (test_result_id,exam_domain_id,question_count,answered_count,correct_count,unanswered_count,excluded_count,created)
            SELECT '{result_id}',d.id,1,0,0,1,0,UTC_TIMESTAMP(6) FROM exam_domains d
            JOIN learning_sessions s ON s.exam_version_id=d.exam_version_id WHERE s.id='{sid}' LIMIT 1;
            INSERT INTO history_migrations
            (migration_uuid,source_snapshot_uuid,member_id,snapshot_hash,source_guest_hash,migrated_counts,completed_at,expires_at,created)
            VALUES ('{migration}','{snapshot}',{member},UNHEX(REPEAT('ab',32)),UNHEX('{source_hash}'),
            '{metadata}',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)+INTERVAL 7 DAY,UTC_TIMESTAMP(6));
            INSERT INTO history_migrations
            (migration_uuid,source_snapshot_uuid,member_id,snapshot_hash,source_guest_hash,migrated_counts,completed_at,expires_at,created)
            VALUES ('{expired_migration}','{expired_source}',{member},UNHEX(REPEAT('ef',32)),UNHEX(REPEAT('12',32)),
            '{expired_meta}',FROM_UNIXTIME({now - 120}),UTC_TIMESTAMP(6)+INTERVAL 7 DAY,FROM_UNIXTIME({now - 120}));
        """)
        assert query(f"SELECT COUNT(*) FROM test_domain_results WHERE test_result_id='{result_id}'") == "1"
        assert query(f"SELECT COUNT(*) FROM member_sessions WHERE member_id={member}") == "2"
        original = json.dumps({"version": 0, "records": {
            f"consumed:{operation}": {"binding": {"generation": generation}, "status": "consumed"},
            f"rate:{generation}": {"attempts": [now]},
            "unrelated": {"binding": {"generation": str(uuid4())}},
        }}).encode()
        Path(proof, "records").write_bytes(original)
        Path(proof_witness, "latest").write_text(sha256(original).hexdigest())
        Path(proof_witness, "lock").touch()

        def remove(op=operation, fault=None):
            scoped_env = dict(env)
            if fault:
                scoped_env["GAP011_DELETE_FAULT"] = fault
            output = subprocess.run(
                ["php", str(scripts / "delete.php"), generation, op, proof, proof_witness],
                text=True, capture_output=True, timeout=20, check=True, env=scoped_env,
            )
            return json.loads(output.stdout)

        def start_oauth(signin, fields, barrier=None, identity=None):
            start = signin.request.post(origin + "/account/login/start", form=fields, max_redirects=0)
            assert start.status == 303
            oauth = {key: values[0] for key, values in parse_qs(urlparse(start.headers["location"]).query).items()}
            code = b64encode(json.dumps({
                "mode": "success" if barrier is None else "admission-exchange-pause",
                "barrier": barrier, "sub": identity or subject, "email": identity or "changed@example.invalid",
                "nonce": oauth["nonce"], "challenge": oauth["code_challenge"],
            }).encode()).decode()
            return oauth["redirect_uri"] + "?" + urlencode({"code": code, "state": oauth["state"]})

        subject = query(f"SELECT google_sub FROM members WHERE id={member}")
        bound = page(tokens["owner"])
        assert bound.goto(origin + "/account/settings").ok
        bound_fields = bound.locator('form[action="/account/logout"]').evaluate(
            "form => Object.fromEntries(new FormData(form))"
        )
        bound_callback = start_oauth(bound, bound_fields)
        anonymous = page()
        assert anonymous.goto(origin + "/account/login").ok
        anonymous_fields = anonymous.locator('form[action="/account/login/start"]').evaluate(
            "form => Object.fromEntries(new FormData(form))"
        )
        anonymous_callback = start_oauth(anonymous, anonymous_fields)
        signin = page()
        subprocess.run(["php", str(Path(__file__).with_name("member-fixtures.php")), "important-policy"], check=True)
        assert signin.goto(origin + "/account/login").ok
        start_fields = signin.locator('form[action="/account/login/start"]').evaluate(
            "form => Object.fromEntries(new FormData(form))"
        )
        callback = start_oauth(signin, start_fields)
        assert signin.request.get(callback, max_redirects=0).status == 303
        assert signin.goto(origin + "/account/login").ok
        consent = signin.locator('form[action="/account/login/consent"]').evaluate(
            "form => new URLSearchParams(new FormData(form)).toString()"
        ) + "&consent=1"
        query("DELETE FROM policy_versions WHERE version_no='fixture-2'")

        login_dir = Path(env["MEMBER_LOGIN_SESSION_BASE"], "member-login")

        def login_file(page):
            value = next(cookie["value"] for cookie in page.context.cookies() if cookie["name"] == "cw_member_login")
            return login_dir / f"sess_{value}"

        bound_file, consent_file, anonymous_file = map(login_file, (bound, signin, anonymous))
        assert all(file.is_file() for file in (bound_file, consent_file, anonymous_file))
        unaffected = page(tokens["other"])
        assert unaffected.goto(origin + "/account/settings").ok
        unaffected_fields = unaffected.locator('form[action="/account/logout"]').evaluate(
            "form => Object.fromEntries(new FormData(form))"
        )
        start_oauth(unaffected, unaffected_fields)
        unaffected_file = login_file(unaffected)
        unaffected_digest = sha256(unaffected_file.read_bytes()).hexdigest()


        if env.get("GAP011_FINALIZE") == "1":
            assert owner.goto(origin + "/account/settings").ok
            owner.get_by_role("link", name="退会手続きの案内").click()
            assert owner.url.endswith("/account/withdrawal")
            before = query(checksums)
            shared_before = query(shared)
            controls = control_data()
            form = owner.locator('form[action="/account/withdrawal/reauth"]')
            fields = form.evaluate("form => Object.fromEntries(new FormData(form))")
            confirm_path = origin + "/account/withdrawal/confirm"
            assert owner.request.post(confirm_path, form=fields | {"confirmed": "1"}).status == 403
            _, confirmation = withdrawal_form(origin, container, owner, subject, "changed@example.invalid")
            assert owner.request.post(confirm_path, form=confirmation | {"confirmed": "0"}).status == 400
            assert device.goto(origin + "/account/withdrawal").ok
            device_fields = device.locator('form[action="/account/withdrawal/reauth"]').evaluate(
                "form => Object.fromEntries(new FormData(form))"
            )
            assert device.request.post(confirm_path, form=confirmation | device_fields).status == 403
            assert other.goto(origin + "/account/withdrawal").ok
            other_fields = other.locator('form[action="/account/withdrawal/reauth"]').evaluate(
                "form => Object.fromEntries(new FormData(form))"
            )
            assert other.request.post(confirm_path, form=confirmation | other_fields).status == 403
            assert query(checksums) == before and ledger("inspect")["access"] == "absent"
            owner.get_by_role("checkbox", name="削除内容を確認し、退会を希望します。").check()
            with owner.expect_navigation() as navigation:
                owner.get_by_role("button", name="退会を確定する").click()
            assert navigation.value.status == 200, owner.locator("body").inner_text()
            assert owner.get_by_role("heading", name="退会が完了しました").is_visible()
            completed = ledger("inspect")
            assert completed["access"] == "completed" and completed["record"][0] == confirmation["withdrawal_operation"]
            assert ledger("flow")["generation"] == 1
            assert device.request.get(origin + "/mypage", max_redirects=0).status == 401
            assert owner.request.post(confirm_path, form=confirmation).status in {401, 403}
            assert not any(cookie["name"] == "cw_member" for cookie in owner.context.cookies())
            for table in ("members", "member_sessions", "answers", "learning_sessions", "bookmarks",
                          "learning_preferences", "operation_receipts", "member_consents"):
                column = "id" if table == "members" else "member_id"
                assert query(f"SELECT COUNT(*) FROM {table} WHERE {column}={member}") == "0", table
            assert query(f"SELECT COUNT(*) FROM learning_session_items WHERE learning_session_id='{sid}'") == "0"
            minimized = query(f"SELECT member_id, migrated_counts, expires_at, HEX(snapshot_hash) "
                              f"FROM history_migrations WHERE migration_uuid='{migration}'")
            assert minimized == "NULL\t{}\t" + expiry + "\t" + "0" * 64, minimized
            assert not bound_file.exists() and not consent_file.exists()
            assert sha256(unaffected_file.read_bytes()).hexdigest() == unaffected_digest
            records = json.loads(Path(env["WITHDRAWAL_TEST_STATE"], "records").read_bytes())["records"]
            assert records == [], "the target proof and rate record must be physically removed"
            assert query(shared) == shared_before and control_data() == controls
            assert sha256(source_file.read_bytes()).hexdigest() == guest_digest
            assert anonymous.request.get(anonymous_callback).ok
            assert not any(cookie["name"] == "cw_member" for cookie in anonymous.context.cookies())
            assert anonymous.goto(origin + "/account/login").ok
            assert anonymous.locator('form[action="/account/login/consent"]').count() == 0
            fresh_fields = anonymous.locator('form[action="/account/login/start"]').evaluate(
                "form => Object.fromEntries(new FormData(form))"
            )
            assert anonymous.request.get(start_oauth(anonymous, fresh_fields), max_redirects=0).status == 303
            assert anonymous.goto(origin + "/account/login").ok
            anonymous.get_by_role("button", name="同意して続ける").click()
            assert anonymous.goto(origin + "/account/settings").ok
            new_member, new_generation = query(
                "SELECT id, incarnation_uuid FROM members WHERE email='changed@example.invalid'"
            ).split("\t")
            assert new_member != member and new_generation != generation
            assert query(f"SELECT COUNT(*) FROM learning_sessions WHERE member_id={new_member}") == "0"
            for table in ("test_draft_answers", "test_domain_results", "test_results"):
                assert query(f"SELECT COUNT(*) FROM {table}") == "0", table
            assert query(f"SELECT COUNT(*) FROM history_migrations WHERE migration_uuid='{expired_migration}'") == "0"
            print("STEP4-B3 PASS: formal withdrawal, physical cleanup, ledger completion, and new registration",
                  flush=True)

            worker = ["php", str(Path(__file__).with_name("withdrawal-worker.php"))]
            maintenance_env = dict(env, WITHDRAWAL_MAINTENANCE="isolated", WITHDRAWAL_RECOVERY="isolated",
                                   OPERATION_RECEIPT_PURGE="1")

            def cli(mode, *args, clock=0, check=True, extra_env=None):
                return subprocess.run(worker + [str(clock), mode, *args], env=maintenance_env | (extra_env or {}),
                                      check=check, capture_output=True, text=True, timeout=15)

            def recover(target_gen, *args, clock=0, extra_env=None):
                result = cli("recover", "--target", target_gen, *args, clock=clock, extra_env=extra_env)
                return json.loads(result.stdout) if result.stdout else None

            def stop_worker(args, extra_env):
                running = subprocess.Popen(worker + args, env=maintenance_env | extra_env,
                                           stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
                                           text=True)
                try:
                    assert select.select([running.stdout], [], [], 10)[0], "Worker did not reach its checkpoint"
                    assert running.stdout.readline().strip() == "ready"
                finally:
                    if running.poll() is None:
                        running.kill()
                    _, stderr = running.communicate(timeout=8)
                assert running.returncode == -signal.SIGKILL, stderr

            maintenance_time = now + 31 * 86400
            receipt_uuid = str(uuid4())
            query(f"""INSERT INTO operation_receipts
                (operation_uuid,member_id,operation_type,request_hash,result_reference,expires_at,created,modified)
                VALUES ('{receipt_uuid}',{new_member},'START',UNHEX(REPEAT('11',32)),JSON_OBJECT(),
                FROM_UNIXTIME({maintenance_time - 300}),FROM_UNIXTIME({maintenance_time - 300 - 30 * 86400}),
                FROM_UNIXTIME({maintenance_time - 300 - 30 * 86400}))""")
            receipt = f"SELECT COUNT(*) FROM operation_receipts WHERE operation_uuid='{receipt_uuid}'"
            history = f"SELECT COUNT(*) FROM history_migrations WHERE migration_uuid='{migration}'"
            assert cli("history", clock=int(absolute.timestamp())).stdout.strip() == "Eligible history migrations: 1"
            assert query(history) == "1"
            assert cli("history", "--apply", clock=int(absolute.timestamp()) - 1).stdout.strip().endswith(": 0")
            assert query(history) == "1"
            assert cli("history", "--apply", clock=int(absolute.timestamp())).stdout.strip().endswith(": 1")
            assert query(history) == "0"
            count = cli("receipts", clock=maintenance_time).stdout
            assert count.startswith("Eligible operation receipts: ") and query(receipt) == "1"
            cli("receipts", "--apply", clock=maintenance_time - 1)
            assert query(receipt) == "1"
            stop_worker([str(maintenance_time), "receipts", "--apply"],
                        {"GAP011_DELETE_FAULT": "pause-maintenance"})
            assert query(receipt) == "1", "Maintenance must roll back when the worker is killed"
            cli("receipts", "--apply", clock=maintenance_time)
            assert query(receipt) == "0"
            controls = control_data()  # Maintenance may retire expired control receipts.
            print("STEP4-C maintenance PASS: dry-run, original guest expiry and receipt grace boundaries", flush=True)

            # The expiry worker holds its DB row and generation before a live withdrawal arrives.
            race_receipt = str(uuid4())
            query(f"""INSERT INTO operation_receipts
                (operation_uuid,member_id,operation_type,request_hash,result_reference,expires_at,created,modified)
                VALUES ('{race_receipt}',{new_member},'START',UNHEX(REPEAT('11',32)),JSON_OBJECT(),
                FROM_UNIXTIME({maintenance_time - 300}),FROM_UNIXTIME({maintenance_time - 300 - 30 * 86400}),
                FROM_UNIXTIME({maintenance_time - 300 - 30 * 86400}))""")
            _, race_payload = withdrawal_form(origin, container, anonymous, subject, "changed@example.invalid")
            sync_id = uuid4().hex
            trace = Path(env["MEMBER_LOGIN_SESSION_BASE"], f"render-{sync_id}.entered")
            cookies = "; ".join(f"{c['name']}={c['value']}" for c in anonymous.context.cookies())
            race_request = Request(confirm_path, urlencode(race_payload).encode(), {
                "Content-Type": "application/x-www-form-urlencoded", "Cookie": cookies,
                "X-Admission-Test-Render": sync_id, "X-Admission-Test-Stage": "entry",
            })

            def send_withdrawal():
                with build_opener(PreserveRedirect()).open(race_request, timeout=12) as response:
                    return response.status

            paused = subprocess.Popen(worker + [str(maintenance_time), "receipts", "--apply"],
                                      env=dict(maintenance_env, GAP011_DELETE_FAULT="pause-maintenance"),
                                      stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
            with ThreadPoolExecutor(max_workers=1) as pool:
                try:
                    assert select.select([paused.stdout], [], [], 10)[0]
                    assert paused.stdout.readline().strip() == "ready"
                    pending_withdrawal = pool.submit(send_withdrawal)
                    deadline = monotonic() + 1
                    while not trace.exists():
                        assert not pending_withdrawal.done() and monotonic() < deadline
                        sleep(0.01)
                    assert ledger("inspect", generation=new_generation)["access"] == "absent"
                    assert not pending_withdrawal.done()
                    paused.communicate("release\n", timeout=10)
                    assert paused.returncode == 0
                    assert pending_withdrawal.result(timeout=12) == 200
                    assert ledger("inspect", generation=new_generation)["access"] == "completed"
                finally:
                    if paused.poll() is None:
                        paused.kill()
                        paused.communicate(timeout=5)
            print("STEP4-C maintenance-first PASS: live withdrawal waited through receipt commit", flush=True)

            # Use distinct expired rows of the same member. Live requests retain valid inputs
            # and compete for the same generation lock without changing the authority clock.
            control_gen = query(f"SELECT incarnation_uuid FROM members WHERE id={control}")
            start_headers, error = signed_update(other.context, origin, "/learning-sessions", "POST",
                                                 control_intent, control_actor)
            assert error is None
            def new_migration_request():
                donor = page()
                assert donor.goto(origin + "/questions/practice-example-1").ok
                donor.get_by_role("button", name="ブックマーク登録").click()
                other.context.add_cookies([c for c in donor.context.cookies() if c["name"] == "cw_guest"])
                assert other.goto(origin + "/account/history-migration").ok
                fields = other.locator('form[action="/account/history-migration"]').evaluate(
                    "form => Object.fromEntries(new FormData(form))"
                )
                return "/api/v1/history-migrations", {
                    "consent": True, "snapshot_id": fields["snapshot_id"], "operation_id": fields["operation_id"],
                }, {"X-Actor-Context": fields["operation_context"], "X-CSRF-Token": unquote(fields["_csrfToken"])}

            def test_live_maintenance(mode, maintenance_first):
                marker = uuid4().hex
                prefix = Path(env["MEMBER_LOGIN_SESSION_BASE"], f"render-{marker}")
                ready = prefix.with_suffix(".ready")
                release = prefix.with_suffix(".release")
                extra = {"X-Admission-Test-Render": marker}
                if maintenance_first:
                    ready = prefix.with_suffix(".entered")
                    extra["X-Admission-Test-Stage"] = "entry"
                marker_id = str(uuid4())
                if mode == "history":
                    source_id = str(uuid4())
                    meta = json.dumps({
                        "guest_absolute_expires_at": datetime.fromtimestamp(now - 172800, timezone.utc)
                        .strftime("%Y-%m-%dT%H:%M:%SZ"),
                        "member_incarnation_uuid": control_gen, "counts": {},
                    })
                    query(f"""INSERT INTO history_migrations
                        (migration_uuid,source_snapshot_uuid,member_id,snapshot_hash,source_guest_hash,
                         migrated_counts,completed_at,expires_at,created)
                        VALUES ('{marker_id}','{source_id}',{control},UNHEX(REPEAT('ef',32)),
                        UNHEX(SHA2('{source_id}',256)),'{meta}',FROM_UNIXTIME({now - 691200}),
                        FROM_UNIXTIME({now - 86400}),FROM_UNIXTIME({now - 691200}))""")
                    exists = f"SELECT COUNT(*) FROM history_migrations WHERE migration_uuid='{marker_id}'"
                    path, body, headers = new_migration_request()
                    if not maintenance_first:
                        ready = Path(env["MEMBER_LOGIN_SESSION_BASE"], "history-commit-ready")
                        release = ready.with_name("history-commit-release")
                        extra = {"X-History-Test-Fault": "hold-commit"}
                else:
                    query(f"""INSERT INTO operation_receipts
                        (operation_uuid,member_id,operation_type,request_hash,result_reference,expires_at,created,modified)
                        VALUES ('{marker_id}',{control},'START',UNHEX(REPEAT('11',32)),JSON_OBJECT(),
                        FROM_UNIXTIME({now - 600}),FROM_UNIXTIME({now - 600 - 30 * 86400}),
                        FROM_UNIXTIME({now - 600 - 30 * 86400}))""")
                    exists = f"SELECT COUNT(*) FROM operation_receipts WHERE operation_uuid='{marker_id}'"
                    path, body, headers = "/api/v1/learning-sessions", control_intent, start_headers

                member_cookies = "; ".join(f"{c['name']}={c['value']}" for c in other.context.cookies())
                request = Request(origin + path, json.dumps(body).encode(), headers | extra | {
                    "Cookie": member_cookies, "Content-Type": "application/json",
                })

                def send():
                    with build_opener(PreserveRedirect()).open(request, timeout=12) as response:
                        return response.status

                def wait_for_entry(future):
                    deadline = monotonic() + 2
                    while not ready.exists():
                        assert not future.done() and monotonic() < deadline, mode
                        sleep(0.01)

                args = worker + ["0", mode, "--apply"]
                with ThreadPoolExecutor(max_workers=2) as pool:
                    if maintenance_first:
                        process = subprocess.Popen(args, env=dict(maintenance_env, GAP011_DELETE_FAULT="pause-maintenance"),
                                                   stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
                                                   text=True)
                        try:
                            assert select.select([process.stdout], [], [], 10)[0]
                            assert process.stdout.readline().strip() == "ready"
                            live = pool.submit(send)
                            wait_for_entry(live)
                            assert query(exists) == "1" and not live.done()
                            process.communicate("release\n", timeout=10)
                            assert process.returncode == 0
                            assert live.result(timeout=12) in {200, 201}
                        finally:
                            if process.poll() is None:
                                process.kill()
                                process.communicate(timeout=5)
                    else:
                        live = pool.submit(send)
                        expired = None
                        try:
                            wait_for_entry(live)
                            expired = subprocess.Popen(
                                args, env=dict(maintenance_env, GAP011_DELETE_FAULT="observe-maintenance"),
                                stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True,
                            )
                            assert select.select([expired.stdout], [], [], 10)[0]
                            assert expired.stdout.readline().strip() == "entered"
                            assert query(exists) == "1" and expired.poll() is None
                        finally:
                            release.touch()
                            if expired is not None:
                                output, errors = expired.communicate(timeout=12)
                        assert live.result(timeout=12) in {200, 201}
                        assert expired.returncode == 0 and output.strip().endswith(": 1"), errors
                assert query(exists) == "0"
                print(f"STEP4-C {mode} {'maintenance-first' if maintenance_first else 'request-first'} PASS",
                      flush=True)

            for domain in ("history", "receipts"):
                for maintenance_first in (True, False):
                    test_live_maintenance(domain, maintenance_first)
            controls = control_data()

            fault_cases = [
                ("prepared", 409, "prepared", True), ("pending", 503, "pending", True),
                ("authorized", 202, "authorized", True), ("disconnect", 202, "authorized", True),
                ("lost-commit", 200, "completed", False), ("completed", 200, "completed", False),
                ("receipt-insert", 202, "authorized", True),
                ("receipt-cleanup", 200, "completed", False),
                ("receipt-cleanup-commit", 200, "completed", False),
                ("session-unlink", 202, "authorized", False), ("session-lock", 202, "authorized", False),
                ("witness-missing", 503, "absent", True), ("root-tampered", 503, "absent", True),
                ("double-submit", 200, "completed", False), ("different-operation", 200, "completed", False),
                *((fault, 202, "authorized", True) for fault in
                  ("after-proof", "after-oauth", "before-completion", "after-completion")),
            ]
            actors = json.loads(subprocess.check_output([
                "php", str(Path(__file__).with_name("member-fixtures.php")), "admission-matrix",
                str(len(fault_cases)),
            ], text=True, timeout=35))
            for (fault, expected_status, expected_state, remains), profile in zip(fault_cases, actors, strict=True):
                email = profile["email"]
                target, target_gen = query(
                    f"SELECT id, incarnation_uuid FROM members WHERE email='{email}'"
                ).split("\t")
                client = page(profile["cookie"])
                assert client.goto(origin + "/account/settings").ok
                session_fields = client.locator('form[action="/account/logout"]').evaluate(
                    "form => Object.fromEntries(new FormData(form))"
                )
                start_oauth(client, session_fields, identity=email)
                pending_file = login_file(client)
                _, payload = withdrawal_form(origin, container, client, email, email)
                op = payload["withdrawal_operation"]
                if fault == "prepared":
                    proof_data = json.loads(Path(env["WITHDRAWAL_TEST_STATE"], "records").read_bytes())["records"]
                    record = next(row for row in proof_data.values() if row.get("operation") == op)
                    expired = client.request.post(confirm_path, form=payload, headers={
                        "X-History-Test-Fault": "operation-deadline", "X-History-Test-Time": str(record["expires"]),
                    })
                    assert expired.status == 403
                    assert ledger("inspect", generation=target_gen)["access"] == "absent"

                if fault == "authorized":
                    blocked_receipt = str(uuid4())
                    query(f"""INSERT INTO operation_receipts
                        (operation_uuid,member_id,operation_type,request_hash,result_reference,expires_at,created,modified)
                        VALUES ('{blocked_receipt}',{target},'START',UNHEX(REPEAT('11',32)),JSON_OBJECT(),
                        FROM_UNIXTIME({now - 600}),FROM_UNIXTIME({now - 600 - 30 * 86400}),
                        FROM_UNIXTIME({now - 600 - 30 * 86400}))""")
                before_fault = query(checksums)
                before_flow = ledger("flow")["generation"]
                held = None
                witness = Path(env["WITHDRAWAL_ADMISSION_WITNESS"], "latest")
                parked = witness.with_name("parked")
                root_object = Path(env["WITHDRAWAL_ADMISSION_OBJECTS"], json.loads(witness.read_bytes())[3])
                root_bytes = None
                try:
                    if fault == "session-lock":
                        held = subprocess.Popen(["php", "-r", """
                            $h = fopen($argv[1], 'rb'); flock($h, LOCK_SH); echo "ready\n"; fgets(STDIN);
                        """, str(login_dir)], stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True)
                        assert held.stdout.readline().strip() == "ready"
                    if fault == "witness-missing":
                        witness.rename(parked)
                    if fault == "root-tampered":
                        root_bytes = root_object.read_bytes()
                        root_object.write_bytes(b"invalid")
                    if fault in {"witness-missing", "root-tampered"}:
                        for mode in ("history", "receipts", "recover"):
                            assert cli(mode, "--apply", check=False).returncode != 0, mode
                    if fault in {"double-submit", "different-operation"}:
                        alternate, alternate_payload = client, payload
                        if fault == "different-operation":
                            alternate = page()
                            assert alternate.goto(origin + "/account/login").ok
                            login_fields = alternate.locator('form[action="/account/login/start"]').evaluate(
                                "form => Object.fromEntries(new FormData(form))"
                            )
                            callback = start_oauth(alternate, login_fields, identity=email)
                            assert alternate.request.get(callback, max_redirects=0).status == 303
                            assert alternate.goto(origin + "/account/settings").ok
                            _, alternate_payload = withdrawal_form(origin, container, alternate, email, email)
                            assert alternate_payload["withdrawal_operation"] != op

                        def request_data(browser_page, fields):
                            cookies = "; ".join(f"{c['name']}={c['value']}" for c in browser_page.context.cookies())
                            return Request(confirm_path, urlencode(fields).encode(), {
                                "Content-Type": "application/x-www-form-urlencoded", "Cookie": cookies,
                            })

                        barrier = Barrier(2)

                        def send(request):
                            barrier.wait(timeout=5)
                            try:
                                with build_opener(PreserveRedirect()).open(request, timeout=12) as response:
                                    return response.status
                            except HTTPError as error:
                                return error.code

                        requests = (request_data(client, payload), request_data(alternate, alternate_payload))
                        with ThreadPoolExecutor(max_workers=2) as pool:
                            statuses = list(pool.map(send, requests))
                        assert statuses.count(200) == 1 and any(code in {401, 403} for code in statuses), statuses
                        if statuses[1] == 200:
                            op = alternate_payload["withdrawal_operation"]
                        if alternate is not client:
                            alternate.context.close()
                        status = 200
                    else:
                        response = client.request.post(
                            confirm_path, form=payload, headers={"X-Withdrawal-Test-Fault": "authorized" if fault in {
                                "after-proof", "after-oauth", "before-completion", "after-completion",
                            } else fault}, max_redirects=0,
                        )
                        status = response.status
                        if status == 202:
                            assert "退会が確定しました" in response.text() and "退会が完了しました" not in response.text()
                            assert not any(c["name"] == "cw_member" for c in client.context.cookies())
                finally:
                    if held is not None:
                        held.communicate("release\n", timeout=5)
                    if parked.exists():
                        parked.rename(witness)
                    if root_bytes is not None:
                        root_object.write_bytes(root_bytes)
                assert status == expected_status, (fault, status, expected_status)
                state = ledger("inspect", generation=target_gen)
                assert state["access"] == expected_state, (fault, state)
                assert (query(f"SELECT COUNT(*) FROM members WHERE id={target}") == "1") == remains
                if remains:
                    assert query(checksums) == before_fault, fault
                if expected_state != "absent":
                    assert state["record"][0] == op
                if expected_state in {"pending", "authorized", "completed"}:
                    stale_device = page(profile["cookie"])
                    assert stale_device.request.get(origin + "/account/settings").status in {401, 403}
                    assert stale_device.request.post(confirm_path, form=payload).status in {400, 401, 403}
                    stale_device.context.close()
                assert ledger("flow")["generation"] == before_flow + (
                    1 if expected_state in {"authorized", "completed"} else 0
                )
                if fault in {"session-unlink", "session-lock"}:
                    assert pending_file.is_file()
                    assert ledger("complete", generation=target_gen, operation=op) == "rejected"
                    assert ledger("inspect", generation=target_gen)["access"] == "authorized"
                if fault == "prepared":
                    assert recover(target_gen, "--apply")["state"] == "PREPARED"
                    assert query(checksums) == before_fault
                if fault == "pending":
                    assert recover(target_gen, "--apply")["action"] == "pending-held"
                    assert ledger("inspect", generation=target_gen)["access"] == "pending"
                    assert recover(target_gen, "--apply", clock=now + 600)["action"] == "fenced"
                    assert ledger("inspect", generation=target_gen)["access"] == "absent"
                if fault == "authorized":
                    cli("receipts", "--apply")
                    assert query(f"SELECT COUNT(*) FROM operation_receipts "
                                 f"WHERE operation_uuid='{blocked_receipt}'") == "1"
                    assert recover(target_gen)["action"] == "retry-available"
                    inspection_env = dict(maintenance_env)
                    for variable in ("WITHDRAWAL_FINALIZATION", "WITHDRAWAL_RECOVERY", "WITHDRAWAL_TEST_STATE"):
                        inspection_env.pop(variable, None)
                    inspection = ["php", "bin/cake.php", "recover_withdrawals", "--target", target_gen]
                    result = subprocess.run(inspection, env=inspection_env, check=True, capture_output=True, text=True)
                    assert json.loads(result.stdout)["state"] == "AUTHORIZED"
                    assert subprocess.run(inspection + ["--apply"], env=inspection_env,
                                          capture_output=True).returncode != 0
                    assert query(checksums) == before_fault
                    stop_worker(["0", "recover", "--target", target_gen, "--apply"],
                                {"GAP011_DELETE_FAULT": "pause-delete"})
                    assert query(checksums) == before_fault
                    with ThreadPoolExecutor(max_workers=2) as pool:
                        retries = list(pool.map(lambda _: recover(target_gen, "--apply"), range(2)))
                    assert any(row["action"] == "completed" for row in retries), retries
                    assert ledger("inspect", generation=target_gen)["access"] == "completed"
                    assert ledger("flow")["generation"] == before_flow + 1
                    returning = page()
                    assert returning.goto(origin + "/account/login").ok
                    login_fields = returning.locator('form[action="/account/login/start"]').evaluate(
                        "form => Object.fromEntries(new FormData(form))"
                    )
                    assert returning.request.get(start_oauth(returning, login_fields, identity=email),
                                                    max_redirects=0).status == 303
                    assert returning.goto(origin + "/account/login").ok
                    returning.get_by_role("button", name="同意して続ける").click()
                    assert returning.goto(origin + "/account/settings").ok
                    new_id, registered_gen = query(
                        f"SELECT id, incarnation_uuid FROM members WHERE email='{email}'"
                    ).split("\t")
                    assert registered_gen != target_gen
                    assert query(f"SELECT COUNT(*) FROM learning_sessions WHERE member_id={new_id}") == "0"
                    assert recover(target_gen, "--apply")["state"] == "COMPLETED"
                    assert query(f"SELECT COUNT(*) FROM members WHERE id={new_id}") == "1"
                    returning.context.close()
                    print("STEP4-C rollback/retry PASS: SIGKILL and two independent workers", flush=True)
                if fault == "disconnect":
                    stop_worker(["0", "recover", "--target", target_gen, "--apply"],
                                {"GAP011_DELETE_FAULT": "pause-commit"})
                    assert query(f"SELECT COUNT(*) FROM members WHERE id={target}") == "0"
                    receipt_condition = f"WHERE incarnation_uuid='{target_gen}'"
                    verified_at, mac = query(f"SELECT verified_at, HEX(verification_mac) "
                                             f"FROM withdrawal_deletion_receipts {receipt_condition}").split("\t")
                    assert cli("history", "--apply", check=False).returncode != 0
                    assert recover(target_gen, "--cleanup-receipts", "--apply")["action"] == "receipt-held"
                    query(f"DELETE FROM withdrawal_deletion_receipts {receipt_condition}")
                    assert recover(target_gen, "--apply")["state"] == "AUTHORIZED"
                    assert query(f"SELECT COUNT(*) FROM withdrawal_deletion_receipts {receipt_condition}") == "0"
                    query(f"""INSERT INTO withdrawal_deletion_receipts VALUES
                        ('{op}', '{target_gen}', '{verified_at}', 1, UNHEX('{mac}'))""")
                    for update, restore in (
                        ("verification_mac=UNHEX(REPEAT('00',32))", f"verification_mac=UNHEX('{mac}')"),
                        (f"operation_uuid='{uuid4()}'", f"operation_uuid='{op}'"),
                    ):
                        query(f"UPDATE withdrawal_deletion_receipts SET {update} {receipt_condition}")
                        assert recover(target_gen, "--apply")["state"] == "AUTHORIZED"
                        query(f"UPDATE withdrawal_deletion_receipts SET {restore} {receipt_condition}")
                    unrelated = uuid4()
                    query(f"UPDATE withdrawal_deletion_receipts SET incarnation_uuid='{unrelated}' {receipt_condition}")
                    assert recover(target_gen, "--apply")["state"] == "AUTHORIZED"
                    query(f"UPDATE withdrawal_deletion_receipts SET incarnation_uuid='{target_gen}' "
                          f"WHERE operation_uuid='{op}'")
                    for config in (
                        {"WITHDRAWAL_RECEIPT_KEY": ""},
                        {"WITHDRAWAL_RECEIPT_KEY": "b4" * 32},
                        {"WITHDRAWAL_RECEIPT_BOUNDARY": "e3" * 16},
                        {"WITHDRAWAL_RECEIPT_ENVIRONMENT": "another-fixture"},
                    ):
                        assert recover(target_gen, "--apply", extra_env=config)["state"] == "AUTHORIZED"
                    result = recover(target_gen, "--apply", extra_env={
                        "WITHDRAWAL_RECEIPT_KEY": "b4" * 32,
                        "WITHDRAWAL_RECEIPT_PREVIOUS_KEY": env["WITHDRAWAL_RECEIPT_KEY"],
                    })
                    assert result["action"] == "completed" and result["state"] == "COMPLETED", result
                    assert query(f"SELECT COUNT(*) FROM withdrawal_deletion_receipts "
                                 f"WHERE incarnation_uuid='{target_gen}'") == "0"
                    print("WDR-02 commit restart PASS: authenticated TB47 recovery", flush=True)
                if fault in {"after-proof", "after-oauth", "before-completion", "after-completion"}:
                    stop_worker(["0", "recover", "--target", target_gen, "--apply"],
                                {"GAP011_RESTART_FAULT": fault})
                    assert query(f"SELECT COUNT(*) FROM members WHERE id={target}") == "0"
                    result = recover(target_gen, "--apply")
                    assert result["state"] == "COMPLETED", result
                    if fault == "after-completion":
                        assert query(f"SELECT COUNT(*) FROM withdrawal_deletion_receipts "
                                     f"WHERE incarnation_uuid='{target_gen}'") == "1"
                        assert recover(target_gen, "--cleanup-receipts")["action"] == "inspect-completed-receipt"
                        assert recover(target_gen, "--cleanup-receipts", "--apply")["action"] == "receipt-absent"
                    else:
                        assert result["action"] == "completed", result
                    assert query(f"SELECT COUNT(*) FROM withdrawal_deletion_receipts "
                                 f"WHERE incarnation_uuid='{target_gen}'") == "0"
                    assert ledger("flow")["generation"] == before_flow + 1
                    print(f"STEP4-C SIGKILL {fault} PASS: {result['state']}", flush=True)
                if fault in {"receipt-insert", "receipt-cleanup", "receipt-cleanup-commit"}:
                    receipt_count = f"SELECT COUNT(*) FROM withdrawal_deletion_receipts WHERE incarnation_uuid='{target_gen}'"
                    assert query(receipt_count) == ("1" if fault == "receipt-cleanup" else "0")
                    if fault == "receipt-cleanup":
                        with ThreadPoolExecutor(max_workers=2) as pool:
                            cleaned = list(pool.map(lambda _: recover(target_gen, "--cleanup-receipts", "--apply"),
                                                    range(2)))
                        assert all(row is None or row["action"] == "receipt-absent" for row in cleaned), cleaned
                        assert any(row is not None for row in cleaned), cleaned
                        assert query(receipt_count) == "0"
                    if fault == "receipt-insert":
                        assert recover(target_gen, "--apply")["state"] == "COMPLETED"
                if fault == "session-lock":
                    assert recover(target_gen, "--cleanup-receipts", "--apply")["action"] == "receipt-held"
                    assert query(f"SELECT COUNT(*) FROM withdrawal_deletion_receipts "
                                 f"WHERE incarnation_uuid='{target_gen}'") == "1"
                client.context.close()
                print(f"STEP4-B3 {fault} PASS: {status}, {expected_state}", flush=True)
            assert query(shared) == shared_before and control_data() == controls
            assert sha256(source_file.read_bytes()).hexdigest() == guest_digest

            return

        def exchange_request(callback, cookies):
            try:
                with urlopen(Request(callback, headers={"Cookie": cookies}), timeout=28) as response:
                    return response.status
            except RemoteDisconnected:
                return "disconnected"

        def waiting_exchange(pool):
            client = page()
            assert client.goto(origin + "/account/login").ok
            fields = client.locator('form[action="/account/login/start"]').evaluate(
                "form => Object.fromEntries(new FormData(form))"
            )
            key = uuid4().hex
            barrier = Path(env["MEMBER_LOGIN_SESSION_BASE"], f"exchange-{key}")
            callback = start_oauth(client, fields, key)
            cookies = "; ".join(f"{item['name']}={item['value']}" for item in client.context.cookies())
            future = pool.submit(exchange_request, callback, cookies)
            ready = barrier.with_suffix(".ready")
            deadline = monotonic() + 5
            while not ready.exists() or not ready.read_text().isdigit():
                assert not future.done() and monotonic() < deadline
                sleep(0.01)
            return client, barrier, int(ready.read_text()), future

        query(f"UPDATE notification_outbox o JOIN question_reports r ON r.id=JSON_EXTRACT(o.payload,'$.report_id') "
              f"SET next_retry_at=UTC_TIMESTAMP(6)+INTERVAL 1 DAY WHERE r.member_id={control}")
        baseline = query(checksums)
        shared_before = query(shared)
        controls = control_data()
        root = ledger("inspect")["root"]
        assert ledger("prepare", root=root) is True
        assert remove() == "denied"
        assert ledger("pending", root=ledger("inspect")["root"]) is True
        assert remove() == "denied"
        with ThreadPoolExecutor(max_workers=2) as pool:
            resumed, resume_barrier, resume_pid, resume = waiting_exchange(pool)
            terminated, kill_barrier, pid, killed = waiting_exchange(pool)
            try:
                # The PHP server coordinator can also handle requests. Kill a
                # child so the independent callback can still resume.
                if os.getpgid(pid) == pid:
                    resumed, terminated = terminated, resumed
                    resume_barrier, kill_barrier = kill_barrier, resume_barrier
                    resume_pid, pid = pid, resume_pid
                    resume, killed = killed, resume
                assert pid != resume_pid and os.getpgid(pid) != pid
                pending = ledger("inspect")
                assert ledger("authorize", root=pending["root"], version=pending["pending"]) is True
                subprocess.run(["php", "bin/cake.php", "report_notifications"], capture_output=True, check=True)
                assert remove(str(uuid4())) == "denied"
                witness = Path(env["WITHDRAWAL_ADMISSION_WITNESS"], "latest")
                parked = witness.with_name("test-parked")
                witness.rename(parked)
                try:
                    assert remove() == "unavailable"
                finally:
                    parked.rename(witness)
                assert query(checksums) == baseline
                assert owner.request.get(origin + "/account/settings").status == 403
                assert device.request.get(origin + "/mypage").status == 403

                query(f"UPDATE history_migrations SET migrated_counts=JSON_OBJECT() WHERE migration_uuid='{migration}'")
                assert remove()["database"] == "incomplete"
                assert query(f"SELECT COUNT(*) FROM answers WHERE member_id={member}") == "1"
                query(f"UPDATE history_migrations SET migrated_counts='{metadata}' WHERE migration_uuid='{migration}'")
                assert query(checksums) == baseline
                assert remove(fault="disconnect")["database"] in ("incomplete", "unknown")
                assert query(checksums) == baseline
                assert ledger("inspect")["access"] == "authorized"

                completed = remove(fault="lost-commit")
                assert completed == {"database": "verified", "withdrawalProofs": "verified",
                                     "oauth": "pending", "complete": False}, completed
                assert bound_file.exists() and consent_file.exists()
                assert not resume.done() and not killed.done()
                os.kill(pid, signal.SIGKILL)
                assert killed.result(timeout=8) == "disconnected"
                resume_barrier.with_suffix(".release").touch()
                resumed_status = resume.result(timeout=8)
                assert resumed_status == 200, resumed_status
            finally:
                resume_barrier.with_suffix(".release").touch()
                kill_barrier.with_suffix(".release").touch()

        for client in (resumed, terminated):
            assert client.goto(origin + "/account/login").ok
            assert client.locator('form[action="/account/login/consent"]').count() == 0
            assert not any(cookie["name"] == "cw_member" for cookie in client.context.cookies())

        completed = remove()
        assert completed == {"database": "verified", "withdrawalProofs": "verified",
                             "oauth": "erased", "complete": False}, completed
        assert not bound_file.exists() and not consent_file.exists()
        assert anonymous_file.exists() and sha256(unaffected_file.read_bytes()).hexdigest() == unaffected_digest
        assert remove() == completed | {"oauth": "absent"}
        assert ledger("inspect")["access"] == "authorized"
        # The browser-bound, pre-deletion OAuth request must not reach consent after deletion.
        rejected = bound.request.get(bound_callback, max_redirects=0)
        assert rejected.status == 303 and rejected.headers["location"] == "/account/login"
        assert bound.goto(origin + "/account/login").ok
        assert bound.locator('form[action="/account/login/consent"]').count() == 0
        assert not bound_file.exists()
        # With no cookie the old subject is indistinguishable from a new applicant after physical deletion.
        rejected = anonymous.request.get(anonymous_callback, max_redirects=0)
        assert rejected.status == 303 and rejected.headers["location"] == "/account/login"
        assert anonymous.goto(origin + "/account/login").ok
        assert anonymous.get_by_text("Googleログインを最初からやり直してください。").is_visible()
        assert anonymous.locator('form[action="/account/login/consent"]').count() == 0
        assert not any(cookie["name"] == "cw_member" for cookie in anonymous.context.cookies())

        fresh_fields = anonymous.locator('form[action="/account/login/start"]').evaluate(
            "form => Object.fromEntries(new FormData(form))"
        )
        fresh_callback = start_oauth(anonymous, fresh_fields)
        assert anonymous.request.get(fresh_callback, max_redirects=0).status == 503
        stale_consent = signin.request.post(origin + "/account/login/consent", data=consent,
                                            headers={"Content-Type": "application/x-www-form-urlencoded"},
                                            max_redirects=0)
        assert stale_consent.status == 409, stale_consent.status
        assert not any(cookie["name"] == "cw_member" for cookie in signin.context.cookies())
        assert query(f"SELECT COUNT(*) FROM members WHERE id={member}") == "0"
        for table in ("answers", "bookmarks", "learning_preferences", "learning_sessions",
                      "operation_receipts", "member_consents", "member_sessions"):
            assert query(f"SELECT COUNT(*) FROM {table} WHERE member_id={member}") == "0", table
        for table in ("test_draft_answers", "test_domain_results", "test_results"):
            assert query(f"SELECT COUNT(*) FROM {table}") == "0", table
        assert query("SELECT COUNT(*) FROM learning_session_items") == "1"
        minimized = query(f"SELECT member_id,migrated_counts,expires_at,HEX(source_guest_hash),HEX(snapshot_hash) "
                          f"FROM history_migrations WHERE migration_uuid='{migration}'").split("\t")
        assert minimized == ["NULL", "{}", expiry, source_hash.upper(), "00" * 32], minimized
        assert query(f"SELECT COUNT(*) FROM history_migrations WHERE migration_uuid='{expired_migration}'") == "0"
        remaining = json.loads(Path(proof, "records").read_text())["records"]
        assert list(remaining) == ["unrelated"]
        assert owner.request.get(origin + "/account/settings").status == 401
        assert device.request.get(origin + "/mypage").status == 401
        old_cookie = {"name": "cw_member", "value": tokens["owner"], "url": origin}
        owner.context.add_cookies([old_cookie])
        assert api_request(owner.context, origin, f"/history-migrations/{migration}", actor=actor).status == 401
        owner.context.add_cookies([old_cookie])
        assert api_request(owner.context, origin, "/learning-sessions", "POST", intent, actor).status == 401
        assert other.request.get(origin + "/account/settings").status == 200
        assert query(shared) == shared_before
        assert query(fixture_vars + (scripts / "operations-verified.sql").read_text()) == "1"
        assert query(f"SELECT COUNT(*) FROM admin_audit_logs WHERE admin_id={member} AND action='member-suspend' "
                     "AND target_type='member' AND target_id IS NULL AND details IS NULL") == "1"
        assert query("SELECT JSON_EXTRACT(result_reference,'$.target') FROM operation_receipts "
                     "WHERE operation_type='MEMBER_MANAGEMENT'") == control
        assert control_data() == controls
        assert guest.context.cookies() == independent_guest
        other.context.add_cookies([cookie for cookie in independent_guest if cookie["name"] == "cw_guest"])
        assert other.goto(origin + "/practice/setup?certification_code=sample-ai&exam_version_code=2026").ok
        other_actor = other.locator("input[name=actor]").input_value()
        preview = api_request(other.context, origin, "/history-migrations/preview", actor=other_actor)
        assert preview.ok and preview.json()["data"]["eligible"] is False
        assert api_request(other.context, origin, f"/history-migrations/{migration}", actor=other_actor).status == 404
        assert source_file.exists() and sha256(source_file.read_bytes()).hexdigest() == guest_digest

        replacement = str(uuid4())
        query(f"INSERT INTO members (id,incarnation_uuid,google_sub,email,status,created,modified) "
              f"VALUES ({member},'{replacement}','synthetic-new-generation','new@example.invalid','ACTIVE',"
              f"UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))")
        assert remove() == completed | {"oauth": "absent"}
        assert query(f"SELECT incarnation_uuid FROM members WHERE id={member}") == replacement
        proof_latest = Path(proof_witness, "latest")
        proof_latest.unlink()
        assert remove() == completed | {"withdrawalProofs": "unknown", "oauth": "absent"}
        assert not proof_latest.exists()
        # Exercise native serialization and an exact OAuth expiry without waiting five minutes.
        session_fixture = login_dir / "sess_expiry-fixture"
        php = 'require "vendor/autoload.php"; require "config/bootstrap.php";'
        subprocess.run(["php", "-r", php + """
            file_put_contents($argv[1], serialize([
                'Config' => ['time' => 1000],
                'transaction' => ['startedAt' => 1000, 'browserGeneration' => null],
            ]));
        """, str(session_fixture)], check=True)
        def purge_at(now):
            return subprocess.check_output(["php", "-r", php + """
                echo App\\Service\\Account\\LoginSessionFiles::purge((int)$argv[1]);
            """, str(now)], text=True)
        # Run in its own directory so the synthetic clock cannot affect live browser fixtures.
        with TemporaryDirectory() as expiry_dir:
            Path(expiry_dir, "member-login").mkdir(mode=0o700)
            expiry_file = Path(expiry_dir, "member-login", session_fixture.name)
            session_fixture.rename(expiry_file)
            previous = os.environ["MEMBER_LOGIN_SESSION_BASE"]
            os.environ["MEMBER_LOGIN_SESSION_BASE"] = expiry_dir
            try:
                assert purge_at(1299) == "absent" and expiry_file.is_file()
                worker = subprocess.Popen(["php", "-r", """
                    $h = fopen($argv[1], 'rb'); flock($h, LOCK_SH); echo "ready\n"; fgets(STDIN);
                """, str(expiry_file.parent)], stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True)
                try:
                    assert worker.stdout.readline().strip() == "ready"
                    assert purge_at(1300) == "pending" and expiry_file.is_file()
                finally:
                    worker.kill()
                    worker.communicate(timeout=5)
                failed = subprocess.run(["php", "-r", """
                    namespace App\\Service\\Account {
                        function unlink(string $path): bool { return false; }
                    }
                    namespace {
                        require 'vendor/autoload.php';
                        require 'config/bootstrap.php';
                        echo App\\Service\\Account\\LoginSessionFiles::purge(1300);
                    }
                """], check=True, text=True, capture_output=True)
                assert failed.stdout == "failed" and failed.stderr == "" and expiry_file.is_file()
                assert purge_at(1300) == "erased" and not expiry_file.exists()
                assert purge_at(1300) == "absent"
                expiry_file.write_bytes(b"private-fixture-invalid")
                assert purge_at(1300) == "unknown" and expiry_file.is_file()
            finally:
                os.environ["MEMBER_LOGIN_SESSION_BASE"] = previous

        cleanup = subprocess.run(["php", "bin/cake.php", "purge_login_sessions"],
                                 text=True, capture_output=True, check=True, env=env)
        assert "Login session purge:" in cleanup.stdout
        # The isolated COMPLETED fixture only opens the registration fence for this test.
        complete_fixture(env, ledger("inspect"), generation)
        assert ledger("inspect")["access"] == "completed"
        new_callback = start_oauth(anonymous, fresh_fields)
        assert anonymous.request.get(new_callback, max_redirects=0).status == 303
        assert anonymous.goto(origin + "/account/login").ok
        anonymous.get_by_role("button", name="同意して続ける").click()
        assert anonymous.goto(origin + "/account/settings").ok
        new_member, new_generation = query(
            "SELECT id, incarnation_uuid FROM members WHERE email='changed@example.invalid'"
        ).split("\t")
        assert new_member != member and new_generation != generation
        assert query(f"SELECT COUNT(*) FROM learning_sessions WHERE member_id={new_member}") == "0"
        assert query(f"SELECT COUNT(*) FROM member_consents WHERE member_id={new_member}") == "2"

        browser.close()
    print("STEP4-B PASS: authorized deletion, TB26, FK, lost commit, old sessions, OAuth flow restart, reused ID")


if __name__ == "__main__":
    run(*sys.argv[1:])
