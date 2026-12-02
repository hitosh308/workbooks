"""DEV-009 browser regression against isolated MySQL and signed Google HTTP fixtures."""
from base64 import b64encode
from hashlib import sha256
import json
from pathlib import Path
import subprocess
import sys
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
        expect(page_a.get_by_text("履歴の引き継ぎ機能は準備中です", exact=False)).to_be_visible()
        assert cookie(device_a, "cw_guest") == guest_cookie
        assert cookie(device_a, "cw_member").startswith("v1.")
        assert query("SELECT COUNT(*) FROM member_consents WHERE consented_at IS NOT NULL") == "2"
        assert query("SELECT COUNT(*) FROM learning_sessions") == "0"
        page_a.get_by_role("link", name="学習を続ける").click()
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
        browser.close()


if __name__ == "__main__":
    run(*sys.argv[1:4], Path(sys.argv[4]))
