"""Bookmark review acceptance checks on isolated MySQL and Chromium."""

import json
import re
from pathlib import Path
import sys
import subprocess
import time
from urllib.parse import parse_qsl, urlencode

from playwright.sync_api import expect, sync_playwright

from browser import (api_request, bookmark_button, check_bookmark_interruption, check_bookmark_order,
                     check_completed_bookmark_recovery, check_navigation, fictional_metadata,
                     mysql, question_navigation, signed_update, sql, uuid4)
from mypage import add_qualifications


def check_bookmark_form_order(browser, page, origin, item_path, actor, label):
    ctx = page.context

    def read():
        response = api_request(ctx, origin, item_path, actor=actor)
        assert response.ok, response.text()
        return response.json()["data"]["item"]

    before = read()
    endpoint = "/bookmarks/" + before["question_code"]
    form_url = origin + "/learning-bookmarks/" + before["question_code"]
    assert not before["bookmarked"]

    def submit(no_js, desired):
        with no_js.expect_response(lambda response: response.url == form_url and response.request.method == "POST") as sent:
            bookmark_button(no_js, not desired).click()
        return sent.value

    with browser.new_context(java_script_enabled=False, storage_state=ctx.storage_state()) as fallback:
        no_js = fallback.new_page()
        assert no_js.goto(page.url).ok
        assert api_request(ctx, origin, endpoint, "PUT", {"operation_id": uuid4()}, actor).ok
        assert api_request(ctx, origin, endpoint, "DELETE", {"operation_id": uuid4()}, actor).ok
        stale_form = submit(no_js, True)
        assert stale_form.status == 409 and read() == before

        assert no_js.goto(page.url).ok
        delayed = {"operation_id": uuid4()}
        _, failure = signed_update(ctx, origin, endpoint, "PUT", delayed, actor)
        assert failure is None
        form = no_js.locator("[data-practice-bookmark]")
        fields = {field.get_attribute("name"): field.input_value() for field in form.locator("input[name]").all()}
        without_csrf = {name: value for name, value in fields.items() if name != "_csrfToken"}
        assert no_js.request.post(form_url, form=without_csrf, max_redirects=0).status == 403
        assert read() == before
        assert submit(no_js, True).status == 303 and read()["bookmarked"]
        assert submit(no_js, False).status == 303 and read() == before
        stale_api = api_request(ctx, origin, endpoint, "PUT", delayed, actor)
        assert stale_api.status == 409 and read() == before
        assert no_js.request.post(form_url, form=fields, max_redirects=0).status == 303
        assert read() == before
    print(f"CNT-112-I03-REV01 F02 PASS {label}: SSR/API in both orders, no-JS CSRF and replay")


def check_publication_exhaustion(origin, container, page, actor, mode):
    def api(path, method="GET", body=None):
        return api_request(page.context, origin, path, method, body, actor)

    settings = {"operation_id": uuid4(), "certification_code": "sample-ai", "exam_version_code": "2026",
                "mode": mode, "question_count": 5}
    if mode == "REVIEW_BOOKMARK":
        for number in range(1, 4):
            assert api(f"/bookmarks/practice-example-{number}", "PUT", {"operation_id": uuid4()}).ok
    started = api("/learning-sessions", "POST", settings)
    if started.status == 409:
        started = api("/learning-sessions", "POST", settings | {"accept_adjusted_count": True})
    assert started.ok, started.text()
    session = started.json()["data"]
    sid = session["session_id"]
    path = "/learning-sessions/" + sid
    url = origin + "/practice/" + sid
    assert page.goto(url).ok
    item = api(path + "/items/1").json()["data"]["item"]
    selected = sql(container, f"""
        SELECT c.id FROM question_choices c JOIN question_versions v ON v.id=c.question_version_id
        JOIN questions q ON q.id=v.question_id WHERE q.code='{item['question_code']}'
        AND v.version_no={item['question_version']} AND c.is_correct=1
    """).splitlines()
    for choice in selected:
        page.locator(f'#question-answer .ui-choices input[value="{choice}"]').check()
    answer_form = page.locator("#question-answer")
    answer_url = origin + answer_form.get_attribute("action")
    with page.expect_request(answer_url) as answer:
        page.get_by_role("button", name="回答する").click()
    assert page.url == url + "/explanation/1"
    navigation = question_navigation(page, "top").locator("form")
    navigate_url = origin + navigation.get_attribute("action")
    navigate_fields = navigation.evaluate("form => Object.fromEntries(new FormData(form))")
    stopped = sql(container, f"""
        SELECT DISTINCT q.id FROM questions q JOIN exam_questions i ON i.question_id=q.id
        JOIN exam_versions e ON e.id=i.exam_version_id JOIN certifications cert ON cert.id=e.certification_id
        WHERE e.code='2026' AND cert.code='sample-ai' AND q.status='PUBLISHED' AND q.code<>'{item['question_code']}'
    """).splitlines()
    ids = ",".join(stopped)
    sql(container, f"UPDATE questions SET status='SUSPENDED' WHERE id IN ({ids})")
    try:
        assert page.reload().ok and page.url == url + "/result", f"Stalled explanation at {page.url}"
        expect(page.get_by_role("status")).to_contain_text("対象の公開が停止されたため演習を終了しました。")
        saved = page.request.post(navigate_url, form=navigate_fields, max_redirects=0)
        assert saved.status == 303 and saved.headers["location"] == f"/practice/{sid}/result"
        assert "cw_event_" not in saved.headers.get("set-cookie", "")
        replay = page.request.post(answer_url, data=answer.value.post_data, max_redirects=0,
                                   headers={"Content-Type": answer.value.headers["content-type"]})
        assert replay.status == 303 and "cw_event_" not in replay.headers.get("set-cookie", "")
        state = api(path).json()["data"]
        assert state["status"] == "TERMINATED" and state["end_reason"] == "PUBLICATION_STOPPED"
        result = api(path + "/result").json()["data"]
        assert (result["answered_count"], result["correct_count"], result["unanswered_count"], result["denominator"]) == (1, 1, 0, 1)
        assert result["excluded_count"] == session["question_count"] - 1
    finally:
        sql(container, f"UPDATE questions SET status='PUBLISHED' WHERE id IN ({ids})")
    assert api(path).json()["data"] == state


def check_review_navigation(browser, origin, container, page, actor, other):
    context = page.context

    def api(path, method="GET", payload=None):
        return api_request(context, origin, path, method, payload, actor)

    for number in range(1, 4):
        assert api(f"/bookmarks/practice-example-{number}", "PUT", {"operation_id": uuid4()}).ok
    settings = {"operation_id": uuid4(), "certification_code": "sample-ai", "exam_version_code": "2026",
                "mode": "REVIEW_BOOKMARK", "question_count": 5}
    offer = api("/learning-sessions", "POST", settings)
    assert offer.status == 409 and offer.json()["error"]["details"]["available_count"] == 3, offer.text()
    started = api("/learning-sessions", "POST", settings | {"accept_adjusted_count": True})
    assert started.ok, started.text()
    sid = started.json()["data"]["session_id"]
    path = "/learning-sessions/" + sid
    url = origin + "/practice/" + sid
    assert page.goto(url).ok

    def choose_correct(position):
        choices = sql(container, f"""
            SELECT c.id FROM question_choices c JOIN learning_session_items i
                ON i.question_version_id=c.question_version_id
            WHERE i.learning_session_id='{sid}' AND i.position={position} AND c.is_correct=1
        """).splitlines()
        for choice in choices:
            page.locator(f'#question-answer .ui-choices input[value="{choice}"]').check()
        page.get_by_role("button", name="回答する").click()
        expect(page.get_by_role("heading", name="正解・解説")).to_be_visible()

    choose_correct(1)
    first = api(path + "/items/1").json()["data"]
    positions = dict(enumerate(sql(container, f"""
        SELECT q.code FROM learning_session_items i JOIN exam_questions e ON e.id=i.exam_question_id
        JOIN questions q ON q.id=e.question_id WHERE i.learning_session_id='{sid}' ORDER BY i.position
    """).splitlines(), start=1))
    assert len(positions) == 3
    stopped = positions[2]
    sql(container, f"UPDATE questions SET status='SUSPENDED' WHERE code='{stopped}';")
    try:
        assert page.reload().ok
        check_navigation(page, None, 3)
        forward = question_navigation(page, "top").locator("form")
        fields = forward.evaluate("form => Object.fromEntries(new FormData(form))")
        navigate = origin + forward.get_attribute("action")
        bookmark = origin + page.locator("[data-practice-bookmark]").get_attribute("data-bookmark-url")

        def let_navigation_save_first(route):
            moved = page.request.post(navigate, form=fields, max_redirects=0)
            assert moved.status == 303, moved.text()
            route.continue_()

        page.route(bookmark, let_navigation_save_first)
        with page.expect_response(lambda response: response.url == bookmark and response.request.method == "DELETE") as removal:
            bookmark_button(page, True).click()
        assert removal.value.ok
        page.unroute(bookmark, let_navigation_save_first)
        assert page.goto(url).ok
        check_navigation(page, 1, None)
        third = api(path + "/items/3").json()["data"]
        assert third["item"]["question_code"] == positions[3] and third["item"]["bookmarked"]
        question_navigation(page, "bottom").get_by_role("button", name="前の問題").click()
        assert page.url == url + "/explanation/1"
        returned = api(path + "/items/1").json()["data"]
        assert returned["explanation"] == first["explanation"]
        assert returned["item"] == first["item"] | {"revision": returned["item"]["revision"], "bookmarked": False}
        assert api(path + "/answers", "POST", {
            "answer_id": uuid4(), "revision": returned["item"]["revision"], "position": 1,
            "selected_choice_ids": returned["item"]["selected_choice_ids"], "confidence": "LOW",
        }).status == 409
        assert other.request.get(page.url).status == 404
        question_navigation(page, "top").get_by_role("button", name="次の問題").click()
        choose_correct(3)
        completed = api(path).json()["data"]
        assert completed["status"] == "COMPLETED" and completed["excluded_count"] == 1
        check_navigation(page, "1", "result")
        question_navigation(page, "bottom").get_by_role("link", name="前の問題").click()
        check_navigation(page, None, "3")
        assert page.request.get(url + "/explanation/2").status in (404, 410)
        assert other.request.get(page.url).status == 404
        assert api(path + "/items/1").status == 404

        check_completed_bookmark_recovery(browser, page, origin)
        assert api(path).json()["data"] == completed
        assert api(path + "/result").json()["data"]["correct_count"] == 2
        assert sql(container, f"SELECT COUNT(*) FROM answers WHERE learning_session_id='{sid}'").strip() == "2"
    finally:
        sql(container, f"UPDATE questions SET status='PUBLISHED' WHERE code='{stopped}';")
    print("CNT-112-I02 PASS: member review navigation, suspended position, bookmark race and immutable answers")


def check_standard_switch(browser, origin, container, token):
    """The certification's standard is authoritative only for new general SSR starts."""
    base = "/certifications/sample-ai"
    certification = "?certification_code=sample-ai"
    old_context = certification + "&exam_version_code=2026"
    form_selector = 'form[action="/learning"]'

    def set_standard(code):
        return f"""UPDATE certifications c JOIN exam_versions e ON e.certification_id=c.id
            SET c.default_exam_version_id=e.id WHERE c.code='sample-ai' AND e.code='{code}';"""

    def form(page):
        return page.locator(form_selector).first.evaluate(
            "(form) => new URLSearchParams(new FormData(form)).toString()"
        )

    def send(page, data):
        return page.request.post(origin + "/learning", data=data, max_redirects=0,
                                 headers={"Content-Type": "application/x-www-form-urlencoded"})

    def stored():
        return sql(container, """SELECT (SELECT COUNT(*) FROM learning_sessions),
            (SELECT COUNT(*) FROM learning_preferences);""")

    for actor in (None, token):
        ctx = browser.new_context()
        if actor is not None:
            ctx.add_cookies([{"name": "cw_member", "value": actor, "url": origin, "httpOnly": True}])
        page = ctx.new_page()
        try:
            assert page.goto(origin + base).ok
            first = form(page)
            completed = send(page, first)
            assert completed.status == 303, completed.text()
            assert page.goto(origin + "/practice/setup" + old_context).ok
            stale_practice = form(page)
            assert page.goto(origin + "/mock-test/setup" + old_context).ok
            page.get_by_role("button", name="実力テストを開始").click()
            expect(page.get_by_role("heading", name="出題数の確認")).to_be_visible()
            stale_shortage = form(page)
            assert page.goto(origin + "/review" + certification).ok
            expect(page.get_by_text("資格を選ぶ", exact=True)).to_have_count(0)
            expect(page.locator("details a[href*='exam_version_code']")).to_have_count(0)
            page.get_by_role("link", name="演習する（未回答問題）").click()
            standard_review = dict(parse_qsl(form(page)))
            assert standard_review["standard_review"] == "1"
            before = stored()

            if actor is None:
                # Give the operator the certification row first. The start must wait for the
                # transaction to commit and then observe the newly selected edition.
                with subprocess.Popen(mysql(container), stdin=subprocess.PIPE, stdout=subprocess.PIPE,
                                      text=True) as writer:
                    try:
                        writer.stdin.write("START TRANSACTION; " + set_standard("2025") + " SELECT 'locked';\n")
                        writer.stdin.flush()
                        assert writer.stdout.readline().strip() == "locked"
                        page.evaluate("""(body) => {
                            window.pendingStart = fetch('/learning', {method: 'POST', body: new URLSearchParams(body)})
                                .then(response => response.status);
                        }""", stale_practice)
                        deadline = time.monotonic() + 8
                        while time.monotonic() < deadline:
                            if "SELECT default_exam_version_id FROM certifications" in sql(container, "SHOW FULL PROCESSLIST;"):
                                break
                            time.sleep(0.05)
                        else:
                            raise AssertionError("Start did not wait for the certification row.")
                        writer.stdin.write("COMMIT; SELECT 'committed';\n")
                        writer.stdin.flush()
                        assert writer.stdout.readline().strip() == "committed"
                        assert page.evaluate("window.pendingStart") == 409
                    finally:
                        writer.stdin.close()
            else:
                sql(container, set_standard("2025"))
            for stale in (stale_practice, stale_shortage, urlencode(standard_review)):
                rejected = send(page, stale)
                assert rejected.status == 409 and "演習対象の試験版が変更" in rejected.text()
            old_settings = page.request.post(
                origin + "/learning-preferences/2026", data=stale_practice, max_redirects=0,
                headers={"Content-Type": "application/x-www-form-urlencoded"},
            )
            assert old_settings.status == 409, old_settings.text()
            standard_review.pop("standard_review")
            assert send(page, urlencode(standard_review)).status == 403
            replay = send(page, first)
            assert replay.status == 303 and replay.headers["location"] == completed.headers["location"]
            assert stored() == before
            assert page.goto(origin + completed.headers["location"]).ok

            assert page.goto(origin + "/review" + certification).ok
            expect(page.locator(".dashboard-context")).to_contain_text("2025年度版")
            assert page.goto(origin + "/review" + old_context).ok
            page.get_by_role("link", name="演習する（未回答問題）").click()
            expect(page.locator('input[name="standard_review"]')).to_have_count(0)
            page.locator('select[name="question_count"]').select_option("5")
            old_start = send(page, form(page))
            assert old_start.status == 303, old_start.text()
            assert page.goto(origin + old_start.headers["location"]).ok

            rejected = page.goto(origin + "/practice/setup" + old_context)
            assert rejected.status == 409
            expect(page.get_by_role("link", name="資格詳細へ")).to_have_attribute("href", base)
            assert page.goto(origin + base).ok
            expect(page.locator("#catalog-coverage")).to_contain_text("2025年度版")
        finally:
            sql(container, set_standard("2026"))
            ctx.close()
    print("IMP-VER-001 PASS: guest/member stale forms, signed review, shortage, receipt, old review and concurrent designation")



def check_dashboard(browser, origin, container, page, actor, other, screenshots):
    review = origin + "/review"
    parameters = "?certification_code=sample-ai&exam_version_code=2026"
    sample = '[data-review-certification="sample-ai"]'
    cards = "[data-review-certification]"
    past = page.locator("#review-past")
    start = api_request(page.context, origin, "/learning-sessions", "POST", {
        "operation_id": uuid4(), "certification_code": "sample-ai", "exam_version_code": "2026",
        "mode": "SINGLE_QUESTION", "question_code": "practice-example-1", "question_count": 1,
    }, actor)
    assert start.ok, start.text()
    sid = start.json()["data"]["session_id"]
    assert page.goto(origin + "/practice/" + sid).ok
    wrong = sql(container, """
        SELECT c.id FROM question_choices c JOIN question_versions v ON v.id=c.question_version_id
        JOIN questions q ON q.id=v.question_id
        WHERE q.code='practice-example-1' AND c.is_correct=0
        ORDER BY v.version_no DESC, c.id LIMIT 1;
    """).strip()
    page.locator(f'#question-answer input[value="{wrong}"]').check()
    page.get_by_role("button", name="回答する").click()
    expect(page.get_by_role("heading", name="正解・解説")).to_be_visible()

    def order(client=page):
        return client.locator(f'{cards}:visible').evaluate_all(
            "items => items.map(item => item.dataset.reviewCertification)"
        )

    def open_dashboard(client=page):
        response = client.goto(review)
        assert response.ok and response.headers["cache-control"] == "private, no-store"
        expect(client.get_by_text("資格を選ぶ", exact=True)).to_have_count(0)
        expect(client.get_by_role("link", name="ブックマーク一覧")).to_have_count(0)

    open_dashboard()
    assert order() == ["sample-ai"]
    summary = api_request(page.context, origin, "/review/summary" + parameters, actor=actor).json()["data"]
    for mode, key in (("REVIEW_INCORRECT", "incorrect"), ("REVIEW_UNANSWERED", "unanswered"),
                      ("REVIEW_BOOKMARK", "bookmarked")):
        count = summary[key]
        assert count > 0, summary
        metric = page.locator(f'{sample} [data-review-mode="{mode}"]')
        expect(metric.locator(".review-count")).to_have_text(f"{count} 問")
        metric.get_by_role("link").click()
        expect(page.locator("main")).to_contain_text(f"出題可能 {count}問")
        expect(page.locator('input[name="standard_review"]')).to_have_value("1")
        assert "exam_version_code=2026" in page.url
        open_dashboard()

    unanswered = page.locator(f'{sample} [data-review-mode="REVIEW_UNANSWERED"]').get_by_role("link")
    stale_link = unanswered.get_attribute("href")
    change_standard = """
        UPDATE certifications c JOIN exam_versions e ON c.id=e.certification_id
        SET c.default_exam_version_id=e.id WHERE c.code='sample-ai' AND e.code='{}';
    """
    sql(container, change_standard.format("2025"))
    try:
        assert page.request.get(origin + stale_link).status == 409
        open_dashboard()
        expect(unanswered).to_have_attribute("href", re.compile(r"exam_version_code=2025&standard_review=1"))
    finally:
        sql(container, change_standard.format("2026"))

    stop = """
        UPDATE exam_versions e JOIN certifications c ON c.id=e.certification_id
        SET e.status='{}' WHERE c.code='sample-ai' AND e.code='2026';
    """
    sql(container, stop.format("SUSPENDED"))
    try:
        open_dashboard()
        assert order() == ["sample-ai"]
        assert page.locator(sample).locator(".review-count").all_text_contents() == ["0 問"] * 3
        assert page.locator(sample).get_by_role("button", name="対象なし").count() == 3
        assert page.request.get(review + parameters).status == 404
    finally:
        sql(container, stop.format("PUBLISHED"))

    add_qualifications(container, sid, 1, 2)

    def date_qualifications(codes, offset):
        sql(container, f"""
            SET @review_member=(SELECT member_id FROM learning_sessions WHERE id='{sid}');
            SET @review_date=UTC_TIMESTAMP(6) {offset};
            UPDATE learning_sessions s JOIN exam_versions e ON s.exam_version_id=e.id
            JOIN certifications c ON e.certification_id=c.id
            SET s.started_at=@review_date,
                s.completed_at=IF(s.completed_at IS NULL, NULL, @review_date),
                s.created=@review_date, s.modified=@review_date
            WHERE c.code IN ({','.join(repr(code) for code in codes)})
              AND s.member_id=@review_member;
        """)

    date_qualifications(["dashboard-1", "dashboard-2"], "- INTERVAL 30 DAY + INTERVAL 1 MINUTE")
    open_dashboard()
    assert order() == ["sample-ai", "dashboard-1", "dashboard-2"]
    expect(page.get_by_role("link", name="全件表示", exact=False)).to_have_count(0)
    expected_date = sql(container, """
        SELECT DATE_FORMAT(CONVERT_TZ(started_at,'+00:00','+09:00'),'%Y/%m/%d')
        FROM learning_sessions s JOIN exam_versions e ON e.id=s.exam_version_id
        JOIN certifications c ON c.id=e.certification_id WHERE c.code='dashboard-1';
    """).strip()
    expect(page.locator('[data-review-certification="dashboard-1"] time')).to_have_text(expected_date)

    add_qualifications(container, sid, 3, 5)
    date_qualifications(["dashboard-3"], "- INTERVAL 1 HOUR")
    date_qualifications(["dashboard-4", "dashboard-5"], "- INTERVAL 30 DAY - INTERVAL 1 MINUTE")
    date_qualifications(["sample-ai"], "- INTERVAL 1 DAY")
    open_dashboard()
    assert order() == ["dashboard-3", "sample-ai", "dashboard-1"]
    expect(past.locator("summary")).to_have_text("過去に学習した資格（2資格）")
    expect(past.locator("details")).not_to_have_attribute("open", "")
    page.get_by_role("link", name="全件表示（4資格）").click()
    assert order() == ["dashboard-3", "sample-ai", "dashboard-1", "dashboard-2"]
    page.get_by_role("combobox", name="並び替え").select_option("incorrect")
    expect(page).to_have_url(re.compile(r"sort=incorrect"))
    assert order() == ["sample-ai", "dashboard-3", "dashboard-1", "dashboard-2"]
    page.get_by_role("link", name="上位3資格を表示").click()
    assert order() == ["sample-ai", "dashboard-3", "dashboard-1"]

    page.set_viewport_size({"width": 1280, "height": 900})
    tiles = page.locator(sample + " .review-menu")
    positions = [tile.bounding_box() for tile in tiles.all()]
    assert len({position["y"] for position in positions}) == 1
    page.screenshot(path=screenshots / "imp-ui-009-desktop.png", full_page=True)
    page.set_viewport_size({"width": 390, "height": 844})
    page.evaluate("scrollTo(0, 0)")
    page.screenshot(path=screenshots / "imp-ui-009-mobile.png")
    past.locator("summary").click()
    assert order()[-2:] == ["dashboard-4", "dashboard-5"]
    page.evaluate("scrollTo(0, 0)")
    page.screenshot(path=screenshots / "imp-ui-009-mobile-past.png", full_page=True)
    page.set_viewport_size({"width": 320, "height": 730})
    for scale in ("100%", "200%"):
        page.locator("html").evaluate("(el, scale) => el.style.fontSize = scale", scale)
        assert page.evaluate("document.documentElement.scrollWidth === innerWidth")
        for control in page.locator(".review-menu:visible .btn").all():
            box = control.bounding_box()
            assert box is not None and 0 <= box["x"] < box["x"] + box["width"] <= 320
            assert control.evaluate("""element => {
                const range = document.createRange();
                range.selectNodeContents(element);
                return range.getClientRects().length === 1;
            }"""), control.inner_text()
    assert page.locator(".ui-bottom-nav .nav-link > span").evaluate_all("""labels => labels.every(label => {
        const range = document.createRange();
        range.selectNodeContents(label);
        const fontSize = parseFloat(getComputedStyle(label).fontSize);
        return Array.from(range.getClientRects()).every(rect => rect.width > 1.5 * fontSize);
    })""")
    page.screenshot(path=screenshots / "imp-ui-009-320-text-200.png", full_page=True)

    add_qualifications(container, sid, 6, 24)
    open_dashboard()
    assert len(order()) == 3
    page.get_by_role("link", name="全件表示（23資格）").click()
    assert len(order()) == 23
    old_codes = [f"dashboard-{i}" for i in range(6, 25)]
    date_qualifications(old_codes, "- INTERVAL 90 DAY")
    date_qualifications(["sample-ai"], "- INTERVAL 31 DAY")
    open_dashboard(other)
    expect(other.locator('[data-review-certification^="dashboard-"]')).to_have_count(0)
    date_qualifications(["dashboard-3"], "- INTERVAL 32 DAY")
    date_qualifications(["dashboard-1", "dashboard-2"], "- INTERVAL 30 DAY - INTERVAL 30 SECOND")

    with browser.new_context(java_script_enabled=False, storage_state=page.context.storage_state(),
                             viewport={"width": 390, "height": 844}, reduced_motion="reduce") as context:
        fallback = context.new_page()
        open_dashboard(fallback)
        expect(fallback.get_by_role("heading", name="過去に学習した資格（25資格）")).to_be_visible()
        assert order(fallback) == ["dashboard-1"]
        fallback.get_by_role("combobox", name="並び替え").select_option("incorrect")
        fallback.get_by_role("button", name="並び替えを適用").click()
        expect(fallback).to_have_url(re.compile(r"sort=incorrect"))
        assert order(fallback) == ["dashboard-1"]
        fallback.locator("#review-past summary").press("Enter")
        assert len(order(fallback)) == 11 and order(fallback)[1] == "sample-ai"
        fallback.get_by_role("link", name="次へ").press("Enter")
        assert len(order(fallback)) == 11 and "sample-ai" not in order(fallback)
        fallback.get_by_role("link", name="前へ").press("Enter")
        assert order(fallback)[1] == "sample-ai"
        fallback.locator(sample).get_by_role("link", name="復習する（不正解問題）").press("Enter")
        fallback.get_by_role("button", name="演習を開始").click()
        fallback.get_by_role("button", name=re.compile(r"\d+問で開始")).click()
        expect(fallback.get_by_role("heading", name="問題演習")).to_be_visible()

    print("IMP-UI-009 PASS: member dashboard, JST boundary, stable sort, past pagination and no-JS start")



def run(origin, container, executable, fixtures, screenshots):
    screenshots.mkdir(parents=True, exist_ok=True)
    tokens = json.loads(fixtures.read_text())
    question = "practice-example-1"
    parameters = "?certification_code=sample-ai&exam_version_code=2026"
    menu = origin + "/review" + parameters
    listing = origin + "/mypage?tab=bookmarks#learning-bookmarks"
    bookmark_menu = '[data-review-mode="REVIEW_BOOKMARK"]'
    bookmark_count = bookmark_menu + " .review-count"
    setup = origin + "/practice/setup" + parameters
    endpoint = "/bookmarks/" + question

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=executable, args=["--no-sandbox"])

        def learner(token=None, touch=False):
            context = browser.new_context(viewport={"width": 390, "height": 844}, is_mobile=touch, has_touch=touch)
            if token is not None:
                context.add_cookies([{"name": "cw_member", "value": token, "url": origin, "httpOnly": True}])
            page = context.new_page()
            page.goto(setup)
            return context, page, page.locator("input[name=actor]").input_value()

        check_standard_switch(browser, origin, container, tokens["other"])

        with browser.new_context() as anonymous:
            empty_page = anonymous.new_page()
            assert empty_page.goto(origin + "/review").ok
            expect(empty_page.locator("[data-review-certification]")).to_have_count(0)
            expect(empty_page.get_by_role("link", name="資格を探す", exact=True)).to_have_attribute("href", "/certifications")
            expect(empty_page.get_by_text("ゲストの学習データは利用開始から7日間", exact=False)).to_be_visible()
            assert not any(cookie["name"] == "cw_guest" for cookie in anonymous.cookies())

        guest, page, actor = learner()
        page.goto(menu)
        expect(page.locator(bookmark_count)).to_have_text("0 問")
        expect(page.get_by_role("link", name="復習する（ブックマーク）")).to_have_count(0)
        payload = {"operation_id": uuid4(), "certification_code": "sample-ai", "exam_version_code": "2026",
                   "mode": "REVIEW_BOOKMARK", "question_count": 5}
        empty = api_request(guest, origin, "/learning-sessions", "POST", payload, actor)
        assert empty.status == 409 and empty.json()["error"]["code"] == "INSUFFICIENT_QUESTIONS"

        page.goto(origin + "/questions/" + question)
        page.get_by_role("button", name="ブックマーク登録").click()
        expect(page.get_by_role("button", name="ブックマーク解除")).to_be_visible()
        page.goto(origin + "/review")
        expect(page.locator("[data-review-certification]")).to_have_count(1)
        expect(page.locator('[aria-label="学習履歴なし"]')).to_be_visible()
        expect(page.locator(bookmark_count)).to_have_text("1 問")
        page.screenshot(path=screenshots / "s015-review.png", full_page=True)
        legacy = page.request.get(
            origin + "/review/bookmarks" + parameters + "&page=2&next=https://example.invalid", max_redirects=0,
        )
        assert legacy.status == 302
        assert legacy.headers["cache-control"] == "private, no-store"
        assert legacy.headers["location"].endswith("/mypage?tab=bookmarks&bookmark_page=2#learning-bookmarks")
        assert page.goto(origin + "/review/bookmarks" + parameters).ok
        expect(page).to_have_url(listing)
        expect(page.locator("main")).to_contain_text("登録総数 1件")
        expect(page.locator(f'tbody a[href="/questions/{question}"]')).to_be_visible()
        page.screenshot(path=screenshots / "s016-bookmarks.png", full_page=True)

        page.goto(origin + "/review")
        page.get_by_role("link", name="復習する（ブックマーク）").click()
        expect(page.locator("select[name=question_count]")).to_have_value("10")
        page.get_by_role("button", name="演習を開始").click()
        expect(page.get_by_role("heading", name="出題数の確認")).to_be_visible()
        page.get_by_role("button", name="1問で開始").click()
        expect(page.get_by_role("heading", name="問題演習")).to_be_visible()
        path = "/learning-sessions/" + page.url.rsplit("/", 1)[-1]
        state = api_request(guest, origin, path, actor=actor).json()["data"]
        assert state["mode"] == "REVIEW_BOOKMARK"
        assert not page.request.get(origin + "/api/v1" + endpoint).ok
        before = api_request(guest, origin, path + "/items/1", actor=actor).json()["data"]
        assert before["item"]["question_code"] == question and before["explanation"] is None
        assert api_request(guest, origin, endpoint, "DELETE", {"operation_id": uuid4()}, actor).ok
        assert page.reload().ok
        check_bookmark_form_order(browser, page, origin, path + "/items/1", actor, "guest")
        bookmark_button(page, False).click()
        bookmark_button(page, True)
        page.get_by_role("button", name="中断", exact=True).click()
        page.goto(origin + "/practice/" + state["session_id"])
        page.get_by_role("button", name="再開", exact=True).click()
        after = api_request(guest, origin, path + "/items/1", actor=actor).json()["data"]
        assert before["item"]["choices"] == after["item"]["choices"]
        correct_choice = sql(container, f"""
            SELECT qc.id FROM question_choices qc
            JOIN question_versions qv ON qv.id=qc.question_version_id
            JOIN questions q ON q.id=qv.question_id
            WHERE q.code='{question}' AND qv.version_no=1 AND qc.is_correct=1;
        """).strip()
        page.locator(f'#question-answer .ui-choices input[value="{correct_choice}"]').check()
        page.get_by_role("button", name="回答する").click()
        expect(page.get_by_role("heading", name="正解・解説")).to_be_visible()
        result = api_request(guest, origin, path + "/result", actor=actor).json()["data"]
        assert result["correct_count"] == 1
        assert sql(container, f"SELECT COUNT(*) FROM learning_sessions WHERE id='{state['session_id']}';").strip() == "0"
        page.goto(listing)
        expect(page.locator("main")).to_contain_text("登録総数 1件")

        prompt = page.locator(f'tbody a[href="/questions/{question}"]').inner_text().strip()
        assert prompt
        try:
            sql(container, f"UPDATE questions SET status='SUSPENDED' WHERE code='{question}';")
            page.reload()
            expect(page.locator("main")).to_contain_text("登録総数 1件")
            expect(page.locator("main")).to_contain_text("公開停止・利用不可")
            expect(page.locator("main")).not_to_contain_text(prompt)
            page.screenshot(path=screenshots / "s016-unavailable.png", full_page=True)
            page.goto(origin + "/review")
            expect(page.locator(bookmark_count)).to_have_text("0 問")
            expect(page.locator(bookmark_menu).get_by_role("button", name="対象なし")).to_be_disabled()
        finally:
            sql(container, f"UPDATE questions SET status='PUBLISHED' WHERE code='{question}';")
        page.reload()
        expect(page.locator(bookmark_count)).to_have_text("1 問")
        sql(container, f"UPDATE questions SET status='SUSPENDED' WHERE code='{question}';")
        try:
            page.goto(listing)
            page.locator('summary[aria-label="ブックマーク解除"]').click()
            page.get_by_role("button", name="解除する").click()
            expect(page.locator("main")).to_contain_text("登録総数 0件")
        finally:
            sql(container, f"UPDATE questions SET status='PUBLISHED' WHERE code='{question}';")
        print("DEV-012 PASS: guest bookmark review, shortage, pause/resume, review answer, suspension and removal")

        member, member_page, member_actor = learner(tokens["owner"], touch=True)
        device, device_page, device_actor = learner(tokens["device"])
        other, other_page, _ = learner(tokens["other"])
        registration = {"operation_id": uuid4()}
        assert api_request(member, origin, endpoint, "PUT", registration, member_actor).ok
        conflict = api_request(member, origin, endpoint, "DELETE", registration, member_actor)
        assert conflict.status == 403
        device_page.goto(listing)
        expect(device_page.locator("main")).to_contain_text("登録総数 1件")
        other_page.goto(listing)
        expect(other_page.locator("main")).to_contain_text("登録総数 0件")
        payload = payload | {"operation_id": uuid4()}
        start = api_request(member, origin, "/learning-sessions", "POST", payload, member_actor)
        assert start.status == 409
        start = api_request(member, origin, "/learning-sessions", "POST",
                            {**payload, "accept_adjusted_count": True}, member_actor)
        assert start.ok, start.text()
        member_path = "/learning-sessions/" + start.json()["data"]["session_id"]
        pinned = api_request(member, origin, member_path + "/items/1", actor=member_actor).json()["data"]
        assert member_page.goto(origin + "/practice/" + start.json()["data"]["session_id"]).ok
        bookmark_button(member_page, True).tap()
        bookmark_button(member_page, False)
        check_bookmark_order(member_page, origin, member_path + "/items/1", member_actor)
        bookmark_button(member_page, False).tap()
        bookmark_button(member_page, True)
        check_bookmark_interruption(member_page, origin)
        check_bookmark_form_order(browser, member_page, origin, member_path + "/items/1", member_actor, "member")
        bookmark_button(member_page, False).tap()
        bookmark_button(member_page, True)
        assert api_request(member, origin, member_path + "/items/1", actor=member_actor).json()["data"] == pinned
        print("CNT-112-I03 PASS: 会員の復習、非同期登録・解除、複数タブと古い操作")
        plan = sql(container, f"""
            EXPLAIN SELECT b.question_id FROM bookmarks b
            JOIN questions q ON q.id=b.question_id
            WHERE b.member_id=(SELECT MIN(id) FROM members) AND q.code='{question}';
        """).strip()
        assert "PRIMARY" in plan, plan
        sql(container, f"""
            START TRANSACTION;
            SET @question = (SELECT id FROM questions WHERE code='{question}');
            SET @old = (SELECT id FROM question_versions WHERE question_id=@question AND version_no=1);
            SET @exam = (SELECT exam_version_id FROM exam_questions WHERE question_version_id=@old);
            UPDATE exam_questions SET status='SUPERSEDED' WHERE question_version_id=@old;
            INSERT INTO question_versions
                (question_id,version_no,knowledge_item_id,question_type,body,explanation,difficulty,
                 required_selection_count,shuffle_enabled,status,content_hash,created,modified)
            SELECT @question,2,knowledge_item_id,question_type,'DEV012_PUBLIC_V2',explanation,difficulty,
                required_selection_count,shuffle_enabled,status,UNHEX(SHA2('DEV012_V2',256)),
                UTC_TIMESTAMP(),UTC_TIMESTAMP()
            FROM question_versions WHERE id=@old;
            SET @new=LAST_INSERT_ID();
            INSERT INTO question_choices
                (question_version_id,code,body,is_correct,explanation,sort_order,created,modified)
            SELECT @new,code,body,is_correct,explanation,sort_order,UTC_TIMESTAMP(),UTC_TIMESTAMP()
            FROM question_choices WHERE question_version_id=@old;
            INSERT INTO exam_questions
                (exam_version_id,question_id,question_version_id,status,sort_order,created,modified)
            VALUES (@exam,@question,@new,'ACTIVE',11,UTC_TIMESTAMP(),UTC_TIMESTAMP());
            {fictional_metadata('v.id = @new')}
            COMMIT;
        """)
        device_page.reload()
        expect(device_page.locator("main")).to_contain_text("DEV012_PUBLIC_V2")
        expect(device_page.locator("main")).to_contain_text("登録総数 1件")
        retry = {**payload, "operation_id": uuid4()}
        assert api_request(device, origin, "/learning-sessions", "POST", retry, device_actor).status == 409
        next_start = api_request(device, origin, "/learning-sessions", "POST",
                                 {**retry, "accept_adjusted_count": True}, device_actor)
        assert next_start.ok, next_start.text()
        next_path = "/learning-sessions/" + next_start.json()["data"]["session_id"]
        next_item = api_request(device, origin, next_path + "/items/1", actor=device_actor).json()["data"]["item"]
        assert next_item["question_version"] != pinned["item"]["question_version"]
        assert api_request(device, origin, endpoint, "DELETE", {"operation_id": uuid4()}, device_actor).ok
        assert api_request(member, origin, endpoint, "PUT", registration, member_actor).ok
        member_page.goto(listing)
        expect(member_page.locator("main")).to_contain_text("登録総数 0件")
        current = api_request(member, origin, member_path + "/items/1", actor=member_actor).json()["data"]
        assert pinned["item"]["choices"] == current["item"]["choices"]
        assert current["item"]["question_code"] == question
        expect(page.locator("main")).to_contain_text("登録総数 0件")
        for mode in ("PRACTICE", "REVIEW_BOOKMARK"):
            check_publication_exhaustion(origin, container, page, actor, mode)
            check_publication_exhaustion(origin, container, member_page, member_actor, mode)
        print("CNT-112-I02-REV01 F01 PASS: guest/member practice and review publication exhaustion")
        check_review_navigation(browser, origin, container, member_page, member_actor, other_page)
        check_dashboard(browser, origin, container, member_page, member_actor, other_page, screenshots)
        device.close()
        other.close()
        sql(container, "UPDATE member_sessions SET revoked_at=UTC_TIMESTAMP(6) WHERE member_id=(SELECT MIN(id) FROM members);")
        denied = api_request(member, origin, endpoint, "PUT", {"operation_id": uuid4()}, member_actor)
        assert denied.status == 401, denied.text()
        browser.close()
        print("DEV-012 PASS: isolated member sessions, separate account, second device, replay, version update, pinned exercise and expired authorization")


if __name__ == "__main__":
    run(sys.argv[1], sys.argv[2], sys.argv[3], Path(sys.argv[4]), Path(sys.argv[5]))
