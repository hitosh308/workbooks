"""Exercise the read-only My Page with isolated MySQL and Chromium."""

import json
from pathlib import Path
import re
import sys
import time

from playwright.sync_api import expect, sync_playwright

from browser import api_request, bulk_catalog, fictional_metadata, sql, uuid4


def add_qualifications(container, session, first, last):
    """Supply learned catalog entries whose formerly available exercises have no visible questions."""
    titles = {1: "架空 情報セキュリティ検定", 2: "架空 データ分析検定", 3: "架空 クラウド基礎認定"}
    rows = ",".join(f"({number}, '{titles.get(number, f'架空 学習資格 {number:02}')}')"
                    for number in range(first, last + 1))
    sql(container, f"""
        CREATE TEMPORARY TABLE dashboard_qualifications (n INT, title VARCHAR(255));
        INSERT INTO dashboard_qualifications VALUES {rows};
        INSERT INTO certifications (code, name, status, created, modified)
            SELECT CONCAT('dashboard-', n), title, 'PUBLISHED', UTC_TIMESTAMP(), UTC_TIMESTAMP()
            FROM dashboard_qualifications;
        INSERT INTO exam_versions (certification_id, code, name, status, created, modified)
            SELECT c.id, '2026', '2026年度版', 'PUBLISHED', UTC_TIMESTAMP(), UTC_TIMESTAMP()
            FROM dashboard_qualifications d JOIN certifications c ON c.code=CONCAT('dashboard-', d.n);
        UPDATE certifications c JOIN exam_versions e ON e.certification_id=c.id
            JOIN dashboard_qualifications d ON c.code=CONCAT('dashboard-', d.n)
            SET c.default_exam_version_id=e.id;
        INSERT INTO learning_sessions
            (id, member_id, exam_version_id, mode, settings, status, current_position, revision,
             started_at, completed_at, created, modified)
            SELECT UUID(), s.member_id, e.id, 'PRACTICE', JSON_OBJECT(), 'TERMINATED', 1, 0,
                UTC_TIMESTAMP() + INTERVAL d.n HOUR, UTC_TIMESTAMP() + INTERVAL d.n HOUR,
                UTC_TIMESTAMP(), UTC_TIMESTAMP()
            FROM dashboard_qualifications d JOIN certifications c ON c.code=CONCAT('dashboard-', d.n)
            JOIN exam_versions e ON e.certification_id=c.id JOIN learning_sessions s ON s.id='{session}';
    """)


def confirm_removal(page, row):
    row.locator("summary[aria-label=ブックマーク解除]").click()
    page.get_by_role("dialog", name="ブックマークを解除しますか？").get_by_role("button", name="解除する").click()


def check_bookmarks(owner, other, no_script, origin, container, screenshots, stored):
    learning = origin + "/mypage?sort=progress&all=1"
    mypage = learning + "&tab=bookmarks"
    bookmarks = owner.get_by_role("region", name="ブックマーク一覧")
    rows = bookmarks.locator("tbody tr")
    links = rows.locator('a[href^="/questions/"]')
    dialog = owner.get_by_role("dialog", name="ブックマークを解除しますか？")
    primary = "/questions/sample-1"
    cross = "/questions/dev008-bulk-020"
    assert owner.goto(origin + primary).ok
    owner.get_by_role("button", name="ブックマーク登録").click()
    assert owner.goto(learning).ok
    expect(owner.get_by_role("link", name="学習記録", exact=True)).to_have_attribute("aria-current", "page")
    expect(bookmarks).to_have_count(0)
    owner.get_by_role("link", name="ブックマーク一覧", exact=True).click()
    expect(owner).to_have_url(mypage)
    expect(owner.get_by_role("link", name="ブックマーク一覧", exact=True)).to_have_attribute("aria-current", "page")
    expect(owner.locator(".my-learning-card")).to_have_count(0)
    expect(rows).to_have_count(1)
    expect(links).to_have_attribute("href", primary)

    # A newer change on another device invalidates the list's earlier removal proof.
    assert no_script.goto(origin + primary).ok
    no_script.get_by_role("button", name="ブックマーク解除", exact=True).click()
    no_script.get_by_role("button", name="ブックマーク登録", exact=True).click()
    confirm_removal(owner, rows.first)
    expect(bookmarks.get_by_text("別の操作でブックマークが更新されました。", exact=False)).to_be_visible()
    expect(rows).to_have_count(1)
    expect(bookmarks.get_by_text("登録総数 1件")).to_be_visible()

    bulk_catalog(container, count=20)
    sql(container, f"""
        SET @first=(SELECT id FROM questions WHERE code='sample-1');
        SET @other=(SELECT id FROM questions WHERE code='dev008-bulk-020');
        SET @other_cert=(SELECT id FROM certifications WHERE code='sample-empty');
        SET @old=(SELECT id FROM exam_versions WHERE code='2025' AND
            certification_id=(SELECT certification_id FROM questions WHERE id=@first));
        DELETE FROM exam_questions WHERE question_id=@other;
        UPDATE questions SET certification_id=@other_cert WHERE id=@other;
        INSERT INTO exam_questions
            (exam_version_id,question_id,question_version_id,status,sort_order,created,modified)
        SELECT c.default_exam_version_id,q.question_id,q.id,'ACTIVE',1,UTC_TIMESTAMP(),UTC_TIMESTAMP()
        FROM question_versions q JOIN certifications c ON c.id=@other_cert WHERE q.question_id=@other;
        UPDATE question_versions SET body=REPEAT('長い架空問題文',40) WHERE question_id=@other;
        INSERT INTO question_versions
            (question_id,version_no,knowledge_item_id,question_type,body,explanation,difficulty,content_hash,
             status,required_selection_count,shuffle_enabled,change_type,predecessor_version_id,
             inherits_history,created,modified)
        SELECT question_id,2,knowledge_item_id,question_type,'過去の試験版の架空問題文',
            'ブックマークに表示しない架空解説',difficulty,UNHEX(SHA2('fix01-old-version',256)),
            status,required_selection_count,shuffle_enabled,'MINOR',id,1,UTC_TIMESTAMP(),UTC_TIMESTAMP()
        FROM question_versions WHERE question_id=@first;
        SET @old_version=LAST_INSERT_ID();
        INSERT INTO question_choices
            (question_version_id,code,body,is_correct,explanation,sort_order,created,modified)
        SELECT @old_version,code,'ブックマークに表示しない架空選択肢',is_correct,explanation,sort_order,created,modified
        FROM question_choices WHERE question_version_id=(SELECT id FROM question_versions
            WHERE question_id=@first AND version_no=1);
        UPDATE exam_questions SET status='SUPERSEDED' WHERE exam_version_id=@old AND question_id=@first;
        INSERT INTO exam_questions
            (exam_version_id,question_id,question_version_id,status,sort_order,created,modified)
        VALUES (@old,@first,@old_version,'ACTIVE',1,UTC_TIMESTAMP(),UTC_TIMESTAMP());
        {fictional_metadata('v.id = @old_version')}
        INSERT INTO bookmarks (member_id,question_id,created,modified)
        SELECT (SELECT MIN(id) FROM members),id,TIMESTAMP('2026-12-16 00:00:00')
            + INTERVAL CAST(RIGHT(code,3) AS UNSIGNED) SECOND,UTC_TIMESTAMP()
        FROM questions WHERE code LIKE 'dev008-bulk-%';
        UPDATE bookmarks SET created='2026-12-16 01:00:00' WHERE question_id=@first;
    """)
    saved = stored()
    assert owner.goto(mypage).ok
    expect(bookmarks.get_by_role("columnheader")).to_have_text(["資格名", "問題"])
    expect(bookmarks.get_by_role("link", name="復習メニュー", exact=True)).to_have_count(0)
    expect(bookmarks.get_by_role("link", name="ブックマーク一覧", exact=True)).to_have_count(0)
    expect(rows).to_have_count(20)
    expected_links = [primary] + [f"/questions/dev008-bulk-{n:03}" for n in range(20, 1, -1)]
    assert [link.get_attribute("href") for link in links.all()] == expected_links
    expect(rows.nth(1).get_by_role("cell").first).to_have_text("架空 準備資格")
    expect(links.first).to_contain_text("基礎の架空問題")
    expect(links.nth(1)).to_contain_text("…")
    assert owner.request.get(origin + "/learning-bookmarks/sample-1").status == 404
    assert owner.request.post(origin + "/learning-bookmarks/sample-1", form={"return_to": "mypage"}).status == 403
    assert other.goto(mypage).ok
    expect(other.get_by_text("ブックマークした問題はありません。")).to_be_visible()
    trigger = rows.first.locator("summary[aria-label=ブックマーク解除]")
    for cancel in (lambda: dialog.get_by_role("link", name="キャンセル").click(),
                   lambda: owner.keyboard.press("Escape"),
                   lambda: owner.get_by_role("heading", name="ブックマーク一覧").click()):
        trigger.click()
        expect(dialog).to_be_visible()
        expect(dialog.get_by_role("link", name="キャンセル")).to_be_focused()
        cancel()
        expect(dialog).to_have_count(0)
    assert stored() == saved

    # The standard version wins even if the old exam contains a newer question version.
    # When the standard question fails the quality gate, both screens show the eligible fallback.
    sql(container, """UPDATE question_versions v JOIN questions q ON q.id=v.question_id
        SET v.approved_quality_review_id=NULL WHERE q.code='sample-1' AND v.version_no=1""")
    owner.reload()
    expect(links.first).to_have_text("過去の試験版の架空問題文")
    link = links.first.get_attribute("href")
    links.first.click()
    expect(owner.get_by_text("過去の試験版の架空問題文", exact=True)).to_be_visible()
    assert owner.url == origin + link
    sql(container, """
        UPDATE questions SET status='SUSPENDED' WHERE code='sample-1';
        UPDATE certifications SET status='SUSPENDED' WHERE code='sample-empty';
    """)
    assert owner.goto(mypage).ok
    expect(rows.locator("p", has_text="公開停止・利用不可")).to_have_count(2)
    for path in (primary, cross):
        assert owner.request.get(origin + path).status == 404
        expect(rows.locator(f'a[href="{path}"]')).to_have_count(0)
    for secret in ("過去の試験版の架空問題文", "長い架空問題文", "ブックマークに表示しない架空"):
        expect(bookmarks).not_to_contain_text(secret)
    assert stored() == saved
    # Drop the first response after the write commits. The retry must use the same signed operation.
    delete_requests = []
    primary_api = origin + "/api/v1/bookmarks/sample-1"

    def lose_committed_response(route):
        delete_requests.append((route.request.post_data_json, route.request.headers["x-operation-context"]))
        if len(delete_requests) == 1:
            assert route.fetch().ok
            route.abort()
        else:
            route.continue_()

    owner.route(primary_api, lose_committed_response)
    owner.evaluate("window.inPlaceBookmarkUpdate = true")
    confirm_removal(owner, rows.first)
    expect(bookmarks.get_by_text("登録総数 20件")).to_be_visible()
    expect(owner).to_have_url(mypage)
    assert owner.evaluate("window.inPlaceBookmarkUpdate") is True
    assert len(delete_requests) == 2 and delete_requests[0] == delete_requests[1]
    owner.unroute(primary_api, lose_committed_response)
    expect(rows).to_have_count(20)
    expect(rows.locator("p", has_text="公開停止・利用不可")).to_have_count(1)
    sql(container, """UPDATE certifications SET status='PUBLISHED' WHERE code='sample-empty';
        INSERT INTO bookmarks (member_id,question_id,created,modified)
        SELECT (SELECT MIN(id) FROM members),id,'2026-12-16 01:00:00',UTC_TIMESTAMP()
        FROM questions WHERE code='sample-1';
        UPDATE questions SET status='PUBLISHED' WHERE code='sample-1';
    """)

    assert owner.goto(mypage).ok
    bookmarks.get_by_role("link", name="次へ").click()
    expect(owner).to_have_url(mypage + "&bookmark_page=2#learning-bookmarks")
    owner.get_by_role("link", name="学習記録", exact=True).click()
    expect(owner.locator(".my-learning-card")).to_have_count(22)
    expect(owner.get_by_role("combobox", name="並び替え")).to_have_value("progress")
    owner.get_by_role("link", name="ブックマーク一覧", exact=True).click()
    expect(owner).to_have_url(mypage + "&bookmark_page=2")
    expect(rows).to_have_count(1)
    expect(links).to_have_attribute("href", "/questions/dev008-bulk-001")

    # Fail both initial sends, including the automatic retry. Resume with the original proof.
    delete_requests.clear()
    last_api = origin + "/api/v1/bookmarks/dev008-bulk-001"

    def interrupted_send(route):
        delete_requests.append((route.request.post_data_json, route.request.headers["x-operation-context"]))
        if len(delete_requests) <= 2:
            route.abort()
        else:
            route.continue_()

    owner.route(last_api, interrupted_send)
    owner.evaluate("window.inPlaceBookmarkUpdate = true")
    confirm_removal(owner, rows)
    expect(bookmarks.get_by_text("解除の結果を確認できませんでした。", exact=False)).to_be_visible()
    expect(rows).to_have_count(1)
    expect(bookmarks.get_by_text("登録総数 21件")).to_be_visible()
    bookmarks.get_by_role("button", name="再試行").click()
    expect(owner).to_have_url(mypage)
    assert owner.evaluate("window.inPlaceBookmarkUpdate") is True
    assert len(delete_requests) == 3 and all(entry == delete_requests[0] for entry in delete_requests)
    owner.unroute(last_api, interrupted_send)
    expect(rows).to_have_count(20)
    expect(bookmarks.get_by_role("link", name="次へ")).to_have_count(0)

    # Keep three distinct fixtures for review screenshots after checking the 20-row boundary.
    sql(container, """
        DELETE b FROM bookmarks b JOIN questions q ON q.id=b.question_id
        WHERE b.member_id=(SELECT MIN(id) FROM members) AND q.code LIKE 'dev008-bulk-%'
          AND q.code NOT IN ('dev008-bulk-019','dev008-bulk-020');
    """)
    for width in (1280, 390, 320):
        owner.set_viewport_size({"width": width, "height": 900})
        assert owner.goto(origin + "/mypage?sort=progress&tab=bookmarks").ok
        expect(rows).to_have_count(3)
        assert owner.locator("html").evaluate("node => node.scrollWidth <= window.innerWidth"), width
        cells = rows.first.get_by_role("cell")
        assert cells.first.bounding_box()["x"] < cells.last.bounding_box()["x"], width
        owner.screenshot(path=screenshots / f"s021-bookmarks-{width}.png", full_page=True)
        owner.locator("html").evaluate("node => node.style.fontSize = '200%'")
        assert owner.locator("html").evaluate("node => node.scrollWidth <= window.innerWidth"), (width, "200% text")
        if width == 320:
            owner.set_viewport_size({"width": 320, "height": 568})
            expect(owner.locator("html")).to_have_css("font-size", "32px")
            expect(bookmarks.get_by_role("columnheader")).to_have_text(["資格名", "問題"])
            qualification = cells.first.bounding_box()
            question = cells.last.bounding_box()
            table = bookmarks.get_by_role("table").bounding_box()
            assert question["y"] >= qualification["y"] + qualification["height"]
            assert question["width"] >= table["width"] * 0.95
            owner.screenshot(path=screenshots / "s021-bookmarks-320-text-200.png", full_page=True)
        else:
            owner.locator("html").evaluate("node => node.style.fontSize = ''")
        trigger = rows.first.locator("summary[aria-label=ブックマーク解除]")
        trigger.click()
        expect(dialog).to_be_visible()
        bounds = dialog.bounding_box()
        assert bounds["x"] >= 0 and bounds["x"] + bounds["width"] <= width, (width, bounds)
        assert bounds["y"] >= 0 and bounds["y"] + bounds["height"] <= owner.viewport_size["height"], (width, bounds)
        if width != 320:
            owner.screenshot(path=screenshots / f"s021-confirm-{width}.png", full_page=True)
            owner.keyboard.press("Escape")
            expect(dialog).to_have_count(0)
            continue

        cancel = dialog.get_by_role("link", name="キャンセル")
        remove = dialog.get_by_role("button", name="解除する")
        for action in (cancel, remove):
            expect(action).to_be_in_viewport(ratio=1)
            bounds = action.bounding_box()
            assert bounds["width"] >= 44 and bounds["height"] >= 44
            assert action.evaluate("""node => {
                const text = document.createRange();
                text.selectNodeContents(node);
                return text.getClientRects().length === 1;
            }""")
        assert cancel.bounding_box()["y"] < remove.bounding_box()["y"]
        owner.screenshot(path=screenshots / "s021-confirm-320.png")
        before_cancel = stored()
        cancel.click()
        expect(dialog).to_have_count(0)
        expect(trigger).to_be_focused()
        expect(bookmarks.get_by_text("登録総数 3件")).to_be_visible()
        assert stored() == before_cancel

        owner.evaluate("window.inPlaceBookmarkUpdate = true")
        trigger.click()
        with owner.expect_response(primary_api) as response:
            remove.click()
        assert response.value.ok
        expect(rows).to_have_count(2)
        expect(bookmarks.get_by_text("登録総数 2件")).to_be_visible()
        expect(rows.locator(f'a[href="{primary}"]')).to_have_count(0)
        expect(owner.get_by_role("link", name="ブックマーク一覧", exact=True)).to_have_attribute("aria-current", "page")
        assert owner.evaluate("window.inPlaceBookmarkUpdate") is True
        owner.screenshot(path=screenshots / "s021-removed-320-text-200.png", full_page=True)

    assert no_script.goto(mypage).ok
    no_script_bookmarks = no_script.get_by_role("region", name="ブックマーク一覧")
    confirm_removal(no_script, no_script_bookmarks.locator("tbody tr").first)
    expect(no_script).to_have_url(mypage + "#learning-bookmarks")
    expect(no_script_bookmarks.get_by_text("登録総数 1件")).to_be_visible()


def run(origin, container, executable, fixtures, screenshots):
    screenshots.mkdir(parents=True, exist_ok=True)
    tokens = json.loads(fixtures.read_text())
    question = "practice-example-1"
    question_url = f"{origin}/questions/{question}"
    mypage_url = origin + "/mypage"
    history_url = mypage_url + "/history"
    result_link = "演習結果へ"

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=executable, args=["--no-sandbox"])

        def learner(token=None, javascript=True):
            context = browser.new_context(viewport={"width": 390, "height": 844}, java_script_enabled=javascript)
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
            page.locator('input[name=confidence][value=HIGH]').check()
            page.get_by_role("button", name="回答する").click()
            expect(page.get_by_role("heading", name="正解・解説")).to_be_visible()

        guest = learner()
        assert guest.request.get(history_url).status == 401
        guest.goto(origin)
        guest.get_by_role("link", name="マイページ").filter(visible=True).click()
        expect(guest.get_by_text("表示できる学習記録はありません。")).to_be_visible()
        expect(guest.get_by_role("link", name="資格を探す", exact=True)).to_be_visible()
        expect(guest.get_by_role("heading", name="演習を続ける")).to_have_count(0)
        expect(guest.locator(".my-learning-totals, .my-learning-card, .my-learning-history")).to_have_count(0)
        expect(guest.get_by_role("link", name="学習記録", exact=True)).to_have_attribute("aria-current", "page")
        guest.get_by_role("link", name="ブックマーク一覧", exact=True).click()
        expect(guest.get_by_text("ブックマークした問題はありません。")).to_be_visible()
        expect(guest.get_by_text("保存上限は回答500件", exact=False)).to_be_visible()
        guest.screenshot(path=screenshots / "s021-empty-390.png", full_page=True)
        guest.set_viewport_size({"width": 1280, "height": 900})
        guest.screenshot(path=screenshots / "s021-empty-1280.png", full_page=True)
        guest.set_viewport_size({"width": 390, "height": 844})
        guest.goto(question_url)
        storage = Path("tmp/sessions/guest-practice")
        previous_files = set(storage.glob("sess_*"))
        guest.get_by_role("button", name="ブックマーク登録").click()
        [guest_file] = set(storage.glob("sess_*")) - previous_files
        guest_session = start(guest)
        guest.get_by_role("button", name="中断", exact=True).click()
        saved_guest = guest_file.read_bytes()
        for detail_path in ("/certifications/sample-ai", "/certifications/sample-ai/2026"):
            response = guest.goto(origin + detail_path)
            assert response.headers["cache-control"] == "private, no-store"
            assert response.headers["x-robots-tag"] == "noindex"
            expect(guest.get_by_role("link", name="この試験版の演習の続きへ")).to_have_attribute(
                "href", f"/practice/{guest_session}")
            expect(guest.get_by_text("ブックマークから出題可能 1 問", exact=True)).to_be_visible()
        guest.goto(origin + "/certifications/sample-ai/2025")
        expect(guest.get_by_role("link", name="この試験版の演習の続きへ")).to_have_count(0)
        assert guest_file.read_bytes() == saved_guest
        show(guest)
        assert guest_file.read_bytes() == saved_guest
        expect(guest.locator(".my-learning-card[open]")).to_have_count(1)
        expect(guest.locator(".my-learning-resume-row")).to_have_count(1)
        expect(guest.get_by_role("link", name="詳細学習状況")).to_have_count(0)
        expect(guest.get_by_role("link", name="ログイン", exact=True)).to_be_visible()
        expect(guest.get_by_text("ゲスト履歴の保存期限", exact=False)).to_be_visible()
        expect(guest.locator("dt:text-is('出題可能なブックマーク') + dd")).to_have_text("1 問")
        guest.screenshot(path=screenshots / "s021-guest.png", full_page=True)
        guest.get_by_role("link", name="資格詳細", exact=True).click()
        expect(guest).to_have_url(origin + "/certifications/sample-ai")
        show(guest)
        guest.get_by_role("link", name="この資格の復習メニュー", exact=True).click()
        expect(guest).to_have_url(origin + "/review?certification_code=sample-ai")
        expect(guest.locator('[data-review-mode="REVIEW_BOOKMARK"] .review-count')).to_have_text("1 問")
        expect(guest.locator('a[href*="mode=REVIEW_UNANSWERED"]')).to_have_attribute(
            "href", re.compile("exam_version_code=2026&standard_review=1"))
        show(guest)
        guest.get_by_role("link", name="ブックマーク一覧", exact=True).click()
        guest_bookmarks = guest.get_by_role("region", name="ブックマーク一覧")
        expect(guest_bookmarks.locator('a[href^="/questions/"]')).to_have_attribute("href", f"/questions/{question}")
        expect(guest.get_by_text("ゲスト履歴の保存期限", exact=False)).to_be_visible()
        assert guest_file.read_bytes() == saved_guest
        guest.evaluate("window.inPlaceBookmarkUpdate = true")
        reads = []
        writes = []
        guest_bookmarks_url = mypage_url + "?tab=bookmarks"

        def lose_list_response(route):
            reads.append(route.request.url)
            if len(reads) == 1:
                route.abort()
            else:
                route.continue_()

        guest.on("request", lambda request: writes.append(request.url) if request.method == "DELETE" else None)
        guest.route(guest_bookmarks_url, lose_list_response)
        guest_bookmarks.locator("summary[aria-label=ブックマーク解除]").click()
        guest_bookmarks.get_by_role("button", name="解除する").evaluate("(button) => { button.click(); button.click(); }")
        expect(guest_bookmarks.get_by_text("ブックマーク一覧を更新できませんでした。", exact=False)).to_be_visible()
        expect(guest_bookmarks.get_by_text("登録総数 1件")).to_be_visible()
        guest_bookmarks.get_by_role("button", name="再試行").click()
        expect(guest).to_have_url(mypage_url + "?tab=bookmarks")
        expect(guest.get_by_text("ブックマークした問題はありません。")).to_be_visible()
        expect(guest_bookmarks.get_by_text("登録総数 0件")).to_be_visible()
        assert len(writes) == 1 and len(reads) == 2
        guest.unroute(guest_bookmarks_url, lose_list_response)
        assert guest.evaluate("window.inPlaceBookmarkUpdate") is True
        assert guest.goto(question_url).ok
        guest.get_by_role("button", name="ブックマーク登録").click()
        show(guest)
        guest.get_by_role("link", name="続きから解く").click()
        guest.get_by_role("button", name="再開", exact=True).click()
        answer(guest)
        show(guest)
        expect(guest.get_by_text("保持中の演習の回答 1 件", exact=True)).to_be_visible()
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
        guest.get_by_role("link", name="ブックマーク一覧", exact=True).click()
        expect(guest.get_by_text("ゲスト学習データの期限が切れたか", exact=False)).to_be_visible()
        expect(guest.get_by_text("ブックマークした問題はありません。")).to_be_visible()
        assert guest_file.read_bytes() == expired, "GET /mypage must leave expired guest state untouched"
        guest.screenshot(path=screenshots / "s021-expired-390.png", full_page=True)

        assert guest.goto(origin + "/review").ok
        expect(guest.get_by_text("ゲスト学習データの期限が切れたか", exact=False)).to_be_visible()
        expect(guest.locator("[data-review-certification]")).to_have_count(0)
        expect(guest.get_by_role("link", name="資格を探す", exact=True)).to_be_visible()
        assert guest_file.read_bytes() == expired, "GET /review must leave expired guest state untouched"

        owner = learner(tokens["owner"])
        owner_session = start(owner)
        actor = owner.locator("#question-answer input[name=actor]").input_value()
        answer(owner)
        show(owner)
        expect(owner.get_by_role("heading", name="学習全体")).to_be_visible()
        expect(owner.get_by_role("link", name="アカウント設定", exact=True)).to_be_visible()
        expect(owner.locator('a[href*="mode=REVIEW_UNANSWERED"]')).to_have_count(0)
        expect(owner.locator("dt:text-is('未回答問題') + dd")).to_have_text("6 問")
        expect(owner.locator("dt:text-is('出題可能なブックマーク') + dd")).to_have_text("0 問")
        expect(owner.get_by_role("link", name=result_link)).to_have_attribute(
            "href", f"/practice/{owner_session}/result")
        owner.screenshot(path=screenshots / "s021-member.png", full_page=True)
        owner.get_by_role("link", name="すべての学習履歴", exact=True).click()
        expect(owner.get_by_role("heading", name="学習履歴", exact=True)).to_be_visible()
        owner.select_option("select[name=certification]", "sample-ai")
        owner.select_option("select[name=version]", "2026")
        owner.select_option("select[name=mode]", "SINGLE_QUESTION")
        owner.get_by_role("button", name="絞り込む").click()
        expect(owner.get_by_role("link", name="履歴詳細")).to_have_count(1)
        owner.screenshot(path=screenshots / "s023-history.png", full_page=True)
        owner.get_by_role("link", name="履歴詳細").click()
        detail_url = owner.url
        expect(owner.get_by_role("heading", name="学習履歴詳細")).to_be_visible()
        expect(owner.get_by_text("問題版 1", exact=False)).to_be_visible()
        expect(owner.get_by_text("高い", exact=True)).to_be_visible()
        expect(owner.get_by_role("link", name="正解・解説を確認")).to_be_visible()
        owner.screenshot(path=screenshots / "s023-detail.png", full_page=True)
        assert owner.request.get(history_url + "?session=invalid").status == 400
        owner.get_by_role("link", name="学習履歴に戻る").click()
        expect(owner.locator("select[name=mode]")).to_have_value("SINGLE_QUESTION")
        device = learner(tokens["device"])
        show(device)
        expect(device.get_by_role("link", name=result_link)).to_have_attribute(
            "href", f"/practice/{owner_session}/result")

        other = learner(tokens["other"])
        show(other)
        expect(other.get_by_role("link", name=result_link)).to_have_count(0)
        assert other.request.get(f"{origin}/practice/{owner_session}/result").status == 404
        assert other.request.get(detail_url).status == 404

        setup = origin + "/practice/setup?certification_code=sample-ai&exam_version_code=2026"
        assert device.goto(setup).ok
        device_actor = device.locator('input[name="actor"]').input_value()
        started = api_request(owner.context, origin, "/learning-sessions", "POST", {
            "operation_id": uuid4(), "certification_code": "sample-ai", "exam_version_code": "2026",
            "mode": "PRACTICE", "question_count": 5, "order": "REGISTERED",
        }, actor)
        assert started.ok, started.text()
        active = started.json()["data"]
        active_path = f"/learning-sessions/{active['session_id']}"
        result_path = f"/learning-sessions/{owner_session}/result"

        def stored():
            return sql(container, f"""
                SET @owner=(SELECT member_id FROM learning_sessions WHERE id='{owner_session}');
                SELECT * FROM learning_sessions WHERE member_id=@owner ORDER BY id;
                SELECT i.* FROM learning_session_items i JOIN learning_sessions s ON s.id=i.learning_session_id
                WHERE s.member_id=@owner ORDER BY i.learning_session_id,i.position;
                SELECT * FROM answers WHERE member_id=@owner ORDER BY id;
                SELECT * FROM bookmarks WHERE member_id=@owner ORDER BY question_id;
                SELECT operation_uuid, operation_type, HEX(request_hash), result_reference, expires_at, created, modified
                FROM operation_receipts WHERE member_id=@owner ORDER BY operation_uuid;
            """)

        before = stored()
        assert before
        try:
            sql(container, f"UPDATE questions SET status='SUSPENDED' WHERE code IN ('sample-1','{question}');")
            result = api_request(owner.context, origin, result_path, actor=actor)
            assert result.ok, result.text()
            counts = result.json()["data"]
            assert counts["excluded_count"] == 1 and counts["answered_count"] == counts["denominator"] == 0
            assert counts["accuracy"] is None
            after_result = stored()
            for page, context in ((owner, actor), (device, device_actor)):
                page.evaluate("""([url, actor]) => {
                    window.stateRequest = fetch(url, {headers: {'X-Actor-Context': actor}})
                        .then(async response => [response.status, await response.json()]);
                }""", ["/api/v1" + active_path, context])
            states = [page.evaluate("() => window.stateRequest") for page in (owner, device)]
            assert states[0] == states[1] and states[0][0] == 200, states
            after_state = stored()
            assert before == after_result == after_state, (
                f"GET saved member rows: result={before != after_result}, state={after_result != after_state}"
            )
            current = states[0][1]["data"]
            assert current["excluded_count"] > 0 and current["current_position"] > 1
            assert current["revision"] == active["revision"]

            practice_url = f"{origin}/practice/{owner_session}"
            assert owner.request.get(practice_url).ok
            assert owner.request.get(practice_url + "/result").ok
            assert owner.request.get(practice_url + "/explanation/1").status == 410
            assert owner.request.get(practice_url + "/media/1/problem-diagram").status == 410
            direct_item = api_request(owner.context, origin, f"/learning-sessions/{owner_session}/items/1", actor=actor)
            assert direct_item.status == 410 and direct_item.json()["error"]["code"] == "CONTENT_SUSPENDED"
            assert owner.request.get(origin + "/").ok
            show(owner)
            expect(owner.get_by_role("link", name=result_link)).to_have_count(0)
            owner.goto(detail_url)
            expect(owner.get_by_text("本文・選択肢・解説は表示できません", exact=False)).to_be_visible()
            expect(owner.get_by_text("現在の集計対象外", exact=True)).to_be_visible()
            expect(owner.get_by_text("高い", exact=True)).to_be_visible()
            expect(owner.get_by_role("link", name="正解・解説を確認")).to_have_count(0)
            assert stored() == before, "GET changed the saved revision or answer validity"
        finally:
            sql(container, f"UPDATE questions SET status='PUBLISHED' WHERE code IN ('sample-1','{question}');")
        # Clone one isolated fixture under stable, same-second UUIDs to exercise page boundaries.
        sql(container, f"""
            CREATE TEMPORARY TABLE history_numbers (n INT);
            INSERT INTO history_numbers VALUES {",".join(f"({n})" for n in range(1, 22))};
            INSERT INTO learning_sessions
                (id, member_id, exam_version_id, mode, settings, status, current_position, revision,
                 started_at, completed_at, created, modified)
                SELECT CONCAT('aaaaaaaa-aaaa-4aaa-8aaa-', LPAD(n, 12, '0')),
                    s.member_id, s.exam_version_id, s.mode, s.settings, s.status,
                    s.current_position, s.revision, s.started_at, s.completed_at, s.created, s.modified
                FROM learning_sessions s CROSS JOIN history_numbers WHERE s.id='{owner_session}';
            INSERT INTO learning_session_items
                (learning_session_id, exam_question_id, question_version_id, position, choice_order,
                 status, created, modified)
                SELECT CONCAT('aaaaaaaa-aaaa-4aaa-8aaa-', LPAD(n, 12, '0')), i.exam_question_id,
                    i.question_version_id, i.position, i.choice_order, 'UNANSWERED', i.created, i.modified
                FROM learning_session_items i CROSS JOIN history_numbers WHERE i.learning_session_id='{owner_session}';
        """)
        response = owner.goto(history_url + "?certification=sample-ai&version=2026&mode=SINGLE_QUESTION")
        assert response.status == 200
        assert response.headers["cache-control"] == "private, no-store"
        assert response.headers["x-robots-tag"] == "noindex"
        links = owner.get_by_role("link", name="履歴詳細")
        expect(links).to_have_count(20)
        first_page = [link.get_attribute("href").split("&session=")[1] for link in links.all()]
        owner.get_by_role("link", name="次のページ").click()
        expect(links).to_have_count(2)
        expect(owner.locator("select[name=certification]")).to_have_value("sample-ai")
        expect(owner.locator("select[name=version]")).to_have_value("2026")
        expect(owner.locator("select[name=mode]")).to_have_value("SINGLE_QUESTION")
        page_ids = first_page + [link.get_attribute("href").split("&session=")[1] for link in links.all()]
        assert len(set(page_ids)) == 22
        assert page_ids == sorted(page_ids, reverse=True)

        older_active = active['session_id']
        latest_active = "bbbbbbbb-bbbb-4bbb-8bbb-000000000001"
        sql(container, f"""
            INSERT INTO learning_sessions
                (id, member_id, exam_version_id, mode, settings, status, current_position, revision,
                 started_at, completed_at, created, modified)
                SELECT '{latest_active}', member_id, exam_version_id, mode, settings, 'PAUSED', current_position,
                    revision, started_at + INTERVAL 1 MINUTE, NULL, created, modified
                FROM learning_sessions WHERE id='{older_active}';
            INSERT INTO learning_session_items
                (learning_session_id, exam_question_id, question_version_id, position, choice_order,
                 status, created, modified)
                SELECT '{latest_active}', exam_question_id, question_version_id, position, choice_order,
                    status, created, modified FROM learning_session_items WHERE learning_session_id='{older_active}';
            UPDATE learning_sessions SET status='TERMINATED', completed_at=UTC_TIMESTAMP() + INTERVAL 30 MINUTE
                WHERE id='aaaaaaaa-aaaa-4aaa-8aaa-000000000021';
            UPDATE learning_sessions SET completed_at=UTC_TIMESTAMP() + INTERVAL 20 MINUTE WHERE id='{owner_session}';
        """)
        cards = owner.locator(".my-learning-card")
        total = owner.locator("dt:text-is('学習中の資格') + dd")
        add_qualifications(container, owner_session, 1, 2)
        show(owner)
        expect(cards).to_have_count(3)
        expect(total).to_have_text("3 資格")
        expect(owner.get_by_role("link", name=re.compile("全件表示"))).to_have_count(0)
        add_qualifications(container, owner_session, 3, 3)
        show(owner)
        expect(cards).to_have_count(3)
        expect(total).to_have_text("4 資格")
        owner.get_by_role("link", name="全件表示（4資格）").click()
        expect(cards).to_have_count(4)
        expect(owner.locator(".my-learning-card[open]")).to_have_count(1)
        add_qualifications(container, owner_session, 4, 22)

        before_dashboard = stored()
        show(owner)
        expect(cards).to_have_count(3)
        expect(total).to_have_text("23 資格")
        expect(cards.first.locator("summary")).to_contain_text("架空 学習資格 22")
        expect(cards.first.get_by_role("button", name="問題演習を始める")).to_be_disabled()
        expect(cards.first.get_by_text("出題対象なし", exact=True)).to_have_count(3)
        expect(cards.first.get_by_role("link", name=re.compile("設定へ"))).to_have_count(0)
        expect(cards.first.locator(".my-learning-card-count")).to_contain_text("進捗 未測定")

        resume = owner.get_by_role("link", name="続きから解く", exact=True)
        expect(resume).to_have_count(1)
        expect(resume).to_have_attribute("href", f"/practice/{latest_active}")
        owner.locator(".my-learning-resume summary").click()
        expect(resume).to_have_count(2)
        expect(resume.last).to_have_attribute("href", f"/practice/{older_active}")
        assert owner.request.get(origin + resume.last.get_attribute("href")).ok
        owner.locator(".my-learning-resume summary").click()
        results = owner.get_by_role("link", name=result_link)
        expect(results).to_have_count(5)
        expect(results.first).to_have_attribute("href", "/practice/aaaaaaaa-aaaa-4aaa-8aaa-000000000021/result")
        expect(results.first.locator("..")).to_contain_text("途中終了")
        expect(results.first.locator("..")).to_contain_text("正答率 未測定")
        expect(results.nth(1).locator("..")).to_contain_text("正答率 100%")
        expect(results.first.locator("..").locator("time")).to_have_attribute("datetime", re.compile(r"\+09:00$"))

        sort = owner.get_by_role("combobox", name="並び替え")
        expect(sort).to_have_value("")
        expect(owner.get_by_role("button", name="並び替えを適用")).to_be_hidden()
        sort.select_option("progress")
        expect(sort).to_have_value("progress")
        expect(cards.first.locator("summary")).to_contain_text("架空 ＡＩ　 資格")
        expect(owner.locator(".my-learning-card[open]")).to_have_count(1)
        collapsed = cards.nth(1).locator(":scope > summary")
        collapsed.focus()
        owner.keyboard.press("Enter")
        expect(owner.locator(".my-learning-card[open]")).to_have_count(2)
        owner.keyboard.press("Space")
        expect(owner.locator(".my-learning-card[open]")).to_have_count(1)
        owner.get_by_role("link", name="全件表示（23資格）").click()
        expect(cards).to_have_count(23)
        expect(cards.first.locator("summary")).to_contain_text("架空 ＡＩ　 資格")
        expect(owner.locator(".my-learning-card[open]")).to_have_count(1)
        sort.select_option("")
        expect(cards).to_have_count(23)
        expect(cards.first.locator("summary")).to_contain_text("架空 学習資格 22")
        sort.select_option("progress")
        expect(cards.first.locator("summary")).to_contain_text("架空 ＡＩ　 資格")
        owner.get_by_role("link", name="上位3資格を表示").click()
        expect(cards).to_have_count(3)
        assert stored() == before_dashboard, "Dashboard sorting, viewing and resumption GET changed saved data"

        for width in (1280, 390, 320):
            owner.set_viewport_size({"width": width, "height": 900})
            assert owner.goto(mypage_url + "?sort=progress").ok
            assert owner.locator("html").evaluate("node => node.scrollWidth <= window.innerWidth"), width
            grid = owner.locator(".my-learning-totals")
            columns = "node => getComputedStyle(node).gridTemplateColumns.split(' ').filter(col => parseFloat(col) > 0).length"
            assert grid.evaluate(columns) == 3, width
            owner.screenshot(path=screenshots / f"s021-multiple-{width}.png", full_page=True)
            owner.locator("html").evaluate("node => node.style.fontSize = '200%'")
            assert owner.locator("html").evaluate("node => node.scrollWidth <= window.innerWidth"), (width, "200% text")
            if width == 320:
                assert grid.evaluate(columns) == 1
                owner.screenshot(path=screenshots / "s021-multiple-320-text-200.png", full_page=True)
        owner.locator("html").evaluate("node => node.style.fontSize = ''")
        sql(container, "UPDATE certifications SET status='SUSPENDED' WHERE code='dashboard-22'")
        show(owner)
        expect(total).to_have_text("22 資格")
        expect(cards.first.locator("summary")).to_contain_text("架空 学習資格 21")

        no_script = learner(tokens["device"], javascript=False)
        assert no_script.goto(mypage_url + "?all=1").ok
        no_script.get_by_role("combobox", name="並び替え").select_option("progress")
        no_script.get_by_role("button", name="並び替えを適用").click()
        expect(no_script.get_by_role("combobox", name="並び替え")).to_have_value("progress")
        expect(no_script.locator(".my-learning-card")).to_have_count(22)
        expect(no_script.locator(".my-learning-card").first.locator("summary")).to_contain_text("架空 ＡＩ　 資格")
        check_bookmarks(owner, other, no_script, origin, container, screenshots, stored)

        owner.get_by_role("button", name="ログアウト").click()
        show(owner)
        expect(owner.get_by_role("link", name=result_link)).to_have_count(0)
        assert owner.request.get(detail_url).status == 401

        sql(container, "UPDATE member_sessions SET revoked_at=UTC_TIMESTAMP(6) "
                       "WHERE member_id=(SELECT MIN(id) FROM members);")
        assert device.request.get(mypage_url).status == 401
    print("DEV-013 S021/S023 PASS: guest/member/expiry, resume, history, sorting with and without JavaScript, "
          "bookmark version/visibility, pagination, removal, ownership, read-only GET and responsive dashboard")


if __name__ == "__main__":
    run(sys.argv[1], sys.argv[2], sys.argv[3], Path(sys.argv[4]), Path(sys.argv[5]))
