"""Exercise the REV-02 member application through HTTP with isolated MySQL."""
import json
from pathlib import Path
import sys
from urllib.parse import parse_qs, unquote, urlparse

from playwright.sync_api import expect, sync_playwright
import yaml

from browser import api_request, sql, uuid4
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
        expect(guest_page.get_by_role("button", name="Googleで続ける")).to_be_visible()
        login_csrf = next(cookie["value"] for cookie in guest.cookies() if cookie["name"] == "csrfToken")
        oauth = guest.request.post(origin + "/account/login/start", headers={"X-CSRF-Token": unquote(login_csrf)},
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
            return owner.request.post(origin + "/api/v1" + path + "/answers", data=payload, headers={
                "X-CSRF-Token": unquote(csrf), "X-Actor-Context": actor, "X-REV02-TEST-FAULT": kind,
            })

        assert checked(fault(data, "member-commit"), "post", 503)["code"] == "SERVICE_UNAVAILABLE"
        assert Path(fixture_path).with_name("rev02-commit-disconnected").read_text() == "1"
        assert item(path) == first
        assert total(f"SELECT COUNT(*) FROM answers WHERE learning_session_id='{exercise}'") == 0
        assert total(f"SELECT COUNT(*) FROM operation_receipts WHERE operation_uuid='{data['answer_id']}'") == 0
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
        sql(container, f"DELETE FROM operation_receipts WHERE operation_uuid='{data['answer_id']}';")
        assert submit(path, data)["explanation"] == member_view["explanation"]
        assert total(f"SELECT COUNT(*) FROM answers WHERE learning_session_id='{exercise}'") == 1
        page.goto(app_url + "/explanation/1")
        page.reload()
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
        for tab, form, token, csrf_header in [
            (page, first_write, actor, csrf), (device_page, second_write, device_actor, other_csrf),
        ]:
            tab.evaluate("""args => {
                window.outcome = fetch(args[0], {
                    method: 'POST', headers: {'Content-Type':'application/json',
                    'X-CSRF-Token':args[1], 'X-Actor-Context':args[2]}, body:JSON.stringify(args[3])
                }).then(async response => [response.status, await response.json()]);
            }""", [origin + "/api/v1" + new_path + "/answers", unquote(csrf_header), token, form])
            requests.append(tab)
        results = [tab.evaluate("() => window.outcome") for tab in requests]
        assert sorted(result[0] for result in results) == [200, 409], results
        assert all("explanation" not in result[1] for result in results if result[0] == 409)
        assert total(f"SELECT COUNT(*) FROM answers WHERE learning_session_id='{new_id}'") == 1
        print("AC06/11 member: concurrent requests from two devices produced one accepted answer")

        # Multi-slot practice uses the same formal endpoints and can resume on a different device.
        started = api_request(owner, origin, "/learning-sessions", "POST", {
            "operation_id": uuid4(), "certification_code": "sample-ai", "exam_version_code": "2026",
            "mode": "PRACTICE", "question_count": 5, "order": "REGISTERED",
        }, actor)
        assert started.ok, started.text()
        normal = "/learning-sessions/" + started.json()["data"]["session_id"]
        answered = submit(normal, selection(item(normal)))
        for action in ("pause", "resume"):
            response = api_request(device, origin, normal + "/" + action, "POST", {
                "operation_id": uuid4(), "revision": answered["session"]["revision"],
            }, device_actor)
            assert response.ok, response.text()
            answered = {"session": response.json()["data"]}
        assert item(normal, ctx=device, context=device_actor)["explanation"] is not None
        current_question = item(normal)["item"]["question_code"]
        bookmark = api_request(owner, origin, "/bookmarks/" + current_question, "PUT",
                               {"operation_id": uuid4()}, actor)
        assert bookmark.ok and item(normal, ctx=device, context=device_actor)["item"]["bookmarked"]
        assert total("SELECT COUNT(*) FROM learning_preferences") == 1

        sql(container, f"SET @v={V1}; UPDATE question_versions SET content_hidden=1 WHERE id=@v;")
        assert item(path, 410)["code"] == "CONTENT_SUSPENDED"
        assert page.request.get(app_url + "/media/1/explanation-diagram").status == 410
        assert total(f"""SELECT COUNT(*) FROM answers WHERE learning_session_id='{exercise}'
            AND invalidated_at IS NULL""") == 1
        assert submit(path, data)["excluded"]
        assert total(f"""SELECT COUNT(*) FROM answers WHERE learning_session_id='{exercise}'
            AND invalidated_at IS NOT NULL""") == 1

        page.goto(origin + "/account/login")
        page.get_by_role("button", name="ログアウト").click()
        assert not any(cookie["name"] == "cw_member" for cookie in owner.cookies())
        assert item(normal, ctx=device, context=device_actor)["explanation"] is not None
        assert page.request.get(new_url + "/explanation/1").status == 404
        print("Member resume, formal stop, per-device logout and guest separation PASS")
        browser.close()


if __name__ == "__main__":
    run(*sys.argv[1:])
