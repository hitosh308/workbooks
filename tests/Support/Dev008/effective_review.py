"""Acceptance checks for the GAP-020 projection and the review entry points."""
from concurrent.futures import ThreadPoolExecutor
import json
import os
from pathlib import Path
import subprocess
import sys
from time import monotonic, sleep
from urllib.error import HTTPError
from urllib.parse import unquote, urlencode
from urllib.request import Request, urlopen

from playwright.sync_api import expect, sync_playwright
import yaml

from browser import api_request, fictional_metadata, mysql, signed_update, sql, uuid4
from rev02 import validator

CODES = {"certification_code": "sample-ai", "exam_version_code": "2026"}
PARAMETERS = "?" + urlencode(CODES)
SINGLE = "practice-example-1"
UNANSWERED = "REVIEW_UNANSWERED"
INCORRECT = "REVIEW_INCORRECT"


def run(origin, container, executable, fixture):
    tokens = json.loads(Path(fixture).read_text())
    spec = yaml.safe_load((Path(__file__).resolve().parents[3] / "docs/openapi.yaml").read_text())
    sandbox = Path(os.environ["DEV004_MYSQL_SOCKET"]).parents[1]

    def query(statement):
        return sql(container, statement).strip()

    query(f"""
        UPDATE questions SET status='SUSPENDED'
        WHERE certification_id=(SELECT id FROM certifications WHERE code='sample-ai') AND code<>'{SINGLE}';
    """)
    ids = query(f"""
        SELECT q.id, v.id, i.id, i.exam_version_id FROM questions q
        JOIN question_versions v ON v.question_id=q.id
        JOIN exam_questions i ON i.question_version_id=v.id
        JOIN exam_versions e ON e.id=i.exam_version_id
        WHERE q.code='{SINGLE}' AND e.code='2026'
    """)
    question, version, inclusion, exam = map(int, ids.split())
    query(f'''
        INSERT IGNORE INTO exam_question_domains (exam_question_id, exam_domain_id)
        SELECT {inclusion}, id FROM exam_domains WHERE exam_version_id={exam} AND code='basics'
    ''')
    assert int(query(f"SELECT COUNT(*) FROM exam_question_domains WHERE exam_question_id={inclusion}")) > 1
    correct, wrong = query(f"""
        SELECT id FROM question_choices WHERE question_version_id={version} ORDER BY is_correct DESC
    """).splitlines()

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=executable, args=["--no-sandbox"])

        def learner(token=None):
            context = browser.new_context(viewport={"width": 390, "height": 844})
            if token:
                context.add_cookies([{"name": "cw_member", "value": token, "url": origin}])
            page = context.new_page()
            assert page.goto(origin + "/practice/setup" + PARAMETERS).ok
            return page, page.locator('input[name=actor]').input_value()

        def request(learner, path, method="GET", data=None, status=200):
            page, actor = learner
            response = api_request(page.context, origin, path, method, data, actor)
            assert response.status == status, (path, response.status, response.text())
            return response

        def summary(learner, incorrect, unanswered, bookmarked=0, parameters=PARAMETERS):
            response = request(learner, "/review/summary" + parameters)
            assert response.headers["cache-control"] == "private, no-store"
            value = response.json()
            validator(spec, "/api/v1/review/summary", "get", 200).validate(value)
            assert value["data"] == {"incorrect": incorrect, "unanswered": unanswered, "bookmarked": bookmarked}

        def start_payload(mode):
            return CODES | {"mode": mode, "question_count": 10 if mode == "MOCK_TEST" else 5,
                            "operation_id": uuid4()}

        def offer(learner, payload, count):
            response = request(learner, "/learning-sessions", "POST", payload, 409).json()
            assert response["error"]["details"]["available_count"] == count, response

        def start(learner, mode, count=1):
            payload = start_payload(mode)
            offer(learner, payload, count)
            payload["accept_adjusted_count"] = True
            session = request(learner, "/learning-sessions", "POST", payload).json()["data"]
            assert session["mode"] == mode and session["question_count"] == count
            replay = request(learner, "/learning-sessions", "POST", payload).json()["data"]
            assert replay["session_id"] == session["session_id"]
            return session

        def route(session):
            return "/learning-sessions/" + session["session_id"]

        def answer_payload(session, choice):
            return {"answer_id": uuid4(), "revision": session["revision"], "position": 1,
                    "selected_choice_ids": [choice], "confidence": None}

        def answer(learner, session, choice):
            response = request(learner, route(session) + "/answers", "POST", answer_payload(session, choice)).json()
            assert response["data"]["explanation"]["is_correct"] == (choice == correct)

        def db_snapshot():
            return query("""
                SELECT id, status, revision, modified FROM learning_sessions ORDER BY id;
                SELECT id, invalidated_at, created FROM answers ORDER BY id;
                SELECT * FROM bookmarks ORDER BY member_id, question_id;
                SELECT * FROM learning_preferences ORDER BY member_id, exam_version_id;
                SELECT member_id, operation_uuid, operation_type, result_reference
                    FROM operation_receipts ORDER BY member_id, operation_uuid;
            """)

        guest, owner, device, other = [learner(token) for token in
                                       (None, tokens["owner"], tokens["device"], tokens["other"])]
        guest_files = Path("tmp/sessions/guest-practice")
        existing = set(guest_files.glob("sess_*"))
        baseline = db_snapshot()
        for participant in (guest, owner, other):
            summary(participant, 0, 1)
        assert set(guest_files.glob("sess_*")) == existing and db_snapshot() == baseline
        request((guest[0], other[1]), "/review/summary" + PARAMETERS, status=403)
        request(owner, "/review/summary?certification_code=sample-ai", status=400)
        request(owner, "/review/summary" + PARAMETERS.replace("2026", "not-found"), status=404)
        offer(guest, start_payload(INCORRECT), 0)

        page = guest[0]
        assert page.goto(origin + "/review" + PARAMETERS).ok
        expect(page.get_by_role("link", name="不正解問題の復習の設定へ")).to_have_count(0)
        link = page.get_by_role("link", name="未回答問題の演習の設定へ")
        link.focus()
        page.keyboard.press("Enter")
        expect(page.locator('select[name="question_count"]')).to_have_value("10")
        expect(page.locator('select[name="question_count"] option')).to_have_count(4)
        assert page.evaluate("document.documentElement.scrollWidth === innerWidth")
        page.get_by_role("button", name="演習を開始").click()
        expect(page.get_by_role("heading", name="出題数の確認")).to_be_visible()
        page.get_by_role("button", name="1問で開始").click()
        guest_id = page.url.rsplit("/", 1)[-1]
        guest_session = request(guest, "/learning-sessions/" + guest_id).json()["data"]
        item = request(guest, route(guest_session) + "/items/1").json()["data"]
        assert item["item"]["question_code"] == SINGLE and item["explanation"] is None
        request(learner(), route(guest_session), status=404)
        answer(guest, guest_session, wrong)
        summary(guest, 1, 0)
        summary(other, 0, 1)

        ordinary = start(owner, "PRACTICE")
        answer(owner, ordinary, wrong)
        summary(device, 1, 0)
        request(other, route(ordinary), status=404)

        fixed = start(owner, INCORRECT)
        before = request(owner, route(fixed) + "/items/1").json()["data"]
        uuid_path = "$.slot_uuids.\"1\""
        fixed_uuid = query(f"SELECT JSON_UNQUOTE(JSON_EXTRACT(settings, '{uuid_path}')) FROM learning_sessions "
                           f"WHERE id='{fixed['session_id']}'")
        assert len(fixed_uuid) == 36
        answer(device, start(device, "PRACTICE"), correct)
        summary(owner, 0, 0)
        offer(device, start_payload(INCORRECT), 0)
        assert request(owner, route(fixed) + "/items/1").json()["data"] == before
        paused = request(owner, route(fixed) + "/pause", "POST", {
            "operation_id": uuid4(), "revision": fixed["revision"],
        }).json()["data"]
        resumed = request(owner, route(fixed) + "/resume", "POST", {
            "operation_id": uuid4(), "revision": paused["revision"],
        }).json()["data"]
        answer(owner, resumed, wrong)
        result = request(owner, route(fixed) + "/result").json()["data"]
        assert result["correct_count"] == 0 and result["incorrect_count"] == 1
        summary(owner, 1, 0)
        summary(guest, 1, 0)
        request(owner, "/bookmarks/" + SINGLE, "PUT", {"operation_id": uuid4()})
        summary(owner, 1, 0, 1)
        baseline = db_snapshot()
        query(f"UPDATE exam_questions SET status='SUSPENDED' WHERE id={inclusion}")
        summary(owner, 0, 0)
        query(f"UPDATE exam_questions SET status='ACTIVE' WHERE id={inclusion}")
        summary(owner, 1, 0, 1)
        assert db_snapshot() == baseline

        query(f"UPDATE answers SET invalidated_at=UTC_TIMESTAMP(6) WHERE learning_session_id='{fixed['session_id']}'")
        summary(owner, 0, 0, 1)
        query(f"UPDATE answers SET invalidated_at=UTC_TIMESTAMP(6) WHERE question_id={question}")
        summary(owner, 0, 1, 1)

        # Each stopped scope excludes both new review candidates and registered bookmarks.
        for table, identity, active, stopped in (
            ("certifications", "(SELECT certification_id FROM exam_versions WHERE id=%d)" % exam, "PUBLISHED", "SUSPENDED"),
            ("exam_versions", str(exam), "PUBLISHED", "SUSPENDED"),
            ("questions", str(question), "PUBLISHED", "SUSPENDED"),
            ("question_versions", str(version), "PUBLISHED", "SUSPENDED"),
            ("exam_questions", str(inclusion), "ACTIVE", "SUSPENDED"),
        ):
            query(f"UPDATE {table} SET status='{stopped}' WHERE id={identity}")
            if table in ("certifications", "exam_versions"):
                request(owner, "/review/summary" + PARAMETERS, status=404)
            else:
                summary(owner, 0, 0)
            query(f"UPDATE {table} SET status='{active}' WHERE id={identity}")
            summary(owner, 0, 1, 1)

        # Candidate changes invalidate a shortage offer even if the previous GET was successful.
        stale = start_payload(UNANSWERED)
        offer(owner, stale, 1)
        pending = start(owner, UNANSWERED)
        abandoned = start(owner, UNANSWERED)
        terminated = request(owner, route(abandoned) + "/terminate", "POST", {
            "operation_id": uuid4(), "revision": abandoned["revision"],
        }).json()["data"]
        assert terminated["status"] == "TERMINATED"
        assert request(owner, route(abandoned) + "/result").json()["data"]["denominator"] == 0
        summary(owner, 0, 1, 1)
        answer(device, start(device, "PRACTICE"), correct)
        stale["accept_adjusted_count"] = True
        offer(owner, stale, 0)
        summary(owner, 0, 0, 1)
        query(f"UPDATE question_versions SET content_hidden=1 WHERE id={version}")
        request(owner, route(pending) + "/items/1", status=410)
        summary(owner, 0, 0)
        query(f"UPDATE question_versions SET content_hidden=0 WHERE id={version}")
        summary(owner, 0, 0, 1)

        # Separate PHP workers and member DB transactions, synchronized immediately before commit.
        concurrent = start(owner, "PRACTICE")

        def prepared(participant, endpoint, payload, fault, method="POST"):
            page, actor = participant
            headers, failure = signed_update(page.context, origin, endpoint, method, payload, actor)
            assert failure is None
            headers["Cookie"] = "; ".join(f"{c['name']}={c['value']}" for c in page.context.cookies())
            headers["Content-Type"] = "application/json"
            headers["X-History-Test-Fault"] = fault
            return Request(origin + "/api/v1" + endpoint, json.dumps(payload).encode(), headers, method=method)

        def send(value):
            try:
                with urlopen(value, timeout=25) as response:
                    return response.status, json.load(response)
            except HTTPError as error:
                return error.code, json.load(error)

        def marker(name):
            return sandbox / ("history-" + name)

        def await_marker(name):
            deadline = monotonic() + 12
            while not marker(name).exists():
                assert monotonic() < deadline, name
                sleep(0.02)

        def dashboard(attendee):
            page, _ = attendee
            response = page.goto(origin + "/mypage/statistics/sample-ai/2026", timeout=6000)
            assert response.ok, response.status
            return [page.get_by_role("heading", name=heading).locator("..").inner_text()
                    for heading in ("学習指標", "復習・追加演習", "分野別学習状況")]

        def race(write, attendee, expected_count, mode=INCORRECT):
            before = dashboard(attendee)
            reader = prepared(attendee, "/learning-sessions", start_payload(mode), "observe-worker")
            for name in ("commit-ready", "commit-release", "observe-worker"):
                marker(name).unlink(missing_ok=True)
            with ThreadPoolExecutor(max_workers=2) as workers:
                first = workers.submit(send, write)
                try:
                    await_marker("commit-ready")
                    assert dashboard(attendee) == before
                    second = workers.submit(send, reader)
                    await_marker("observe-worker")
                    assert not second.done()
                finally:
                    marker("commit-release").touch()
                assert first.result()[0] == 200, first.result()
                status, response = second.result()
                assert status == 409 and response["error"]["details"]["available_count"] == expected_count, response
            after = dashboard(attendee)
            assert after != before, "A committed answer, test, bookmark update or migration must update the dashboard"

        failed_answer = prepared(owner, route(concurrent) + "/answers", answer_payload(concurrent, wrong),
                                 "fail-commit")
        assert send(failed_answer)[0] == 503
        summary(owner, 0, 0, 1)
        assert query(f"SELECT COUNT(*) FROM answers WHERE learning_session_id='{concurrent['session_id']}'") == "0"
        race(prepared(owner, route(concurrent) + "/answers", answer_payload(concurrent, wrong), "hold-commit"), device, 1)
        summary(owner, 1, 0, 1)

        # Holding review start through commit also holds the catalog publication rows.
        start_race = start_payload(INCORRECT)
        offer(owner, start_race, 1)
        start_race["accept_adjusted_count"] = True
        writer = prepared(owner, "/learning-sessions", start_race, "hold-commit")
        for name in ("commit-ready", "commit-release"):
            marker(name).unlink(missing_ok=True)
        with ThreadPoolExecutor(max_workers=1) as workers:
            first = workers.submit(send, writer)
            try:
                await_marker("commit-ready")
                with subprocess.Popen(mysql(container), text=True, stdin=subprocess.PIPE,
                                      stdout=subprocess.PIPE) as stop:
                    stop.stdin.write(f"SELECT 'ready'; UPDATE questions SET status='SUSPENDED' WHERE id={question};\n")
                    stop.stdin.close()
                    assert stop.stdout.readline().strip() == "ready"
                    assert stop.poll() is None
                    assert query(f"SELECT status FROM questions WHERE id={question}") == "PUBLISHED"
                    marker("commit-release").touch()
                    assert stop.wait(timeout=10) == 0
            finally:
                marker("commit-release").touch()
            status, response = first.result()
            assert status == 200, response
        request(owner, route(response["data"]) + "/items/1", status=410)
        summary(owner, 0, 0)
        query(f"UPDATE questions SET status='PUBLISHED' WHERE id={question}")

        review_writer = start(owner, INCORRECT)
        race(prepared(owner, route(review_writer) + "/answers", answer_payload(review_writer, correct),
                      "hold-commit"), device, 0)
        summary(owner, 0, 0, 1)
        answer(owner, start(owner, "PRACTICE"), wrong)

        race(prepared(owner, "/bookmarks/" + SINGLE, {"operation_id": uuid4()}, "hold-commit", "DELETE"),
             device, 0, "REVIEW_BOOKMARK")
        summary(owner, 1, 0)
        request(owner, "/bookmarks/" + SINGLE, "PUT", {"operation_id": uuid4()})
        summary(owner, 1, 0, 1)

        # A draft and a blank test slot stay unanswered; only a submitted real answer enters R.
        query(f"UPDATE exam_versions SET test_enabled=1 WHERE id={exam}; "
              "UPDATE questions SET status='PUBLISHED' WHERE code='practice-example-2'")
        mock = start(other, "MOCK_TEST", 2)
        mock_position = next(position for position in (1, 2) if request(
            other, route(mock) + f"/items/{position}"
        ).json()["data"]["item"]["question_code"] == SINGLE)
        draft = request(other, route(mock) + f"/drafts/{mock_position}", "PUT", {
            "operation_id": uuid4(), "revision": mock["revision"], "selected_choice_ids": [wrong],
            "confidence": None,
        }).json()["data"]
        summary(other, 0, 2)
        race(prepared(other, route(mock) + "/submit", {
            "operation_id": uuid4(), "revision": draft["revision"], "confirmed_unanswered": True,
        }, "hold-commit"), other, 1)
        summary(other, 1, 1)
        score = request(other, route(mock) + "/result").json()["data"]
        assert (score["answered_count"], score["incorrect_count"], score["unanswered_count"]) == (1, 1, 1)
        query(f"UPDATE answers SET invalidated_at=UTC_TIMESTAMP(6) WHERE learning_session_id='{mock['session_id']}'")
        summary(other, 0, 2)
        assert request(other, route(mock) + "/result").json()["data"] == score
        query("UPDATE questions SET status='SUSPENDED' WHERE code='practice-example-2'")

        # The approved migration becomes visible atomically through the same member lock.
        migrating = learner()
        old_guest = start(migrating, UNANSWERED)
        answer(migrating, old_guest, wrong)
        summary(migrating, 1, 0)
        transfer_page = migrating[0]
        transfer_page.context.add_cookies([{"name": "cw_member", "value": tokens["other"], "url": origin}])
        assert transfer_page.goto(origin + "/account/history-migration").ok
        form = transfer_page.locator('form[action="/account/history-migration"]').evaluate(
            "form => Object.fromEntries(new FormData(form))"
        )
        cookies = transfer_page.context.cookies()
        headers = {
            "Cookie": "; ".join(f"{cookie['name']}={cookie['value']}" for cookie in cookies),
            "Content-Type": "application/json",
            "X-CSRF-Token": unquote(next(cookie["value"] for cookie in cookies if cookie["name"] == "csrfToken")),
            "X-Actor-Context": form["operation_context"],
            "X-History-Test-Fault": "hold-commit",
        }
        payload = {"consent": True, "snapshot_id": form["snapshot_id"], "operation_id": form["operation_id"]}
        migration = Request(origin + "/api/v1/history-migrations", json.dumps(payload).encode(), headers, method="POST")
        race(migration, other, 1)
        summary(other, 1, 0)
        assert query(f"SELECT COUNT(*) FROM answers WHERE learning_session_id='{old_guest['session_id']}'") == "1"

        # Even the same question version starts unanswered in another exam version.
        query(f"""
            INSERT INTO exam_questions
                (exam_version_id,question_id,question_version_id,status,sort_order,created,modified)
            SELECT other.id,{question},{version},'ACTIVE',10,UTC_TIMESTAMP(),UTC_TIMESTAMP()
            FROM exam_versions other JOIN exam_versions current_exam ON current_exam.certification_id=other.certification_id
            WHERE current_exam.id={exam} AND other.code='2025'
        """)
        summary(owner, 0, 1, 1, PARAMETERS.replace("2026", "2025"))

        old_slot = start(owner, INCORRECT)
        old_item = request(owner, route(old_slot) + "/items/1").json()["data"]
        # Confirm approved minor lineage in the real publication/quality joins.
        query(f"""
            UPDATE exam_questions SET status='SUPERSEDED' WHERE id={inclusion};
            INSERT INTO question_versions
                (question_id,version_no,knowledge_item_id,question_type,body,explanation,difficulty,
                 content_hash,status,required_selection_count,shuffle_enabled,change_type,predecessor_version_id,
                 inherits_history,created,modified)
            SELECT question_id,2,knowledge_item_id,question_type,body,explanation,difficulty,
                UNHEX(SHA2('gap003-minor-fixture',256)),status,required_selection_count,shuffle_enabled,
                'MINOR',id,1,UTC_TIMESTAMP(),UTC_TIMESTAMP() FROM question_versions WHERE id={version};
            SET @minor=LAST_INSERT_ID();
            INSERT INTO question_choices
                (question_version_id,code,body,is_correct,explanation,sort_order,created,modified)
            SELECT @minor,code,body,is_correct,explanation,sort_order,UTC_TIMESTAMP(),UTC_TIMESTAMP()
                FROM question_choices WHERE question_version_id={version};
            INSERT INTO exam_questions
                (exam_version_id,question_id,question_version_id,status,sort_order,created,modified)
            VALUES ({exam},{question},@minor,'ACTIVE',10,UTC_TIMESTAMP(),UTC_TIMESTAMP());
        """ + fictional_metadata(f"v.question_id={question} AND v.version_no=2"))
        summary(owner, 1, 0, 1)
        summary(guest, 1, 0)
        assert request(owner, route(old_slot) + "/items/1").json()["data"] == old_item
        query(f"UPDATE question_versions SET change_type='SCORING' WHERE question_id={question} AND version_no=2")
        summary(owner, 0, 1, 1)
        query(f"UPDATE question_versions SET change_type='MINOR' WHERE question_id={question} AND version_no=2")
        query(f"UPDATE question_versions SET score_invalidated_at=UTC_TIMESTAMP(6) WHERE id={version}")
        summary(owner, 0, 1, 1)
        summary(guest, 0, 1)
        query(f"UPDATE question_versions SET status='SUSPENDED' WHERE question_id={question} AND version_no=2")
        summary(owner, 0, 0)
        query(f"UPDATE question_versions SET status='PUBLISHED' WHERE question_id={question} AND version_no=2")
        summary(owner, 0, 1, 1)

        baseline = db_snapshot()
        stored = {path: path.read_bytes() for path in guest_files.glob("sess_*")}
        summary(owner, 0, 1, 1)
        summary(guest, 0, 1)
        request(owner, route(ordinary))
        assert db_snapshot() == baseline
        assert {path: path.read_bytes() for path in guest_files.glob("sess_*")} == stored
        member = query("SELECT id FROM members WHERE google_sub='rev02-member-owner'")
        print(query(f"""
            EXPLAIN SELECT id,question_id,question_version_id,is_correct,answered_at,accepted_sequence,
                invalidated_at IS NULL FROM answers
                WHERE member_id={int(member)} AND exam_version_id={exam} AND question_id IN ({question});
            EXPLAIN SELECT id,question_id,version_no,predecessor_version_id,change_type,inherits_history,
                status,score_invalidated_at FROM question_versions WHERE question_id IN ({question})
                ORDER BY question_id,id;
            SELECT @@session.time_zone;
        """))
        assert query("SELECT @@session.time_zone") == "+00:00"
        browser.close()

    print("GAP-003: API01/03/13/21, actor parity, fixed slots, publication, mock submission, migration, read-only and six concurrency cases passed")


if __name__ == "__main__":
    run(*sys.argv[1:])
