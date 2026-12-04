"""DEV-009 browser regression against isolated MySQL and signed Google HTTP fixtures."""
from base64 import b64encode
from concurrent.futures import ThreadPoolExecutor
from hashlib import sha256
from http.client import HTTPConnection, RemoteDisconnected
import json
import os
from pathlib import Path
import re
import signal
import socket
import subprocess
import sys
from time import monotonic, sleep, time
from urllib.parse import parse_qs, unquote, urlencode, urlparse

from playwright.sync_api import expect, sync_playwright

from browser import api_request, sql, uuid4


LOGIN = "/account/login"
CATALOG = "/certifications"


def cookie(context, name):
    return next((entry["value"] for entry in context.cookies() if entry["name"] == name), None)


def run(origin, container, executable, output):
    output.mkdir(parents=True, exist_ok=True)
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=executable, args=["--no-sandbox"])

        def learner():
            context = browser.new_context(viewport={"width": 390, "height": 844})
            page = context.new_page()
            page.set_default_timeout(8000)
            return context, page

        def start(page):
            button = page.get_by_role("button", name="Google でログイン")
            expect(button).to_be_visible()
            assert button.locator("img").evaluate("e => e.complete && e.naturalWidth > 0")
            fields = button.locator("xpath=ancestor::form").evaluate("e => Object.fromEntries(new FormData(e))")
            return page.request.post(origin + LOGIN + "/start", form=fields, max_redirects=0)

        def oauth(page, mode="success", subject="dev009-primary", email="test@example.invalid", target=CATALOG):
            page.goto(origin + LOGIN + "?" + urlencode({"return_to": target}))
            response = start(page)
            assert response.status == 303, (response.status, response.text())
            destination = urlparse(response.headers["location"])
            assert destination.hostname == "accounts.google.com"
            query = {key: values[0] for key, values in parse_qs(destination.query).items()}
            assert query["scope"] == "openid email" and query["code_challenge_method"] == "S256"
            assert query["response_type"] == "code" and "max_age" not in query
            assert len(query["state"]) == len(query["nonce"]) == 64 and query["state"] != query["nonce"]
            assert query["redirect_uri"] == origin + LOGIN + "/callback"
            code = b64encode(json.dumps({
                "mode": mode, "sub": subject, "email": email, "nonce": query["nonce"],
                "challenge": query["code_challenge"],
            }).encode()).decode()
            values = {"state": query["state"], "code": code}
            if mode == "state":
                values["state"] = "incorrect"
            if mode == "cancel":
                values = {"state": query["state"], "error": "access_denied"}
            callback = query["redirect_uri"] + "?" + urlencode(values)
            page.goto(callback)
            return callback

        def query(statement):
            return sql(container, statement).strip()

        def fresh():
            assert query("SELECT COUNT(*) FROM members") == "0"
            assert query("SELECT COUNT(*) FROM member_sessions") == "0"

        for mode in ("state", "nonce", "signature", "issuer", "audience", "expired", "missing",
                     "unverified", "unavailable", "cancel"):
            failed, page = learner()
            oauth(page, mode)
            notice = "キャンセルしました" if mode == "cancel" else "ログインを"
            expect(page.get_by_text(notice, exact=False).first).to_be_visible()
            expect(page.get_by_role("link", name="ゲストで学習を続ける")).to_be_visible()
            assert cookie(failed, "cw_member") is None
            fresh()
            failed.close()
        print("OIDC PASS: state, nonce, signature, issuer, audience, expiry, claims, cancellation and provider outage")

        limited, page = learner()
        page.goto(origin + LOGIN)
        page.screenshot(path=output / "dev009-login.png", full_page=True)
        assert all(start(page).status == 303 for _ in range(5))
        assert start(page).status == 429
        limited.close()
        print("OIDC PASS: login start attempts are limited without affecting guest learning")

        declined, page = learner()
        oauth(page)
        fresh()
        page.get_by_role("button", name="同意しない").click()
        expect(page.get_by_text("規約への同意を見送りました", exact=False)).to_be_visible()
        assert cookie(declined, "cw_member") is None
        fresh()
        declined.close()
        print("E PASS: decline preserves guest access and creates no account")

        device_a, page_a = learner()
        page_a.goto(origin + "/questions/practice-example-1")
        page_a.get_by_role("button", name="この問題を解く").click()
        page_a.locator("#question-answer .ui-choices input").first.check()
        page_a.get_by_role("button", name="回答する").click()
        expect(page_a.get_by_role("heading", name="正解・解説")).to_be_visible()
        guest_explanation = page_a.url
        guest_cookie = cookie(device_a, "cw_guest")
        admin_name = "__Host-poc02-admin"
        device_a.add_cookies([{
            "name": admin_name, "value": "reserved", "url": origin.replace("http:", "https:"), "secure": True,
        }])

        callback = oauth(page_a)
        fresh()
        expect(page_a.get_by_role("button", name="同意して続ける")).to_be_visible()
        assert page_a.evaluate("document.documentElement.scrollWidth === window.innerWidth")
        page_a.screenshot(path=output / "dev009-consent.png", full_page=True)
        for label, text in (("利用規約", "terms-fixture"), ("プライバシーポリシー", "privacy-fixture")):
            href = page_a.get_by_role("link", name=label).get_attribute("href")
            document = device_a.request.get(origin + href)
            assert document.ok and document.text() == text and "text/plain" in document.headers["content-type"]
        assert device_a.request.get(callback, max_redirects=0).status == 303
        fresh()
        page_a.get_by_role("button", name="同意して続ける").click()
        expect(page_a.get_by_role("heading", name="ゲストの学習履歴を引き継ぐ")).to_be_visible()
        assert cookie(device_a, "cw_guest") == guest_cookie
        assert cookie(device_a, "cw_member").startswith("v1.")
        assert query("SELECT COUNT(*) FROM member_consents WHERE consented_at IS NOT NULL") == "2"
        assert query("SELECT COUNT(*) FROM learning_sessions") == "0"
        page_a.get_by_role("link", name="今は引き継がない").click()
        assert page_a.url == origin + CATALOG
        expect(page_a.get_by_role("button", name="ログアウト")).to_be_visible()
        member_a = query("SELECT CONCAT(id, ':', incarnation_uuid) FROM members")
        print("A PASS: signed callback, replay protection, initial consent, member creation and preserved guest history")

        device_b, page_b = learner()
        oauth(page_b, email="changed@example.invalid", target="//example.invalid")
        assert page_b.url == origin + "/"
        expect(page_b.get_by_role("button", name="ログアウト")).to_be_visible()
        assert query("SELECT CONCAT(id, ':', incarnation_uuid) FROM members") == member_a
        assert query("SELECT email FROM members") == "changed@example.invalid"
        assert query("SELECT COUNT(*) FROM member_consents") == "2"
        token_b = cookie(device_b, "cw_member")
        assert token_b != cookie(device_a, "cw_member")
        print("B PASS: same sub, updated email, no redundant consent, and unsafe return URL rejected")

        public_question = origin + "/questions/practice-example-1"
        page_b.goto(public_question)
        individual = page_b.locator("form").filter(has=page_b.get_by_role("button", name="この問題を解く"))
        actor_b = individual.locator('input[name="actor"]').input_value()
        saved = api_request(device_b, origin, "/bookmarks/practice-example-1", "PUT",
                            {"operation_id": uuid4()}, actor_b)
        assert saved.ok, saved.text()
        assert page_a.goto(public_question).ok
        expect(page_a.get_by_text("ブックマーク登録済み", exact=True)).to_be_visible()
        assert page_b.goto(origin + "/").ok

        logout_csrf = unquote(cookie(device_b, "csrfToken"))
        logout_fields = {"account_context": page_b.locator('input[name="account_context"]').input_value()}
        assert device_b.request.post(origin + "/account/logout", form=logout_fields, max_redirects=0).status == 403
        assert device_a.request.post(
            origin + "/account/logout", form=logout_fields,
            headers={"X-CSRF-Token": unquote(cookie(device_a, "csrfToken"))}, max_redirects=0,
        ).status == 403
        page_a.get_by_role("button", name="ログアウト").click()
        assert cookie(device_a, "cw_member") is None
        assert cookie(device_a, "cw_guest") == guest_cookie and cookie(device_a, admin_name) == "reserved"
        assert cookie(device_b, "cw_member") == token_b
        assert page_a.goto(public_question).ok
        expect(page_a.get_by_text("ブックマーク登録済み", exact=True)).to_have_count(0)
        assert page_a.goto(guest_explanation).status == 200
        expect(page_a.get_by_role("heading", name="正解・解説")).to_be_visible()
        assert page_b.reload().status == 200
        print("C PASS: logout CSRF, stale-account isolation, other device stays signed in and guest answer survives")

        page_b.goto(origin + "/questions/practice-example-1")
        page_b.get_by_role("button", name="この問題を解く").click()
        exercise = page_b.url.rsplit("/", 1)[-1]
        path = "/learning-sessions/" + exercise
        actor = page_b.locator("#question-answer input[name=actor]").input_value()
        item = api_request(device_b, origin, path + "/items/1", actor=actor).json()["data"]["item"]
        answer = {"answer_id": uuid4(), "revision": item["revision"], "position": 1,
                  "selected_choice_ids": [item["choices"][0]["id"]]}
        query("RENAME TABLE member_sessions TO dev009_unavailable")
        try:
            assert device_b.request.post(
                origin + "/account/logout", form=logout_fields, headers={"X-CSRF-Token": logout_csrf},
                max_redirects=0,
            ).status == 503
            assert page_b.reload().status == 503
            assert api_request(device_b, origin, path + "/answers", "POST", answer, actor).status == 503
            assert cookie(device_b, "cw_member") == token_b
            assert query("SELECT COUNT(*) FROM answers") == "0"
        finally:
            query("RENAME TABLE dev009_unavailable TO member_sessions")
        assert page_b.reload().status == 200
        print("F PASS: auth database failure returns 503, preserves cookies and makes no answer writes")

        digest = sha256(token_b.encode()).hexdigest()
        query(f"UPDATE member_sessions SET revoked_at=UTC_TIMESTAMP(6) WHERE token_hash=UNHEX('{digest}')")
        assert api_request(device_b, origin, path + "/answers", "POST", answer, actor).status == 401
        assert api_request(device_b, origin, path + "/answers", "POST", answer, actor).status == 403
        assert query("SELECT COUNT(*) FROM answers") == "0"
        print("D PASS: revoked cookie and replay without cookie cannot save member work as guest")

        another, page = learner()
        oauth(page, subject="dev009-other", email="changed@example.invalid")
        assert query("SELECT COUNT(*) FROM members") == "1"
        subprocess.run(["php", str(Path(__file__).with_name("member-fixtures.php")), "important-policy"], check=True)
        page.get_by_role("button", name="同意して続ける").click()
        expect(page.get_by_text("規約が更新されました", exact=False)).to_be_visible()
        assert cookie(another, "cw_member") is None and query("SELECT COUNT(*) FROM members") == "1"
        page.get_by_role("button", name="同意して続ける").click()
        assert query("SELECT COUNT(*) FROM members WHERE email='changed@example.invalid'") == "2"
        oauth(page_b, email="changed@example.invalid")
        expect(page_b.get_by_role("button", name="同意して続ける")).to_be_visible()
        page_b.get_by_role("button", name="同意して続ける").click()
        assert query("SELECT COUNT(*) FROM member_consents WHERE policy_version_id=(SELECT id FROM policy_versions"
                     " WHERE version_no='fixture-2')") == "2"
        print("Policy PASS: different subject stays separate, stale consent rejected, material change requires consent")
        oauth(page_a, email="changed@example.invalid")
        if page_a.get_by_role("button", name="同意して続ける").count():
            page_a.get_by_role("button", name="同意して続ける").click()
        expect(page_a.get_by_role("heading", name="ゲストの学習履歴を引き継ぐ")).to_be_visible()
        page_a.screenshot(path=output / "gap001-migration.png", full_page=True)
        assert page_a.evaluate("document.documentElement.scrollWidth === window.innerWidth")
        form = page_a.locator('form[action="/account/history-migration"]')
        fields = form.evaluate("form => Object.fromEntries(new FormData(form))")
        actor = page_a.locator("[data-actor-context]").get_attribute("data-actor-context")
        api = origin + "/api/v1/history-migrations"
        headers = {"X-Actor-Context": actor}
        preview = device_a.request.get(api + "/preview", headers=headers)
        assert preview.ok, preview.text()
        preview_data = preview.json()["data"]
        assert preview_data["snapshot_id"] == fields["snapshot_id"]
        assert preview_data["counts"] == {"sessions": 1, "answers": 1, "bookmarks": 0, "tests": 0}
        assert query("SELECT COUNT(*) FROM history_migrations") == "0"
        payload = {key: fields[key] for key in ("operation_id", "snapshot_id")}
        signed = {"X-Actor-Context": fields["operation_context"],
                  "X-CSRF-Token": unquote(cookie(device_a, "csrfToken"))}
        assert device_a.request.post(api, data={**payload, "consent": True}).status == 403
        assert device_a.request.post(api, data={**payload, "consent": False}, headers=signed).status == 400
        assert device_a.request.post(api, data={**payload, "consent": True}, headers=headers | {
            "X-CSRF-Token": signed["X-CSRF-Token"],
        }).status == 403

        member_cookie = next(value for value in device_a.cookies() if value["name"] == "cw_member")
        old_epoch = device_a.request.post(api, data={**payload, "consent": True}, headers=signed | {
            "X-History-Test-Fault": "restore-epoch",
        })
        assert old_epoch.status in (401, 403), old_epoch.text()
        device_a.add_cookies([member_cookie])
        assert query("SELECT COUNT(*) FROM history_migrations") == "0"

        # Fail after the learning insert to prove rollback across all permanent tables.
        query("CREATE TRIGGER gap001_fail BEFORE INSERT ON history_migrations FOR EACH ROW "
              "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture migration failure'")
        try:
            rejected = device_a.request.post(api, data={**payload, "consent": True}, headers=signed)
            assert rejected.status == 503, rejected.text()
            assert query("SELECT COUNT(*) FROM answers") == "0"
            assert query("SELECT COUNT(*) FROM operation_receipts WHERE operation_type='HISTORY_MIGRATION'") == "0"
            assert device_a.request.get(api + "/preview", headers=headers).json()["data"] == preview_data
        finally:
            query("DROP TRIGGER gap001_fail")
        failed_commit = device_a.request.post(api, data={**payload, "consent": True}, headers=signed | {
            "X-History-Test-Fault": "fail-commit",
        })
        assert failed_commit.status == 503, failed_commit.text()
        assert query("SELECT COUNT(*) FROM history_migrations") == "0"
        assert query("SELECT COUNT(*) FROM answers") == "0"
        assert device_a.request.get(api + "/preview", headers=headers).json()["data"] == preview_data

        # Independently fail the Session publication after the MySQL transaction commits.
        directory = Path("tmp/sessions/guest-practice")
        old_mode = directory.stat().st_mode & 0o777
        directory.chmod(0o500)
        try:
            accepted = device_a.request.post(api, data={**payload, "consent": True}, headers=signed | {
                "X-History-Test-Fault": "lost-commit",
            })
            assert accepted.ok, accepted.text()
            success = accepted.json()["data"]
            assert success["guest_cleanup_pending"] is True, success
            assert query("SELECT COUNT(*) FROM answers") == "1"
            lookup = api + "/" + success["migration_id"]
            assert device_a.request.get(lookup, headers=headers).json()["data"] == success
        finally:
            directory.chmod(old_mode)

        # A new guest exercise added after the DB commit must survive the old cleanup.
        changed_guest, changed_page = learner()
        original_cookie = next(value for value in device_a.cookies() if value["name"] == "cw_guest")
        changed_guest.add_cookies([original_cookie])
        changed_page.goto(origin + "/questions/practice-example-1")
        changed_page.get_by_role("button", name="この問題を解く").click()
        additional_exercise = changed_page.url
        changed_page.locator("#question-answer .ui-choices input").first.check()
        changed_page.get_by_role("button", name="回答する").click()

        replay = device_a.request.post(api, data={**payload, "consent": True}, headers=signed)
        assert replay.ok, replay.text()
        completed = replay.json()["data"]
        assert completed == {**success, "guest_cleanup_pending": False}, completed
        # Lose the response and resubmit the same operation after the guest data have been removed.
        assert device_a.request.post(api, data={**payload, "consent": True}, headers=signed).json()["data"] == completed
        assert device_a.request.get(lookup, headers=headers).json()["data"] == completed
        assert changed_guest.request.get(additional_exercise).ok
        assert changed_guest.request.get(guest_explanation).status == 404
        assert query("SELECT COUNT(*) FROM history_migrations") == "1"
        assert query("SELECT COUNT(*) FROM answers") == "1"
        assert query("SELECT COUNT(*) FROM operation_receipts WHERE operation_type='HISTORY_MIGRATION'") == "1"
        page_a.goto(origin + "/mypage/history")
        expect(page_a.get_by_role("heading", name="学習履歴")).to_be_visible()
        assert device_a.request.get(guest_explanation).ok
        page.goto(origin + "/questions/practice-example-1")
        other_actor = page.locator('form').filter(has=page.get_by_role("button", name="この問題を解く")).locator(
            'input[name="actor"]'
        ).input_value()
        assert another.request.get(lookup, headers={"X-Actor-Context": other_actor}).status == 404
        assert changed_guest.request.get(lookup, headers=headers).status == 401
        original_date = query("SELECT completed_at FROM history_migrations")
        try:
            query("UPDATE history_migrations SET completed_at = UTC_TIMESTAMP(6) - INTERVAL 7 DAY + INTERVAL 5 SECOND")
            assert device_a.request.get(lookup, headers=headers).ok
            query("UPDATE history_migrations SET completed_at = UTC_TIMESTAMP(6) - INTERVAL 7 DAY")
            assert device_a.request.get(lookup, headers=headers).status == 404
        finally:
            query(f"UPDATE history_migrations SET completed_at = '{original_date}'")
        print("GAP-001 PASS: mobile S020, skip and later migration, API15–17, consent, CSRF, "
              "transaction rollback, cleanup failure, replay, and member history")
        # Build a new source, then preview it independently as two different members.
        parallel_guest, parallel_page = learner()
        parallel_page.goto(origin + "/questions/practice-example-1")
        parallel_page.get_by_role("button", name="この問題を解く").click()
        parallel_page.locator("#question-answer .ui-choices input").first.check()
        parallel_page.get_by_role("button", name="回答する").click()
        parallel_cookie = next(value for value in parallel_guest.cookies() if value["name"] == "cw_guest")
        device_a.add_cookies([parallel_cookie])
        another.add_cookies([parallel_cookie])

        def prepare(context, page):
            assert page.goto(origin + "/account/history-migration").ok
            values = page.locator('form[action="/account/history-migration"]').evaluate(
                "form => Object.fromEntries(new FormData(form))"
            )
            body = json.dumps({key: values[key] for key in ("operation_id", "snapshot_id")} | {"consent": True})
            request_headers = {
                "Cookie": "; ".join(f"{value['name']}={value['value']}" for value in context.cookies()),
                "Content-Type": "application/json",
                "X-CSRF-Token": unquote(cookie(context, "csrfToken")),
                "X-Actor-Context": values["operation_context"],
            }
            return body, request_headers

        first = prepare(device_a, page_a)
        second = prepare(another, page)
        assert json.loads(first[0])["snapshot_id"] != json.loads(second[0])["snapshot_id"]
        sandbox = Path(os.environ["DEV004_MYSQL_SOCKET"]).parents[1]

        def wait_for(marker):
            limit = monotonic() + 5
            while not (sandbox / marker).exists():
                assert monotonic() < limit, marker
                sleep(0.02)

        def send(prepared, fault, destination=None):
            body, request_headers = prepared
            connection = HTTPConnection(destination or urlparse(origin).netloc, timeout=12)
            try:
                connection.request("POST", "/api/v1/history-migrations", body,
                                   request_headers | {"X-History-Test-Fault": fault})
                response = connection.getresponse()
                return response.status, json.loads(response.read())
            finally:
                connection.close()

        with ThreadPoolExecutor(max_workers=3) as workers:
            winner = workers.submit(send, first, "hold-commit")
            try:
                wait_for("history-commit-ready")
                contender = workers.submit(send, second, "observe-worker")
                wait_for("history-observe-worker")
                same_operation = workers.submit(send, first, "observe-replay")
                wait_for("history-observe-replay")
                assert not contender.done() and not same_operation.done()
                assert query("SELECT COUNT(*) FROM history_migrations") == "1"
            finally:
                (sandbox / "history-commit-release").touch()
            status, result = winner.result()
            assert status == 200, result
            duplicate_status, duplicate_result = same_operation.result()
            assert duplicate_status == 200 and duplicate_result == result, duplicate_result
            status, result = contender.result()
            assert status == 409, result
        assert query("SELECT COUNT(*) FROM history_migrations") == "2"
        assert query("SELECT COUNT(*) FROM answers") == "2"
        print("GAP-001 PASS: independent PHP workers, different member generations and snapshots, one commit")
        # Register another new member, invalidate the first preview, and finish using only the SSR form.
        newcomer, newcomer_page = learner()
        newcomer_page.goto(public_question)
        newcomer_page.get_by_role("button", name="この問題を解く").click()
        paused_url = newcomer_page.url
        choice_order = newcomer_page.locator("#question-answer .ui-choices input").evaluate_all(
            "choices => choices.map(choice => choice.value)"
        )
        newcomer_page.get_by_role("button", name="中断", exact=True).click()
        oauth(newcomer_page, subject="gap001-new-member", email="gap001-member@example.invalid")
        newcomer_page.get_by_role("button", name="同意して続ける").click()
        old_preview = prepare(newcomer, newcomer_page)
        guest_only, guest_only_page = learner()
        guest_only.add_cookies([next(value for value in newcomer.cookies() if value["name"] == "cw_guest")])
        guest_only_page.goto(public_question)
        guest_actor = guest_only_page.locator('form').filter(
            has=guest_only_page.get_by_role("button", name="この問題を解く")
        ).locator('input[name="actor"]').input_value()
        marked = api_request(guest_only, origin, "/bookmarks/practice-example-1", "PUT",
                             {"operation_id": uuid4()}, guest_actor)
        assert marked.ok, marked.text()
        assert send(old_preview, "")[0] == 409
        assert query("SELECT COUNT(*) FROM history_migrations") == "2"
        newcomer_page.reload()
        consent = newcomer_page.get_by_role("button", name="学習履歴を引き継ぐ")
        consent.focus()
        consent.press("Enter")
        expect(newcomer_page.get_by_role("heading", name="学習履歴の引き継ぎが完了しました")).to_be_visible()
        assert query("SELECT COUNT(*) FROM history_migrations") == "3"
        assert newcomer_page.goto(paused_url).ok
        newcomer_page.get_by_role("button", name="再開", exact=True).click()
        assert newcomer_page.locator("#question-answer .ui-choices input").evaluate_all(
            "choices => choices.map(choice => choice.value)"
        ) == choice_order
        print("GAP-001 PASS: new registration, stale snapshot rejection, keyboard SSR consent and paused exercise resume")
        # Mimic retention after withdrawal while the old source is still usable in its browser.
        newcomer.add_cookies([original_cookie])
        retired_id = success["migration_id"]
        old_source_hash = query(f"SELECT HEX(source_guest_hash) FROM history_migrations WHERE migration_uuid='{retired_id}'")
        query(f"UPDATE history_migrations SET source_guest_hash=UNHEX(REPEAT('fd',32)) "
              f"WHERE migration_uuid='{retired_id}'")
        try:
            prepared_retired = prepare(newcomer, newcomer_page)
        finally:
            query(f"UPDATE history_migrations SET source_guest_hash=UNHEX('{old_source_hash}'), "
                  "expires_at=STR_TO_DATE(JSON_UNQUOTE(JSON_EXTRACT(migrated_counts, "
                  "'$.guest_absolute_expires_at')), '%Y-%m-%dT%H:%i:%sZ'), "
                  f"member_id=NULL, migrated_counts=JSON_OBJECT() WHERE migration_uuid='{retired_id}'")
        retired_status, retired_error = send(prepared_retired, "")
        assert retired_status == 409 and retired_error["error"]["code"] == "DUPLICATE_CONFLICT", retired_error
        assert query("SELECT COUNT(*) FROM history_migrations") == "3"

        # A legacy operation is invalid after the member has a new registration generation.
        state = query("SELECT id FROM members WHERE email='gap001-member@example.invalid'")
        query(f"UPDATE members SET incarnation_uuid=UUID() WHERE id={state}")
        assert newcomer.request.get(lookup, headers=headers).status == 401
        oauth(newcomer_page, subject="gap001-new-member", email="gap001-member@example.invalid")
        fresh_headers = prepared_retired[1] | {
            "Cookie": "; ".join(f"{value['name']}={value['value']}" for value in newcomer.cookies()),
            "X-CSRF-Token": unquote(cookie(newcomer, "csrfToken")),
        }
        assert send((prepared_retired[0], fresh_headers), "")[0] == 403
        print("GAP-001 PASS: anonymized TB26 rejects an otherwise matching request, old registration is revoked")
        # The signed browser identity is still live when the guest history reaches its original limit.
        before_files = set(directory.glob("sess_*"))
        expiring, expiring_page = learner()
        expiring_page.goto(public_question)
        expiring_page.get_by_role("button", name="この問題を解く").click()
        expiring_actor = expiring_page.locator("#question-answer input[name=actor]").input_value()
        bookmark_path = "/bookmarks/practice-example-1"
        assert api_request(expiring, origin, bookmark_path, "PUT", {"operation_id": uuid4()}, expiring_actor).ok
        [expiring_file] = set(directory.glob("sess_*")) - before_files
        newcomer.add_cookies([next(value for value in expiring.cookies() if value["name"] == "cw_guest")])
        expiry_operation = prepare(newcomer, newcomer_page)
        original_session = expiring_file.read_bytes()
        at_boundary, replacements = re.subn(
            rb's:10:"created_at";i:\d+;',
            f's:10:"created_at";i:{int(time()) - 604800};'.encode(),
            original_session,
            count=1,
        )
        assert replacements == 1
        expiring_file.write_bytes(at_boundary)
        assert send(expiry_operation, "")[0] == 410
        assert expiring_file.read_bytes() == at_boundary
        assert query("SELECT COUNT(*) FROM history_migrations") == "3"
        print("GAP-001 PASS: guest absolute limit blocks new migration without deleting its Session")
        expiring_file.write_bytes(original_session)
        # Run one disposable HTTP process so a real process death cannot stop the browser test server.
        with socket.socket() as reserving:
            reserving.bind(("127.0.0.1", 0))
            worker_port = reserving.getsockname()[1]
        worker_origin = f"127.0.0.1:{worker_port}"
        worker_env = dict(os.environ, GAP001_EXIT_WORKER_FIXTURE="1")
        worker_env.pop("PHP_CLI_SERVER_WORKERS", None)
        with subprocess.Popen(
            ["php", "-d", "auto_prepend_file=" + str(Path(__file__).with_name("history-worker.php").resolve()),
             "-S", worker_origin, "-t", "webroot"],
            env=worker_env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
        ) as worker:
            try:
                limit = monotonic() + 5
                while True:
                    try:
                        with socket.create_connection(("127.0.0.1", worker_port), timeout=0.2):
                            break
                    except OSError:
                        assert worker.poll() is None and monotonic() < limit
                        sleep(0.02)
                try:
                    send(expiry_operation, "exit-after-commit", worker_origin)
                except (RemoteDisconnected, ConnectionResetError):
                    pass
                else:
                    raise AssertionError("Migration response was expected to be lost.")
                assert worker.wait(timeout=5) == -signal.SIGKILL
            finally:
                if worker.poll() is None:
                    worker.terminate()
        assert expiring_file.read_bytes() == original_session
        assert query("SELECT COUNT(*) FROM history_migrations") == "4"
        assert api_request(expiring, origin, bookmark_path, "DELETE", {"operation_id": uuid4()}, expiring_actor).ok
        assert api_request(expiring, origin, bookmark_path, "PUT", {"operation_id": uuid4()}, expiring_actor).ok
        expiring_page.locator("#question-answer .ui-choices input").first.check()
        expiring_page.get_by_role("button", name="回答する").click()
        status, recovered = send(expiry_operation, "")
        assert status == 200 and recovered["data"]["guest_cleanup_pending"] is False, recovered
        read_context = newcomer_page.locator("[data-actor-context]").get_attribute("data-actor-context")
        after_cleanup = newcomer.request.get(api + "/preview", headers={"X-Actor-Context": read_context}).json()["data"]
        assert after_cleanup["counts"] == {"sessions": 1, "answers": 1, "bookmarks": 1, "tests": 0}, after_cleanup
        assert after_cleanup["eligible"] is False
        print("GAP-001 PASS: worker exit after commit, replay recovery and recreated bookmark protection")

        expired_id = uuid4()
        query("INSERT INTO history_migrations (migration_uuid,source_snapshot_uuid,member_id,snapshot_hash,"
              "source_guest_hash,migrated_counts,completed_at,expires_at,created) VALUES "
              f"('{expired_id}','{uuid4()}',NULL,UNHEX(REPEAT('fc',32)),UNHEX(REPEAT('fb',32)),JSON_OBJECT(),"
              "UTC_TIMESTAMP(6)-INTERVAL 8 DAY,UTC_TIMESTAMP(6)-INTERVAL 1 HOUR,UTC_TIMESTAMP(6)-INTERVAL 8 DAY)")
        purge = ["php", "bin/cake.php", "purge_history_migrations"]
        assert subprocess.check_output(purge, text=True).strip() == "Eligible history migrations: 1"
        assert query("SELECT COUNT(*) FROM history_migrations") == "5"
        assert subprocess.check_output(purge + ["--apply"], text=True).strip() == "Removed history migrations: 1"
        assert query("SELECT COUNT(*) FROM history_migrations") == "4"
        print("GAP-001 PASS: physical purge preserves live result and retired-source retention")
        browser.close()


if __name__ == "__main__":
    run(*sys.argv[1:4], Path(sys.argv[4]))
