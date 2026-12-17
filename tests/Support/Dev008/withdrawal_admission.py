"""Exercise the real account, learning and replay admission paths with an isolated ledger."""
from base64 import b64encode
from hashlib import sha256
from hmac import new as hmac_new
from urllib.error import HTTPError
from urllib.parse import parse_qs, unquote, urlencode, urlparse
from urllib.request import HTTPRedirectHandler, Request, build_opener, urlopen
from concurrent.futures import ThreadPoolExecutor
import fcntl
import json
import os
import select
import signal
from pathlib import Path
import subprocess
import sys
from time import monotonic, sleep
from uuid import uuid4

from playwright.sync_api import sync_playwright

from browser import api_request, mysql, question_navigation, signed_update, sql
from rev02 import setup_media


class PreserveRedirect(HTTPRedirectHandler):
    """Keep the response from the operation being raced."""
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def complete_fixture(env, authorized, incarnation):
    """Construct a test-only signed COMPLETED witness without invoking a production transition."""
    def signed_object(kind, data):
        body = json.dumps([1, "fixture", "withdrawals", kind, 1, data], separators=(",", ":"))
        mac = hmac_new(bytes.fromhex(env["WITHDRAWAL_ADMISSION_KEY"]), body.encode(), sha256).hexdigest()
        envelope = json.dumps([body, mac], separators=(",", ":")).encode()
        digest = sha256(envelope).hexdigest()
        Path(env["WITHDRAWAL_ADMISSION_OBJECTS"], digest).write_bytes(envelope)
        return digest

    completed_record = authorized["record"][:]
    completed_record[2] = "COMPLETED"
    parent = authorized["root"]
    next_version = parent[2] + 1
    digest = signed_object("record", completed_record)
    completed_root = signed_object("root", [next_version, parent, {incarnation: digest}, []])
    Path(env["WITHDRAWAL_ADMISSION_WITNESS"], "latest").write_text(
        json.dumps(["fixture", "withdrawals", next_version, completed_root, 1])
    )
    return completed_root


def withdrawal_form(origin, container, owner, google_subject, email):
    assert owner.goto(origin + "/account/withdrawal").ok
    fields = owner.locator('form[action="/account/withdrawal/reauth"]').evaluate(
        "form => Object.fromEntries(new FormData(form))"
    )
    started = owner.request.post(origin + "/account/withdrawal/reauth",
                                 form=fields | {"intent": "start"}, max_redirects=0)
    assert started.status == 303
    started_at = int(sql(container, "SELECT UNIX_TIMESTAMP()").strip())
    limit = monotonic() + 4
    while int(sql(container, "SELECT UNIX_TIMESTAMP()").strip()) <= started_at:
        assert monotonic() < limit
        sleep(0.05)
    query = {key: values[0] for key, values in parse_qs(urlparse(started.headers["location"]).query).items()}
    signed_code = b64encode(json.dumps({
        "mode": "withdrawal-fresh", "sub": google_subject, "email": email,
        "nonce": query["nonce"], "challenge": query["code_challenge"],
    }).encode()).decode()
    callback = query["redirect_uri"] + "?" + urlencode({"code": signed_code, "state": query["state"]})
    response = owner.request.get(callback, max_redirects=0)
    assert response.status == 303 and response.headers["location"] == "/account/withdrawal"
    assert owner.goto(origin + "/account/withdrawal").ok
    confirmation_form = owner.locator('form[action="/account/withdrawal/confirm"]')
    assert confirmation_form.count() == 1, "Synthetic withdrawal confirmation was not issued"
    confirm = confirmation_form.evaluate("form => Object.fromEntries(new FormData(form))") | {"confirmed": "1"}
    return fields, confirm


def run(origin, container, executable, fixtures):
    tokens = json.loads(Path(fixtures).read_text())
    incarnation = sql(container, "SELECT incarnation_uuid FROM members WHERE email='changed@example.invalid'").strip()
    subject = sql(container, "SELECT google_sub FROM members WHERE email='changed@example.invalid'").strip()
    checksum = ("CHECKSUM TABLE members, member_sessions, member_consents, learning_sessions, "
                "answers, operation_receipts, history_migrations, test_draft_answers, test_results, "
                "test_domain_results, bookmarks, learning_preferences EXTENDED")
    operation = str(uuid4())
    now = int(sql(container, "SELECT UNIX_TIMESTAMP()").strip())
    env = os.environ
    worker = Path(__file__).resolve().parents[1] / "Deletion" / "transition.php"
    command = ["php", str(worker), env["WITHDRAWAL_ADMISSION_OBJECTS"], env["WITHDRAWAL_ADMISSION_WITNESS"]]
    root = Path(env["WITHDRAWAL_ADMISSION_ROOT"])
    witness = Path(env["WITHDRAWAL_ADMISSION_WITNESS"], "latest")
    generation_lock = root / f"generation-{incarnation}.lock"

    def ledger(action, **fields):
        data = {"action": action, "generation": incarnation, "operation": operation,
                "authenticated": now - 1, "expires": now + 298, "now": now} | fields
        result = subprocess.run(command, input=json.dumps(data) + "\n", text=True,
                                capture_output=True, timeout=10, check=True)
        return json.loads(result.stdout)

    setup_media(container)
    sql(container, """
        INSERT IGNORE INTO exam_question_domains (exam_question_id, exam_domain_id)
        SELECT i.id, d.id FROM exam_questions i JOIN questions q ON q.id=i.question_id
        JOIN exam_domains d ON d.exam_version_id=i.exam_version_id AND d.code='basics'
        WHERE q.code='practice-example-1'
    """)

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=executable, args=["--no-sandbox"])

        def page(token=None):
            context = browser.new_context()
            if token is not None:
                context.add_cookies([{"name": "cw_member", "value": token, "url": origin}])
            return context.new_page()

        owner, device, control, guest = (page(tokens[key]) for key in ("owner", "device", "other", "owner"))
        guest.context.clear_cookies()
        assert owner.goto(origin + "/account/settings").status == 200
        assert device.goto(origin + "/mypage").status == 200
        assert control.goto(origin + "/account/settings").status == 200
        assert guest.goto(origin + "/questions/practice-example-1").status == 200

        def start_google(signin, google_subject, email):
            signin.goto(origin + "/account/login")
            login_fields = signin.locator('form[action="/account/login/start"]').evaluate(
                "form => Object.fromEntries(new FormData(form))"
            )
            start = signin.request.post(origin + "/account/login/start", form=login_fields, max_redirects=0)
            assert start.status == 303
            query = {key: values[0] for key, values in parse_qs(urlparse(start.headers["location"]).query).items()}
            code = b64encode(json.dumps({
                "mode": "success", "sub": google_subject, "email": email,
                "nonce": query["nonce"], "challenge": query["code_challenge"],
            }).encode()).decode()
            return query["redirect_uri"] + "?" + urlencode({"code": code, "state": query["state"]})

        def google_callback(signin, google_subject, email):
            return signin.request.get(start_google(signin, google_subject, email), max_redirects=0)

        fresh = page()
        assert google_callback(fresh, "admission-new-fixture", "new@example.invalid").status == 303
        assert not any(cookie["name"] == "cw_member" for cookie in fresh.context.cookies())
        assert fresh.goto(origin + "/account/login").status == 200
        fresh.get_by_role("button", name="同意して続ける").click()
        assert fresh.goto(origin + "/account/settings").status == 200

        pending_signup = page()
        assert google_callback(pending_signup, "admission-pending-fixture", "pending@example.invalid").status == 303
        assert pending_signup.goto(origin + "/account/login").ok
        stale_form = pending_signup.locator('form[action="/account/login/consent"]')
        assert stale_form.count() == 1

        # Each mutation is accepted first with a real target, CSRF and signed operation context.
        def allowed_cases(reserve_first=False):
            setup = "/practice/setup?certification_code=sample-ai&exam_version_code=2026"
            assert owner.goto(origin + setup).ok
            actor = owner.locator("input[name=actor]").input_value()
            intent = {"certification_code": "sample-ai", "exam_version_code": "2026", "mode": "SINGLE_QUESTION",
                      "question_code": "practice-example-1", "question_count": 1, "operation_id": str(uuid4())}
            cases = []

            def accept(method, path, payload=None):
                headers, failure = signed_update(owner.context, origin, path, method, payload, actor)
                assert failure is None, path
                response = owner.request.fetch(origin + "/api/v1" + path, method=method,
                                               headers=headers, data=payload, max_redirects=0)
                assert response.ok, (path, response.status, response.text())
                cases.append((method, "/api/v1" + path, payload, headers))
                return response.json()["data"]

            started = accept("POST", "/learning-sessions", intent)
            sid = started["session_id"]
            path = f"/learning-sessions/{sid}"
            item = accept("GET", path + "/items/1")["item"]
            accept("GET", path)
            accept("POST", path + "/answers", {
                "position": 1, "revision": started["revision"], "answer_id": str(uuid4()),
                "confidence": "HIGH", "selected_choice_ids": [item["choices"][1]["id"]],
            })
            for method in ("PUT", "DELETE"):
                accept(method, "/bookmarks/practice-example-1", {"operation_id": str(uuid4())})
            for route in ("/account/settings", "/mypage", "/mypage/history", "/questions/practice-example-1", setup):
                response = owner.request.get(origin + route, max_redirects=0)
                assert response.status == 200, (route, response.status)
                cases.append(("GET", route, None, {}))

            added = []

            def additional(method, route, payload=None):
                result = accept(method, route, payload)
                added.append(cases.pop())
                return result

            def visit(route, status=200):
                response = owner.request.get(origin + route, max_redirects=0)
                assert response.status == status, (route, response.status)
                added.append(("GET", route, None, {}))
                return response

            for route in ("/", "/certifications", "/certifications/search?q=AI", "/categories/sample-it",
                          "/certifications/sample-ai", "/certifications/sample-ai/2026"):
                assert 'action="/account/logout"' in visit(route).text(), route

            assert "ログインしています。" in visit("/account/login").text()
            visit("/account/withdrawal")
            visit("/mypage/statistics/sample-ai/2026")
            visit("/review")
            visit("/review/bookmarks", status=302)
            visit("/mock-test/setup?certification_code=sample-ai&exam_version_code=2026")
            visit(f"/practice/{sid}/explanation/1")
            media = visit(f"/practice/{sid}/media/1/explanation-diagram")
            assert media.headers["content-type"].startswith("image/png")
            additional("GET", "/review/summary?certification_code=sample-ai&exam_version_code=2026")

            def adjusted_start(mode, count):
                request = {"certification_code": "sample-ai", "exam_version_code": "2026", "mode": mode,
                           "question_count": count, "operation_id": str(uuid4())}
                offer = api_request(owner.context, origin, "/learning-sessions", "POST", request, actor)
                assert offer.status == 409 and offer.json()["error"]["details"]["available_count"] > 0, offer.text()
                request["accept_adjusted_count"] = True
                return additional("POST", "/learning-sessions", request)

            additional("PUT", "/bookmarks/practice-example-1", {"operation_id": str(uuid4())})
            for mode in ("REVIEW_INCORRECT", "REVIEW_UNANSWERED", "REVIEW_BOOKMARK"):
                assert adjusted_start(mode, 50)["mode"] == mode

            def correct_choices(item):
                return sql(container, f"""
                    SELECT c.id FROM question_choices c
                    JOIN question_versions v ON v.id=c.question_version_id
                    JOIN questions q ON q.id=v.question_id
                    WHERE q.code='{item["question_code"]}' AND v.version_no={item["question_version"]}
                        AND c.is_correct=1 ORDER BY c.id
                """).splitlines()

            mock = adjusted_start("MOCK_TEST", 50)
            mock_id = mock["session_id"]
            mock_path = f"/learning-sessions/{mock_id}"
            visit(f"/mock-test/{mock_id}")
            mock_item = additional("GET", mock_path + "/items/1")["item"]
            mock = additional("PUT", mock_path + "/drafts/1", {
                "revision": mock["revision"], "selected_choice_ids": correct_choices(mock_item),
                "confidence": "HIGH", "operation_id": str(uuid4()),
            })
            for action in ("pause", "resume"):
                mock = additional("POST", mock_path + "/" + action, {
                    "revision": mock["revision"], "operation_id": str(uuid4()),
                })
            additional("POST", mock_path + "/submit", {
                "revision": mock["revision"], "confirmed_unanswered": True, "operation_id": str(uuid4()),
            })
            additional("GET", mock_path + "/result")
            visit(f"/mock-test/{mock_id}/result")
            visit(f"/mock-test/{mock_id}/explanation/1")

            terminating = additional("POST", "/learning-sessions", intent | {"operation_id": str(uuid4())})
            additional("POST", f"/learning-sessions/{terminating['session_id']}/terminate", {
                "revision": terminating["revision"], "operation_id": str(uuid4()),
            })
            visit(f"/practice/{terminating['session_id']}/result")

            additional("POST", "/operation-contexts", {
                "operation": "start", "target": {key: intent[key] for key in
                    ("certification_code", "exam_version_code", "mode", "question_code")},
            })
            additional("PUT", "/learning-preferences/2026", {
                "operation_id": str(uuid4()), "certification_code": "sample-ai", "domain_codes": [],
                "question_count": 5, "order": "REGISTERED", "shuffle_choices": False,
            })
            analytics = {"operation_id": str(uuid4()), "analytics_enabled": False}
            csrf, failure = signed_update(owner.context, origin, "/analytics-consent", "PUT", None, actor)
            assert failure is None
            response = owner.request.put(origin + "/api/v1/analytics-consent", headers=csrf, data=analytics)
            assert response.ok, response.status
            added.append(("PUT", "/api/v1/analytics-consent", analytics, csrf))

            def migration_form():
                source = page()
                assert source.goto(origin + "/questions/practice-example-1").ok
                source.get_by_role("button", name="ブックマーク登録").click()
                owner.context.add_cookies([c for c in source.context.cookies() if c["name"] == "cw_guest"])
                assert owner.goto(origin + "/account/history-migration").ok
                fields = owner.locator('form[action="/account/history-migration"]').evaluate(
                    "form => Object.fromEntries(new FormData(form))"
                )
                cookies = "; ".join(f"{c['name']}={c['value']}" for c in owner.context.cookies())
                return fields, {"Cookie": cookies}

            migration_path = "/api/v1/history-migrations"
            fields, cookies = migration_form()
            actor_headers = cookies | {"X-Actor-Context": actor}
            preview = owner.request.get(origin + migration_path + "/preview", headers=actor_headers)
            assert preview.ok and preview.json()["data"]["snapshot_id"] == fields["snapshot_id"]
            added.append(("GET", migration_path + "/preview", None, actor_headers))
            payload = {key: fields[key] for key in ("snapshot_id", "operation_id")} | {"consent": True}
            signed = cookies | {"X-Actor-Context": fields["operation_context"],
                                "X-CSRF-Token": unquote(fields["_csrfToken"])}
            accepted = owner.request.post(origin + migration_path, data=payload, headers=signed, max_redirects=0)
            assert accepted.ok, (accepted.status, accepted.text())
            added.append(("POST", migration_path, payload, signed))
            migration_id = accepted.json()["data"]["migration_id"]
            lookup = migration_path + "/" + migration_id
            assert owner.request.get(origin + lookup, headers=actor_headers).ok
            added.append(("GET", lookup, None, actor_headers))
            visit("/account/history-migration/" + migration_id)

            fields, cookies = migration_form()
            added.append(("GET", "/account/history-migration", None, cookies))
            encoded = urlencode(fields | {"consent": "true"})
            form_headers = cookies | {"Content-Type": "application/x-www-form-urlencoded"}
            confirmed = owner.request.post(origin + "/account/history-migration", data=encoded,
                                           headers=form_headers, max_redirects=0)
            assert confirmed.status == 303, (confirmed.status, confirmed.text())
            assert "/account/history-migration/" in confirmed.headers["location"]
            added.append(("POST", "/account/history-migration", encoded, form_headers))

            def capture_form(path, button, reserve_only=False):
                if reserve_only:
                    action, encoded = button.evaluate("""button => [
                        button.getAttribute('formaction') || button.form.action,
                        new URLSearchParams(new FormData(button.form, button)).toString(),
                    ]""")
                    fields = parse_qs(encoded)
                    assert urlparse(action).path == path and fields.get("_csrfToken"), path
                    assert fields.get("operation_context") or fields.get("preferences_operation_context"), path
                    first.append(("POST", path, encoded, {
                        "Content-Type": "application/x-www-form-urlencoded",
                        "Cookie": "; ".join(f"{c['name']}={c['value']}" for c in owner.context.cookies()),
                    }))
                    return None
                with owner.expect_response(
                    lambda response: response.request.method == "POST" and response.url == origin + path,
                ) as captured:
                    button.click()
                response = captured.value
                assert response.status == 303, (path, response.status)
                request = response.request
                headers = request.all_headers()
                assert request.post_data and "operation_context" in request.post_data
                added.append(("POST", path, request.post_data, {
                    "Content-Type": headers["content-type"], "Cookie": headers["cookie"],
                }))
                owner.wait_for_load_state()
                return urlparse(response.headers["location"]).path

            assert owner.goto(origin + "/questions/practice-example-1").ok
            practice_path = capture_form("/learning", owner.get_by_role("button", name="この問題を解く"))
            visit(practice_path)
            exercise = "/learning/" + practice_path.split("/")[-1]
            capture_form(exercise + "/pause", owner.get_by_role("button", name="中断", exact=True))
            capture_form(exercise + "/resume", owner.get_by_role("button", name="再開", exact=True))
            owner.locator("#question-answer .ui-choices input").first.check()
            capture_form(exercise + "/answer", owner.get_by_role("button", name="回答する", exact=True))

            assert owner.goto(origin + "/questions/practice-example-1").ok
            capture_form("/learning-bookmarks/practice-example-1", owner.get_by_role("button", name="ブックマーク解除"))
            assert owner.goto(origin + setup).ok
            capture_form("/learning-preferences/2026", owner.get_by_role("button", name="設定を保存", exact=True))

            assert owner.goto(origin + "/questions/practice-example-1").ok
            practice_path = capture_form("/learning", owner.get_by_role("button", name="この問題を解く"))
            exercise = "/learning/" + practice_path.split("/")[-1]
            capture_form(exercise + "/terminate", owner.get_by_role("button", name="途中終了", exact=True))

            mock = adjusted_start("MOCK_TEST", 50)
            mock_id = mock["session_id"]
            assert owner.goto(origin + f"/mock-test/{mock_id}").ok
            mock_ui = f"/learning/{mock_id}"
            capture_form(mock_ui + "/navigate", question_navigation(owner, "top").get_by_role("button", name="次の問題"))
            second_item = api_request(owner.context, origin, f"/learning-sessions/{mock_id}/items/2", actor=actor)
            assert second_item.ok
            for choice in correct_choices(second_item.json()["data"]["item"]):
                owner.locator(f'#mock-draft .ui-choices input[value="{choice}"]').check()
            capture_form(mock_ui + "/draft", owner.get_by_role("button", name="仮回答を保存", exact=True))
            owner.get_by_text("提出内容を確認", exact=True).click()
            owner.get_by_label("未回答の問題があることを確認しました").check()
            capture_form(mock_ui + "/submit", owner.get_by_role("button", name="提出する", exact=True))

            first = []
            if reserve_first:
                def reserve(method, route, payload):
                    signed, error = signed_update(owner.context, origin, route, method, payload, actor)
                    assert error is None
                    first.append((method, "/api/v1" + route, payload, signed))

                reserve("POST", "/learning-sessions", intent | {"operation_id": str(uuid4())})
                reserve("PUT", "/learning-preferences/2026", {
                    "operation_id": str(uuid4()), "certification_code": "sample-ai", "domain_codes": [],
                    "question_count": 5, "order": "REGISTERED", "shuffle_choices": False,
                })
                first.append(("PUT", "/api/v1/analytics-consent",
                              {"operation_id": str(uuid4()), "analytics_enabled": True}, csrf))
                additional("PUT", "/bookmarks/practice-example-2", {"operation_id": str(uuid4())})
                reserve("DELETE", "/bookmarks/practice-example-2", {"operation_id": str(uuid4())})

                unused = adjusted_start("MOCK_TEST", 50)
                unused_path = "/learning-sessions/" + unused["session_id"]
                item = additional("GET", unused_path + "/items/1")["item"]
                for action in ("pause", "terminate"):
                    reserve("POST", unused_path + "/" + action, {
                        "revision": unused["revision"], "operation_id": str(uuid4()),
                    })
                reserve("PUT", unused_path + "/drafts/1", {
                    "revision": unused["revision"], "selected_choice_ids": correct_choices(item),
                    "confidence": "HIGH", "operation_id": str(uuid4()),
                })
                reserve("POST", unused_path + "/submit", {
                    "revision": unused["revision"], "confirmed_unanswered": True, "operation_id": str(uuid4()),
                })
                paused = adjusted_start("MOCK_TEST", 50)
                paused_path = "/learning-sessions/" + paused["session_id"]
                paused = additional("POST", paused_path + "/pause", {
                    "revision": paused["revision"], "operation_id": str(uuid4()),
                })
                reserve("POST", paused_path + "/resume", {
                    "revision": paused["revision"], "operation_id": str(uuid4()),
                })

                fields, cookies = migration_form()
                first.append(("POST", migration_path, {
                    key: fields[key] for key in ("snapshot_id", "operation_id")
                } | {"consent": True}, cookies | {
                    "X-Actor-Context": fields["operation_context"], "X-CSRF-Token": unquote(fields["_csrfToken"]),
                }))
                fields, cookies = migration_form()
                first.append(("POST", "/account/history-migration", urlencode(fields | {"consent": "true"}),
                              cookies | {"Content-Type": "application/x-www-form-urlencoded"}))

                # Read the actual server-issued forms without submitting them so their target state stays fresh.
                individual = "/questions/practice-example-1"
                assert owner.goto(origin + individual).ok
                capture_form("/learning", owner.get_by_role("button", name="この問題を解く"), reserve_only=True)
                regular = additional("POST", "/learning-sessions", intent | {"operation_id": str(uuid4())})
                regular_id = regular["session_id"]
                regular_ui = f"/learning/{regular_id}"
                assert owner.goto(origin + f"/practice/{regular_id}").ok
                for action, name in (("pause", "中断"), ("terminate", "途中終了")):
                    capture_form(regular_ui + "/" + action, owner.get_by_role("button", name=name, exact=True),
                                 reserve_only=True)
                owner.locator("#question-answer .ui-choices input").first.check()
                capture_form(regular_ui + "/answer", owner.get_by_role("button", name="回答する", exact=True),
                             reserve_only=True)

                another = additional("POST", "/learning-sessions", intent | {"operation_id": str(uuid4())})
                paused_id = another["session_id"]
                additional("POST", f"/learning-sessions/{paused_id}/pause", {
                    "revision": another["revision"], "operation_id": str(uuid4()),
                })
                assert owner.goto(origin + f"/practice/{paused_id}").ok
                capture_form(f"/learning/{paused_id}/resume", owner.get_by_role("button", name="再開", exact=True),
                             reserve_only=True)

                unused_id = unused["session_id"]
                mock_screen = origin + f"/mock-test/{unused_id}"
                mock_submit = f"/learning/{unused_id}"
                assert owner.goto(mock_screen).ok
                capture_form(mock_submit + "/navigate", question_navigation(owner, "top").get_by_role("button", name="次の問題"),
                             reserve_only=True)
                for choice in correct_choices(item):
                    owner.locator(f'#mock-draft .ui-choices input[value="{choice}"]').check()
                capture_form(mock_submit + "/draft", owner.get_by_role("button", name="仮回答を保存", exact=True),
                             reserve_only=True)
                assert owner.goto(mock_screen).ok
                owner.get_by_text("提出内容を確認", exact=True).click()
                owner.get_by_label("未回答の問題があることを確認しました").check()
                capture_form(mock_submit + "/submit", owner.get_by_role("button", name="提出する", exact=True),
                             reserve_only=True)

                assert owner.goto(origin + "/questions/practice-example-2").ok
                capture_form("/learning-bookmarks/practice-example-2",
                             owner.get_by_role("button", name="ブックマーク解除"), reserve_only=True)
                assert owner.goto(origin + setup).ok
                capture_form("/learning-preferences/2026", owner.get_by_role("button", name="設定を保存", exact=True),
                             reserve_only=True)

            return actor, intent, sid, cases, added, first

        def account_fields(browser_page):
            assert browser_page.goto(origin + "/account/settings").ok
            return browser_page.locator('form[action="/account/logout"]').evaluate(
                "form => Object.fromEntries(new FormData(form))"
            )

        def allowed_auth():
            member_fields = account_fields(owner)
            start = owner.request.post(origin + "/account/login/start", form=member_fields, max_redirects=0)
            assert start.status == 303 and urlparse(start.headers["location"]).scheme == "https"
            signed_in = page()
            completed = google_callback(signed_in, subject, "changed@example.invalid")
            assert completed.status == 303
            assert any(cookie["name"] == "cw_member" for cookie in signed_in.context.cookies())
            ended = signed_in.request.post(origin + "/account/logout", form=account_fields(signed_in), max_redirects=0)
            assert ended.status == 303
            assert not any(cookie["name"] == "cw_member" for cookie in signed_in.context.cookies())
            return member_fields

        def allowed_withdrawal(owner=owner, google_subject=subject, email="changed@example.invalid"):
            fields, confirm = withdrawal_form(origin, container, owner, google_subject, email)
            proofs = Path(env["WITHDRAWAL_TEST_STATE"], "records")
            digest = sha256(proofs.read_bytes()).hexdigest()
            response = owner.request.post(origin + "/account/withdrawal/confirm", form=confirm, max_redirects=0)
            assert response.status == 503 and sha256(proofs.read_bytes()).hexdigest() == digest
            return fields, confirm, digest

        snapshot = ledger("inspect")
        assert snapshot["access"] == "absent"
        allowed_auth()
        allowed_withdrawal()
        _, _, _, absent_cases, absent_added, _ = allowed_cases()
        assert ledger("prepare", root=snapshot["root"]) is True
        prepared = ledger("inspect")
        assert prepared["access"] == "prepared"
        member_fields = allowed_auth()
        reauth_form, confirm_form, proof_digest = allowed_withdrawal()
        actor, intent, sid, prepared_cases, prepared_added, prepared_first = allowed_cases(reserve_first=True)
        logout_fields = account_fields(device)
        callbacks = [(page(), status) for status in (403, 403, 403, 503)]
        callback_requests = [(client, start_google(client, subject, "changed@example.invalid"), status)
                             for client, status in callbacks]
        auth_index = 0

        subprocess.run(["php", str(Path(__file__).with_name("member-fixtures.php")), "important-policy"], check=True)

        def pending_consent():
            client = page()
            response = google_callback(client, subject, "changed@example.invalid")
            assert response.status == 303 and not any(c["name"] == "cw_member" for c in client.context.cookies())
            assert client.goto(origin + "/account/login").ok
            body = client.locator('form[action="/account/login/consent"]').evaluate(
                "form => new URLSearchParams(new FormData(form)).toString()"
            ) + "&consent=1"
            return client, body

        consent_clients = [pending_consent() for _ in callback_requests]
        consent_positive, consent_body = pending_consent()

        def send_consent(client, body):
            return client.request.post(origin + "/account/login/consent", data=body, max_redirects=0,
                                       headers={"Content-Type": "application/x-www-form-urlencoded"})

        assert send_consent(consent_positive, consent_body).status == 303
        assert any(c["name"] == "cw_member" for c in consent_positive.context.cookies())
        sql(container, """
            INSERT IGNORE INTO member_consents (member_id, policy_version_id, consented_at, created)
            SELECT m.id, p.id, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)
            FROM members m CROSS JOIN policy_versions p WHERE p.version_no='fixture-2'
        """)

        headers, failure = signed_update(owner.context, origin, "/learning-sessions", "POST", intent, actor)
        assert failure is None

        fresh_intent = intent | {"operation_id": str(uuid4())}
        fresh_session = api_request(owner.context, origin, "/learning-sessions", "POST", fresh_intent, actor)
        assert fresh_session.ok
        fresh_data = fresh_session.json()["data"]
        fresh_sid = fresh_data["session_id"]
        item = api_request(owner.context, origin, f"/learning-sessions/{fresh_sid}/items/1", actor=actor)
        assert item.ok
        fresh_answer = {"position": 1, "revision": fresh_data["revision"], "answer_id": str(uuid4()),
                        "confidence": "HIGH", "selected_choice_ids": [item.json()["data"]["item"]["choices"][0]["id"]]}
        fresh_writes = []
        for path, method, payload in (
            (f"/learning-sessions/{fresh_sid}/answers", "POST", fresh_answer),
            ("/bookmarks/practice-example-1", "PUT", {"operation_id": str(uuid4())}),
        ):
            signed, error = signed_update(owner.context, origin, path, method, payload, actor)
            assert error is None
            fresh_writes.append((method, "/api/v1" + path, payload, signed))

        # Hold the real member row so a request takes the generation lock and then waits on MySQL.
        browser_cookies = "; ".join(f"{item['name']}={item['value']}" for item in owner.context.cookies())
        mysql_lock = subprocess.Popen(mysql(container), stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True)
        try:
            mysql_lock.stdin.write(
                f"START TRANSACTION; SELECT id FROM members WHERE incarnation_uuid='{incarnation}' FOR UPDATE;\n"
            )
            mysql_lock.stdin.flush()
            assert mysql_lock.stdout.readline().strip().isdigit()

            def replay_intent():
                replay_headers = headers | {"Cookie": browser_cookies,
                                             "Content-Type": "application/json"}
                request = Request(origin + "/api/v1/learning-sessions", json.dumps(intent).encode(), replay_headers)
                with urlopen(request, timeout=10) as response:
                    return response.status

            def queue_pending():
                with generation_lock.open("rb") as locked:
                    fcntl.flock(locked, fcntl.LOCK_EX)
                    return ledger("pending", root=prepared["root"])

            with ThreadPoolExecutor(max_workers=2) as pool:
                replay = pool.submit(replay_intent)
                limit = monotonic() + 4
                with generation_lock.open("rb") as probe:
                    while True:
                        try:
                            fcntl.flock(probe, fcntl.LOCK_EX | fcntl.LOCK_NB)
                        except BlockingIOError:
                            break
                        fcntl.flock(probe, fcntl.LOCK_UN)
                        if replay.done():
                            raise AssertionError(("request failed before taking generation lock", replay.result()))
                        assert monotonic() < limit
                        sleep(0.01)
                writer = pool.submit(queue_pending)
                assert not writer.done() and not replay.done()
                mysql_lock.stdin.write("COMMIT;\n")
                mysql_lock.stdin.flush()
                assert replay.result(timeout=10) == 200
                assert writer.result(timeout=10) is True
        finally:
            mysql_lock.stdin.close()
            mysql_lock.wait(timeout=10)
            mysql_lock.stdout.close()
        pending = ledger("inspect")
        assert pending["access"] == "pending"
        assert pending_signup.reload().ok and stale_form.count() == 1
        stale_consent = stale_form.evaluate("form => new URLSearchParams(new FormData(form)).toString()") + "&consent=1"

        registrar = page()
        assert google_callback(registrar, "admission-race-fixture", "race@example.invalid").status == 303
        assert registrar.goto(origin + "/account/login").ok
        registration = registrar.locator('form[action="/account/login/consent"]').evaluate(
            "form => new URLSearchParams(new FormData(form)).toString()"
        ) + "&consent=1"
        registration_cookies = "; ".join(f"{cookie['name']}={cookie['value']}" for cookie in registrar.context.cookies())

        signin = page()
        assert google_callback(signin, subject, "changed@example.invalid").status == 403
        assert not any(cookie["name"] == "cw_member" for cookie in signin.context.cookies())
        assert pending["access"] == "pending"
        reads = [
            "/account/settings", "/account/withdrawal", "/mypage", "/mypage/history", "/review",
            "/review/bookmarks", "/mock-test/setup", "/practice/setup", "/questions/practice-example-1",
            f"/practice/{sid}", f"/practice/{sid}/explanation/1", f"/practice/{sid}/media/1/test",
            f"/mock-test/{sid}/result", f"/mock-test/{sid}", f"/mock-test/{sid}/explanation/1",
            f"/practice/{sid}/result", "/api/v1/review/summary", f"/api/v1/learning-sessions/{sid}",
            f"/api/v1/history-migrations/{sid}", "/api/v1/history-migrations/preview",
            "/account/history-migration", f"/account/history-migration/{sid}",
            f"/api/v1/learning-sessions/{sid}/items/1", f"/api/v1/learning-sessions/{sid}/result",
            "/mypage/statistics/sample-ai/2026",
        ]
        writes = [
            ("POST", "/account/logout"), ("POST", "/account/withdrawal/reauth"),
            ("POST", "/account/withdrawal/confirm"), ("POST", "/api/v1/operation-contexts"),
            ("POST", f"/api/v1/learning-sessions/{sid}/answers"), ("PUT", f"/api/v1/learning-sessions/{sid}/drafts/1"),
            ("POST", f"/api/v1/learning-sessions/{sid}/submit"), ("PUT", "/api/v1/bookmarks/practice-example-1"),
            ("PUT", "/api/v1/learning-preferences/practice"), ("PUT", "/api/v1/analytics-consent"),
            ("POST", "/learning"), ("POST", f"/learning/{sid}/answer"), ("POST", f"/learning/{sid}/pause"),
            ("POST", f"/learning/{sid}/resume"), ("POST", f"/learning/{sid}/terminate"),
            ("POST", f"/learning/{sid}/navigate"), ("POST", f"/learning/{sid}/draft"),
            ("POST", f"/learning/{sid}/submit"), ("DELETE", "/api/v1/bookmarks/practice-example-1"),
        ]
        migration = {"consent": True, "operation_id": str(uuid4()), "snapshot_id": str(uuid4())}

        def verify_valid_denial(status, added=False):
            requests = absent_cases + prepared_cases + fresh_writes
            if added:
                requests += absent_added + prepared_added + prepared_first
            for method, path, payload, request_headers in requests:
                response = owner.request.fetch(origin + path, method=method, data=payload,
                                               headers=request_headers, max_redirects=0)
                assert response.status == status, (method, path, response.status, status)
                if path.startswith("/api/"):
                    assert response.json()["error"]["code"] == (
                        "ACCESS_DENIED" if status == 403 else "SERVICE_UNAVAILABLE"
                    )

        def verify_blocked(status):
            nonlocal auth_index
            unaffected = sql(container, checksum)
            verify_valid_denial(status, added=True)
            for client, route, form in (
                (owner, "/account/login/start", member_fields),
                (device, "/account/logout", logout_fields),
                (owner, "/account/withdrawal/reauth", reauth_form | {"intent": "start"}),
                (owner, "/account/withdrawal/confirm", confirm_form),
            ):
                response = client.request.post(origin + route, form=form, max_redirects=0)
                assert response.status == status, (route, response.status, status)
            signin_client, callback, expected = callback_requests[auth_index]
            assert expected == status
            consent_client, consent_body = consent_clients[auth_index]
            consent_result = send_consent(consent_client, consent_body)
            assert consent_result.status == status, ("/account/login/consent", consent_result.status, status)
            assert not any(cookie["name"] == "cw_member" for cookie in consent_client.context.cookies())
            auth_index += 1
            response = signin_client.request.get(callback, max_redirects=0)
            assert response.status == status, ("/account/login/callback", response.status, status)
            assert not any(cookie["name"] == "cw_member" for cookie in signin_client.context.cookies())
            for path in reads:
                response = owner.request.get(origin + path, headers={"X-Actor-Context": actor}, max_redirects=0)
                assert response.status == status, (path, response.status, status)
            for verb, path in writes:
                response = device.request.fetch(origin + path, method=verb, data={}, max_redirects=0)
                assert response.status == status, (path, response.status, status)

            for path, payload in (("/api/v1/learning-sessions", intent), ("/api/v1/history-migrations", migration)):
                response = owner.request.post(origin + path, data=payload, headers=headers, max_redirects=0)
                assert response.status == status, (path, response.status, status)
            assert sql(container, checksum) == unaffected

        verify_blocked(403)
        assert control.request.get(origin + "/account/settings").status == 200
        assert guest.request.get(origin + "/questions/practice-example-1").status == 200
        # Use a distinct network connection while the isolated writer owns the same generation lock.
        def request_settings():
            request = Request(origin + "/account/settings", headers={"Cookie": f"cw_member={tokens['device']}"})
            try:
                with urlopen(request, timeout=8) as response:
                    return response.status
            except HTTPError as error:
                return error.code

        def register():
            request = Request(origin + "/account/login/consent", data=registration.encode(), headers={
                "Cookie": registration_cookies, "Content-Type": "application/x-www-form-urlencoded",
            })
            with urlopen(request, timeout=8) as response:
                return response.status

        policy_lock = subprocess.Popen(mysql(container), stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True)
        try:
            policy_lock.stdin.write("START TRANSACTION; SELECT MIN(id) FROM policy_versions FOR UPDATE;\n")
            policy_lock.stdin.flush()
            assert policy_lock.stdout.readline().strip().isdigit()
            # Wait for the live HTTP registration to hold the registration permit while its DB transaction waits on the policy row.
            with ThreadPoolExecutor(max_workers=3) as pool, generation_lock.open("rb") as locked:
                fcntl.flock(locked, fcntl.LOCK_EX)
                registering = pool.submit(register)
                try:
                    with (root / "auth-flow.lock").open("rb") as witness_lock:
                        limit = monotonic() + 1.5
                        while True:
                            try:
                                fcntl.flock(witness_lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
                            except BlockingIOError:
                                break
                            fcntl.flock(witness_lock, fcntl.LOCK_UN)
                            assert not registering.done() and monotonic() < limit
                            sleep(0.01)
                    waiting = pool.submit(request_settings)
                    authorizing = pool.submit(ledger, "authorize", root=pending["root"], version=pending["pending"],
                                              boundary="registration-fixture")
                    sleep(0.15)
                    assert not registering.done() and not authorizing.done() and not waiting.done()
                finally:
                    policy_lock.stdin.write("COMMIT;\n")
                    policy_lock.stdin.flush()
                assert registering.result(timeout=8) == 200
                assert authorizing.result(timeout=8) is True
                fcntl.flock(locked, fcntl.LOCK_UN)
                assert waiting.result(timeout=8) == 403
        finally:
            policy_lock.stdin.close()
            policy_lock.wait(timeout=10)
            policy_lock.stdout.close()

        assert ledger("inspect")["access"] == "authorized"
        verify_blocked(403)
        assert sql(container, "SELECT COUNT(*) FROM members WHERE google_sub='admission-race-fixture'").strip() == "1"
        before = sql(container, checksum)
        response = pending_signup.request.post(
            origin + "/account/login/consent", data=stale_consent,
            headers={"Content-Type": "application/x-www-form-urlencoded"}, max_redirects=0,
        )
        assert response.status == 409
        assert pending_signup.reload().ok and stale_form.count() == 0
        assert not any(cookie["name"] == "cw_member" for cookie in pending_signup.context.cookies())
        assert sql(container, checksum) == before

        completed_root = complete_fixture(env, ledger("inspect"), incarnation)
        assert ledger("inspect")["access"] == "completed"
        verify_blocked(403)
        assert control.request.get(origin + "/account/settings").status == 200

        # The old anonymous signup needed a restart. Fresh registration is allowed after completion.
        assert google_callback(pending_signup, "admission-pending-fixture", "pending@example.invalid").status == 303
        assert pending_signup.goto(origin + "/account/login").ok
        pending_signup.get_by_role("button", name="同意して続ける").click()
        assert pending_signup.goto(origin + "/account/settings").status == 200

        fresh_during_fault = page()
        fault_callback = start_google(fresh_during_fault, "admission-unavailable-fixture", "unavailable@example.invalid")
        saved = witness.read_bytes()
        try:
            witness.unlink()
            assert control.request.get(origin + "/account/settings").status == 503
            verify_blocked(503)
            response = fresh_during_fault.request.get(fault_callback, max_redirects=0)
            assert response.status == 503
            assert not any(cookie["name"] == "cw_member" for cookie in fresh_during_fault.context.cookies())
            assert sql(container, "SELECT COUNT(*) FROM members WHERE google_sub='admission-unavailable-fixture'").strip() == "0"
            assert guest.request.get(origin + "/questions/practice-example-1").status == 200
        finally:
            witness.write_bytes(saved)
        assert sha256(Path(env["WITHDRAWAL_TEST_STATE"], "records").read_bytes()).hexdigest() == proof_digest
        root_object = Path(env["WITHDRAWAL_ADMISSION_OBJECTS"], completed_root)
        root_bytes = root_object.read_bytes()
        parked_object = root_object.with_name("parked-root")
        checksum_before_faults = sql(container, checksum)
        envelope = json.loads(root_bytes)
        invalid_signature = json.dumps([envelope[0], "0" * 64], separators=(",", ":")).encode()
        invalid_digest = sha256(invalid_signature).hexdigest()
        invalid_object = root_object.with_name(invalid_digest)
        invalid_object.write_bytes(invalid_signature)
        try:
            root_object.rename(parked_object)
            verify_valid_denial(503)
            parked_object.rename(root_object)

            root_object.write_bytes(b"invalid")
            verify_valid_denial(503)
            root_object.write_bytes(root_bytes)

            # The original signed root is authentic but cannot prove the current witness.
            latest = json.loads(saved)
            witness.write_text(json.dumps(latest[:3] + [snapshot["root"][3], latest[4]]))
            verify_valid_denial(503)

            witness.write_text(json.dumps(latest[:4] + [latest[4] + 1]))
            verify_valid_denial(503)

            witness.write_text(json.dumps(latest[:3] + [invalid_digest, latest[4]]))
            verify_valid_denial(503)
        finally:
            if parked_object.exists():
                parked_object.rename(root_object)
            root_object.write_bytes(root_bytes)
            witness.write_bytes(saved)
            invalid_object.unlink()
        original_mode = root.stat().st_mode & 0o777
        try:
            root.chmod(0o755)
            verify_valid_denial(503)
        finally:
            root.chmod(original_mode)
        assert sql(container, checksum) == checksum_before_faults
        assert sql(container, f"SELECT COUNT(*) FROM answers WHERE learning_session_id='{fresh_sid}'").strip() == "0"
        # Business writer uses A, the account's real subject and generation locks, row locks,
        # and the consumed-proof continuation. The following never publishes a raw CAS.
        def binding(email):
            return sql(container, f"SELECT incarnation_uuid FROM members WHERE email='{email}'").strip()

        def business_fields(target, **options):
            clock = int(sql(container, "SELECT UNIX_TIMESTAMP()").strip())
            return {"boundary": "business", "action": "confirm", "generation": target,
                    "operation": str(uuid4()), "authenticated": clock - 1, "expires": clock + 240} | options

        def business(fields):
            return ledger("confirm", **{k: v for k, v in fields.items() if k != "action"})

        def start_writer(fields, point):
            writer = subprocess.Popen(command, stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True)
            writer.stdin.write(json.dumps(fields | {"barrier": point}) + "\n")
            writer.stdin.flush()
            try:
                assert select.select([writer.stdout], [], [], 8)[0]
                assert writer.stdout.readline().strip() == point
            except BaseException:
                writer.kill()
                writer.communicate()
                raise
            return writer

        def resume_writer(writer):
            output, _ = writer.communicate("go\n", timeout=8)
            assert writer.returncode == 0
            return json.loads(output)

        def require_marker(marker, future):
            limit = monotonic() + 5
            while not marker.exists():
                assert not future.done() and monotonic() < limit
                sleep(0.01)

        def admitted_request(client, inputs, pool):
            barrier = uuid4().hex
            marker = Path(env["MEMBER_LOGIN_SESSION_BASE"], f"render-{barrier}")
            cookies = "; ".join(f"{item['name']}={item['value']}" for item in client.context.cookies())

            verb, path, payload, headers = inputs

            def read():
                body = payload.encode() if isinstance(payload, str) else (
                    json.dumps(payload).encode() if payload is not None else None
                )
                request = Request(origin + path, body, {
                    "Cookie": cookies, "X-Admission-Test-Render": barrier, "Content-Type": "application/json",
                } | headers, method=verb)
                try:
                    with build_opener(PreserveRedirect()).open(request, timeout=10) as response:
                        return response.status, response.read()
                except HTTPError as error:
                    return error.code, error.read()

            return marker, pool.submit(read)

        reader_first_gen = binding("new@example.invalid")
        writer_first_gen = binding("pending@example.invalid")
        assert reader_first_gen and writer_first_gen and reader_first_gen != writer_first_gen
        ordered = business_fields(reader_first_gen)
        assert business(ordered | {"probe": "publication"}) == "rejected"
        assert business(ordered | {"authenticated": now - 300, "expires": now}) == "rejected"
        assert business(ordered | {"reverse": True}) == "unavailable"
        held = start_writer(ordered, "upper")
        try:
            assert ledger("inspect", generation=reader_first_gen)["access"] == "absent"
            assert business(ordered) == "unavailable"
            assert control.request.get(origin + "/account/settings").ok
        finally:
            held.kill()
            held.communicate(timeout=8)
        assert held.returncode == -signal.SIGKILL
        assert business(ordered | {"exception": True}) == "rejected"
        assert ledger("inspect", generation=reader_first_gen)["access"] == "absent"

        setup_query = "?certification_code=sample-ai&exam_version_code=2026"
        routes = [
            ("B2-01", "/"), ("B2-02", "/certifications"), ("B2-03", "/certifications/search?q=AI"),
            ("B2-04", "/categories/sample-it"), ("B2-05", "/certifications/sample-ai"),
            ("B2-06", "/certifications/sample-ai/2026"), ("B2-07", "/account/login"),
            ("B2-12", "/account/settings"), ("B2-13", "/account/withdrawal"), ("B2-19", "/mypage"),
            ("B2-20", "/mypage/history"), ("B2-21", "/mypage/statistics/sample-ai/2026"),
            ("B2-22", "/review"), ("B2-23", "/review/bookmarks"), ("B2-24", "/mock-test/setup" + setup_query),
            ("B2-25", "/practice/setup" + setup_query), ("B2-26", "/questions/practice-example-1"),
        ]
        routes.extend((f"B2-{number:02}", None) for number in (
            8, 9, 10, 11, 14, 15, 16, 17, 18, 27, 28, 29, 30, 31, 32, 33, 34, 35, 36, 37, 38, 39, 40, 41, 42, 43,
            44, 45, 46, 47, 48, 49, 50, 51, 52, 53, 54, 55, 56, 57, 58, 59, 60, 61, 62,
        ))
        def prepare_case(case, client, path, provider_subject):
            if path is not None:
                return "GET", path, None, {}

            assert client.goto(origin + "/practice/setup" + setup_query).ok
            actor = client.locator("input[name=actor]").input_value()
            start_intent = {
                "certification_code": "sample-ai", "exam_version_code": "2026", "mode": "SINGLE_QUESTION",
                "question_code": "practice-example-1", "question_count": 1, "operation_id": str(uuid4()),
            }

            def accepted(route, method="GET", payload=None):
                response = api_request(client.context, origin, route, method, payload, actor)
                assert response.ok, (case, route, response.status, response.text())
                return response.json()["data"]

            def request(method, route, payload=None):
                headers, failure = signed_update(client.context, origin, route, method, payload, actor)
                assert failure is None, case
                return method, "/api/v1" + route, payload, headers

            def form_request(button):
                action, encoded = button.evaluate("""button => [
                    button.getAttribute('formaction') || button.form.action,
                    new URLSearchParams(new FormData(button.form, button)).toString(),
                ]""")
                assert parse_qs(encoded).get("_csrfToken"), case
                return "POST", urlparse(action).path, encoded, {
                    "Content-Type": "application/x-www-form-urlencoded",
                }

            if case in ("B2-08", "B2-11"):
                fields = account_fields(client)
                path = "/account/login/start" if case == "B2-08" else "/account/logout"
                return "POST", path, urlencode(fields), {"Content-Type": "application/x-www-form-urlencoded"}
            if case == "B2-15":
                _, confirm, _ = allowed_withdrawal(client, provider_subject, provider_subject)
                return "POST", "/account/withdrawal/confirm", urlencode(confirm), {
                    "Content-Type": "application/x-www-form-urlencoded", "X-Admission-Test-Stage": "startup",
                }
            if case == "B2-14":
                assert client.goto(origin + "/account/withdrawal").ok
                return form_request(client.locator('form[action="/account/withdrawal/reauth"] button[value="start"]'))
            if case in ("B2-16", "B2-17", "B2-18", "B2-45", "B2-46", "B2-47"):
                visitor = page()
                assert visitor.goto(origin + "/questions/practice-example-1").ok
                visitor.get_by_role("button", name="ブックマーク登録").click()
                client.context.add_cookies([c for c in visitor.context.cookies() if c["name"] == "cw_guest"])
                assert client.goto(origin + "/account/history-migration").ok
                form = client.locator('form[action="/account/history-migration"]')
                fields = form.evaluate("form => Object.fromEntries(new FormData(form))")
                if case == "B2-16":
                    return "GET", "/account/history-migration", None, {}
                if case == "B2-17":
                    return form_request(form.get_by_role("button", name="学習履歴を引き継ぐ"))
                if case == "B2-45":
                    return request("GET", "/history-migrations/preview")
                payload = {k: fields[k] for k in ("snapshot_id", "operation_id")} | {"consent": True}
                signed = {"X-Actor-Context": fields["operation_context"],
                          "X-CSRF-Token": unquote(fields["_csrfToken"])}
                migration = "/api/v1/history-migrations"
                if case == "B2-46":
                    return "POST", migration, payload, signed
                response = client.request.post(origin + migration, data=payload, headers=signed)
                assert response.ok, (case, response.status)
                result_id = response.json()["data"]["migration_id"]
                if case == "B2-47":
                    return request("GET", "/history-migrations/" + result_id)
                return "GET", "/account/history-migration/" + result_id, None, {}
            if case in ("B2-34", "B2-42"):
                assert client.goto(origin + "/questions/practice-example-1").ok
                label = "この問題を解く" if case == "B2-34" else "ブックマーク登録"
                return form_request(client.get_by_role("button", name=label, exact=True))
            if case == "B2-43":
                return form_request(client.get_by_role("button", name="設定を保存", exact=True))

            if case == "B2-44":
                method, route, _, headers = request("PUT", "/analytics-consent")
                payload = {"operation_id": str(uuid4()), "analytics_enabled": True}
                return method, route, payload, headers
            if case == "B2-48":
                return request("POST", "/operation-contexts", {
                    "operation": "start", "target": {key: start_intent[key] for key in
                        ("certification_code", "exam_version_code", "mode", "question_code")},
                })
            if case == "B2-49":
                return request("GET", "/review/summary" + setup_query)
            if case == "B2-50":
                return request("POST", "/learning-sessions", start_intent)
            if case == "B2-62":
                return request("PUT", "/learning-preferences/2026", {
                    "certification_code": "sample-ai", "domain_codes": [], "question_count": 5,
                    "order": "REGISTERED", "shuffle_choices": False, "operation_id": str(uuid4()),
                })
            if case in ("B2-60", "B2-61"):
                bookmark = "/bookmarks/practice-example-1"
                if case == "B2-61":
                    accepted(bookmark, "PUT", {"operation_id": str(uuid4())})
                return request("PUT" if case == "B2-60" else "DELETE", bookmark, {"operation_id": str(uuid4())})

            if case in ("B2-27", "B2-28", "B2-29", "B2-39", "B2-40", "B2-41", "B2-53", "B2-54", "B2-55"):
                mock = {"certification_code": "sample-ai", "exam_version_code": "2026", "mode": "MOCK_TEST",
                        "question_count": 50, "operation_id": str(uuid4())}
                offer = api_request(client.context, origin, "/learning-sessions", "POST", mock, actor)
                assert offer.status == 409, (case, offer.status)
                mock["accept_adjusted_count"] = True
                session = accepted("/learning-sessions", "POST", mock)
            else:
                session = accepted("/learning-sessions", "POST", start_intent)
            session_path = "/learning-sessions/" + session["session_id"]
            session_id = session["session_id"]
            if case in ("B2-35", "B2-36", "B2-37", "B2-38"):
                if case == "B2-37":
                    accepted(session_path + "/pause", "POST", {
                        "revision": session["revision"], "operation_id": str(uuid4()),
                    })
                assert client.goto(origin + f"/practice/{session_id}").ok
                label = {"B2-35": "回答する", "B2-36": "中断", "B2-37": "再開", "B2-38": "途中終了"}[case]
                if case == "B2-35":
                    client.locator("#question-answer .ui-choices input").first.check()
                return form_request(client.get_by_role("button", name=label, exact=True))
            if case in ("B2-39", "B2-40", "B2-41"):
                assert client.goto(origin + f"/mock-test/{session_id}").ok
                label = {"B2-39": "次の問題", "B2-40": "仮回答を保存", "B2-41": "提出する"}[case]
                if case == "B2-40":
                    item = accepted(session_path + "/items/1")["item"]
                    choices = sql(container, f"""
                        SELECT c.id FROM question_choices c JOIN question_versions v ON v.id=c.question_version_id
                        JOIN questions q ON q.id=v.question_id WHERE q.code='{item["question_code"]}'
                            AND v.version_no={item["question_version"]} AND c.is_correct=1
                    """).splitlines()
                    for choice in choices:
                        client.locator(f'#mock-draft .ui-choices input[value="{choice}"]').check()
                if case == "B2-41":
                    client.get_by_text("提出内容を確認", exact=True).click()
                    client.get_by_label("未回答の問題があることを確認しました").check()
                scope = question_navigation(client, "top") if case == "B2-39" else client
                return form_request(scope.get_by_role("button", name=label, exact=True))
            if case == "B2-27":
                return "GET", f"/mock-test/{session_id}", None, {}
            if case in ("B2-28", "B2-29"):
                accepted(session_path + "/submit", "POST", {
                    "revision": session["revision"], "confirmed_unanswered": True, "operation_id": str(uuid4()),
                })
                suffix = "explanation/1" if case == "B2-28" else "result"
                return "GET", f"/mock-test/{session_id}/{suffix}", None, {}
            if case == "B2-30":
                return "GET", f"/practice/{session_id}", None, {}
            if case in ("B2-31", "B2-32"):
                item = accepted(session_path + "/items/1")["item"]
                accepted(session_path + "/answers", "POST", {
                    "position": 1, "revision": session["revision"], "answer_id": str(uuid4()),
                    "confidence": "HIGH", "selected_choice_ids": [item["choices"][0]["id"]],
                })
                suffix = "explanation/1" if case == "B2-31" else "media/1/explanation-diagram"
                return "GET", f"/practice/{session_id}/{suffix}", None, {}
            if case == "B2-33":
                accepted(session_path + "/terminate", "POST", {
                    "revision": session["revision"], "operation_id": str(uuid4()),
                })
                return "GET", f"/practice/{session_id}/result", None, {}
            if case == "B2-51":
                return request("GET", session_path)
            if case == "B2-52":
                return request("GET", session_path + "/items/1")
            if case in ("B2-53", "B2-55"):
                payload = {"revision": session["revision"], "confirmed_unanswered": True,
                           "operation_id": str(uuid4())}
                if case == "B2-55":
                    return request("POST", session_path + "/submit", payload)
                accepted(session_path + "/submit", "POST", payload)
                return request("GET", session_path + "/result")
            if case == "B2-54":
                item = accepted(session_path + "/items/1")["item"]
                choices = sql(container, f"""
                    SELECT c.id FROM question_choices c JOIN question_versions v ON v.id=c.question_version_id
                    JOIN questions q ON q.id=v.question_id
                    WHERE q.code='{item["question_code"]}' AND v.version_no={item["question_version"]}
                        AND c.is_correct=1 ORDER BY c.id
                """).splitlines()
                return request("PUT", session_path + "/drafts/1", {
                    "revision": session["revision"], "selected_choice_ids": choices,
                    "confidence": "HIGH", "operation_id": str(uuid4()),
                })
            if case == "B2-56":
                item = accepted(session_path + "/items/1")["item"]
                return request("POST", session_path + "/answers", {
                    "position": 1, "revision": session["revision"], "answer_id": str(uuid4()),
                    "confidence": "HIGH", "selected_choice_ids": [item["choices"][0]["id"]],
                })
            action = {"B2-57": "pause", "B2-58": "resume", "B2-59": "terminate"}[case]
            if action == "resume":
                session = accepted(session_path + "/pause", "POST", {
                    "revision": session["revision"], "operation_id": str(uuid4()),
                })
            return request("POST", session_path + "/" + action, {
                "revision": session["revision"], "operation_id": str(uuid4()),
            })

        selected = os.getenv("GAP011_IAC21_IDS")
        if selected:
            ids = set(selected.split(","))
            assert ids <= {case for case, _ in routes}, ids
            routes = [(case, path) for case, path in routes if case in ids]
        partition = os.getenv("GAP011_IAC21_PART", None if selected else "1")
        if partition is not None:
            assert partition in {"1", "2", "3", "4"}, partition
            routes = [(case, path) for case, path in routes
                      if (int(case.split("-")[1]) - 1) // 16 + 1 == int(partition)]
        assert routes, "No IAC21 cases selected"
        actor_count = 3 * len(routes) + 2 * sum(case != "B2-01" for case, _ in routes)
        actors = iter(json.loads(subprocess.check_output([
            "php", str(Path(__file__).with_name("member-fixtures.php")), "admission-matrix", str(actor_count),
        ], text=True, timeout=45))) if actor_count else iter(())

        def prepare_oauth(case, profile, generation):
            client = page()
            email = profile["email"]
            headers = {"X-Admission-Test-Stage": "entry"}
            if case == "B2-09":
                callback = urlparse(start_google(client, email, email))
                return client, ("GET", callback.path + "?" + callback.query, None, headers)

            # Re-consent is required for this account; the installed policy remains current.
            sql(container, f"""DELETE c FROM member_consents c JOIN members m ON m.id=c.member_id
                JOIN policy_versions p ON p.id=c.policy_version_id
                WHERE m.incarnation_uuid='{generation}' AND p.version_no='fixture-2'""")
            assert google_callback(client, email, email).status == 303
            assert client.goto(origin + "/account/login").ok
            form = client.locator('form[action="/account/login/consent"]')
            encoded = form.evaluate("form => new URLSearchParams(new FormData(form)).toString()") + "&consent=1"
            return client, ("POST", "/account/login/consent", encoded, headers | {
                "Content-Type": "application/x-www-form-urlencoded",
            })


        def oauth_race(case, first, second, first_fields, second_fields):
            def session_count(generation):
                return int(sql(container, f"""SELECT COUNT(*) FROM member_sessions s JOIN members m
                    ON m.id=s.member_id WHERE m.incarnation_uuid='{generation}'""").strip())

            first_gen, second_gen = first_fields["generation"], second_fields["generation"]
            client, inputs = prepare_oauth(case, first, first_gen)
            blocked_client, blocked_inputs = prepare_oauth(case, second, second_gen)
            before_login = session_count(first_gen)
            row = subprocess.Popen(mysql(container), stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True)
            with ThreadPoolExecutor(max_workers=1) as pool:
                held = None
                try:
                    row.stdin.write(f"START TRANSACTION; SELECT id FROM members "
                                    f"WHERE incarnation_uuid='{first_gen}' FOR UPDATE;\n")
                    row.stdin.flush()
                    assert row.stdout.readline().strip().isdigit()
                    _, login = admitted_request(client, inputs, pool)
                    with (root / "auth-flow.lock").open("rb") as probe:
                        limit = monotonic() + 1.5
                        while True:
                            try:
                                fcntl.flock(probe, fcntl.LOCK_EX | fcntl.LOCK_NB)
                            except BlockingIOError:
                                break
                            fcntl.flock(probe, fcntl.LOCK_UN)
                            assert not login.done() and monotonic() < limit, case
                            sleep(0.01)
                    held = start_writer(first_fields, "entry")
                    held.stdin.write("go\n")
                    held.stdin.flush()
                    assert ledger("inspect", generation=first_gen)["access"] == "absent"
                    assert not login.done() and held.poll() is None
                    row.stdin.write("COMMIT;\n")
                    row.stdin.flush()
                    assert login.result(timeout=8)[0] == 303
                    assert json.loads(held.communicate(timeout=8)[0]) is True, case
                finally:
                    row.stdin.close()
                    row.wait(timeout=8)
                    row.stdout.close()
                    if held is not None and held.poll() is None:
                        held.kill()
                        held.communicate(timeout=8)
            assert session_count(first_gen) == before_login + 1
            assert ledger("inspect", generation=first_gen)["access"] == "authorized"

            before_blocked = session_count(second_gen)
            held = start_writer(second_fields, "generation")
            with ThreadPoolExecutor(max_workers=1) as pool:
                marker, login = admitted_request(blocked_client, blocked_inputs, pool)
                try:
                    require_marker(marker.with_suffix(".entered"), login)
                    assert resume_writer(held) is True, case
                    assert login.result(timeout=8)[0] == 403
                finally:
                    if held.poll() is None:
                        held.kill()
                        held.communicate(timeout=8)
            assert session_count(second_gen) == before_blocked
            client.context.close()
            blocked_client.context.close()

        for case, path in routes:
            if case == "B2-01":
                first_client, second_client = fresh, pending_signup
                first_fields = ordered
                second_fields = business_fields(writer_first_gen)
            else:
                first, second = next(actors), next(actors)
                first_client, second_client = page(first["cookie"]), page(second["cookie"])
                first_fields = business_fields(binding(first["email"]))
                second_fields = business_fields(binding(second["email"]))

            if case in ("B2-09", "B2-10"):
                oauth_race(case, first, second, first_fields, second_fields)
                first_client.context.close()
                second_client.context.close()
                print(f"IAC21 {case} PASS: OAuth finalization and business authorization in both orders")
                continue
            first_inputs = prepare_case(case, first_client, path, subject if case == "B2-01" else first["email"])
            second_inputs = prepare_case(case, second_client, path, subject if case == "B2-01" else second["email"])
            proof_before_case = Path(env["WITHDRAWAL_TEST_STATE"], "records").read_bytes() if case == "B2-15" else None
            commit_checked = {"B2-50", "B2-54", "B2-55", "B2-56", "B2-60", "B2-61", "B2-62"}

            def receipt_count(inputs):
                payload = inputs[2]
                operation_id = payload.get("answer_id", payload.get("operation_id"))
                return sql(container, f"SELECT COUNT(*) FROM operation_receipts "
                                      f"WHERE operation_uuid='{operation_id}'").strip()

            # Member response first. The writer has A but cannot enter the member's generation.
            with ThreadPoolExecutor(max_workers=1) as pool:
                marker, reader = admitted_request(first_client, first_inputs, pool)
                held = None
                try:
                    require_marker(marker.with_suffix(".ready"), reader)
                    if case in commit_checked:
                        assert receipt_count(first_inputs) == "1", case
                    held = start_writer(first_fields, "upper")
                    held.stdin.write("go\n")
                    held.stdin.flush()
                    assert select.select([held.stdout], [], [], 5)[0]
                    assert held.stdout.readline().strip() == "waiting-member"
                    target = first_fields["generation"]
                    with (root / f"generation-{target}.lock").open("rb") as probe:
                        try:
                            fcntl.flock(probe, fcntl.LOCK_EX | fcntl.LOCK_NB)
                        except BlockingIOError:
                            pass
                        else:
                            raise AssertionError((case, "Member response released its generation lock"))
                    assert ledger("inspect", generation=target)["access"] == "absent"
                    marker.with_suffix(".release").touch()
                    status, body = reader.result(timeout=8)
                    if case == "B2-15":
                        assert status == 503 and body, (case, status)
                    elif case == "B2-23":
                        assert status == 302, (case, status)
                    else:
                        assert status == 303 or (200 <= status < 300 and body), (case, status)
                    assert json.loads(held.communicate(timeout=8)[0]) is True, case
                finally:
                    marker.with_suffix(".release").touch()
                    if held is not None and held.poll() is None:
                        held.kill()
                        held.communicate(timeout=8)
            assert ledger("inspect", generation=target)["access"] == "authorized"

            # Withdrawal first. The independent HTTP request is in the worker while the writer owns the generation.
            held = start_writer(second_fields, "generation")
            with ThreadPoolExecutor(max_workers=1) as pool:
                marker, reader = admitted_request(second_client, second_inputs, pool)
                try:
                    require_marker(marker.with_suffix(".entered"), reader)
                    assert not marker.with_suffix(".ready").exists()
                    assert resume_writer(held) is True, case
                    status, body = reader.result(timeout=8)
                    assert status == 403 and b'/account/logout' not in body, (case, status)
                    assert not marker.with_suffix(".ready").exists(), case
                    if case in commit_checked:
                        assert receipt_count(second_inputs) == "0", case
                finally:
                    marker.with_suffix(".release").touch()
                    if held.poll() is None:
                        held.kill()
                        held.communicate(timeout=8)
            assert ledger("inspect", generation=second_fields["generation"])["access"] == "authorized"
            if proof_before_case is not None:
                assert Path(env["WITHDRAWAL_TEST_STATE"], "records").read_bytes() == proof_before_case
            if case != "B2-01":
                first_client.context.close()
                second_client.context.close()
            print(f"IAC21 {case} PASS: member response and business authorization in both orders")

        assert business(ordered) is True
        assert business(ordered | {"operation": str(uuid4())}) == "rejected"
        assert control.request.get(origin + "/account/settings").ok

        # Reuse the same valid requests after obtaining a healthy admission. Each
        # OAuth fault receives a fresh transaction because callback claims it once.
        healthy_witness = witness.read_bytes()
        latest = json.loads(healthy_witness)
        objects = Path(env["WITHDRAWAL_ADMISSION_OBJECTS"])
        current_object = objects / latest[3]
        healthy_object = current_object.read_bytes()
        parked = objects / "iac22-parked"
        bad_signature = json.dumps([json.loads(healthy_object)[0], "0" * 64],
                                   separators=(",", ":")).encode()
        unsigned_object = objects / sha256(bad_signature).hexdigest()
        unsigned_object.write_bytes(bad_signature)

        def request_without_test_barrier(client, inputs):
            verb, path, payload, headers = inputs
            headers = {key: value for key, value in headers.items() if not key.startswith("X-Admission-Test-")}
            return client.request.fetch(origin + path, method=verb, data=payload, headers=headers, max_redirects=0)

        def reject_fault(case, fault, client, inputs):
            try:
                if fault == "root-missing":
                    current_object.rename(parked)
                elif fault == "object-corrupt":
                    current_object.write_bytes(b"invalid")
                elif fault == "old-root":
                    witness.write_text(json.dumps(latest[:3] + [snapshot["root"][3], latest[4]]))
                elif fault == "unknown-key":
                    witness.write_text(json.dumps(latest[:4] + [latest[4] + 1]))
                elif fault == "invalid-hmac":
                    witness.write_text(json.dumps(latest[:3] + [unsigned_object.name, latest[4]]))
                elif fault == "invalid-config":
                    root.chmod(0o755)
                response = request_without_test_barrier(client, inputs)
                assert response.status == 503, (case, fault, response.status, response.text()[:250])
                if inputs[1].startswith("/api/"):
                    assert response.json()["error"]["code"] == "SERVICE_UNAVAILABLE", (case, fault)
            finally:
                if parked.exists():
                    parked.rename(current_object)
                if fault == "object-corrupt":
                    current_object.write_bytes(healthy_object)
                if fault in {"old-root", "unknown-key", "invalid-hmac"}:
                    witness.write_bytes(healthy_witness)
                root.chmod(original_mode)

        try:
            for case, path in routes:
                profile = next(actors)
                client = page(profile["cookie"])
                generation = binding(profile["email"])
                inputs = None
                if case not in {"B2-09", "B2-10"}:
                    inputs = prepare_case(case, client, path, profile["email"])
                before_fault = sql(container, checksum) if inputs is not None else None
                for fault in ("root-missing", "object-corrupt", "old-root", "unknown-key",
                              "invalid-hmac", "invalid-config"):
                    if inputs is None:
                        oauth_client, oauth_inputs = prepare_oauth(case, profile, generation)
                        try:
                            reject_fault(case, fault, oauth_client, oauth_inputs)
                            assert not any(c["name"] == "cw_member" for c in oauth_client.context.cookies())
                        finally:
                            oauth_client.context.close()
                    else:
                        reject_fault(case, fault, client, inputs)
                if before_fault is not None:
                    assert sql(container, checksum) == before_fault, (case, "fault changed member data")
                client.context.close()
                print(f"IAC22 {case} PASS: six additional ledger faults with valid inputs", flush=True)
        finally:
            unsigned_object.unlink()

        def lost_reply_inputs(case, path, profile):
            generation = binding(profile["email"])
            if case in {"B2-09", "B2-10"}:
                client, inputs = prepare_oauth(case, profile, generation)
            else:
                client = page(profile["cookie"])
                inputs = prepare_case(case, client, path, profile["email"])
            return client, inputs, generation

        for case, path in routes:
            pending_profile, committed_profile = next(actors), next(actors)
            pending_client, pending_inputs, pending_gen = lost_reply_inputs(case, path, pending_profile)
            committed_client, committed_inputs, committed_gen = lost_reply_inputs(case, path, committed_profile)
            pending_fields = business_fields(pending_gen)
            pending_fields.pop("action")
            pending_fields.pop("boundary")
            pending_fields["now"] = pending_fields["authenticated"] + 1
            head = ledger("inspect", generation=pending_gen)["root"]
            assert ledger("prepare", root=head, **pending_fields) is True
            prepared = ledger("inspect", generation=pending_fields["generation"])
            assert ledger("pending", root=prepared["root"], unknown=True, **pending_fields) == "unknown"
            pending = ledger("inspect", generation=pending_fields["generation"])
            assert pending["access"] == "pending"
            if case == "B2-01":
                # A lost AUTHORIZED request before CAS has no commit result to adopt.
                stalled = start_writer(pending_fields | {
                    "action": "authorize", "root": pending["root"], "version": pending["pending"],
                    "pause": "before",
                }, "paused")
                stalled.kill()
                output, _ = stalled.communicate(timeout=8)
                assert stalled.returncode == -signal.SIGKILL and output == ""
                assert ledger("inspect", generation=pending_gen) == pending
            response = request_without_test_barrier(pending_client, pending_inputs)
            assert response.status == 403, (case, "unknown pending", response.status)

            committed_fields = business_fields(committed_gen)
            held = start_writer(committed_fields, "committed")
            held.kill()
            output, _ = held.communicate(timeout=8)
            assert held.returncode == -signal.SIGKILL and output == ""
            response = request_without_test_barrier(committed_client, committed_inputs)
            assert response.status == 403, (case, "unknown authorization", response.status)
            resolved = ledger("inspect", generation=committed_fields["generation"])
            assert resolved["access"] == "authorized" and resolved["record"][0] == committed_fields["operation"]
            assert ledger("inspect", generation=pending_fields["generation"])["access"] == "pending"
            pending_client.context.close()
            committed_client.context.close()
            print(f"IAC22 {case} PASS: lost pending and AUTHORIZED replies preserve blocking", flush=True)

        (root / "publication").write_text("closed")
        assert control.request.get(origin + "/account/settings").status == 503
        assert guest.request.get(origin + "/questions/practice-example-1").status == 503
        browser.close()
    print("STEP3-C PASS: admission, maintenance gate, pending/authorized, two devices and control actors")


if __name__ == "__main__":
    run(*sys.argv[1:])
