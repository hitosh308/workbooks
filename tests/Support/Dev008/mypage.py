"""Exercise the read-only My Page with isolated MySQL and Chromium."""

import json
from pathlib import Path
import re
import sys
import time

from playwright.sync_api import expect, sync_playwright

from browser import sql


def run(origin, container, executable, fixtures, screenshots):
    screenshots.mkdir(parents=True, exist_ok=True)
    tokens = json.loads(fixtures.read_text())
    question = "practice-example-1"
    question_url = f"{origin}/questions/{question}"
    mypage_url = origin + "/mypage"
    result_link = "演習結果へ"

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=executable, args=["--no-sandbox"])

        def learner(token=None):
            context = browser.new_context(viewport={"width": 390, "height": 844})
            if token is not None:
                context.add_cookies([{"name": "cw_member", "value": token, "url": origin, "httpOnly": True}])
            return context.new_page()

        def show(page):
            response = page.goto(mypage_url)
            assert response.status == 200
            assert response.headers["cache-control"] == "private, no-store"
            assert response.headers["x-robots-tag"] == "noindex"
            expect(page.get_by_role("heading", name="マイページ")).to_be_visible()
            assert page.locator("html").evaluate("(node) => node.scrollWidth <= window.innerWidth")

        def start(page):
            page.goto(question_url)
            page.get_by_role("button", name="この問題を解く").click()
            expect(page.get_by_role("heading", name="問題演習")).to_be_visible()
            return page.url.rsplit("/", 1)[-1]

        def answer(page):
            page.locator("#question-answer .ui-choices input").first.check()
            page.get_by_role("button", name="回答する").click()
            expect(page.get_by_role("heading", name="正解・解説")).to_be_visible()

        guest = learner()
        guest.goto(origin)
        guest.get_by_role("link", name="マイページ").filter(visible=True).click()
        expect(guest.get_by_text("表示できる学習記録はありません。")).to_be_visible()
        guest.goto(question_url)
        storage = Path("tmp/sessions/guest-practice")
        previous_files = set(storage.glob("sess_*"))
        guest.get_by_role("button", name="ブックマーク登録").click()
        [guest_file] = set(storage.glob("sess_*")) - previous_files
        guest_session = start(guest)
        guest.get_by_role("button", name="中断", exact=True).click()
        saved_guest = guest_file.read_bytes()
        show(guest)
        assert guest_file.read_bytes() == saved_guest
        expect(guest.get_by_text("ゲスト履歴の保存期限", exact=False)).to_be_visible()
        expect(guest.get_by_text("ブックマークから出題可能 1 問", exact=False)).to_be_visible()
        guest.screenshot(path=screenshots / "s021-guest.png", full_page=True)
        guest.get_by_role("link", name="復習メニュー", exact=True).filter(visible=True).click()
        expect(guest.get_by_text("出題可能 1問", exact=False)).to_be_visible()
        show(guest)
        guest.get_by_role("link", name="再開画面へ").click()
        guest.get_by_role("button", name="再開", exact=True).click()
        answer(guest)
        show(guest)
        expect(guest.get_by_role("link", name=result_link)).to_have_count(1)
        guest.get_by_role("link", name=result_link).click()
        assert guest.url.endswith(f"/practice/{guest_session}/result")
        assert sql(container, f"SELECT COUNT(*) FROM learning_sessions WHERE id='{guest_session}';").strip() == "0"

        expired, replaced = re.subn(
            rb'(s:11:"activity_at";i:)\d+;',
            lambda match: match[1] + str(int(time.time()) - 86401).encode() + b";",
            guest_file.read_bytes(),
            count=1,
        )
        assert replaced == 1
        guest_file.write_bytes(expired)
        show(guest)
        expect(guest.get_by_text("ゲスト学習データの期限が切れたか", exact=False)).to_be_visible()
        expect(guest.get_by_role("link", name=result_link)).to_have_count(0)
        assert guest_file.read_bytes() == expired, "GET /mypage must leave expired guest state untouched"

        owner = learner(tokens["owner"])
        owner_session = start(owner)
        answer(owner)
        show(owner)
        expect(owner.get_by_text("会員の学習記録")).to_be_visible()
        expect(owner.get_by_text("ブックマークから出題可能 0 問", exact=False)).to_be_visible()
        expect(owner.get_by_role("link", name=result_link)).to_have_attribute(
            "href", f"/practice/{owner_session}/result")
        owner.screenshot(path=screenshots / "s021-member.png", full_page=True)
        device = learner(tokens["device"])
        show(device)
        expect(device.get_by_role("link", name=result_link)).to_have_attribute(
            "href", f"/practice/{owner_session}/result")

        other = learner(tokens["other"])
        show(other)
        expect(other.get_by_role("link", name=result_link)).to_have_count(0)
        assert other.request.get(f"{origin}/practice/{owner_session}/result").status == 404

        def stored():
            return sql(container, f"""
                SELECT s.revision, s.status, a.invalidated_at
                FROM learning_sessions s JOIN answers a ON a.learning_session_id=s.id
                WHERE s.id='{owner_session}';
            """)

        before = stored()
        assert before
        try:
            sql(container, f"UPDATE questions SET status='SUSPENDED' WHERE code='{question}';")
            show(owner)
            expect(owner.get_by_role("link", name=result_link)).to_have_count(0)
            assert stored() == before, "GET /mypage changed the saved revision or answer validity"
        finally:
            sql(container, f"UPDATE questions SET status='PUBLISHED' WHERE code='{question}';")
        show(owner)
        owner.get_by_role("button", name="ログアウト").click()
        show(owner)
        expect(owner.get_by_role("link", name=result_link)).to_have_count(0)

        sql(container, "UPDATE member_sessions SET revoked_at=UTC_TIMESTAMP(6) "
                       "WHERE member_id=(SELECT MIN(id) FROM members);")
        assert device.request.get(mypage_url).status == 401
    print("DEV-013 S021 PASS: guest expiry, resume, results, bookmarks, mock member, device, isolation and read-only GET")


if __name__ == "__main__":
    run(sys.argv[1], sys.argv[2], sys.argv[3], Path(sys.argv[4]), Path(sys.argv[5]))
