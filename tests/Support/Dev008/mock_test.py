"""Run the official mock test routes with Chromium, isolated MySQL and separate member devices."""
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime
from http.client import HTTPConnection
import json
import os
from pathlib import Path
import re
import subprocess
import sys
from time import monotonic, sleep
from urllib.error import HTTPError
from urllib.parse import unquote, urlsplit
from urllib.request import Request, urlopen

from playwright.sync_api import expect, sync_playwright
import yaml

from browser import (api_request, bookmark_button, bulk_catalog, capture_navigation, check_answer_choices,
                     check_navigation, check_reflow, choice_order, fictional_metadata, mysql, question_navigation,
                     signed_update, sql, uuid4)
from rev02 import setup_media, validator

SETUP = "/mock-test/setup?certification_code=sample-ai&exam_version_code=2026"


def run(origin, container, executable, fixture):
    tokens = json.loads(Path(fixture).read_text()) if fixture else None

    def query(statement):
        return sql(container, statement).strip()

    spec = yaml.safe_load((Path(__file__).resolve().parents[3] / "docs/openapi.yaml").read_text())
    setup_media(container)
    query("""
        INSERT IGNORE INTO exam_question_domains (exam_question_id, exam_domain_id)
        SELECT i.id, d.id FROM exam_questions i JOIN questions q ON q.id=i.question_id
        JOIN exam_domains d ON d.exam_version_id=i.exam_version_id AND d.code='basics'
        WHERE q.code='practice-example-1'
    """)
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=executable, args=["--no-sandbox"])

        def learner(token=None):
            ctx = browser.new_context(viewport={"width": 390, "height": 844})
            if token:
                ctx.add_cookies([{"name": "cw_member", "value": token, "url": origin}])
            page = ctx.new_page()
            assert page.goto(origin + SETUP).ok
            return page, page.locator('input[name=actor]').input_value()

        def api(learner, path, method="GET", data=None, status=200):
            page, actor = learner
            if data is not None:
                data.setdefault("operation_id", uuid4())
            response = api_request(page.context, origin, path, method, data, actor)
            assert response.status == status, (path, response.status, response.text())
            response_body = response.json()
            contract_path = "/api/v1" + re.sub(r"/[0-9a-f-]{36}", "/{id}", path)
            contract_path = re.sub(r"/(items|drafts)/[1-9][0-9]*$", r"/\1/{position}", contract_path)
            validator(spec, contract_path, method.lower(), status).validate(response_body)
            return response_body.get("data")

        def start(learner, count):
            data = {"certification_code": "sample-ai", "exam_version_code": "2026",
                    "mode": "MOCK_TEST", "question_count": count}
            api(learner, "/learning-sessions", "POST", data, status=409)
            data["accept_adjusted_count"] = True
            return api(learner, "/learning-sessions", "POST", data)

        def correct_ids(item):
            return query(f"""
                SELECT qc.id FROM question_choices qc JOIN question_versions qv ON qv.id=qc.question_version_id
                JOIN questions q ON q.id=qv.question_id
                WHERE q.code='{item['question_code']}' AND qv.version_no={item['question_version']} AND qc.is_correct=1
                ORDER BY qc.id
            """).splitlines()

        storage = Path(__file__).resolve().parents[3] / "tmp/sessions/guest-practice"
        before_files = set(storage.glob("sess_*"))
        guest = learner()
        page, _ = guest
        assert page.goto(origin + "/certifications/sample-ai").ok
        page.get_by_role("link", name="実力テスト", exact=True).click()
        assert "/mock-test/setup" in page.url
        expect(page.locator('select[name=question_count]')).to_have_value("20")
        page.get_by_role("button", name="実力テストを開始").click()
        expect(page.get_by_role("heading", name="出題数の確認")).to_be_visible()
        page.get_by_role("button", name="問で開始").click()
        guest_id = page.url.rsplit("/", 1)[-1]
        [migration_file] = set(storage.glob("sess_*")) - before_files
        guest_path = "/learning-sessions/" + guest_id
        state = api(guest, guest_path)
        api(guest, guest_path + "/result", status=409)
        assert state["mode"] == "MOCK_TEST" and state["question_count"] >= 2
        item = api(guest, guest_path + "/items/1")
        assert item["explanation"] is None
        assert "correct_choice_ids" not in page.content()
        assert "question-choice-result" not in page.content()
        expect(page.locator("[data-practice-bookmark]")).to_have_count(0)
        order = choice_order(page.locator("#mock-draft .ui-choices").first.locator("input"))
        media_item = next(
            item["item"] for item in (api(guest, guest_path + f"/items/{pos}")
                                      for pos in range(1, state["question_count"] + 1))
            if item["item"]["question_code"] == "practice-example-1"
        )
        media_path = f"/practice/{guest_id}/media/{media_item['position']}/"
        assert page.request.get(origin + media_path + "problem-diagram").ok
        assert page.request.get(origin + media_path + "explanation-diagram").status == 404
        assert page.request.get(origin + media_path + "explanation-video").status == 404
        saved_guest = migration_file.read_bytes()
        assert page.request.get(origin + f"/mock-test/{guest_id}/explanation/1").status == 404
        assert api(guest, guest_path) == state and migration_file.read_bytes() == saved_guest
        check_reflow(page)
        assert page.evaluate("document.documentElement.scrollWidth === window.innerWidth")
        check_navigation(page, None, 2)
        if screenshot_dir := os.environ.get("DEV008_SCREENSHOTS"):
            output = Path(screenshot_dir)
            output.mkdir(parents=True, exist_ok=True)
            capture_navigation(page, output, "mock-before")
        required = item["item"]["required_selection_count"] or 1
        for index in range(required):
            page.locator("#mock-draft .ui-choices input").nth(index).check()
        for placement in ("top", "bottom"):
            question_navigation(page, placement).get_by_role("button", name="次の問題").click()
            expect(page.get_by_role("status")).to_contain_text("未保存の変更")
        page.get_by_text("提出内容を確認", exact=True).click()
        page.get_by_label("未回答の問題があることを確認しました").check()
        page.get_by_role("button", name="提出する", exact=True).click()
        assert page.url.endswith("/mock-test/" + guest_id)
        assert api(guest, guest_path)["revision"] == state["revision"]
        page.get_by_role("button", name="仮回答を保存").click()
        assert api(guest, guest_path)["answered_count"] == 1
        assert "question-choice-result" not in page.content()
        assert api(guest, guest_path + "/items/1")["explanation"] is None
        assert page.request.get(origin + f"/mock-test/{guest_id}/explanation/1").status == 404
        question_navigation(page, "top").get_by_role("button", name="次の問題").focus()
        with page.expect_navigation() as navigation:
            page.keyboard.press("Enter")
        assert navigation.value.ok, (navigation.value.status, page.locator("main").inner_text())
        assert api(guest, guest_path)["current_position"] == 2
        if state["question_count"] > 2:
            question_navigation(page, "bottom").get_by_role("button", name="次の問題").click()
            assert api(guest, guest_path)["current_position"] == 3
            question_navigation(page, "top").get_by_role("button", name="前の問題").click()
        question_navigation(page, "bottom").get_by_role("button", name="前の問題").click()
        expect(page.locator("#mock-draft .ui-choices input:checked")).to_have_count(required)
        last = state["question_count"]
        page.locator(".practice-number-list").get_by_role("button", name=f"{last}問目 未回答", exact=True).click()
        check_navigation(page, last - 1, None)
        assert api(guest, guest_path)["status"] == "IN_PROGRESS"
        api(guest, guest_path + "/result", status=409)
        page.locator(".practice-number-list").get_by_role("button", name="1問目 回答済み", exact=True).click()
        page.locator('input[name=confidence][value="HIGH"]').check()
        page.get_by_role("button", name="仮回答を保存").click()
        assert api(guest, guest_path + "/items/1")["item"]["confidence"] == "HIGH"
        page.get_by_role("button", name="回答を解除").click()
        assert api(guest, guest_path)["answered_count"] == 0
        page.get_by_role("button", name="中断", exact=True).click()
        page.goto(origin + "/mock-test/" + guest_id)
        page.get_by_role("button", name="再開", exact=True).click()
        page.get_by_text("提出内容を確認", exact=True).click()
        page.get_by_label("未回答の問題があることを確認しました").check()
        page.get_by_role("button", name="提出する", exact=True).click()
        expect(page.get_by_role("heading", name="実力テスト結果")).to_be_visible()
        check_reflow(page)
        guest_score = api(guest, guest_path + "/result")
        assert guest_score["accuracy"] == 0 and guest_score["answered_count"] == 0
        assert api(guest, guest_path + "/items/1")["explanation"]["is_correct"] is None
        assert page.request.get(origin + media_path + "explanation-diagram").ok
        reviewed = api(guest, guest_path + f"/items/{media_item['position']}")["explanation"]
        assert reviewed["is_correct"] is None and "REV02_EXPLANATION_V1" in reviewed["explanation"]
        assert reviewed["sources"] and reviewed["verified_at"] == "2026-11-30T15:00:00.123456Z"
        assert query(f"SELECT COUNT(*) FROM learning_sessions WHERE id='{guest_id}'") == "0"
        page.get_by_role("link", name="1問目 未回答", exact=True).click()
        page.wait_for_load_state("domcontentloaded")
        explanation_url = page.url
        with page.expect_response(
            lambda response: "/api/v1/bookmarks/" in response.url and response.request.method == "PUT"
        ) as registration:
            bookmark_button(page, False).click()
        assert registration.value.ok, registration.value.status
        bookmark_button(page, True).click()
        bookmark_button(page, False)
        assert page.url == explanation_url and api(guest, guest_path + "/result") == guest_score
        with browser.new_context(java_script_enabled=False, storage_state=page.context.storage_state()) as fallback:
            no_js = fallback.new_page()
            assert no_js.goto(explanation_url).ok
            bookmark_button(no_js, False).click()
            assert no_js.url == explanation_url
            bookmark_button(no_js, True).click()
            assert no_js.url == explanation_url
        expect(page.locator(".ui-status")).to_have_text("未回答")
        check_answer_choices(page, order, [], correct_ids(item["item"]))
        check_reflow(page)
        check_navigation(page, None, "2")
        if screenshot_dir:
            capture_navigation(page, output, "mock-after")
            page.screenshot(path=output / "mock-explanation-unanswered-mobile.png", full_page=True)
        frozen = api(guest, guest_path)
        question_navigation(page, "top").get_by_role("link", name="次の問題").click()
        assert page.url.endswith("/explanation/2")
        expect(page.locator(".ui-status")).to_have_text("未回答")
        expect(page.locator("#mock-draft")).to_have_count(0)
        question_navigation(page, "bottom").get_by_role("link", name="前の問題").click()
        assert page.url == explanation_url and api(guest, guest_path) == frozen
        assert api(guest, guest_path + "/result") == guest_score
        page.get_by_role("link", name="演習結果を見る").click()
        expect(page.get_by_role("heading", name="実力テスト結果")).to_be_visible()
        page.get_by_role("link", name=f"{last}問目 未回答", exact=True).click()
        check_navigation(page, str(last - 1), "result")
        question_navigation(page, "top").get_by_role("link", name="演習結果を見る").click()
        expect(page.get_by_role("heading", name="実力テスト結果")).to_be_visible()
        assert page.goto(origin + "/mypage").ok
        expect(page.get_by_text("実力テスト", exact=False).first).to_be_visible()

        print("GAP-002 guest SSR and API passed")
        if tokens is None:
            browser.close()
            return
        owner = learner(tokens["owner"])
        device = learner(tokens["device"])
        other = learner(tokens["other"])

        original_start = {
            "certification_code": "sample-ai", "exam_version_code": "2026",
            "mode": "MOCK_TEST", "question_count": 50,
        }
        api(owner, "/learning-sessions", "POST", original_start, status=409)
        original_start["accept_adjusted_count"] = True
        state = api(owner, "/learning-sessions", "POST", original_start)
        sid = state["session_id"]
        path = "/learning-sessions/" + sid
        api(other, path, status=404)
        api(guest, path, status=404)
        revision_sql = f"SELECT revision, current_position, modified FROM learning_sessions WHERE id='{sid}'"
        saved_session = query(revision_sql)
        items = [api(owner, path + f"/items/{i}") for i in range(1, state["question_count"] + 1)]
        codes = [entry["item"]["question_code"] for entry in items]
        assert len(codes) == len(set(codes)) and all(entry["explanation"] is None for entry in items)
        assert api(owner, path) == state and query(revision_sql) == saved_session
        invalid_answer = api_request(owner[0].context, origin, path + "/answers", "POST", {
            "answer_id": uuid4(), "revision": state["revision"], "position": 1,
            "selected_choice_ids": [], "confidence": None,
        }, owner[1])
        assert invalid_answer.status == 400
        first = items[0]["item"]
        correct = correct_ids(first)
        draft_path = path + "/drafts/1"
        draft = {"revision": state["revision"], "selected_choice_ids": correct, "confidence": "LOW"}
        state = api(owner, draft_path, "PUT", draft)
        assert api(owner, draft_path, "PUT", draft) == state
        assert api(device, path + "/items/1")["item"]["item_status"] == "DRAFT"
        assert query(f"SELECT COUNT(*) FROM answers WHERE learning_session_id='{sid}'") == "0"
        api(owner, draft_path, "PUT", dict(draft, selected_choice_ids=[]), status=409)
        state = api(device, draft_path, "PUT", {"revision": state["revision"], "selected_choice_ids": [],
                                               "confidence": None})
        assert api(owner, path + "/items/1")["item"]["item_status"] == "UNANSWERED"
        state = api(owner, draft_path, "PUT", {"revision": state["revision"], "selected_choice_ids": correct,
                                              "confidence": "HIGH"})
        state = api(owner, path + "/pause", "POST", {"revision": state["revision"]})
        state = api(device, path + "/resume", "POST", {"revision": state["revision"]})
        api(device, path + "/submit", "POST", {"revision": state["revision"], "confirmed_unanswered": False}, status=409)
        submission = {"revision": state["revision"], "confirmed_unanswered": True}
        query("""CREATE TRIGGER gap002_fail BEFORE INSERT ON test_domain_results
                 FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='test rollback'""")
        try:
            api(owner, path + "/submit", "POST", submission, status=503)
            assert query(f"SELECT COUNT(*) FROM answers WHERE learning_session_id='{sid}'") == "0"
            assert query(f"SELECT COUNT(*) FROM test_results WHERE learning_session_id='{sid}'") == "0"
            assert query(f"SELECT COUNT(*) FROM operation_receipts WHERE operation_uuid='{submission['operation_id']}'") == "0"
            assert api(device, path)["revision"] == state["revision"]
        finally:
            query("DROP TRIGGER gap002_fail")
        score = api(device, path + "/submit", "POST", submission)
        assert score == api(owner, path + "/submit", "POST", submission)
        assert score["correct_count"] == 1 and score["unanswered_count"] == state["question_count"] - 1
        assert score["denominator"] == state["question_count"] and score["domains"]
        assert query(f"SELECT COUNT(*) FROM answers WHERE learning_session_id='{sid}'") == "1"
        assert query(f"SELECT COUNT(*) FROM test_results WHERE learning_session_id='{sid}'") == "1"
        assert query(f"SELECT COUNT(*) FROM operation_receipts WHERE operation_uuid='{submission['operation_id']}'") == "1"
        api(device, path + "/submit", "POST", {"revision": state["revision"] + 1, "confirmed_unanswered": True}, status=409)
        api(device, draft_path, "PUT", {"revision": state["revision"] + 1,
                                       "selected_choice_ids": correct, "confidence": None}, status=409)
        score_before_catalog_change = score
        query(f"UPDATE questions SET status='SUSPENDED' WHERE code='{first['question_code']}'")
        try:
            assert api(owner, path + "/result") == score
            replayed_start = api(owner, "/learning-sessions", "POST", original_start)
            assert replayed_start["revision"] == int(query(f"SELECT revision FROM learning_sessions WHERE id='{sid}'"))
            api(owner, path + "/items/1", status=410)
        finally:
            query(f"UPDATE questions SET status='PUBLISHED' WHERE code='{first['question_code']}'")
        inclusion = query(f"SELECT exam_question_id FROM learning_session_items WHERE learning_session_id='{sid}' AND position=1")
        query(f"UPDATE exam_questions SET status='SUSPENDED' WHERE id={inclusion}")
        try:
            api(owner, path + "/items/1", status=410)
            assert api(owner, path + "/result") == score_before_catalog_change
        finally:
            query(f"UPDATE exam_questions SET status='ACTIVE' WHERE id={inclusion}")
        assert api(owner, path + "/items/1")["explanation"]["is_correct"] is True
        assert query(f"SELECT COUNT(*) FROM answers WHERE learning_session_id='{sid}' AND invalidated_at IS NULL") == "1"

        # Hold the first writer before commit, while the second PHP worker processes its request.
        sandbox = Path(os.environ["DEV004_MYSQL_SOCKET"]).parents[1]

        def wait_for(marker):
            deadline = monotonic() + 10
            while not (sandbox / marker).exists():
                assert monotonic() < deadline, marker
                sleep(0.02)

        def prepared(participant, endpoint, method, payload, fault):
            participant_page, actor = participant
            payload.setdefault("operation_id", uuid4())
            headers, failure = signed_update(participant_page.context, origin, endpoint, method, payload, actor)
            assert failure is None
            headers["Cookie"] = "; ".join(f"{c['name']}={c['value']}" for c in participant_page.context.cookies())
            headers["Content-Type"] = "application/json"
            if fault:
                headers["X-History-Test-Fault"] = fault
            return Request(origin + "/api/v1" + endpoint, json.dumps(payload).encode(), headers, method=method)

        def send(request):
            try:
                with urlopen(request, timeout=25) as response:
                    return response.status, json.load(response)
            except HTTPError as error:
                return error.code, json.load(error)

        def run_race(left, right):
            for marker in ("history-commit-ready", "history-commit-release", "history-observe-worker"):
                (sandbox / marker).unlink(missing_ok=True)
            with ThreadPoolExecutor(max_workers=2) as workers:
                winner = workers.submit(send, left)
                try:
                    wait_for("history-commit-ready")
                    contender = workers.submit(send, right)
                    wait_for("history-observe-worker")
                    assert not contender.done()
                finally:
                    (sandbox / "history-commit-release").touch()
                assert winner.result()[0] == 200
                assert contender.result()[0] == 409, contender.result()

        for first_action, second_action in (("draft", "draft"), ("draft", "submit"), ("submit", "submit"),
                                            ("submit", "pause"), ("submit", "terminate")):
            race = start(owner, 10)
            race_id = race["session_id"]
            race_path = "/learning-sessions/" + race_id
            race_item = api(owner, race_path + "/items/1")["item"]
            choices = [choice["id"] for choice in race_item["choices"][:race_item["required_selection_count"] or 1]]

            def race_request(participant, action, fault):
                payload = {"revision": race["revision"]}
                if action == "draft":
                    payload.update(selected_choice_ids=choices, confidence=None)
                    return prepared(participant, race_path + "/drafts/1", "PUT", payload, fault)
                if action == "submit":
                    payload["confirmed_unanswered"] = True
                return prepared(participant, race_path + "/" + action, "POST", payload, fault)

            run_race(race_request(owner, first_action, "hold-commit"),
                     race_request(device, second_action, "observe-worker"))
            expected = int(first_action == "submit")
            assert query(f"SELECT COUNT(*) FROM test_results WHERE learning_session_id='{race_id}'") == str(expected)

        # A stop must wait for a submission that already holds the publication rows.
        race = start(owner, 10)
        race_path = "/learning-sessions/" + race["session_id"]
        item = api(owner, race_path + "/items/1")["item"]
        race = api(owner, race_path + "/drafts/1", "PUT", {
            "revision": race["revision"], "selected_choice_ids": correct_ids(item), "confidence": None,
        })
        for marker in ("history-commit-ready", "history-commit-release"):
            (sandbox / marker).unlink(missing_ok=True)
        submission = prepared(owner, race_path + "/submit", "POST", {
            "revision": race["revision"], "confirmed_unanswered": True,
        }, "hold-commit")
        try:
            with ThreadPoolExecutor(max_workers=1) as workers:
                winner = workers.submit(send, submission)
                try:
                    wait_for("history-commit-ready")
                    with subprocess.Popen(mysql(container), text=True, stdin=subprocess.PIPE,
                                          stdout=subprocess.PIPE) as stop:
                        stop.stdin.write("SELECT 'ready';\n")
                        stop.stdin.write(f"UPDATE questions SET status='SUSPENDED' WHERE code='{item['question_code']}';\n")
                        stop.stdin.close()
                        assert stop.stdout.readline().strip() == "ready"
                        assert stop.poll() is None
                        assert query(f"SELECT status FROM questions WHERE code='{item['question_code']}'") == "PUBLISHED"
                        (sandbox / "history-commit-release").touch()
                        assert stop.wait(timeout=10) == 0
                finally:
                    (sandbox / "history-commit-release").touch()
                status, response = winner.result()
                assert status == 200 and response["data"]["correct_count"] == 1
            assert api(device, race_path + "/result") == response["data"]
            api(device, race_path + "/items/1", status=410)
        finally:
            query(f"UPDATE questions SET status='PUBLISHED' WHERE code='{item['question_code']}'")

        recover = start(owner, 10)
        recover_path = "/learning-sessions/" + recover["session_id"] + "/submit"
        recovery = {"revision": recover["revision"], "confirmed_unanswered": True}
        tampered = prepared(owner, recover_path, "POST", recovery, None)
        original_signature = tampered.get_header("X-operation-context")
        replacement = "0" if original_signature[-1] != "0" else "1"
        tampered.add_header("X-Operation-Context", original_signature[:-1] + replacement)
        assert send(tampered)[0] == 403
        failed = send(prepared(owner, recover_path, "POST", recovery, "fail-commit"))
        assert failed[0] == 503, failed
        assert query(f"SELECT COUNT(*) FROM test_results WHERE learning_session_id='{recover['session_id']}'") == "0"
        lost = send(prepared(owner, recover_path, "POST", recovery, "lost-commit"))
        assert lost[0] == 503, lost
        assert query(f"SELECT COUNT(*) FROM test_results WHERE learning_session_id='{recover['session_id']}'") == "1"
        recovered = send(prepared(device, recover_path, "POST", recovery, None))
        assert recovered[0] == 200 and recovered[1]["data"]["accuracy"] == 0
        dropped = start(owner, 10)
        dropped_path = "/learning-sessions/" + dropped["session_id"] + "/submit"
        dropped_payload = {"revision": dropped["revision"], "confirmed_unanswered": True}
        for marker in ("history-commit-ready", "history-commit-release"):
            (sandbox / marker).unlink(missing_ok=True)
        request = prepared(owner, dropped_path, "POST", dropped_payload, "hold-commit")
        target = urlsplit(request.full_url)
        disconnected = HTTPConnection(target.netloc, timeout=10)
        try:
            disconnected.request("POST", target.path, body=request.data, headers=dict(request.header_items()))
            wait_for("history-commit-ready")
        finally:
            disconnected.close()
            (sandbox / "history-commit-release").touch()
        deadline = monotonic() + 10
        while query(f"SELECT COUNT(*) FROM test_results WHERE learning_session_id='{dropped['session_id']}'") != "1":
            assert monotonic() < deadline, "Submission did not commit after the client disconnected"
            sleep(0.02)
        status, retry = send(prepared(device, dropped_path, "POST", dropped_payload, None))
        assert status == 200 and retry["data"]["accuracy"] == 0

        # One result per position and one shared instant, regardless of question type.
        for all_correct in (True, False):
            test = start(owner, 20)
            test_id = test["session_id"]
            test_path = "/learning-sessions/" + test_id
            for pos in range(1, test["question_count"] + 1):
                item = api(owner, test_path + f"/items/{pos}")["item"]
                correct = correct_ids(item)
                wrong = next(choice["id"] for choice in item["choices"] if choice["id"] not in correct)
                chosen = correct if all_correct else [*correct[:-1], wrong]
                test = api(owner, test_path + f"/drafts/{pos}", "PUT", {
                    "revision": test["revision"], "selected_choice_ids": chosen, "confidence": "HIGH",
                })
            final = api(owner, test_path + "/submit", "POST", {
                "revision": test["revision"], "confirmed_unanswered": False,
            })
            assert final["accuracy"] == (100 if all_correct else 0)
            assert final["answered_count"] == test["question_count"] and final["unanswered_count"] == 0
            positions = query(f"""
                SELECT i.position FROM answers a JOIN learning_session_items i ON i.id=a.learning_session_item_id
                WHERE a.learning_session_id='{test_id}' ORDER BY a.answered_at, a.accepted_sequence
            """).splitlines()
            assert positions == list(map(str, range(1, test["question_count"] + 1)))
            assert query(f"SELECT COUNT(DISTINCT answered_at) FROM answers WHERE learning_session_id='{test_id}'") == "1"
            assert all(d["answered_count"] == d["question_count"] - d["excluded_count"] for d in final["domains"])

        pinned_test = start(owner, 10)
        pinned_path = "/learning-sessions/" + pinned_test["session_id"]
        slots = [api(owner, pinned_path + f"/items/{pos}")["item"]
                 for pos in range(1, pinned_test["question_count"] + 1)]
        pinned = next(item for item in slots if item["question_code"] == "practice-example-1")
        to_stop = next(item for item in slots if item["question_code"] == "practice-example-2")
        for item in (pinned, to_stop):
            pinned_test = api(owner, pinned_path + f"/drafts/{item['position']}", "PUT", {
                "revision": pinned_test["revision"], "selected_choice_ids": correct_ids(item), "confidence": None,
            })
        query(f"""START TRANSACTION;
            SET @question = (SELECT id FROM questions WHERE code='practice-example-1');
            SET @old = (SELECT id FROM question_versions WHERE question_id=@question AND version_no=1);
            SET @exam = (SELECT exam_version_id FROM exam_questions WHERE question_version_id=@old);
            UPDATE exam_questions SET status='SUPERSEDED' WHERE question_version_id=@old;
            INSERT INTO question_versions
              (question_id, version_no, knowledge_item_id, question_type, body, explanation, difficulty,
               required_selection_count, shuffle_enabled, status, content_hash, created, modified)
            SELECT question_id, 2, knowledge_item_id, question_type, '新版のテスト用問題', explanation, difficulty,
               required_selection_count, shuffle_enabled, status, content_hash, created, modified
            FROM question_versions WHERE id=@old;
            SET @new = LAST_INSERT_ID();
            INSERT INTO question_choices (question_version_id, code, body, is_correct, explanation, sort_order, created, modified)
            SELECT @new, code, body, NOT is_correct, explanation, sort_order, created, modified
            FROM question_choices WHERE question_version_id=@old;
            INSERT INTO exam_questions (exam_version_id, question_id, question_version_id, status, sort_order, created, modified)
            VALUES (@exam, @question, @new, 'ACTIVE', 11, UTC_TIMESTAMP(), UTC_TIMESTAMP());
            {fictional_metadata('v.id = @new')}
            COMMIT;""")
        query("UPDATE questions SET status='SUSPENDED' WHERE code='practice-example-2'")
        try:
            item = api(device, pinned_path + f"/items/{pinned['position']}")["item"]
            assert item["choices"] == pinned["choices"] and item["question_version"] == 1
            api(device, pinned_path + f"/items/{to_stop['position']}", status=410)
            excluded = to_stop["position"]
            start_at = excluded - 1 if excluded > 1 else 2
            pinned_page, _ = device
            pinned_url = origin + "/mock-test/" + pinned_test["session_id"]
            assert pinned_page.goto(pinned_url).ok
            if api(device, pinned_path)["current_position"] != start_at:
                state_label = "回答済み" if start_at == pinned["position"] else "未回答"
                pinned_page.locator(".practice-number-list").get_by_role(
                    "button", name=f"{start_at}問目 {state_label}", exact=True).click()
            previous = next((n for n in range(start_at - 1, 0, -1) if n != excluded), None)
            following = next((n for n in range(start_at + 1, len(slots) + 1) if n != excluded), None)
            check_navigation(pinned_page, previous, following)
            pinned_test = api(owner, pinned_path)
            pinned_result = api(owner, pinned_path + "/submit", "POST", {
                "revision": pinned_test["revision"], "confirmed_unanswered": True,
            })
            assert pinned_result["excluded_count"] == 1 and pinned_result["correct_count"] == 1
            assert pinned_result["answered_count"] == 1
            assert pinned_page.goto(pinned_url + f"/explanation/{start_at}").ok
            check_navigation(pinned_page, str(previous) if previous else None, str(following) if following else "result")
        finally:
            query("UPDATE questions SET status='PUBLISHED' WHERE code='practice-example-2'")

        all_stopped = start(owner, 10)
        stopped_path = "/learning-sessions/" + all_stopped["session_id"]
        query("UPDATE exam_versions SET status='SUSPENDED' WHERE id=(SELECT exam_version_id FROM learning_sessions "
              f"WHERE id='{all_stopped['session_id']}')")
        try:
            score = api(owner, stopped_path + "/submit", "POST", {
                "revision": all_stopped["revision"], "confirmed_unanswered": False,
            })
            assert score["denominator"] == 0 and score["accuracy"] is None
            assert score["status"] == "TERMINATED" and score["excluded_count"] == score["question_count"]
        finally:
            query("UPDATE exam_versions SET status='PUBLISHED' WHERE id=(SELECT exam_version_id FROM learning_sessions "
                  f"WHERE id='{all_stopped['session_id']}')")
        domain_rows = query(f"""
            SELECT i.exam_question_id, d.exam_domain_id FROM learning_session_items i
            JOIN exam_question_domains d ON d.exam_question_id=i.exam_question_id
            WHERE i.learning_session_id='{sid}' AND i.position=1
        """)
        assert domain_rows
        for relation in domain_rows.splitlines():
            inclusion, domain = map(int, relation.split())
            query(f"DELETE FROM exam_question_domains WHERE exam_question_id={inclusion} AND exam_domain_id={domain}")
        assert api(owner, path + "/result") == score_before_catalog_change
        print("GAP-002 exact grading, order, fixed versions and stopped slots passed")

        print("GAP-002 MySQL worker races and commit recovery passed")

        # Import a completed guest test and a paused test containing a draft in the same transfer.
        completed = start(guest, 20)
        completed_id = completed["session_id"]
        completed_path = "/learning-sessions/" + completed_id
        item = api(guest, completed_path + "/items/1")["item"]
        completed = api(guest, completed_path + "/drafts/1", "PUT", {
            "revision": completed["revision"], "selected_choice_ids": correct_ids(item), "confidence": "HIGH",
        })
        transferred_score = api(guest, completed_path + "/submit", "POST", {
            "revision": completed["revision"], "confirmed_unanswered": True,
        })
        ordinary = api(guest, "/learning-sessions", "POST", {
            "certification_code": "sample-ai", "exam_version_code": "2026", "mode": "SINGLE_QUESTION",
            "question_code": "practice-example-3", "question_count": 1,
        })
        ordinary_id = ordinary["session_id"]
        ordinary_path = "/learning-sessions/" + ordinary_id
        ordinary_item = api(guest, ordinary_path + "/items/1")["item"]
        response = api_request(page.context, origin, ordinary_path + "/answers", "POST", {
            "revision": ordinary["revision"], "answer_id": uuid4(), "position": 1,
            "selected_choice_ids": correct_ids(ordinary_item), "confidence": None,
        }, guest[1])
        assert response.ok, response.text()
        stored = json.loads(subprocess.check_output(
            ["php", str(Path(__file__).with_name("guest-state.php")), str(migration_file)], text=True,
        ))
        source_result = stored["sessions"][completed_id]["test_result"]
        source_answer = stored["sessions"][completed_id]["answers"]["1"]

        pending = start(guest, 10)
        pending_id = pending["session_id"]
        pending_path = "/learning-sessions/" + pending_id
        item = api(guest, pending_path + "/items/1")["item"]
        choices = [choice["id"] for choice in item["choices"][:item["required_selection_count"] or 1]]
        pending = api(guest, pending_path + "/drafts/1", "PUT", {
            "revision": pending["revision"], "selected_choice_ids": choices, "confidence": "NORMAL",
        })
        api(guest, pending_path + "/pause", "POST", {"revision": pending["revision"]})
        page.context.add_cookies([{"name": "cw_member", "value": tokens["owner"], "url": origin}])
        assert page.goto(origin + "/account/history-migration").ok
        page.get_by_role("button", name="学習履歴を引き継ぐ").click()
        assert "/account/history-migration/" in page.url
        assert api(owner, guest_path + "/result") == guest_score
        assert api(owner, completed_path + "/result") == transferred_score
        assert query(f"SELECT id FROM test_results WHERE learning_session_id='{completed_id}'") == source_result["id"]
        assert query(f"SELECT id FROM answers WHERE learning_session_id='{completed_id}'") == source_answer["id"]
        assert query(f"SELECT COUNT(*) FROM answers WHERE learning_session_id='{completed_id}' AND confidence='HIGH'") == "1"
        assert query(f"SELECT COUNT(*) FROM answers WHERE learning_session_id='{ordinary_id}'") == "1"
        assert query(f"""SELECT learning_session_id FROM answers
                         WHERE learning_session_id IN ('{completed_id}','{ordinary_id}')
                         ORDER BY answered_at, accepted_sequence""").splitlines() == [completed_id, ordinary_id]
        migrated = api(device, pending_path)
        assert migrated["status"] == "PAUSED"
        api(device, pending_path + "/resume", "POST", {"revision": migrated["revision"]})
        item = api(device, pending_path + "/items/1")["item"]
        assert item["selected_choice_ids"] == sorted(choices, key=int) and item["confidence"] == "NORMAL"
        assert query(f"SELECT COUNT(*) FROM answers WHERE learning_session_id='{pending_id}'") == "0"
        assert query(f"SELECT COUNT(*) FROM test_results WHERE learning_session_id='{guest_id}'") == "1"
        owner_page = owner[0]
        assert owner_page.goto(origin + f"/mypage/history?session={completed_id}&mode=MOCK_TEST").ok
        expect(owner_page.get_by_role("heading", name="学習履歴詳細")).to_be_visible()
        expect(owner_page.get_by_text("実力テスト", exact=False).first).to_be_visible()
        assert owner_page.goto(origin + "/mypage/history?mode=MOCK_TEST").ok
        expect(owner_page.get_by_role("link", name="実力テスト結果").first).to_be_visible()
        # Verify that the requested counts work without shortage using a larger isolated catalog.
        bulk_catalog(container, count=55, test_enabled=True)
        for count in (10, 20, 50):
            started = api(owner, "/learning-sessions", "POST", {
                "certification_code": "sample-ai", "exam_version_code": "bulk",
                "mode": "MOCK_TEST", "question_count": count,
            })
            assert started["question_count"] == count
            assert query(f"SELECT COUNT(*) FROM learning_session_items WHERE learning_session_id='{started['session_id']}'") == str(count)
        old_setup = origin + SETUP.replace("exam_version_code=2026", "exam_version_code=2025")
        assert page.goto(old_setup).status == 409
        expect(page.get_by_role("link", name="資格詳細へ")).to_have_attribute("href", "/certifications/sample-ai")
        designate = """UPDATE certifications c JOIN exam_versions e ON e.certification_id=c.id
            SET c.default_exam_version_id=e.id WHERE c.code='sample-ai' AND e.code='{}'"""
        query(designate.format("2025"))
        try:
            assert page.goto(old_setup).ok
            expect(page.get_by_text("この試験版では実力テストを実施できません。")).to_be_visible()
        finally:
            query(designate.format("2026"))

        query("UPDATE exam_versions SET test_enabled=1 WHERE certification_id="
              "(SELECT id FROM certifications WHERE code='sample-empty')")
        assert page.goto(origin + SETUP.replace("sample-ai", "sample-empty")).ok
        expect(page.get_by_text("出題できる問題がありません。")).to_be_visible()
        api(owner, "/learning-sessions", "POST", {
            "certification_code": "sample-empty", "exam_version_code": "2026",
            "mode": "MOCK_TEST", "question_count": 20,
        }, status=409)

        abandoned = start(owner, 10)
        abandoned_path = "/learning-sessions/" + abandoned["session_id"]
        abandoned = api(owner, abandoned_path + "/terminate", "POST", {"revision": abandoned["revision"]})
        assert abandoned["status"] == "TERMINATED" and abandoned["end_reason"] == "USER_TERMINATED"
        api(owner, abandoned_path + "/resume", "POST", {"revision": abandoned["revision"]}, status=409)
        assert query(f"SELECT COUNT(*) FROM test_results WHERE learning_session_id='{abandoned['session_id']}'") == "0"

        before_files = set(storage.glob("sess_*"))
        failed_guest = learner()
        failed_start = start(failed_guest, 10)
        failure_path = "/learning-sessions/" + failed_start["session_id"]
        [guest_file] = set(storage.glob("sess_*")) - before_files
        before = guest_file.read_bytes()
        guest_submission = {"revision": failed_start["revision"], "confirmed_unanswered": True}
        original_permissions = storage.stat().st_mode & 0o777
        try:
            storage.chmod(0o500)
            api(failed_guest, failure_path + "/submit", "POST", guest_submission, status=503)
        finally:
            storage.chmod(original_permissions)
        assert guest_file.read_bytes() == before
        assert api(failed_guest, failure_path + "/submit", "POST", guest_submission)["accuracy"] == 0
        expired_guest = learner()
        expired = start(expired_guest, 10)
        expired_path = "/learning-sessions/" + expired["session_id"] + "/submit"
        payload = {"revision": expired["revision"], "confirmed_unanswered": True}
        old = prepared(expired_guest, expired_path, "POST", payload, "operation-deadline")
        # Issue timestamps come from MySQL; a future DB clock must reject this valid signature.
        issued = expired_guest[0].context.request.post(origin + "/api/v1/operation-contexts", data={
            "operation": "submit", "target": {"session_id": expired["session_id"]},
        }, headers={key: value for key, value in old.header_items() if key in ("X-csrf-token", "X-actor-context")})
        assert issued.status == 201, issued.text()
        validator(spec, "/api/v1/operation-contexts", "post", 201).validate(issued.json())
        deadline = int(datetime.fromisoformat(issued.json()["data"]["expires_at"]).timestamp()) + 1
        old.add_header("X-History-Test-Time", str(deadline))
        assert send(old)[0] == 409
        capped = learner()
        cap_pause = start(capped, 10)
        cap_pause_path = "/learning-sessions/" + cap_pause["session_id"]
        item = api(capped, cap_pause_path + "/items/1")["item"]
        cap_pause = api(capped, cap_pause_path + "/drafts/1", "PUT", {
            "revision": cap_pause["revision"], "selected_choice_ids": correct_ids(item), "confidence": "LOW",
        })
        api(capped, cap_pause_path + "/pause", "POST", {"revision": cap_pause["revision"]})
        cap_submit = start(capped, 10)
        cap_submit_id = cap_submit["session_id"]
        cap_submit_path = "/learning-sessions/" + cap_submit_id
        item = api(capped, cap_submit_path + "/items/1")["item"]
        cap_submit = api(capped, cap_submit_path + "/drafts/1", "PUT", {
            "revision": cap_submit["revision"], "selected_choice_ids": correct_ids(item), "confidence": None,
        })
        [cap_file] = [file for file in storage.glob("sess_*") if cap_submit_id.encode() in file.read_bytes()]
        evicted = uuid4()
        subprocess.run(["php", str(Path(__file__).with_name("guest-state.php")), str(cap_file), "fill-history", evicted],
                       stdout=subprocess.DEVNULL, check=True)
        cap_score = api(capped, cap_submit_path + "/submit", "POST", {
            "revision": cap_submit["revision"], "confirmed_unanswered": True,
        })
        assert cap_score["answered_count"] == 1 and evicted.encode() not in cap_file.read_bytes()
        assert api(capped, cap_pause_path)["status"] == "PAUSED"
        cap_race = start(capped, 10)
        cap_race_id = cap_race["session_id"]
        guest_submit = prepared(capped, f"/learning-sessions/{cap_race_id}/submit", "POST", {
            "revision": cap_race["revision"], "confirmed_unanswered": True,
        }, "observe-worker")
        cap_page = capped[0]
        cap_page.context.add_cookies([{"name": "cw_member", "value": tokens["owner"], "url": origin}])
        assert cap_page.goto(origin + "/account/history-migration").ok
        form = cap_page.locator('form[action="/account/history-migration"]').evaluate(
            "form => Object.fromEntries(new FormData(form))"
        )
        cookies = cap_page.context.cookies()
        migration_headers = {
            "Cookie": "; ".join(f"{cookie['name']}={cookie['value']}" for cookie in cookies),
            "Content-Type": "application/json",
            "X-CSRF-Token": unquote(next(cookie["value"] for cookie in cookies if cookie["name"] == "csrfToken")),
            "X-Actor-Context": form["operation_context"],
            "X-History-Test-Fault": "hold-commit",
        }
        migration_body = {"consent": True, "snapshot_id": form["snapshot_id"], "operation_id": form["operation_id"]}
        migration = Request(origin + "/api/v1/history-migrations",
                            json.dumps(migration_body).encode(), migration_headers, method="POST")
        for marker in ("history-commit-ready", "history-commit-release", "history-observe-worker"):
            (sandbox / marker).unlink(missing_ok=True)
        with ThreadPoolExecutor(max_workers=2) as workers:
            winner = workers.submit(send, migration)
            try:
                wait_for("history-commit-ready")
                contender = workers.submit(send, guest_submit)
                wait_for("history-observe-worker")
                assert not contender.done()
            finally:
                (sandbox / "history-commit-release").touch()
            status, migration_result = winner.result()
            assert status == 200 and migration_result["data"]["migrated_counts"]["tests"] == 3
            assert contender.result()[0] in (404, 410), contender.result()
        assert api(owner, cap_submit_path + "/result") == cap_score
        assert api(device, cap_pause_path)["status"] == "PAUSED"
        assert query(f"SELECT COUNT(*) FROM test_results WHERE learning_session_id='{cap_race_id}'") == "0"
        # A cleanup error, followed by a guest draft change, must preserve only the changed guest copy.
        cleanup_guest = learner()
        cleanup_test = start(cleanup_guest, 10)
        cleanup_id = cleanup_test["session_id"]
        cleanup_path = "/learning-sessions/" + cleanup_id
        selected_item = api(cleanup_guest, cleanup_path + "/items/1")["item"]
        original_choices = correct_ids(selected_item)
        cleanup_test = api(cleanup_guest, cleanup_path + "/drafts/1", "PUT", {
            "revision": cleanup_test["revision"], "selected_choice_ids": original_choices, "confidence": "LOW",
        })
        changed_draft = prepared(cleanup_guest, cleanup_path + "/drafts/1", "PUT", {
            "revision": cleanup_test["revision"], "selected_choice_ids": [], "confidence": None,
        }, None)
        guest_cookie = next(cookie for cookie in cleanup_guest[0].context.cookies() if cookie["name"] == "cw_guest")
        cleanup_page = cleanup_guest[0]
        cleanup_page.context.add_cookies([{"name": "cw_member", "value": tokens["owner"], "url": origin}])
        assert cleanup_page.goto(origin + "/account/history-migration").ok
        form = cleanup_page.locator('form[action="/account/history-migration"]').evaluate(
            "form => Object.fromEntries(new FormData(form))"
        )
        cookies = cleanup_page.context.cookies()
        headers = {
            "Cookie": "; ".join(f"{cookie['name']}={cookie['value']}" for cookie in cookies),
            "Content-Type": "application/json",
            "X-CSRF-Token": unquote(next(cookie["value"] for cookie in cookies if cookie["name"] == "csrfToken")),
            "X-Actor-Context": form["operation_context"],
        }
        body = json.dumps({"consent": True, "snapshot_id": form["snapshot_id"],
                           "operation_id": form["operation_id"]}).encode()
        cleanup_url = origin + "/api/v1/history-migrations"
        for marker in ("history-commit-ready", "history-commit-release"):
            (sandbox / marker).unlink(missing_ok=True)
        with ThreadPoolExecutor(max_workers=1) as workers:
            migration = workers.submit(send, Request(cleanup_url, body,
                                       headers | {"X-History-Test-Fault": "hold-commit"}, method="POST"))
            try:
                wait_for("history-commit-ready")
                storage.chmod(0o500)
                (sandbox / "history-commit-release").touch()
                status, result = migration.result()
                assert status == 200 and result["data"]["guest_cleanup_pending"]
            finally:
                (sandbox / "history-commit-release").touch()
                storage.chmod(original_permissions)
        assert send(changed_draft)[0] == 200
        status, replay = send(Request(cleanup_url, body, headers, method="POST"))
        assert status == 200 and not replay["data"]["guest_cleanup_pending"]
        assert replay["data"]["migration_id"] == result["data"]["migration_id"]
        assert api(owner, cleanup_path + "/items/1")["item"]["selected_choice_ids"] == original_choices
        guest_copy = browser.new_context()
        guest_copy.add_cookies([guest_cookie])
        guest_page = guest_copy.new_page()
        assert guest_page.goto(origin + SETUP).ok
        guest_actor = guest_page.locator('input[name=actor]').input_value()
        assert api((guest_page, guest_actor), cleanup_path + "/items/1")["item"]["selected_choice_ids"] == []
        other[0].context.add_cookies([guest_cookie])
        assert other[0].goto(origin + "/account/history-migration").ok
        expect(other[0].get_by_role("button", name="学習履歴を引き継ぐ")).to_have_count(0)
        print("GAP-002 requested counts, disabled setup and guest file failure passed")
        print("GAP-002 member draft, rollback, replay, cross-device and immutable score passed")


if __name__ == "__main__":
    run(*sys.argv[1:])
