"""Run the official mock test routes with Chromium, isolated MySQL and separate member devices."""
from concurrent.futures import ThreadPoolExecutor
import json
from pathlib import Path
import sys
from threading import Barrier
from urllib.error import HTTPError
from urllib.request import Request, urlopen

from playwright.sync_api import expect, sync_playwright

from browser import api_request, signed_update, sql, uuid4

SETUP = "/mock-test/setup?certification_code=sample-ai&exam_version_code=2026"


def run(origin, container, executable, fixture):
    tokens = json.loads(Path(fixture).read_text())

    def query(statement):
        return sql(container, statement).strip()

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
            return response.json().get("data")

        def start(learner, count):
            data = {"certification_code": "sample-ai", "exam_version_code": "2026",
                    "mode": "MOCK_TEST", "question_count": count}
            api(learner, "/learning-sessions", "POST", data, status=409)
            data["accept_adjusted_count"] = True
            return api(learner, "/learning-sessions", "POST", data)

        guest = learner()
        owner = learner(tokens["owner"])
        device = learner(tokens["device"])
        other = learner(tokens["other"])
        page, _ = guest
        expect(page.locator('select[name=question_count]')).to_have_value("20")
        page.get_by_role("button", name="実力テストを開始").click()
        expect(page.get_by_role("heading", name="出題数の確認")).to_be_visible()
        page.get_by_role("button", name="問で開始").click()
        guest_id = page.url.rsplit("/", 1)[-1]
        guest_path = "/learning-sessions/" + guest_id
        state = api(guest, guest_path)
        assert state["mode"] == "MOCK_TEST" and state["question_count"] >= 2
        item = api(guest, guest_path + "/items/1")
        assert item["explanation"] is None
        assert "correct_choice_ids" not in page.content()
        assert page.request.get(origin + f"/mock-test/{guest_id}/explanation/1").status == 404
        assert page.evaluate("document.documentElement.scrollWidth === window.innerWidth")
        page.get_by_role("button", name="次の問題").focus()
        with page.expect_navigation() as navigation:
            page.keyboard.press("Enter")
        assert navigation.value.ok, (navigation.value.status, page.locator("main").inner_text())
        assert api(guest, guest_path)["current_position"] == 2
        page.get_by_role("button", name="中断", exact=True).click()
        page.goto(origin + "/mock-test/" + guest_id)
        page.get_by_role("button", name="再開", exact=True).click()
        page.get_by_text("提出内容を確認", exact=True).click()
        page.get_by_label("未回答の問題があることを確認しました").check()
        page.get_by_role("button", name="提出する", exact=True).click()
        expect(page.get_by_role("heading", name="実力テスト結果")).to_be_visible()
        guest_score = api(guest, guest_path + "/result")
        assert guest_score["accuracy"] == 0 and guest_score["answered_count"] == 0
        assert api(guest, guest_path + "/items/1")["explanation"]["is_correct"] is None
        assert query(f"SELECT COUNT(*) FROM learning_sessions WHERE id='{guest_id}'") == "0"
        print("GAP-002 guest SSR and API passed")

        state = start(owner, 50)
        sid = state["session_id"]
        path = "/learning-sessions/" + sid
        api(other, path, status=404)
        api(guest, path, status=404)
        items = [api(owner, path + f"/items/{i}") for i in range(1, state["question_count"] + 1)]
        codes = [entry["item"]["question_code"] for entry in items]
        assert len(codes) == len(set(codes)) and all(entry["explanation"] is None for entry in items)
        first = items[0]["item"]
        correct = query(f"""
            SELECT qc.id FROM question_choices qc JOIN question_versions qv ON qv.id=qc.question_version_id
            JOIN questions q ON q.id=qv.question_id
            WHERE q.code='{first['question_code']}' AND qv.version_no={first['question_version']} AND qc.is_correct=1
            ORDER BY qc.id
        """).splitlines()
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
            assert api(device, path)["revision"] == state["revision"]
        finally:
            query("DROP TRIGGER gap002_fail")
        score = api(device, path + "/submit", "POST", submission)
        assert score == api(owner, path + "/submit", "POST", submission)
        assert score["correct_count"] == 1 and score["unanswered_count"] == state["question_count"] - 1
        assert score["denominator"] == state["question_count"] and score["domains"]
        assert query(f"SELECT COUNT(*) FROM answers WHERE learning_session_id='{sid}'") == "1"
        assert query(f"SELECT COUNT(*) FROM test_results WHERE learning_session_id='{sid}'") == "1"
        api(device, path + "/submit", "POST", {"revision": state["revision"] + 1, "confirmed_unanswered": True}, status=409)
        api(device, draft_path, "PUT", {"revision": state["revision"] + 1,
                                       "selected_choice_ids": correct, "confidence": None}, status=409)
        query(f"UPDATE questions SET status='SUSPENDED' WHERE code='{first['question_code']}'")
        try:
            assert api(owner, path + "/result") == score
            api(owner, path + "/items/1", status=410)
        finally:
            query(f"UPDATE questions SET status='PUBLISHED' WHERE code='{first['question_code']}'")
        # Two devices submit separate signed operations on the same revision.
        race = start(owner, 10)
        race_path = "/learning-sessions/" + race["session_id"] + "/submit"
        gate = Barrier(2)
        requests = []
        for participant in (owner, device):
            participant_page, actor = participant
            payload = {"operation_id": uuid4(), "revision": race["revision"], "confirmed_unanswered": True}
            headers, failure = signed_update(participant_page.context, origin, race_path, "POST", payload, actor)
            assert failure is None
            headers["Cookie"] = "; ".join(f"{c['name']}={c['value']}" for c in participant_page.context.cookies())
            headers["Content-Type"] = "application/json"
            requests.append(Request(origin + "/api/v1" + race_path, json.dumps(payload).encode(), headers, method="POST"))

        def concurrent_submit(request):
            gate.wait(timeout=5)
            try:
                with urlopen(request, timeout=20) as response:
                    return response.status
            except HTTPError as error:
                return error.code

        with ThreadPoolExecutor(max_workers=2) as executor:
            assert sorted(executor.map(concurrent_submit, requests)) == [200, 409]
        assert query(f"SELECT COUNT(*) FROM test_results WHERE learning_session_id='{race['session_id']}'") == "1"

        # Import a completed guest test and a paused test containing a draft in the same transfer.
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
        migrated = api(device, pending_path)
        assert migrated["status"] == "PAUSED"
        api(device, pending_path + "/resume", "POST", {"revision": migrated["revision"]})
        item = api(device, pending_path + "/items/1")["item"]
        assert item["selected_choice_ids"] == sorted(choices, key=int) and item["confidence"] == "NORMAL"
        assert query(f"SELECT COUNT(*) FROM answers WHERE learning_session_id='{pending_id}'") == "0"
        assert query(f"SELECT COUNT(*) FROM test_results WHERE learning_session_id='{guest_id}'") == "1"
        print("GAP-002 member draft, rollback, replay, cross-device and immutable score passed")


if __name__ == "__main__":
    run(*sys.argv[1:])
