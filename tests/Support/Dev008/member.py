"""Exercise the REV-02 member application through HTTP with isolated MySQL."""
from hashlib import sha256
import json
import subprocess
from pathlib import Path
import sys
from urllib.parse import parse_qs, unquote, urlparse

from playwright.sync_api import expect, sync_playwright
import yaml

from browser import api_request, check_answer_choices, choice_order, mysql, signed_update, sql, uuid4
from rev02 import API03, API04, EXAMPLE, FORMATS, SETUP, VERIFIED, V1, publish_new_fixture, setup_media, validator


def run(origin, spec_path, container, executable, fixture_path, output_path):
    spec = yaml.safe_load(Path(spec_path).read_text())
    assert {"date-time", "uri", "uuid"} <= FORMATS.checkers.keys()
    tokens = json.loads(Path(fixture_path).read_text())
    output = Path(output_path)
    output.mkdir(parents=True, exist_ok=True)
    setup_media(container)

    def checked(response, method="get", status=200):
        assert response.status == status, (response.status, response.text())
        data = response.json()
        validator(spec, API03 if method == "get" else API04, method, status).validate(data)
        return data.get("data", data.get("error"))

    def total(query):
        return int(sql(container, query).strip())

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=executable, args=["--no-sandbox"])

        def learner(kind=None):
            context = browser.new_context()
            if kind is not None:
                context.add_cookies([{"name": "cw_member", "value": tokens[kind], "url": origin, "httpOnly": True}])
            page = context.new_page()
            page.goto(origin + SETUP)
            return context, page, page.locator('input[name="actor"]').input_value()

        owner, page, actor = learner("owner")
        device, device_page, device_actor = learner("device")
        stranger, stranger_page, other_actor = learner("other")
        guest, guest_page, guest_actor = learner()

        def begin(code="practice-example-1"):
            page.goto(origin + "/questions/" + code)
            page.get_by_role("button", name="この問題を解く").click()
            app_url = page.url
            exercise = app_url.rsplit("/", 1)[-1]
            assert total(f"SELECT COUNT(*) FROM learning_sessions WHERE id='{exercise}'") == 1
            return app_url, "/learning-sessions/" + exercise, exercise

        def item(path, status=200, ctx=owner, context=actor):
            return checked(api_request(ctx, origin, path + "/items/1", actor=context), status=status)

        def submit(path, payload, status=200, ctx=owner, context=actor):
            return checked(api_request(ctx, origin, path + "/answers", "POST", payload, context), "post", status)

        def selection(before, index=0):
            snapshot = before["item"]
            return {"answer_id": uuid4(), "position": 1, "revision": snapshot["revision"],
                    "selected_choice_ids": [snapshot["choices"][index]["id"]], "confidence": "HIGH"}

        # The configured account route performs PKCE and state verification.
        guest_page.goto(origin + "/account/login")
        expect(guest_page.get_by_role("button", name="Google でログイン")).to_be_visible()
        login_csrf = next(cookie["value"] for cookie in guest.cookies() if cookie["name"] == "csrfToken")
        oauth = guest.request.post(origin + "/account/login/start", headers={"X-CSRF-Token": unquote(login_csrf)},
                                   form={"account_context": guest_page.locator('input[name="account_context"]').input_value()},
                                   max_redirects=0)
        assert oauth.status == 303, (oauth.status, oauth.text())
        authorization = urlparse(oauth.headers["location"])
        query = parse_qs(authorization.query)
        assert authorization.hostname == "accounts.google.com"
        assert query["scope"] == ["openid email"] and query["code_challenge_method"] == ["S256"]
        assert len(query["state"][0]) == 64 and "nonce" in query
        invalid = guest.request.get(origin + "/account/login/callback?state=wrong&code=unused", max_redirects=0)
        assert invalid.status == 303 and not any(cookie["name"] == "cw_member" for cookie in guest.cookies())
        assert total("SELECT COUNT(*) FROM members") == 2

        app_url, path, exercise = begin()
        first = item(path)
        assert first["explanation"] is None
        assert "question-choice-result" not in page.content()
        order = choice_order(page.locator("#question-answer .ui-choices").first.locator("input"))
        assert page.request.get(app_url + "/explanation/1").status == 404
        assert page.request.get(app_url + "/media/1/explanation-diagram").status == 404
        expect(page.get_by_role("img", name="問題図")).to_be_visible()
        assert item(path, ctx=device, context=device_actor) == first
        for other, outsider, other_page in [(stranger, other_actor, stranger_page), (guest, guest_actor, guest_page)]:
            assert item(path, 404, ctx=other, context=outsider)["code"] == "NOT_FOUND"
            assert submit(path, selection(first), 404, ctx=other, context=outsider)["code"] == "NOT_FOUND"
            assert other_page.request.get(app_url + "/explanation/1").status == 404
            assert other_page.request.get(app_url + "/media/1/problem-diagram").status == 404
        assert item(path, 403, ctx=stranger, context=actor)["code"] == "ACCESS_DENIED"

        pinned = sql(container, f"""SELECT s.exam_version_id,i.exam_question_id,i.question_version_id
            FROM learning_sessions s JOIN learning_session_items i ON i.learning_session_id=s.id
            WHERE s.id='{exercise}'""").strip()
        assert pinned.endswith("\t" + str(total(f"SELECT {V1}")))
        publish_new_fixture(container)
        assert item(path) == first
        assert total(f"""SELECT COUNT(*) FROM learning_session_items i JOIN exam_questions q ON q.id=i.exam_question_id
            WHERE i.learning_session_id='{exercise}' AND q.status='SUPERSEDED'""") == 1

        data = selection(first)
        sql(container, "ALTER TABLE answers ADD CONSTRAINT rev02_write_failure CHECK (confidence <> 'HIGH');")
        try:
            assert submit(path, data, 503)["code"] == "SERVICE_UNAVAILABLE"
            assert item(path) == first
            assert total(f"SELECT COUNT(*) FROM answers WHERE learning_session_id='{exercise}'") == 0
            assert page.request.get(app_url + "/explanation/1").status == 404
            page.goto(app_url)
            page.locator("#question-answer .ui-choices input").first.check()
            page.get_by_role("radio", name="高い").check()
            with page.expect_response(lambda r: r.request.method == "POST") as failed_ssr:
                page.get_by_role("button", name="回答する").click()
            assert failed_ssr.value.status == 503
            expect(page.locator("#question-answer .ui-choices input").first).to_be_checked()
            assert total(f"SELECT COUNT(*) FROM answers WHERE learning_session_id='{exercise}'") == 0
        finally:
            sql(container, "ALTER TABLE answers DROP CHECK rev02_write_failure;")
        print("AC06 member: MySQL rejected INSERT; answers, slot status and revision rolled back")

        csrf = next(cookie["value"] for cookie in owner.cookies() if cookie["name"] == "csrfToken")

        def fault(payload, kind):
            headers, failure = signed_update(owner, origin, path + "/answers", "POST", payload, actor)
            assert failure is None, failure.text()
            return owner.request.post(origin + "/api/v1" + path + "/answers", data=payload,
                                      headers=headers | {"X-REV02-TEST-FAULT": kind})

        assert checked(fault(data, "member-commit"), "post", 503)["code"] == "SERVICE_UNAVAILABLE"
        assert Path(fixture_path).with_name("rev02-commit-disconnected").read_text() == "1"
        assert item(path) == first
        assert total(f"SELECT COUNT(*) FROM answers WHERE learning_session_id='{exercise}'") == 0
        assert total(f"""SELECT COUNT(*) FROM operation_receipts r JOIN members m ON m.id=r.member_id
            WHERE m.google_sub='rev02-member-owner' AND r.operation_uuid='{data['answer_id']}'""") == 0
        assert page.request.get(app_url + "/explanation/1").status == 404
        print("AC06 member: MySQL disconnected immediately before PDO COMMIT; no response disclosure or saved rows")

        assert checked(fault(data, "after-answer"), "post", 500)["code"] == "INTERNAL_ERROR"
        member_view = item(path, ctx=device, context=device_actor)
        recovered = submit(path, data)
        assert recovered["explanation"] == member_view["explanation"]
        assert recovered["explanation"]["verified_at"] == VERIFIED and recovered["explanation"]["is_correct"]
        assert member_view["item"]["item_status"] == "ANSWERED"
        assert member_view["item"]["question_version"] == 1
        assert total(f"SELECT COUNT(*) FROM answers WHERE learning_session_id='{exercise}'") == 1
        assert submit(path, selection(first, 1) | {"answer_id": data["answer_id"]}, 409)["code"] == "REVISION_CONFLICT"
        assert item(path) == member_view
        assert item(path, 404, ctx=stranger, context=other_actor)["code"] == "NOT_FOUND"
        assert item(path, 404, ctx=guest, context=guest_actor)["code"] == "NOT_FOUND"
        sql(container, f"""DELETE r FROM operation_receipts r JOIN members m ON m.id=r.member_id
            WHERE m.google_sub='rev02-member-owner' AND r.operation_uuid='{data['answer_id']}';""")
        assert submit(path, data)["explanation"] == member_view["explanation"]
        assert total(f"SELECT COUNT(*) FROM answers WHERE learning_session_id='{exercise}'") == 1
        page.goto(app_url + "/explanation/1")
        page.reload()
        check_answer_choices(page, order, data["selected_choice_ids"], data["selected_choice_ids"])
        device_page.goto(app_url + "/explanation/1")
        check_answer_choices(device_page, order, data["selected_choice_ids"], data["selected_choice_ids"])
        expect(page.get_by_text("問題検証日 2026年12月1日", exact=False)).to_be_visible()
        expect(page.get_by_role("img", name="解説図", exact=True)).to_be_visible()
        assert page.request.get(app_url + "/media/1/explanation-diagram").ok
        assert stranger_page.request.get(app_url + "/media/1/explanation-diagram").status == 404
        page.evaluate("() => { document.activeElement.blur(); window.scrollTo(0, 0); }")
        page.screenshot(path=output / "member-s010.png", full_page=True)
        (output / "member-api03.json").write_text(json.dumps({"data": member_view}, ensure_ascii=False, indent=2))
        (output / "member-api04.json").write_text(json.dumps({"data": recovered}, ensure_ascii=False, indent=2))
        print("AC01/02/03/05/11/13 member: pinned old version, stored answer and authorized explanation across devices")

        # Real concurrent requests go through different authenticated browser sessions for the same member.
        new_url, new_path, new_id = begin()
        newer = item(new_path)
        assert newer["item"]["question_version"] == 2
        first_write = selection(newer, 0)
        second_write = selection(newer, 1)
        other_csrf = next(cookie["value"] for cookie in device.cookies() if cookie["name"] == "csrfToken")
        requests = []
        for ctx, tab, form, token in [
            (owner, page, first_write, actor), (device, device_page, second_write, device_actor),
        ]:
            proof, failure = signed_update(ctx, origin, new_path + "/answers", "POST", form, token)
            assert failure is None, failure.text()
            tab.evaluate("""args => {
                window.outcome = fetch(args[0], {
                    method: 'POST', headers: {'Content-Type':'application/json',
                    'X-CSRF-Token':args[1], 'X-Actor-Context':args[2], 'X-Operation-Context':args[4]},
                    body:JSON.stringify(args[3])
                }).then(async response => [response.status, await response.json()]);
            }""", [origin + "/api/v1" + new_path + "/answers", proof["X-CSRF-Token"], token, form, proof["X-Operation-Context"]])
            requests.append(tab)
        page.evaluate("""([url, actor]) => {
            window.concurrentState = fetch(url, {headers: {'X-Actor-Context': actor}})
                .then(async response => [response.status, await response.json()]);
        }""", [origin + "/api/v1" + new_path, actor])
        results = [tab.evaluate("() => window.outcome") for tab in requests]
        assert sorted(result[0] for result in results) == [200, 409], results
        assert all("explanation" not in result[1] for result in results if result[0] == 409)
        assert total(f"SELECT COUNT(*) FROM answers WHERE learning_session_id='{new_id}'") == 1
        state_status, concurrent_state = page.evaluate("() => window.concurrentState")
        assert state_status == 200, concurrent_state
        state = concurrent_state["data"]
        assert state["answered_count"] in (0, 1)
        assert state["revision"] == newer["item"]["revision"] + state["answered_count"]
        committed = api_request(owner, origin, new_path, actor=actor).json()["data"]
        assert committed["revision"] == newer["item"]["revision"] + 1 and committed["answered_count"] == 1
        print("AC06/11 member: concurrent requests from two devices produced one accepted answer")

        # Multi-slot practice uses the same formal endpoints and can resume on a different device.
        started = api_request(owner, origin, "/learning-sessions", "POST", {
            "operation_id": uuid4(), "certification_code": "sample-ai", "exam_version_code": "2026",
            "mode": "PRACTICE", "question_count": 5, "order": "REGISTERED",
        }, actor)
        assert started.ok, started.text()
        normal = "/learning-sessions/" + started.json()["data"]["session_id"]
        answered = submit(normal, selection(item(normal)))
        pause_id = uuid4()
        for action in ("pause", "resume"):
            mutation = {"operation_id": pause_id if action == "pause" else uuid4(),
                        "revision": answered["session"]["revision"]}
            response = api_request(device, origin, normal + "/" + action, "POST", mutation, device_actor)
            if action == "pause":
                pause_id = mutation["operation_id"]
            assert response.ok, response.text()
            answered = {"session": response.json()["data"]}
        assert item(normal, ctx=device, context=device_actor)["explanation"] is not None
        current_question = item(normal)["item"]["question_code"]
        bookmark_path = "/bookmarks/" + current_question
        registration = {"operation_id": uuid4()}
        bookmark = api_request(owner, origin, bookmark_path, "PUT", registration, actor)
        assert bookmark.ok and item(normal, ctx=device, context=device_actor)["item"]["bookmarked"]
        validator(spec, "/api/v1/bookmarks/{questionCode}", "put", 200).validate(bookmark.json())
        public_question = origin + "/questions/" + current_question
        assert device_page.goto(public_question).ok
        assert device_page.get_by_text("ブックマーク登録済み", exact=True).is_visible()
        guest = browser.new_context()
        try:
            guest_page = guest.new_page()
            assert guest_page.goto(public_question).ok
            assert guest_page.get_by_text("ブックマーク登録済み", exact=True).count() == 0
        finally:
            guest.close()
        removed = api_request(owner, origin, bookmark_path, "DELETE", {"operation_id": uuid4()}, actor)
        assert removed.ok
        validator(spec, "/api/v1/bookmarks/{questionCode}", "delete", 200).validate(removed.json())
        assert api_request(owner, origin, bookmark_path, "PUT", registration, actor).ok
        assert device_page.reload().ok
        assert device_page.get_by_text("ブックマーク登録済み", exact=True).count() == 0
        print("S017 PASS: member bookmark is shared across devices, hidden from guests and not restored by replay")
        assert total("SELECT COUNT(*) FROM learning_preferences") == 1

        owner_id = total("SELECT id FROM members WHERE google_sub='rev02-member-owner'")
        other_id = total("SELECT id FROM members WHERE google_sub='rev02-member-other'")

        def expire(operation):
            sql(container, f"""UPDATE operation_receipts SET expires_at=UTC_TIMESTAMP(6) - INTERVAL 1 SECOND
                WHERE member_id={owner_id} AND operation_uuid='{operation}';""")

        def conflict(response):
            assert response.status == 409, (response.status, response.text())
            assert response.json()["error"]["code"] == "REVISION_CONFLICT"

        assert api_request(owner, origin, bookmark_path, "DELETE", registration, actor).status == 403
        expire(registration["operation_id"])
        conflict(api_request(owner, origin, bookmark_path, "PUT", registration, actor))
        assert total(f"SELECT COUNT(*) FROM bookmarks WHERE member_id={owner_id}") == 0
        assert api_request(stranger, origin, bookmark_path, "PUT", registration, other_actor).status == 403
        independent = {"operation_id": uuid4()}
        assert api_request(stranger, origin, bookmark_path, "PUT", independent, other_actor).ok
        assert total(f"SELECT COUNT(*) FROM bookmarks WHERE member_id={other_id}") == 1
        assert independent["operation_id"] != registration["operation_id"]

        settings_path = "/learning-preferences/2026"
        settings = {"operation_id": uuid4(), "certification_code": "sample-ai", "domain_codes": [],
                    "question_count": 5, "order": "REGISTERED", "shuffle_choices": False}
        saved = api_request(owner, origin, settings_path, "PUT", settings, actor)
        assert saved.ok, saved.text()
        validator(spec, "/api/v1/learning-preferences/{examCode}", "put", 200).validate(saved.json())
        newer_settings = settings | {"operation_id": uuid4(), "order": "RANDOM"}
        saved = api_request(owner, origin, settings_path, "PUT", newer_settings, actor)
        assert saved.ok, saved.text()
        persisted = sql(container, f"SELECT * FROM learning_preferences WHERE member_id={owner_id}")
        expire(settings["operation_id"])
        conflict(api_request(owner, origin, settings_path, "PUT", settings, actor))
        assert sql(container, f"SELECT * FROM learning_preferences WHERE member_id={owner_id}") == persisted

        shortage = settings | {"operation_id": uuid4(), "exam_version_code": "2026", "mode": "PRACTICE",
                               "question_count": 20}
        offered = api_request(owner, origin, "/learning-sessions", "POST", shortage, actor)
        assert offered.status == 409, offered.text()
        assert total(f"""SELECT COUNT(*) FROM operation_receipts WHERE member_id={owner_id}
            AND operation_uuid='{shortage['operation_id']}' AND operation_type='SHORTAGE'""") == 1
        conflict(api_request(owner, origin, "/learning-sessions", "POST", shortage | {"order": "RANDOM"}, actor))
        expire(shortage["operation_id"])
        session_count = total(f"SELECT COUNT(*) FROM learning_sessions WHERE member_id={owner_id}")
        conflict(api_request(owner, origin, "/learning-sessions", "POST",
                             shortage | {"accept_adjusted_count": True}, actor))
        assert total(f"SELECT COUNT(*) FROM learning_sessions WHERE member_id={owner_id}") == session_count

        payload = first_write if results[0][0] == 200 else second_write
        expire(payload["answer_id"])
        before_expired = api_request(owner, origin, new_path, actor=actor).json()["data"]
        conflict(api_request(owner, origin, new_path + "/answers", "POST", payload, actor))
        assert api_request(owner, origin, new_path, actor=actor).json()["data"] == before_expired
        expire(pause_id)
        active = api_request(owner, origin, normal, actor=actor).json()["data"]
        conflict(api_request(owner, origin, normal + "/pause", "POST",
                             {"operation_id": pause_id, "revision": active["revision"]}, actor))
        assert api_request(owner, origin, normal, actor=actor).json()["data"] == active
        print("GAP-007 PASS: actor-scoped UUID, changed/expired replay and unchanged bookmark, settings and answers")

        def original_grade():
            return sql(container, f"""
                SELECT id, selected_choices, is_correct, confidence, answered_at, accepted_sequence
                FROM answers WHERE learning_session_id='{exercise}';
            """)

        grade = original_grade()
        revision = recovered["session"]["revision"]
        sql(container, f"SET @v={V1}; UPDATE question_versions SET content_hidden=1 WHERE id=@v;")
        assert item(path, 410)["code"] == "CONTENT_SUSPENDED"
        assert page.request.get(app_url + "/media/1/explanation-diagram").status == 410
        assert total(f"""SELECT COUNT(*) FROM answers WHERE learning_session_id='{exercise}'
            AND invalidated_at IS NULL""") == 1
        for suffix, operation in (("", "/api/v1/learning-sessions/{id}"),
                                  ("/result", "/api/v1/learning-sessions/{id}/result")):
            response = api_request(owner, origin, path + suffix, actor=actor)
            assert response.ok, response.text()
            validator(spec, operation, "get", 200).validate(response.json())
            result = response.json()["data"]
            assert result["excluded_count"] == 1 and result["answered_count"] == 0
            if not suffix:
                assert result["revision"] == revision
        assert total(f"SELECT revision FROM learning_sessions WHERE id='{exercise}'") == revision
        assert original_grade() == grade
        assert submit(path, data)["excluded"]
        # Content hiding restricts display and the exercise projection without permanently invalidating the answer.
        assert total(f"""SELECT COUNT(*) FROM answers WHERE learning_session_id='{exercise}'
            AND invalidated_at IS NULL""") == 1
        assert original_grade() == grade
        assert total(f"SELECT revision FROM learning_sessions WHERE id='{exercise}'") == revision + 1
        assert submit(path, data)["excluded"]
        assert total(f"SELECT revision FROM learning_sessions WHERE id='{exercise}'") == revision + 1

        page.goto(origin + "/account/login")
        page.get_by_role("button", name="ログアウト").click()
        assert not any(cookie["name"] == "cw_member" for cookie in owner.cookies())
        assert item(normal, ctx=device, context=device_actor)["explanation"] is not None
        assert page.request.get(new_url + "/explanation/1").status == 404
        print("Member resume, formal stop, per-device logout and guest separation PASS")
        def fixture(operation):
            return subprocess.Popen(["php", str(Path(__file__).with_name("member-fixtures.php")), operation])

        processes = [fixture("register"), fixture("register")]
        assert all(process.wait(timeout=15) == 0 for process in processes)
        assert total("SELECT COUNT(*) FROM members WHERE google_sub='rev0304-racing'") == 1
        assert total("""SELECT COUNT(*) FROM member_sessions s JOIN members m ON m.id=s.member_id
            WHERE m.google_sub='rev0304-racing'""") == 2
        print("REV03-AC04: simultaneous accepted registrations created one member and two sessions")

        invalid, invalid_page, _ = learner()
        invalid.add_cookies([{"name": "cw_member", "value": "5" * 64, "url": origin}])
        assert item(normal, 401, ctx=invalid, context=device_actor)["code"] == "AUTH_REQUIRED"
        assert not any(cookie["name"] == "cw_member" for cookie in invalid.cookies())
        invalid.add_cookies([{"name": "cw_member", "value": "6" * 64, "url": origin}])
        error = invalid_page.goto(origin + "/practice/" + normal.rsplit("/", 1)[-1])
        assert error.status == 401
        expect(invalid_page.get_by_role("link", name="ログイン画面へ")).to_be_visible()
        guest_count = total("SELECT COUNT(*) FROM learning_sessions")
        attempted = api_request(invalid, origin, "/learning-sessions", "POST", {
            "operation_id": uuid4(), "certification_code": "sample-ai", "exam_version_code": "2026",
            "mode": "PRACTICE", "question_count": 5, "order": "REGISTERED",
        }, device_actor)
        assert attempted.status == 403 and total("SELECT COUNT(*) FROM learning_sessions") == guest_count
        print("REV04-AC01/09: missing member cookie record is rejected and stale actor cannot start guest work")

        device_hash = sha256(tokens["device"].encode()).hexdigest()
        predicate = f"token_hash=UNHEX('{device_hash}')"
        raw_time = sql(container, f"SELECT last_accessed_at,expires_at FROM member_sessions WHERE {predicate}")
        # API03 and media never extend the idle window.
        assert item(normal, ctx=device, context=device_actor)["explanation"] is not None
        device_page.request.get(new_url + "/media/1/problem-diagram")
        assert sql(container, f"SELECT last_accessed_at,expires_at FROM member_sessions WHERE {predicate}") == raw_time
        practice_url = origin + "/practice/" + normal.rsplit("/", 1)[-1]
        assert device_page.request.get(practice_url, headers={"Sec-Purpose": "prefetch"}).status == 200
        assert sql(container, f"SELECT last_accessed_at,expires_at FROM member_sessions WHERE {predicate}") == raw_time
        assert device_page.goto(practice_url).status == 200
        refreshed = sql(container, f"SELECT last_accessed_at,expires_at FROM member_sessions WHERE {predicate}")
        assert refreshed.split("\t")[0] > raw_time.split("\t")[0]
        assert refreshed.split("\t")[1] == raw_time.split("\t")[1]
        raw_time = refreshed

        device_page.goto(origin + "/account/login")
        logout_context = device_page.locator('input[name="account_context"]').input_value()
        sql(container, "RENAME TABLE member_sessions TO rev04_unavailable_sessions;")
        try:
            assert item(normal, 503, ctx=device, context=device_actor)["code"] == "SERVICE_UNAVAILABLE"
            assert device_page.request.get(new_url + "/explanation/1").status == 503
            assert device_page.request.get(new_url + "/media/1/problem-diagram").status == 503
            assert device.request.post(origin + "/account/logout", headers={"X-CSRF-Token": unquote(other_csrf)},
                                       form={"account_context": logout_context},
                                       max_redirects=0).status == 503
            assert any(cookie["name"] == "cw_member" for cookie in device.cookies())
            assert total(f"SELECT COUNT(*) FROM answers WHERE learning_session_id='{new_id}'") == 1
        finally:
            sql(container, "RENAME TABLE rev04_unavailable_sessions TO member_sessions;")
        assert sql(container, f"SELECT last_accessed_at,expires_at FROM member_sessions WHERE {predicate}") == raw_time
        assert item(normal, ctx=device, context=device_actor)["explanation"] is not None

        # The test connection alone violates FK checks, producing an orphan that normal DDL rejects.
        old_id = total(f"SELECT member_id FROM member_sessions WHERE {predicate}")
        sql(container, f"SET FOREIGN_KEY_CHECKS=0; UPDATE member_sessions SET member_id=999999 WHERE {predicate}")
        try:
            assert item(normal, 503, ctx=device, context=device_actor)["code"] == "SERVICE_UNAVAILABLE"
            assert total(f"SELECT member_id FROM member_sessions WHERE {predicate}") == 999999
        finally:
            sql(container, f"UPDATE member_sessions SET member_id={old_id} WHERE {predicate}")
        sql(container, f"UPDATE member_sessions SET last_accessed_at=UTC_TIMESTAMP(6)+INTERVAL 1 DAY WHERE {predicate}")
        try:
            assert item(normal, 503, ctx=device, context=device_actor)["code"] == "SERVICE_UNAVAILABLE"
            assert any(cookie["name"] == "cw_member" for cookie in device.cookies())
        finally:
            sql(container, f"UPDATE member_sessions SET last_accessed_at=UTC_TIMESTAMP(6) WHERE {predicate}")
        assert item(normal, ctx=device, context=device_actor)["explanation"] is not None
        print("REV04-AC04/05/06/11/12: invalid dates and references, store outage, logout refusal and recovery")

        device_page.goto(origin + "/questions/practice-example-1")
        device_page.get_by_role("button", name="この問題を解く").click()
        race_url = device_page.url
        race_id = race_url.rsplit("/", 1)[-1]
        race_path = "/learning-sessions/" + race_id
        pending_answer = selection(item(race_path, ctx=device, context=device_actor))
        proof, failure = signed_update(device, origin, race_path + "/answers", "POST", pending_answer, device_actor)
        assert failure is None, failure.text()
        with subprocess.Popen(mysql(container), text=True, stdin=subprocess.PIPE, stdout=subprocess.PIPE) as revoking:
            revoking.stdin.write(f"START TRANSACTION; SELECT 'locked' FROM members WHERE id={old_id} FOR UPDATE;\n")
            revoking.stdin.flush()
            assert revoking.stdout.readline().strip() == "locked"
            device_page.evaluate("""args => {
                window.finished = false;
                window.pending = fetch(args[0], {
                    method: 'POST', headers: {'Content-Type':'application/json',
                    'X-CSRF-Token':args[1], 'X-Actor-Context':args[2], 'X-Operation-Context':args[4]},
                    body:JSON.stringify(args[3])
                }).then(async response => [response.status, await response.json()])
                  .finally(() => {window.finished = true;});
            }""", [origin + "/api/v1" + race_path + "/answers", unquote(other_csrf), device_actor, pending_answer,
                  proof["X-Operation-Context"]])
            device_page.wait_for_timeout(200)
            assert not device_page.evaluate("window.finished")
            revoking.stdin.write(f"UPDATE member_sessions SET revoked_at=UTC_TIMESTAMP(6) "
                                 f"WHERE {predicate}; COMMIT;\n")
            revoking.stdin.close()
            assert revoking.wait(timeout=5) == 0
        refused = device_page.evaluate("() => window.pending")
        assert refused[0] == 401 and refused[1]["error"]["code"] == "AUTH_REQUIRED", refused
        assert total(f"SELECT COUNT(*) FROM answers WHERE learning_session_id='{race_id}'") == 0

        assert fixture("suspend").wait(timeout=15) == 0
        assert sql(container, f"SELECT status FROM members WHERE id={old_id}").strip() == "SUSPENDED"
        assert total(f"SELECT COUNT(*) FROM member_sessions WHERE member_id={old_id} AND revoked_at IS NULL") == 0
        sql(container, f"UPDATE members SET status='ACTIVE' WHERE id={old_id}")
        for old in ("owner", "device"):
            invalid.add_cookies([{"name": "cw_member", "value": tokens[old], "url": origin}])
            assert item(normal, 401, ctx=invalid, context=device_actor)["code"] == "AUTH_REQUIRED"
        print("REV04-AC07/08/10: delayed answer did not persist after revocation and old cookies stayed revoked")
        browser.close()


if __name__ == "__main__":
    run(*sys.argv[1:])
