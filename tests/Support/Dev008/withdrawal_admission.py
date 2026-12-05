"""Exercise the real account, learning and replay admission paths with an isolated ledger."""
from base64 import b64encode
from hashlib import sha256
from hmac import new as hmac_new
from urllib.error import HTTPError
from urllib.parse import parse_qs, unquote, urlencode, urlparse
from urllib.request import Request, urlopen
from concurrent.futures import ThreadPoolExecutor
import fcntl
import json
import os
from pathlib import Path
import subprocess
import sys
from time import monotonic, sleep
from uuid import uuid4

from playwright.sync_api import sync_playwright

from browser import api_request, mysql, signed_update, sql
from rev02 import setup_media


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

            def visit(route):
                response = owner.request.get(origin + route, max_redirects=0)
                assert response.status == 200, (route, response.status)
                added.append(("GET", route, None, {}))
                return response

            for route in ("/", "/certifications", "/certifications/search?q=AI", "/categories/sample-it",
                          "/certifications/sample-ai", "/certifications/sample-ai/2026"):
                assert 'action="/account/logout"' in visit(route).text(), route

            assert "ログインしています。" in visit("/account/login").text()
            visit("/account/withdrawal")
            visit("/mypage/statistics/sample-ai/2026")
            visit("/review")
            visit("/review/bookmarks")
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
            capture_form(mock_ui + "/navigate", owner.get_by_role("button", name="次の問題", exact=True))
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
                capture_form(mock_submit + "/navigate", owner.get_by_role("button", name="次の問題", exact=True),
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

        def allowed_withdrawal():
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
                "mode": "withdrawal-fresh", "sub": subject, "email": "changed@example.invalid",
                "nonce": query["nonce"], "challenge": query["code_challenge"],
            }).encode()).decode()
            callback = query["redirect_uri"] + "?" + urlencode({"code": signed_code, "state": query["state"]})
            response = owner.request.get(callback, max_redirects=0)
            assert response.status == 303 and response.headers["location"] == "/account/withdrawal"
            assert owner.goto(origin + "/account/withdrawal").ok
            confirm = owner.locator('form[action="/account/withdrawal/confirm"]').evaluate(
                "form => Object.fromEntries(new FormData(form))"
            ) | {"confirmed": "1"}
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
            # Wait for the live HTTP registration to hold the witness while its DB transaction waits on the policy row.
            with ThreadPoolExecutor(max_workers=3) as pool, generation_lock.open("rb") as locked:
                fcntl.flock(locked, fcntl.LOCK_EX)
                registering = pool.submit(register)
                try:
                    with witness.with_name("lock").open("rb") as witness_lock:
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
                    authorizing = pool.submit(ledger, "authorize", root=pending["root"], version=pending["pending"])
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
        (root / "publication").write_text("closed")
        assert control.request.get(origin + "/account/settings").status == 503
        assert guest.request.get(origin + "/questions/practice-example-1").status == 503
        browser.close()
    print("STEP3-C PASS: admission, maintenance gate, pending/authorized, two devices and control actors")


if __name__ == "__main__":
    run(*sys.argv[1:])
