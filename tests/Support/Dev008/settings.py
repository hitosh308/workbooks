"""Verify member settings against the migrated MySQL schema and real browser cookies."""

import json
from pathlib import Path
import sys
from uuid import uuid4

from playwright.sync_api import expect, sync_playwright

from browser import check_reflow, sql


def run(origin, container, executable, fixtures, screenshots):
    screenshots.mkdir(parents=True, exist_ok=True)
    tokens = json.loads(fixtures.read_text())
    settings = origin + "/account/settings"
    withdrawal = origin + "/account/withdrawal"
    analytics = origin + "/api/v1/analytics-consent"
    question = origin + "/questions/practice-example-1"

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=executable, args=["--no-sandbox"])

        def learner(token=None):
            context = browser.new_context(viewport={"width": 390, "height": 844})
            if token is not None:
                context.add_cookies([{"name": "cw_member", "value": token, "url": origin, "httpOnly": True}])
            return context.new_page()

        def assert_private(response):
            assert response.headers["cache-control"] == "private, no-store"
            assert response.headers["x-robots-tag"] == "noindex"

        guest = learner()
        for url in (settings, withdrawal):
            response = guest.request.get(url)
            assert response.status == 401
            assert_private(response)
        guest.goto(question)
        guest.get_by_role("button", name="ブックマーク登録").click()
        expect(guest.get_by_role("button", name="ブックマーク解除")).to_be_visible()
        guest_actor = guest.locator('input[name="actor"]').first.input_value()
        guest_csrf = guest.locator('input[name="_csrfToken"]').first.input_value()
        guest_headers = {"X-Actor-Context": guest_actor, "X-CSRF-Token": guest_csrf}
        payload = {"operation_id": str(uuid4()), "analytics_enabled": False}
        response = guest.request.put(analytics, headers=guest_headers, data=payload)
        assert response.status == 200
        assert response.json() == {"data": {"operation_id": payload["operation_id"], "saved": True}}
        assert_private(response)
        for suffix in ("reauth", "confirm"):
            assert guest.request.post(withdrawal + "/" + suffix, form={"_csrfToken": guest_csrf}).status == 401
        print("PASS guest consent, private settings and independent guest bookmark")

        guest.context.add_cookies([{"name": "cw_member", "value": tokens["owner"], "url": origin, "httpOnly": True}])
        guest.goto(origin + "/mypage")
        guest.get_by_role("link", name="会員設定", exact=True).click()
        owner = guest
        response = owner.reload()
        assert response.status == 200
        assert_private(response)
        assert response.headers["referrer-policy"] == "no-referrer"
        expect(owner.get_by_role("heading", name="会員設定")).to_be_visible()
        expect(owner.get_by_text("changed@example.invalid", exact=True)).to_be_visible()
        expect(owner.get_by_text("other@example.invalid")).to_have_count(0)
        expect(owner.get_by_text("同意済みの版 fixture-1", exact=False)).to_have_count(2)
        expect(owner.get_by_text("登録日時", exact=True)).to_be_visible()
        check_reflow(owner)
        assert owner.locator("html").evaluate("(node) => node.scrollWidth <= window.innerWidth")
        for label, document in (("利用規約", "terms-fixture"), ("プライバシーポリシー", "privacy-fixture")):
            url = owner.locator("main").get_by_role("link", name=label, exact=True).get_attribute("href")
            assert owner.request.get(origin + url).text() == document

        device = learner(tokens["device"])
        assert device.goto(settings).status == 200
        expect(device.locator("#analytics-current")).to_have_text("未設定")
        other = learner(tokens["other"])
        assert other.goto(settings + "?member_id=1").status == 200
        expect(other.get_by_text("other@example.invalid", exact=True)).to_be_visible()
        expect(other.get_by_text("changed@example.invalid", exact=True)).to_have_count(0)
        form = owner.locator("#analytics-consent")
        actor = form.get_attribute("data-actor")
        csrf = form.locator('input[name="_csrfToken"]').input_value()
        headers = {"X-Actor-Context": actor, "X-CSRF-Token": csrf}
        for invalid in ({**payload, "analytics_enabled": "true"}, {**payload, "member_id": 1},
                        {**payload, "operation_id": "invalid"}, {"analytics_enabled": False}):
            denied = owner.request.put(analytics, headers=headers, data=invalid)
            assert denied.status == 400 and denied.json()["error"]["code"] == "INVALID_REQUEST"
        assert owner.request.put(analytics, headers={"X-Actor-Context": actor}, data=payload).status == 403
        bad_context = {**headers, "X-Actor-Context": device.locator("#analytics-consent").get_attribute("data-actor")}
        assert owner.request.put(analytics, headers=bad_context, data=payload).status == 403
        assert owner.request.put(analytics, headers={**headers, "X-Actor-Context": guest_actor}, data=payload).status == 403
        assert owner.request.get(analytics).status >= 400

        expect(owner.locator("#analytics-current")).to_have_text("同意しない")
        third_party_requests = []
        owner.on("request", lambda request: third_party_requests.append(request.url)
                 if not request.url.startswith(origin + "/") else None)
        for enabled, label in ((True, "同意する"), (False, "同意しない")):
            owner.get_by_label(label, exact=True).check()
            with owner.expect_response(lambda response: response.url == analytics) as result:
                form.get_by_role("button", name="設定を保存").click()
            assert result.value.status == 200
            expect(owner.get_by_role("status")).to_have_text("解析設定を保存しました。")
            expect(owner.locator("#analytics-current")).to_have_text(label)
            owner.reload()
            expect(owner.get_by_label(label, exact=True)).to_be_checked()
            cookies = [cookie for cookie in owner.context.cookies() if cookie["name"] == "cw_analytics_consent"]
            assert len(cookies) == 1 and cookies[0]["httpOnly"] and cookies[0]["expires"] == -1
            assert cookies[0]["value"] == str(int(enabled))
        assert not third_party_requests
        height = owner.locator("html").evaluate("(node) => node.scrollHeight")
        owner.set_viewport_size({"width": 390, "height": max(844, height)})
        owner.evaluate("window.scrollTo(0, 0)")
        owner.screenshot(path=screenshots / "s029-settings.png", full_page=True)
        owner.set_viewport_size({"width": 390, "height": 844})
        print("PASS member boundaries, versioned policy links, API20 validation, consent and refusal")

        before = sql(container, "SELECT id, incarnation_uuid FROM members ORDER BY id;")
        owner.get_by_role("link", name="退会手続きの案内").click()
        response = owner.reload()
        assert_private(response)
        expect(owner.get_by_role("heading", name="退会", exact=True)).to_be_visible()
        expect(owner.get_by_text("現在、退会手続きを開始できません。")).to_be_visible()
        expect(owner.get_by_text("changed@example.invalid", exact=True)).to_be_visible()
        expect(owner.locator("form[action^='/account/withdrawal']")).to_have_count(0)
        check_reflow(owner)
        owner.screenshot(path=screenshots / "s030-withdrawal-unavailable.png", full_page=True)
        account_context = owner.locator('input[name="account_context"]').input_value()
        for suffix in ("reauth", "confirm"):
            route = withdrawal + "/" + suffix
            assert owner.request.get(route).status >= 400
            assert owner.request.post(route, form={"account_context": account_context}).status == 403
            response = owner.request.post(route, form={"account_context": account_context, "_csrfToken": csrf})
            assert response.status == 503
            assert_private(response)
        assert sql(container, "SELECT id, incarnation_uuid FROM members ORDER BY id;") == before
        owner.get_by_role("link", name="会員設定に戻る").click()
        expect(owner.get_by_role("heading", name="会員設定")).to_be_visible()
        assert owner.request.get(origin + "/account/logout").status >= 400
        owner.get_by_role("button", name="ログアウト", exact=True).click()
        expect(owner).to_have_url(origin + "/")
        assert owner.request.get(settings).status == 401
        assert device.request.get(settings).status == 200 and other.request.get(settings).status == 200
        assert owner.request.put(analytics, headers=headers, data=payload).status == 403
        expired = learner(tokens["owner"])
        assert expired.request.get(settings).status == 401
        owner.goto(question)
        expect(owner.get_by_role("button", name="ブックマーク解除")).to_be_visible()
        with owner.expect_response(lambda response: response.request.method == "POST"):
            owner.get_by_role("button", name="この問題を解く").click()
        expect(owner.get_by_role("heading", name="問題演習")).to_be_visible()
        print("PASS withdrawal fails closed, logout preserves other devices and guest learning")
        browser.close()


if __name__ == "__main__":
    run(sys.argv[1], sys.argv[2], sys.argv[3], Path(sys.argv[4]), Path(sys.argv[5]))
