"""DEV-009 browser regression against isolated MySQL and signed Google HTTP fixtures."""
from base64 import b64encode, urlsafe_b64decode
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime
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
from tempfile import TemporaryDirectory
from time import monotonic, sleep, time
from urllib.parse import parse_qs, unquote, urlencode, urlparse

from jsonschema import Draft202012Validator
from playwright.sync_api import expect, sync_playwright
import yaml

from browser import api_request, mysqldump, question_navigation, sql, uuid4
from withdrawal_crashes import exercise_crashes, exercise_update_races, exercise_wait_deadline
from withdrawal_transitions import exercise_transitions


LOGIN = "/account/login"
CATALOG = "/certifications"


def cookie(context, name):
    return next((entry["value"] for entry in context.cookies() if entry["name"] == name), None)


def guest_state(path, preferences=None):
    command = ["php", str(Path(__file__).with_name("guest-state.php")), str(path)]
    if preferences is not None:
        command.append("preferences")
    env = os.environ | {"APP_ENV": "dev004-isolated"}
    return json.loads(subprocess.check_output(command, text=True, env=env, input=json.dumps(preferences)))


def run(origin, container, executable, output):
    output.mkdir(parents=True, exist_ok=True)
    contract = yaml.safe_load(Path("docs/openapi.yaml").read_text())
    schemas = contract["components"]["schemas"]

    def validate(schema, payload):
        Draft202012Validator({"$ref": "#/components/schemas/" + schema,
                              "components": {"schemas": schemas}}).validate(payload)
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=executable, args=["--no-sandbox"])

        def learner():
            context = browser.new_context(viewport={"width": 390, "height": 844})
            page = context.new_page()
            page.set_default_timeout(8000)
            return context, page

        def start(page):
            button = page.get_by_role("button", name="Google でログイン")
            if button.count():
                expect(button).to_be_visible()
                assert button.locator("img").evaluate("e => e.complete && e.naturalWidth > 0")
                fields = button.locator("xpath=ancestor::form").evaluate("e => Object.fromEntries(new FormData(e))")
            else:
                fields = {
                    "account_context": page.locator('input[name="account_context"]').input_value(),
                    "return_to": CATALOG,
                    "_csrfToken": unquote(cookie(page.context, "csrfToken")),
                }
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

        directory = Path("tmp/sessions/guest-practice")
        before_guest = set(directory.glob("sess_*"))
        device_a, page_a = learner()
        page_a.goto(origin + "/questions/practice-example-1")
        page_a.get_by_role("button", name="この問題を解く").click()
        page_a.locator("#question-answer .ui-choices input").first.check()
        page_a.get_by_role("button", name="回答する").click()
        expect(page_a.get_by_role("heading", name="正解・解説")).to_be_visible()
        [first_guest_file] = set(directory.glob("sess_*")) - before_guest
        first_guest_state = guest_state(first_guest_file)
        guest_explanation = page_a.url
        guest_cookie = cookie(device_a, "cw_guest")
        admin_name = "__Host-poc02-admin"
        device_a.add_cookies([{
            "name": admin_name, "value": "reserved", "url": origin.replace("http:", "https:"), "secure": True,
        }])

        fixed_member_cookie = "v1." + "0" * 64 + "." + "0" * 64
        device_a.add_cookies([{"name": "cw_member", "value": fixed_member_cookie, "url": origin}])
        callback = oauth(page_a)
        fresh()
        expect(page_a.get_by_role("button", name="同意して続ける")).to_be_visible()
        assert page_a.evaluate("document.documentElement.scrollWidth === window.innerWidth")
        page_a.screenshot(path=output / "dev009-consent.png", full_page=True)
        for label, text in (("利用規約", "terms-fixture"), ("プライバシーポリシー", "privacy-fixture")):
            href = page_a.locator("main").get_by_role("link", name=label).get_attribute("href")
            document = device_a.request.get(origin + href)
            assert document.ok and document.text() == text and "text/plain" in document.headers["content-type"]
        assert device_a.request.get(callback, max_redirects=0).status == 303
        fresh()
        device_a.add_cookies([{"name": "cw_analytics_consent", "value": "1", "url": origin, "httpOnly": True}])
        with page_a.expect_response(lambda r: r.url.endswith("/account/login/consent")) as registered:
            page_a.get_by_role("button", name="同意して続ける").click()
        assert any("cw_event_" in h and ".sign_up" in h for h in registered.value.header_values("set-cookie"))
        expect(page_a.get_by_role("heading", name="ゲストの学習履歴を引き継ぐ")).to_be_visible()
        assert cookie(device_a, "cw_guest") == guest_cookie
        assert cookie(device_a, "cw_member").startswith("v1.")
        assert cookie(device_a, "cw_member") != fixed_member_cookie
        assert cookie(device_a, admin_name) == "reserved"
        assert query("SELECT COUNT(*) FROM member_consents WHERE consented_at IS NOT NULL") == "2"
        assert query("SELECT COUNT(*) FROM learning_sessions") == "0"
        page_a.get_by_role("link", name="今は引き継がない").click()
        assert page_a.url == origin + CATALOG
        assert guest_state(first_guest_file) == first_guest_state
        expect(page_a.get_by_role("button", name="ログアウト")).to_be_visible()
        if os.getenv("WITHDRAWAL_TEST_STATE"):
            withdrawal = origin + "/account/withdrawal"
            page_a.goto(origin + "/account/settings")
            page_a.get_by_role("link", name="退会手続きの案内").click()
            assert page_a.url == withdrawal
            context_field = page_a.locator('form[action="/account/withdrawal/reauth"] input[name="account_context"]')
            fields = {"account_context": context_field.input_value(),
                      "_csrfToken": unquote(cookie(device_a, "csrfToken"))}
            snapshot = lambda: Path(os.environ["WITHDRAWAL_TEST_STATE"], "records").read_bytes()
            counts = query("SELECT (SELECT COUNT(*) FROM members), (SELECT COUNT(*) FROM member_sessions), "
                           "(SELECT COUNT(*) FROM member_consents), (SELECT COUNT(*) FROM learning_sessions)")

            def begin():
                result = device_a.request.post(withdrawal + "/reauth", form=fields, max_redirects=0)
                assert result.status == 303, result.status
                values = {name: items[0] for name, items in parse_qs(urlparse(result.headers["location"]).query).items()}
                assert values["scope"] == "openid" and values["code_challenge_method"] == "S256"
                assert "auth_time" in values["claims"] and "max_age" not in values
                return values

            def callback_url(values, mode, subject="dev009-primary", **overrides):
                data = {"mode": mode, "sub": subject, "email": "test@example.invalid",
                        "nonce": values["nonce"], "challenge": values["code_challenge"]}
                params = {"state": values["state"], "code": b64encode(json.dumps(data | overrides).encode()).decode()}
                return values["redirect_uri"] + "?" + urlencode(params)

            def proof_status():
                records = json.loads(snapshot())["records"]
                return [entry["status"] for entry in records.values() if "status" in entry]

            confirm_form = page_a.locator('form[action="/account/withdrawal/confirm"]')
            expect(confirm_form).to_have_count(0)
            first = begin()
            probe = callback_url(first, "withdrawal-fresh")
            for ambiguous in (probe + "&st%61te=invalid", probe + "&error=access_denied", probe + "&code%5B%5D=x"):
                rejected = device_a.request.get(ambiguous, max_redirects=0)
                assert rejected.status == 400
                assert rejected.headers["cache-control"] == "private, no-store"
                assert rejected.headers["referrer-policy"] == "no-referrer"
            assert proof_status() == ["started"]
            initial = snapshot()
            wrong_state = first | {"state": "0" * 64}
            assert device_a.request.get(callback_url(wrong_state, "withdrawal-race"), max_redirects=0).status == 303
            assert snapshot() == initial
            old_callback = callback_url(first, "withdrawal-fresh")
            sleep(1.1)
            assert device_a.request.get(old_callback, max_redirects=0).status == 303
            page_a.goto(withdrawal)
            older_confirmation = confirm_form.evaluate("form => Object.fromEntries(new FormData(form))")
            second = begin()
            assert device_a.request.post(withdrawal + "/confirm", form=older_confirmation | {"confirmed": "1"},
                                         max_redirects=0).status == 403
            assert device_a.request.get(old_callback, max_redirects=0).status == 303
            assert proof_status() == ["started"]
            assert device_a.request.post(withdrawal + "/reauth", form=fields | {"intent": "cancel"},
                                         max_redirects=0).status == 303
            assert device_a.request.get(callback_url(second, "withdrawal-old"), max_redirects=0).status == 303
            assert proof_status() == []
            third = begin()
            assert device_a.request.get(callback_url(third, "withdrawal-old"), max_redirects=0).status == 303
            assert proof_status() == ["exchanging"]
            fourth = begin()
            sleep(1.1)
            assert device_a.request.get(callback_url(fourth, "withdrawal-fresh", "other-subject"),
                                        max_redirects=0).status == 303
            assert proof_status() == ["exchanging"]
            final = begin()
            callback = callback_url(final, "withdrawal-race")
            outsider, outsider_page = learner()
            try:
                outsider_page.goto(origin + LOGIN)
                outsider.add_cookies([{"name": "cw_member", "value": cookie(device_a, "cw_member"), "url": origin}])
                assert outsider.request.get(callback, max_redirects=0).status == 303
                assert proof_status() == ["started"]
            finally:
                outsider.close()

            sleep(1.1)
            # Each request uses its own HTTP connection and races on the same challenge.
            headers = {"Cookie": "; ".join(f"{item['name']}={item['value']}" for item in device_a.cookies())}

            def race():
                endpoint = urlparse(callback)
                connection = HTTPConnection(endpoint.hostname, endpoint.port, timeout=8)
                try:
                    connection.request("GET", endpoint.path + "?" + endpoint.query, headers=headers)
                    response = connection.getresponse()
                    response.read()
                    return response.status
                finally:
                    connection.close()

            before_race = json.loads(snapshot())["version"]
            with ThreadPoolExecutor(max_workers=2) as pool:
                callbacks = [pool.submit(race) for _ in range(2)]
                end = monotonic() + 5
                while proof_status() == ["started"] and monotonic() < end:
                    sleep(0.01)
                assert proof_status() == ["exchanging"]
                assert device_a.request.post(withdrawal + "/confirm", form=older_confirmation | {"confirmed": "1"},
                                             max_redirects=0).status == 403
                assert [callback.result(timeout=8) for callback in callbacks] == [303, 303]
            assert proof_status() == ["verified"]
            assert json.loads(snapshot())["version"] == before_race + 2
            verified = snapshot()
            page_a.goto(withdrawal)
            expect(page_a.get_by_text("Google で本人確認ができました。", exact=False)).to_be_visible()
            assert snapshot() == verified
            assert device_a.request.get(callback, max_redirects=0).status == 303
            assert snapshot() == verified
            assert device_a.request.post(withdrawal + "/reauth", form=fields, max_redirects=0).status == 429
            checkbox = confirm_form.get_by_role("checkbox")
            expect(checkbox).not_to_be_checked()
            submitted = confirm_form.evaluate("form => Object.fromEntries(new FormData(form))")
            assert "confirmed" not in submitted
            assert device_a.request.post(withdrawal + "/confirm", form=submitted, max_redirects=0).status == 400
            confirmed = submitted | {"confirmed": "1"}
            context_page = device_a.new_page()
            try:
                context_page.goto(origin + "/questions/practice-example-1")
                learning_actor = context_page.locator('input[name="actor"]').first.input_value()
                issued = device_a.request.post(origin + "/api/v1/operation-contexts", headers={
                    "X-Actor-Context": learning_actor, "X-CSRF-Token": unquote(cookie(device_a, "csrfToken")),
                }, data={"operation": "register", "target": {"question_code": "practice-example-1"}})
                assert issued.status == 201, issued.status
                learning_context = issued.json()["data"]["operation_context"]
            finally:
                context_page.close()
            assert device_a.request.post(withdrawal + "/confirm", form=confirmed | {
                "withdrawal_context": learning_context,
            }, max_redirects=0).status == 403
            outsider, outsider_page = learner()
            try:
                outsider_page.goto(origin + LOGIN)
                outsider.add_cookies([{"name": "cw_member", "value": cookie(device_a, "cw_member"), "url": origin}])
                wrong_browser = confirmed | {"_csrfToken": unquote(cookie(outsider, "csrfToken"))}
                assert outsider.request.post(withdrawal + "/confirm", form=wrong_browser,
                                             max_redirects=0).status == 403
            finally:
                outsider.close()
            for invalid in ({"withdrawal_operation": uuid4()}, {"withdrawal_context": "tampered"},
                            {"withdrawal_context": confirmed["withdrawal_context"] + "a"}):
                assert device_a.request.post(withdrawal + "/confirm", form=confirmed | invalid,
                                             max_redirects=0).status == 403
            proof = next(item for item in json.loads(verified)["records"].values() if item.get("status") == "verified")
            for offset, status in ((-1, 503), (0, 403)):
                assert device_a.request.post(withdrawal + "/confirm", form=confirmed, headers={
                    "X-History-Test-Fault": "operation-deadline", "X-History-Test-Time": str(proof["expires"] + offset),
                }, max_redirects=0).status == status
            original_cookie = next(item for item in device_a.cookies() if item["name"] == "cw_member")
            old_epoch = device_a.request.post(withdrawal + "/confirm", form=confirmed, headers={
                "X-History-Test-Fault": "restore-epoch",
            }, max_redirects=0)
            assert old_epoch.status in (401, 403), old_epoch.status
            device_a.add_cookies([original_cookie])
            assert device_a.request.post(withdrawal + "/confirm", form=confirmed, headers={
                "X-History-Test-Fault": "withdrawal-auth-epoch",
            }, max_redirects=0).status == 403
            try:
                query("UPDATE members SET google_sub='temporary-subject' WHERE google_sub='dev009-primary'")
                assert device_a.request.post(withdrawal + "/confirm", form=confirmed,
                                             max_redirects=0).status == 403
            finally:
                query("UPDATE members SET google_sub='dev009-primary' WHERE google_sub='temporary-subject'")
            page_a.reload()
            refreshed = confirm_form.evaluate("form => Object.fromEntries(new FormData(form))")
            for field in ("withdrawal_operation", "withdrawal_context"):
                assert refreshed[field] == submitted[field]
            assert device_a.request.post(withdrawal + "/confirm", form=confirmed, max_redirects=0).status == 503
            assert snapshot() == verified
            assert query("SELECT (SELECT COUNT(*) FROM members), (SELECT COUNT(*) FROM member_sessions), "
                         "(SELECT COUNT(*) FROM member_consents), (SELECT COUNT(*) FROM learning_sessions)") == counts
            old_generation = proof["binding"]["generation"]
            try:
                query(f"UPDATE members SET incarnation_uuid='{uuid4()}' WHERE google_sub='dev009-primary'")
                assert device_a.request.post(withdrawal + "/confirm", form=confirmed,
                                             max_redirects=0).status in (401, 403)
            finally:
                query(f"UPDATE members SET incarnation_uuid='{old_generation}' WHERE google_sub='dev009-primary'")
                device_a.add_cookies([original_cookie])
            print("STEP2-A PASS: shared callback, signed proof, restart/cancel, stale/wrong subject, browser binding, "
                  "parallel exchange, replay, rate limit, read-only S030 and closed confirmation")
            page_a.goto(origin + CATALOG)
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
        if os.getenv("WITHDRAWAL_TEST_STATE"):
            page_b.goto(withdrawal)
            expect(page_b.get_by_text("Google で本人確認ができました。", exact=False)).to_have_count(0)
            fields_b = {"account_context": page_b.locator(
                'form[action="/account/withdrawal/reauth"] input[name="account_context"]').input_value(),
                "_csrfToken": unquote(cookie(device_b, "csrfToken"))}
            assert device_b.request.post(withdrawal + "/reauth", form=fields_b, max_redirects=0).status == 429
            assert device_b.request.post(withdrawal + "/confirm", form=confirmed | fields_b,
                                         max_redirects=0).status == 403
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
        old_member = next(item for item in device_a.cookies() if item["name"] == "cw_member")
        if os.getenv("WITHDRAWAL_TEST_STATE"):
            assert device_a.request.post(withdrawal + "/reauth", form=fields | {"intent": "cancel"},
                                         max_redirects=0).status == 303
            assert device_a.request.post(withdrawal + "/confirm", form=confirmed, max_redirects=0).status == 403
        page_a.get_by_role("button", name="ログアウト").click()
        assert cookie(device_a, "cw_member") is None
        if os.getenv("WITHDRAWAL_TEST_STATE"):
            device_a.add_cookies([old_member])
            refused_post = device_a.request.post(withdrawal + "/confirm", form=confirmed, max_redirects=0)
            assert refused_post.status == 401
            device_a.add_cookies([old_member])
            refused = device_a.request.get(withdrawal, max_redirects=0)
            assert refused.status in (401, 403)
            assert "Google で本人確認ができました。" not in refused.text()
            # Remove the replayed member cookie while leaving the guest browser unchanged.
            device_a.clear_cookies(name="cw_member")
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
        if os.getenv("WITHDRAWAL_TEST_STATE"):
            page.goto(withdrawal)
            fields_other = {"account_context": page.locator(
                'form[action="/account/withdrawal/reauth"] input[name="account_context"]').input_value(),
                "_csrfToken": unquote(cookie(another, "csrfToken"))}

            assert another.request.post(withdrawal + "/confirm", form=confirmed | fields_other,
                                        max_redirects=0).status == 403

            def begin_other():
                response = another.request.post(withdrawal + "/reauth", form=fields_other, max_redirects=0)
                assert response.status == 303
                return {key: value[0] for key, value in parse_qs(urlparse(response.headers["location"]).query).items()}

            def read_other():
                records = json.loads(snapshot())["records"]
                return next(entry for entry in records.values() if entry.get("binding", {}).get("member") == other_id)

            other_id = int(query("SELECT id FROM members WHERE google_sub='dev009-other'"))
            deadline_challenge = begin_other()
            started = read_other()["started"]
            deadline_callback = callback_url(deadline_challenge, "withdrawal-fresh", "dev009-other")
            assert another.request.get(deadline_callback, headers={
                "X-History-Test-Fault": "operation-deadline", "X-History-Test-Time": str(started + 300),
            }, max_redirects=0).status == 303
            assert read_other()["status"] == "started"
            assert another.request.get(deadline_callback, headers={"X-History-Test-Fault": "restore-epoch"},
                                       max_redirects=0).status == 303
            assert read_other()["status"] == "started"

            nonce = begin_other()
            assert another.request.get(callback_url(nonce, "withdrawal-nonce", "dev009-other"),
                                       max_redirects=0).status == 303
            assert read_other()["status"] == "exchanging"
            pkce = begin_other()
            assert another.request.get(callback_url(pkce, "withdrawal-fresh", "dev009-other", challenge="wrong"),
                                       max_redirects=0).status == 303
            assert read_other()["status"] == "exchanging"

            lost = begin_other()
            sleep(1.1)
            state_file = Path(os.environ["WITHDRAWAL_TEST_STATE"], "records")
            fault_file = state_file.with_suffix(".fault")
            try:
                assert another.request.get(callback_url(lost, "withdrawal-store-lost", "dev009-other"),
                                           max_redirects=0).status == 303
                assert not state_file.exists() and fault_file.exists()
                assert another.request.get(withdrawal, max_redirects=0).status == 503
            finally:
                if fault_file.exists():
                    fault_file.replace(state_file)
            assert read_other()["status"] == "exchanging"
            print("STEP2-A PASS: DB request deadline, old epoch, nonce and PKCE rejection, missing state at proof save")
            usable = begin_other()
            sleep(1.1)
            assert another.request.get(callback_url(usable, "withdrawal-fresh", "dev009-other"),
                                       max_redirects=0).status == 303
            proof_other = read_other()
            assert proof_other["status"] == "verified"
            marker = state_file.with_suffix(".continued")
            args = ["php", str(Path(__file__).with_name("withdrawal-consume.php"))]
            fixture = {
                "cookie": cookie(another, "cw_member"), "browser": proof_other["binding"]["browser"],
                "operation": proof_other["operation"], "context": proof_other["context"], "marker": str(marker),
                "handoff": {
                    "operation": proof_other["operation"], "generation": proof_other["binding"]["generation"],
                    "authenticated": proof_other["authenticated"], "expires": proof_other["expires"],
                    "purpose": "withdrawal-reauth", "member": other_id,
                },
            }
            payload = json.dumps(fixture) + "\n"
            checksum = "CHECKSUM TABLE members, member_sessions, member_consents, learning_sessions, answers EXTENDED"
            before_crashes = query(checksum)
            exercise_crashes(args, fixture, state_file)
            exercise_transitions(state_file, args, fixture)
            session_id = proof_other["binding"]["session"]
            modified = query(f"SELECT modified FROM member_sessions WHERE id={session_id}")

            def reset_logout_fixture():
                # Reset only this synthetic row between the two isolated orderings.
                query(f"UPDATE member_sessions SET revoked_at=NULL, modified='{modified}' WHERE id={session_id}")

            exercise_update_races(args, fixture, state_file, reset_logout_fixture)
            exercise_wait_deadline(args, fixture, state_file)
            assert query(checksum) == before_crashes

            if os.geteuid() != 0:
                for failing_part in ("witness", "records"):
                    with TemporaryDirectory(dir=state_file.parent.parent) as copied_state, \
                         TemporaryDirectory(dir="/dev/shm") as copied_witness:
                        records_copy = Path(copied_state, "records")
                        witness_copy = Path(copied_witness, "latest")
                        records_copy.write_bytes(snapshot())
                        before_witness = sha256(snapshot()).hexdigest()
                        witness_copy.write_text(before_witness)
                        Path(copied_witness, "lock").touch()
                        fixture_env = os.environ | {
                            "WITHDRAWAL_TEST_STATE": copied_state, "WITHDRAWAL_TEST_WITNESS": copied_witness,
                        }
                        readonly = Path(copied_witness if failing_part == "witness" else copied_state)
                        readonly.chmod(0o500)
                        try:
                            fault = subprocess.run(args, input=payload + "start\n", text=True,
                                                   capture_output=True, check=True, env=fixture_env)
                            assert fault.stdout == "ready\n503\n" and not marker.exists()
                            assert records_copy.read_bytes() == snapshot()
                            assert (witness_copy.read_text() == before_witness) == (failing_part == "witness")
                        finally:
                            readonly.chmod(0o700)
                        if failing_part == "records":
                            retry = subprocess.run(args, input=payload + "start\n", text=True,
                                                   capture_output=True, check=True, env=fixture_env)
                            assert retry.stdout == "ready\n503\n" and not marker.exists()
                print("STEP2-B PASS: failed witness write and ambiguous records write stop the continuation")

            def ready_worker():
                worker = subprocess.Popen(args, stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True)
                worker.stdin.write(payload)
                worker.stdin.flush()
                assert worker.stdout.readline() == "ready\n"
                return worker

            workers = [ready_worker(), ready_worker()]
            try:
                for worker in workers:
                    worker.stdin.write("start\n")
                    worker.stdin.flush()
                outcomes = sorted(worker.communicate(timeout=15)[0].strip() for worker in workers)
            finally:
                for worker in workers:
                    if worker.poll() is None:
                        worker.kill()
                        worker.wait()
            assert outcomes == ["403", "consumed"]
            assert marker.read_text() == "continued\n"
            assert read_other()["status"] == "consumed"
            replay = subprocess.run(args, input=payload + "start\n", text=True, capture_output=True, check=True)
            assert replay.stdout == "ready\n403\n" and marker.read_text() == "continued\n"
            page.goto(withdrawal)
            expect(page.locator('form[action="/account/withdrawal/confirm"]')).to_have_count(0)
            print("STEP2-B PASS: signed form, deadline, no-consume POST and independent one-time proof consumption")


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
        validate("MigrationPreview", preview_data)
        assert preview_data["snapshot_id"] == fields["snapshot_id"]
        assert guest_state(first_guest_file) == first_guest_state
        assert int(datetime.fromisoformat(preview_data["expires_at"]).timestamp()) == first_guest_state["created_at"] + 604800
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

        # Leave authentication valid while the signed migration operation crosses its own deadline.
        encoded = signed["X-Actor-Context"].split(".")[0]
        deadline = json.loads(urlsafe_b64decode(encoded + "=" * (-len(encoded) % 4)))[-1]
        token_hash = sha256(member_cookie["value"].encode()).hexdigest()
        timestamps = query(f"SELECT authenticated_at, last_accessed_at, expires_at FROM member_sessions "
                           f"WHERE token_hash=UNHEX('{token_hash}')").split("\t")
        query(f"UPDATE member_sessions SET authenticated_at=FROM_UNIXTIME({deadline}-120), "
              f"last_accessed_at=FROM_UNIXTIME({deadline}-120), expires_at=FROM_UNIXTIME({deadline}-120)+INTERVAL 30 DAY "
              f"WHERE token_hash=UNHEX('{token_hash}')")
        try:
            expired_context = device_a.request.post(api, data={**payload, "consent": True}, headers=signed | {
                "X-History-Test-Fault": "operation-deadline", "X-History-Test-Time": str(deadline),
            })
            assert expired_context.status == 409, expired_context.text()
            validate("Error", expired_context.json())
            assert query("SELECT COUNT(*) FROM history_migrations") == "0"
        finally:
            authenticated, accessed, expires = timestamps
            query(f"UPDATE member_sessions SET authenticated_at='{authenticated}', last_accessed_at='{accessed}', "
                  f"expires_at='{expires}' WHERE token_hash=UNHEX('{token_hash}')")
        print("GAP-001 STEP2 PASS: API16 operation deadline with valid authentication and OpenAPI error envelope")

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
            validate("Migration", success)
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
        durable_before = query("SELECT migration_uuid, migrated_counts, completed_at FROM history_migrations")
        guest_before_read = first_guest_file.read_bytes()
        result_read = device_a.request.get(lookup, headers=headers)
        assert result_read.json()["data"] == completed
        validate("Migration", result_read.json()["data"])
        assert durable_before == query("SELECT migration_uuid, migrated_counts, completed_at FROM history_migrations")
        assert first_guest_file.read_bytes() == guest_before_read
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
                sweep = subprocess.Popen(["php", "bin/cake.php", "purge_guest_sessions", "--apply"])
                contender = workers.submit(send, second, "observe-worker")
                wait_for("history-observe-worker")
                same_operation = workers.submit(send, first, "observe-replay")
                wait_for("history-observe-replay")
                assert not contender.done() and not same_operation.done()
                assert sweep.poll() is None
                assert query("SELECT COUNT(*) FROM history_migrations") == "1"
            finally:
                (sandbox / "history-commit-release").touch()
            status, result = winner.result()
            assert status == 200, result
            duplicate_status, duplicate_result = same_operation.result()
            assert duplicate_status == 200 and duplicate_result == result, duplicate_result
            status, result = contender.result()
            assert status == 409, result
        assert sweep.wait(timeout=10) == 0
        member_state = query("CHECKSUM TABLE member_sessions EXTENDED")
        subprocess.run(["php", "bin/cake.php", "purge_guest_sessions", "--apply"], check=True)
        assert query("CHECKSUM TABLE member_sessions EXTENDED") == member_state
        assert query("SELECT COUNT(*) FROM history_migrations") == "2"
        assert query("SELECT COUNT(*) FROM answers") == "2"
        print("GAP-001 PASS: independent PHP workers, different member generations and snapshots, one commit")
        print("GAP-022 PASS: guest maintenance waits for migration and preserves member sessions")
        # Register another new member, invalidate the first preview, and finish using only the SSR form.
        before_paused = set(directory.glob("sess_*"))
        newcomer, newcomer_page = learner()
        newcomer_page.goto(origin + "/practice/setup?certification_code=sample-ai&exam_version_code=2026")
        newcomer_page.locator('select[name="question_count"]').select_option("5")
        newcomer_page.locator('select[name="order"]').select_option("REGISTERED")
        newcomer_page.get_by_role("button", name="演習を開始").click()
        paused_url = newcomer_page.url
        newcomer_page.locator("#question-answer .ui-choices input").first.check()
        newcomer_page.locator('input[name=confidence][value=HIGH]').check()
        newcomer_page.get_by_role("button", name="回答する").click()
        question_navigation(newcomer_page, "top").get_by_role("button", name="次の問題").click()
        choice_order = newcomer_page.locator("#question-answer .ui-choices input").evaluate_all(
            "choices => choices.map(choice => choice.value)"
        )
        newcomer_page.get_by_role("button", name="中断", exact=True).click()
        [paused_file] = set(directory.glob("sess_*")) - before_paused
        session_id = paused_url.rsplit("/", 1)[-1]
        paused = guest_state(paused_file)["sessions"][session_id]
        assert paused["position"] == 2 and paused["status"] == "PAUSED" and len(paused["slots"]) == 5
        oauth(newcomer_page, subject="gap001-new-member", email="gap001-member@example.invalid")
        newcomer_page.get_by_role("button", name="同意して続ける").click()
        old_preview = prepare(newcomer, newcomer_page)
        signed_snapshot = json.loads(old_preview[0])
        spoofed = {"name": "cw_guest", "value": "0" * 64 + ".1999999999." + "0" * 64, "url": origin}
        unrelated, unrelated_page = learner()
        unrelated.add_cookies([next(value for value in another.cookies() if value["name"] == "cw_member"), spoofed])
        unrelated_page.goto(public_question)
        foreign = unrelated.request.post(api, data=signed_snapshot, headers={
            "X-Actor-Context": old_preview[1]["X-Actor-Context"],
            "X-CSRF-Token": unquote(cookie(unrelated, "csrfToken")),
        })
        assert foreign.status == 403
        same_account, other_device_page = learner()
        oauth(other_device_page, subject="gap001-new-member", email="gap001-member@example.invalid")
        assert cookie(same_account, "cw_member") != cookie(newcomer, "cw_member")
        other_device_page.goto(public_question)
        cross_browser = same_account.request.post(api, data=signed_snapshot, headers={
            "X-Actor-Context": old_preview[1]["X-Actor-Context"],
            "X-CSRF-Token": unquote(cookie(same_account, "csrfToken")),
        })
        assert cross_browser.status == 403
        assert send((json.dumps(signed_snapshot | {"snapshot_id": uuid4()}), old_preview[1]), "")[0] == 403
        previous_member = cookie(newcomer, "cw_member")
        previous_guest = cookie(newcomer, "cw_guest")
        oauth(newcomer_page, subject="gap001-new-member", email="gap001-member@example.invalid")
        assert cookie(newcomer, "cw_member") != previous_member
        assert cookie(newcomer, "cw_guest") == previous_guest
        assert send(old_preview, "")[0] == 401
        old_preview = prepare(newcomer, newcomer_page)
        print("GAP-001 STEP2 PASS: rotated login, old session, cross-browser and cross-member context rejection")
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
        rows = [json.loads(line) for line in query(
            "SELECT JSON_OBJECT('position', i.position, 'slot', JSON_EXTRACT(s.settings, "
            "CONCAT('$.slot_uuids.\"', i.position, '\"')), 'inclusion', i.exam_question_id, "
            "'version', i.question_version_id, 'question', v.question_id, 'choices', i.choice_order, "
            "'current', s.current_position, 'state', s.status, 'status', i.status, "
            "'answer', a.id, 'selected', a.selected_choices, 'correct', a.is_correct, "
            "'confidence', a.confidence, 'answered_at', UNIX_TIMESTAMP(a.answered_at), "
            "'valid', a.invalidated_at IS NULL) FROM learning_sessions s "
            "JOIN learning_session_items i ON i.learning_session_id=s.id "
            "JOIN question_versions v ON v.id=i.question_version_id "
            "LEFT JOIN answers a ON a.learning_session_item_id=i.id "
            f"WHERE s.id='{session_id}' ORDER BY i.position"
        ).splitlines()]
        assert len(rows) == 5, rows
        for index, row in enumerate(rows, start=1):
            slot = paused["slots"][str(index)]
            answer = paused["answers"].get(str(index))
            assert [row["position"], row["current"], row["state"]] == [index, 2, "PAUSED"], row
            assert [row[key] for key in ("slot", "inclusion", "version", "question", "choices")] == [
                slot[key] for key in ("id", "inclusion", "version", "question", "choices")
            ], row
            if answer:
                assert row["status"] == "ANSWERED" and row["answer"] == answer["id"]
                assert row["selected"] == answer["selected"] and bool(row["correct"]) == answer["correct"]
                assert row["confidence"] == answer["confidence"] and bool(row["valid"]) == answer["valid"]
                assert int(row["answered_at"]) == int(datetime.fromisoformat(answer["answered_at"]).timestamp())
            else:
                assert row["status"] == "UNANSWERED" and row["answer"] is None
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
        primary_exam = query("SELECT e.id FROM exam_versions e JOIN certifications c "
                             "ON c.id=e.certification_id WHERE c.code='sample-ai' AND e.code='2026'")
        unchanged_exam, recreated_exam, new_exam = query(
            f"SELECT id FROM exam_versions WHERE id<>{primary_exam} ORDER BY id LIMIT 3"
        ).splitlines()
        initial_settings = {"domain_codes": [], "question_count": 5, "order": "REGISTERED", "shuffle_choices": False}
        initial = {exam: initial_settings for exam in (primary_exam, unchanged_exam, recreated_exam)}
        guest_state(expiring_file, initial)
        newcomer.add_cookies([next(value for value in expiring.cookies() if value["name"] == "cw_guest")])
        expiry_operation = prepare(newcomer, newcomer_page)
        stable_before = guest_state(expiring_file)
        cap_old = expiry_operation
        for attempt in range(34):
            guest_state(expiring_file, {primary_exam: initial_settings | {"question_count": 5 + attempt % 2 * 5}})
            current = prepare(newcomer, newcomer_page)
            assert json.loads(current[0])["snapshot_id"] != json.loads(expiry_operation[0])["snapshot_id"]
            expiry_operation = current
        assert send(cap_old, "")[0] == 409
        assert guest_state(expiring_file)["created_at"] == stable_before["created_at"]
        assert guest_state(expiring_file)["activity_at"] == stable_before["activity_at"]
        assert guest_state(expiring_file)["source_id"] == stable_before["source_id"]
        # The last iteration used a different value. Create a final snapshot for the settings recovery scenario.
        guest_state(expiring_file, initial)
        expiry_operation = prepare(newcomer, newcomer_page)
        same_preview = prepare(newcomer, newcomer_page)
        assert json.loads(same_preview[0])["snapshot_id"] == json.loads(expiry_operation[0])["snapshot_id"]
        print("GAP-001 STEP2 PASS: 35+ previews roll over without extending deadlines or authorizing retired consent")
        original_session = expiring_file.read_bytes()
        def at_age(seconds):
            boundary, replacements = re.subn(
                rb's:10:"created_at";i:\d+;',
                f's:10:"created_at";i:{int(time()) - seconds};'.encode(),
                original_session, count=1,
            )
            assert replacements == 1
            expiring_file.write_bytes(boundary)
            return boundary

        read_context = newcomer_page.locator("[data-actor-context]").get_attribute("data-actor-context")
        preview_read = {"X-Actor-Context": read_context}
        at_age(604795)
        assert newcomer.request.get(api + "/preview", headers=preview_read).ok
        for age in (604800, 604801):
            boundary = at_age(age)
            assert newcomer.request.get(api + "/preview", headers=preview_read).status == 410
            assert send(expiry_operation, "")[0] == 410
            assert expiring_file.read_bytes() == boundary
        assert query("SELECT COUNT(*) FROM history_migrations") == "3"
        print("GAP-001 PASS: preview and writes respect guest absolute expiry before, at and after the boundary")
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
        def save_preference(context, actor, count):
            payload = initial_settings | {
                "certification_code": "sample-ai", "question_count": count, "operation_id": uuid4(),
            }
            result = api_request(context, origin, "/learning-preferences/2026", "PUT", payload, actor)
            assert result.ok, result.text()

        save_preference(expiring, expiring_actor, 10)
        guest_state(expiring_file, {recreated_exam: None})
        guest_state(expiring_file, {recreated_exam: initial_settings, new_exam: initial_settings})
        member_settings_page = newcomer.new_page()
        member_settings_page.goto(public_question)
        member_actor = member_settings_page.locator("form").filter(
            has=member_settings_page.get_by_role("button", name="この問題を解く")
        ).locator('input[name="actor"]').input_value()
        save_preference(newcomer, member_actor, 20)
        member_settings = query(
            f"SELECT settings, revision FROM learning_preferences WHERE member_id={state} AND exam_version_id={primary_exam}"
        )
        pending_operation_id = json.loads(expiry_operation[0])["operation_id"]
        receipts = query(f"SELECT id, HEX(request_hash), result_reference FROM operation_receipts "
                         f"WHERE operation_uuid='{pending_operation_id}'")
        migration_row_query = ("SELECT migration_uuid, HEX(snapshot_hash), HEX(source_guest_hash), "
                               "JSON_REMOVE(migrated_counts,'$.cleanup_pending'), completed_at, expires_at "
                               "FROM history_migrations ORDER BY id DESC LIMIT 1")
        migration_row = query(migration_row_query)
        assert query("SELECT JSON_EXTRACT(migrated_counts,'$.cleanup_pending') "
                     "FROM history_migrations ORDER BY id DESC LIMIT 1") == "true"
        status, recovered = send(expiry_operation, "")
        assert status == 200 and recovered["data"]["guest_cleanup_pending"] is False, recovered
        assert query(migration_row_query) == migration_row
        assert query("SELECT JSON_EXTRACT(migrated_counts,'$.cleanup_pending') "
                     "FROM history_migrations ORDER BY id DESC LIMIT 1") == "false"
        read_context = newcomer_page.locator("[data-actor-context]").get_attribute("data-actor-context")
        after_cleanup = newcomer.request.get(api + "/preview", headers={"X-Actor-Context": read_context}).json()["data"]
        assert after_cleanup["counts"] == {"sessions": 1, "answers": 1, "bookmarks": 1, "tests": 0}, after_cleanup
        assert after_cleanup["eligible"] is False
        assert guest_state(expiring_file)["preferences"] == {
            primary_exam: initial_settings | {"question_count": 10}, recreated_exam: initial_settings,
            new_exam: initial_settings,
        }
        assert query(f"SELECT settings, revision FROM learning_preferences WHERE member_id={state} "
                     f"AND exam_version_id={primary_exam}") == member_settings
        assert query(f"SELECT id, HEX(request_hash), result_reference FROM operation_receipts "
                     f"WHERE operation_uuid='{pending_operation_id}'") == receipts
        print("GAP-001 STEP2 PASS: worker exit, TB26/TB44, unchanged/updated/new/recreated settings and member write")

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
        # A full logical sandbox backup taken immediately before migration.
        restore_guest, restore_page = learner()
        restore_page.goto(public_question)
        restore_page.get_by_role("button", name="この問題を解く").click()
        old_guest_cookie = next(value for value in restore_guest.cookies() if value["name"] == "cw_guest")
        newcomer.add_cookies([old_guest_cookie])
        restore_operation = prepare(newcomer, newcomer_page)
        dump = subprocess.check_output(mysqldump(container), text=True)
        assert send(restore_operation, "")[0] == 200
        assert query("SELECT COUNT(*) FROM history_migrations") == "5"
        query(dump)
        assert query("SELECT COUNT(*) FROM history_migrations") == "4"
        assert send(restore_operation, "restore-epoch")[0] == 401

        renewed, renewed_page = learner()
        renewed.set_extra_http_headers({"X-History-Test-Fault": "restore-epoch"})
        renewed.add_cookies([old_guest_cookie])
        oauth(renewed_page, subject="gap001-new-member", email="gap001-member@example.invalid")
        assert "/account/history-migration" not in renewed_page.url
        renewed_page.goto(public_question)
        epoch_actor = renewed_page.locator("form").filter(
            has=renewed_page.get_by_role("button", name="この問題を解く")
        ).locator('input[name="actor"]').input_value()
        renewed_cookie = "; ".join(f"{value['name']}={value['value']}" for value in renewed.cookies())
        fresh_headers = restore_operation[1] | {"Cookie": renewed_cookie,
            "X-CSRF-Token": unquote(cookie(renewed, "csrfToken"))}
        assert send((restore_operation[0], fresh_headers), "restore-epoch")[0] == 403
        assert renewed.request.get(api + "/preview", headers={"X-Actor-Context": epoch_actor}).status == 404
        assert renewed.request.get(origin + "/account/history-migration", max_redirects=0).status == 303
        issue = renewed.request.post(origin + "/api/v1/operation-contexts",
            data={"operation": "history-migration",
                  "target": {"snapshot_id": json.loads(restore_operation[0])["snapshot_id"]}},
            headers={"X-Actor-Context": epoch_actor, "X-CSRF-Token": fresh_headers["X-CSRF-Token"]})
        assert issue.status == 400, issue.text()
        fresh_guest, fresh_page = learner()
        fresh_guest.set_extra_http_headers({"X-History-Test-Fault": "restore-epoch"})
        fresh_guest.add_cookies([old_guest_cookie])
        fresh_page.goto(public_question)
        assert cookie(fresh_guest, "cw_guest") != old_guest_cookie["value"]
        fresh_page.get_by_role("button", name="この問題を解く").click()
        assert "/practice/" in fresh_page.url
        assert query("SELECT COUNT(*) FROM history_migrations") == "4"
        print("GAP-001 STEP2 PASS: pre-migration DB dump restoration and old/new cookie and context matrix")
        browser.close()


if __name__ == "__main__":
    run(*sys.argv[1:4], Path(sys.argv[4]))
