"""DEV-020 isolated S047, discovery, public information and consent boundaries."""
from datetime import datetime, timezone
from hashlib import sha256
import os
from pathlib import Path
from time import monotonic
from urllib.parse import urlsplit

from playwright.sync_api import expect

from browser import capture_external_links, external_icon_point, question_navigation, sql
from catalog_presentation import edit, stop


RAKUTEN_URL = "https://hb.afl.rakuten.co.jp/ichiba/dev-021-aff01.fixture/?pc=https%3A%2F%2Fshop.invalid%2Fbook&link_type=text&ut=fixture"
RAKUTEN_HREF = RAKUTEN_URL.replace("&", "&amp;")
RAKUTEN_HTML = (f'<a href="{RAKUTEN_HREF}"  target="_blank" '
                'rel="nofollow sponsored noopener" style="word-wrap:break-word;">隔離教材 &amp; 問題集</a>')


def verify(origin, container, manager, password, learner):
    exam, cert = sql(container, "SELECT e.id,c.id FROM exam_versions e JOIN certifications c "
                     "ON c.id=e.certification_id WHERE c.code='sample-ai' AND e.code='2026'").split()
    path = f"/admin/catalog/{cert}/{exam}/materials"
    book_path = path + "?code=fixture-book"
    cover = Path("webroot/img/questions/dev007-diagram.png").read_bytes()
    asset = sql(container, f"""
        INSERT INTO media_assets (code,media_type,storage_path,alt_text,mime_type,content_hash,rights_notes,status,
            created,modified) VALUES ('fixture-cover','IMAGE','images/prompt.png','検証表紙','image/png',
            UNHEX('{sha256(cover).hexdigest()}'),'架空の許諾','PUBLISHED',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6));
        SELECT LAST_INSERT_ID();
    """).strip()
    # Seed already-approved rows to regress their existing public behavior. New admin edits below are draft-only.
    book = sql(container, f"""INSERT INTO materials (code,material_type,title,image_asset_id,status,created,modified)
        VALUES ('fixture-book','REFERENCE','隔離参考書',{asset},'PUBLISHED',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6));
        SELECT LAST_INSERT_ID();""").strip()
    sql(container, f"INSERT INTO material_exam_versions (material_id,exam_version_id) VALUES ({book},{exam})")

    def approved_offer(provider, url, html=None):
        original = 'NULL' if html is None else "UNHEX('" + html.encode().hex() + "')"
        return sql(container, f"""INSERT INTO material_links (material_id,provider,affiliate_url,affiliate_html,status,
            checked_at,created,modified) VALUES ({book},'{provider}','{url}',{original},'PUBLISHED',
            UTC_DATE(),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)); SELECT LAST_INSERT_ID();""").strip()

    approved_offer("fixture", "https://shop.invalid/book")
    checked = datetime.now(timezone.utc).date().isoformat()
    offer = {"offer_enabled": "1", "offer[provider]": "fixture", "offer[checked_at]": checked}
    for invalid in ["http://shop.invalid/book", "https://user@shop.invalid/book"]:
        assert edit(manager, origin, book_path, offer | {"offer[affiliate_url]": invalid}).status == 422
    for mismatched in ["https://shop.invalid.evil.invalid/book", "https://shop.invalid/unapproved"]:
        output = edit(manager, origin, book_path, offer | {"offer[affiliate_url]": mismatched})
        assert output.ok and "掲載承認なし" in output.text()
    assert manager.request.post(origin + f"/admin/exam-versions/actions/save-link").status == 404
    context = learner.context
    requests, measured = [], []
    tag_offline = False
    context.expose_binding("recordMeasurement", lambda _source, payload: measured.append(payload))
    fake_tag = """
        const capture = args => { if (args[0] === 'event') window.recordMeasurement([...args]); };
        dataLayer.forEach(capture);
        const push = dataLayer.push.bind(dataLayer);
        dataLayer.push = args => { capture(args); return push(args); };
    """

    def intercept(route):
        if route.request.url.startswith(origin + "/"):
            return route.continue_()
        requests.append(route.request.url)
        if urlsplit(route.request.url).hostname == "www.googletagmanager.com":
            if tag_offline:
                return route.abort()
            return route.fulfill(content_type="application/javascript", body=fake_tag)
        if route.request.url in ("https://shop.invalid/book", RAKUTEN_URL):
            return route.fulfill(content_type="text/plain", body="fixture seller")
        return route.abort()

    context.route("**/*", intercept)
    for path in ["/certifications/sample-ai", "/certifications/sample-ai/2026"]:
        assert learner.goto(origin + path).ok
        expect(learner.locator('a[rel~="sponsored"]')).to_have_attribute("href", "https://shop.invalid/book")
    image = learner.locator('img[alt="検証表紙"]').get_attribute("src")
    assert learner.request.get(origin + image).body() == cover
    sql(container, f"UPDATE media_assets SET rights_notes='' WHERE id={asset}")
    assert learner.request.get(origin + image).status == 404
    changed = edit(manager, origin, book_path, {"fields[material_type]": "WORKBOOK",
                   "fields[clear_legacy_image]": "1"}, password)
    assert changed.status == 303, changed.text()
    assert sql(container, f"SELECT CONCAT(material_type,':',image_asset_id) FROM materials WHERE id={book}").strip() == f"REFERENCE:{asset}"
    old = sql(container, f"SELECT id FROM exam_versions WHERE certification_id={cert} AND code='2025'").strip()
    assert learner.goto(origin + "/certifications/sample-ai/2025").ok
    expect(learner.locator('a[rel~="sponsored"]')).to_have_count(0)
    attach = edit(manager, origin, f"/admin/catalog/{cert}/{old}/materials?code=fixture-book", {}, password)
    assert attach.status == 303, attach.text()
    learner.reload()
    expect(learner.locator('a[rel~="sponsored"]')).to_have_count(0)
    sql(container, f"INSERT INTO material_exam_versions (material_id,exam_version_id) VALUES ({book},{old})")
    assert manager.goto(origin + book_path).ok
    expect(manager.get_by_text("2025年度版（2025）", exact=False)).to_be_visible()
    scope = f"/admin/catalog/{cert}/{old}/materials"
    assert manager.goto(origin + scope).ok
    manager.get_by_role("link", name="対応教材の関連付け").click()
    form = manager.locator('form[action$="/actions/detach-material"]')
    fields = form.evaluate("f => Object.fromEntries(new FormData(f))")
    assert manager.request.post(origin + form.get_attribute("action"), form=fields | {
        "current": password, "reason": "correction",
    }, max_redirects=0).status == 303
    learner.reload()
    expect(learner.locator('a[rel~="sponsored"]')).to_have_count(0)
    second_link = approved_offer("second", "https://seller.invalid/book")
    assert learner.goto(origin + "/certifications/sample-ai").ok
    expect(learner.locator('a[rel~="sponsored"]')).to_have_count(2)
    assert learner.goto(origin + "/certifications/sample-ai/2026").ok
    expect(learner.locator('a[rel~="sponsored"]')).to_have_count(1)
    stop(manager, origin, book_path, password, second_link)

    rakuten = offer | {"offer[provider]": "rakuten"}
    for invalid in (
        RAKUTEN_HTML + RAKUTEN_HTML,
        RAKUTEN_HTML.replace("</a>", "<img></a>"),
        RAKUTEN_HTML.replace("</a>", "<svg></svg></a>"),
        RAKUTEN_HTML.replace("<a ", '<a onclick="" '),
        RAKUTEN_HTML.replace("<a ", '<a href="" '),
        RAKUTEN_HTML.replace("target=", "TARGET="),
        RAKUTEN_HTML.replace('"_blank"', '"_self"'),
        RAKUTEN_HTML.replace(" sponsored noopener", ""),
        RAKUTEN_HTML.replace("break-word;", "break-word; color:red;"),
        RAKUTEN_HTML.replace("https://", "http://"),
        RAKUTEN_HTML.replace("https://", "javascript:"),
        RAKUTEN_HTML.replace("hb.afl.rakuten.co.jp", "hb.afl.rakuten.co.jp.seller.invalid"),
        RAKUTEN_HTML.replace("hb.afl.rakuten.co.jp", "user@hb.afl.rakuten.co.jp"),
        RAKUTEN_HTML.replace("/ichiba/", "/other/"),
        RAKUTEN_HTML.replace("link_type=text", "link_type=image"),
        RAKUTEN_HTML.replace("link_type=text", "link_type=text&amp;link_type=image"),
        RAKUTEN_HTML.replace("ut=fixture", "ut=&quot;fixture&quot;"),
        RAKUTEN_HTML.replace("ut=fixture", "ut=%00fixture"),
        RAKUTEN_HTML.replace("ut=fixture", "ut=" + "x" * 2048),
        RAKUTEN_HTML.replace("隔離教材", "\t隔離教材"),
        RAKUTEN_HTML.replace("隔離教材 &amp; 問題集", "&#0;"),
        RAKUTEN_HTML.replace("隔離教材 &amp; 問題集", "&nbsp;"),
        RAKUTEN_HTML.replace("隔離教材 &amp; 問題集", "&nbsp"),
        RAKUTEN_HTML.replace("隔離教材", "界" * 3000),
    ):
        assert edit(manager, origin, book_path, rakuten | {"offer[affiliate_html]": invalid}).status == 422
    assert edit(manager, origin, book_path, rakuten | {"offer[affiliate_url]": RAKUTEN_URL}).status == 422
    assert edit(manager, origin, book_path, offer | {"offer[affiliate_url]": RAKUTEN_URL}).status == 422
    assert edit(manager, origin, book_path, rakuten | {"offer[affiliate_url]": "https://shop.invalid/book",
                                                      "offer[affiliate_html]": RAKUTEN_HTML}).status == 422
    unapproved = edit(manager, origin, book_path, rakuten | {
        "offer[affiliate_html]": RAKUTEN_HTML.replace("ut=fixture", "ut=unapproved"),
    })
    assert unapproved.ok and "掲載承認なし" in unapproved.text()
    entered = edit(manager, origin, book_path, rakuten | {"offer[affiliate_html]": RAKUTEN_HTML}, password)
    assert entered.status == 303, entered.text()
    assert RAKUTEN_HTML not in learner.request.get(origin + "/certifications/sample-ai").text()
    assert manager.goto(origin + entered.headers["location"]).ok
    expect(manager.locator('[name="offer[affiliate_html]"]')).to_have_value(RAKUTEN_HTML)
    rakuten_id = approved_offer("rakuten", RAKUTEN_URL, RAKUTEN_HTML)
    edited_html = RAKUTEN_HTML.replace("隔離教材", "隔離参考書 改訂版")
    campaign_edit = rakuten | {"offer[id]": rakuten_id, "offer[affiliate_html]": edited_html,
                              "offer[previous_url]": RAKUTEN_URL}
    assert edit(manager, origin, book_path, campaign_edit | {"offer[previous_url]": "https://wrong.invalid"}).status == 409
    draft = edit(manager, origin, book_path, campaign_edit, password)
    assert draft.status == 303, draft.text()
    assert sql(container, f"SELECT HEX(affiliate_html),affiliate_url FROM material_links WHERE id={rakuten_id}").split() == [
        RAKUTEN_HTML.encode().hex().upper(), RAKUTEN_URL]
    edited_html = RAKUTEN_HTML
    rakuten_link = learner.locator('li[data-provider="rakuten"] > a')
    learner.add_init_script("""document.addEventListener('securitypolicyviolation', e => {
        if (e.effectiveDirective === 'style-src-attr') window.affiliateStyleBlocked = true;
    });""")
    for path in ["/certifications/sample-ai", "/certifications/sample-ai/2026"]:
        response = learner.goto(origin + path)
        assert response.ok and edited_html.encode() in response.body()
        expect(rakuten_link).to_be_visible()
        expect(rakuten_link).to_have_attribute("href", RAKUTEN_URL)
        assert rakuten_link.evaluate("a => a.getAttributeNames()") == ["href", "target", "rel", "style"]
        assert rakuten_link.evaluate("a => getComputedStyle(a, '::after').maskImage") == "none"
        learner.wait_for_function("window.affiliateStyleBlocked === true")

    detail_url = origin + "/certifications/sample-ai"
    if screenshots := os.environ.get("DEV008_SCREENSHOTS"):
        output = Path(screenshots)
        output.mkdir(parents=True, exist_ok=True)
        assert learner.goto(detail_url).ok
        capture_external_links(learner, output, "materials")
    basic = learner.request.get(detail_url, headers={"Authorization": "Basic Zml4dHVyZTpmaXh0dXJl"})
    assert basic.ok and 'data-provider="rakuten"' not in basic.text()
    for corruption in ("affiliate_html='<svg></svg>'", "affiliate_html=NULL",
                       f"affiliate_url='{RAKUTEN_URL}-other'"):
        sql(container, f"UPDATE material_links SET {corruption} WHERE id={rakuten_id}")
        assert 'data-provider="rakuten"' not in learner.request.get(detail_url).text()
        sql(container, f"UPDATE material_links SET affiliate_html=UNHEX('{edited_html.encode().hex()}'), "
            f"affiliate_url='{RAKUTEN_URL}' WHERE id={rakuten_id}")
    stop(manager, origin, book_path, password, rakuten_id)
    assert edited_html not in learner.request.get(detail_url).text()
    # Restore the already-approved fixture for the remaining public regression checks.
    sql(container, f"UPDATE material_links SET status='PUBLISHED' WHERE id={rakuten_id}")
    for path in ["/", "/certifications/search?q=private-query", "/questions/practice-example-1", "/about",
                 "/faq", "/contact", "/terms", "/advertising", "/privacy"]:
        assert learner.goto(origin + path).ok, path
        expect(learner.locator('a[rel~="sponsored"]')).to_have_count(0)
    page_titles = set()
    for path in ["/", "/certifications", "/certifications/sample-ai"]:
        assert learner.goto(origin + path + "?ignored=private-value").ok
        page_titles.add(learner.title())
        canonical = learner.locator('link[rel="canonical"]').get_attribute("href")
        assert urlsplit(canonical).path == path and "private-value" not in canonical
        expect(learner.locator('meta[property="og:url"]')).to_have_attribute("content", canonical)
        assert learner.locator('meta[name="description"]').get_attribute("content")
    assert len(page_titles) == 3
    assert learner.goto(origin + "/certifications/sample-ai/2026").ok
    expect(learner.locator('meta[name="robots"]')).to_have_attribute("content", "noindex,follow")
    assert not requests
    assert "/sitemap.xml" in learner.request.get(origin + "/robots.txt").text()
    assert learner.request.get(origin + "/analytics/frame").status == 404
    urls = learner.request.get(origin + "/sitemap.xml").text()
    assert "/certifications/sample-ai</loc>" in urls and "/questions/" not in urls and "/search" not in urls
    assert learner.request.post(origin + "/contact", form={"kind": "privacy"}).status == 403
    assert learner.goto(origin + "/contact").ok
    csrf = learner.locator('input[name="_csrfToken"]').input_value()
    assert learner.request.post(origin + "/contact", form={"_csrfToken": csrf}).status == 422
    assert learner.request.post(origin + "/contact", form={"_csrfToken": csrf, "reply": "qa@example.invalid",
        "kind": "privacy", "body": "fixture", "consent": "1"}).status == 503

    def preference(value):
        learner.locator(f'input[name="analytics_enabled"][value="{value}"]').check()
        learner.get_by_role("button", name="設定を保存").click()
        expect(learner.locator("#analytics-result")).to_have_text("解析設定を保存しました。")

    assert learner.goto(origin + "/privacy").ok
    preference(0)
    assert not requests
    preference(1)
    second = context.new_page()
    assert second.goto(origin + "/certifications/search?q=private-query").ok
    frame = second.frame_locator('iframe[src="/analytics/frame"]')
    # Inspect only the substitute tag's in-memory command queue.
    expect(frame.locator("script[src^='https://www.googletagmanager.com/']")).to_have_count(1)
    doc = next(f for f in second.frames if f.url == origin + "/analytics/frame")
    doc.wait_for_function("dataLayer.some(x => x[1] === 'certification_search')")
    events = doc.evaluate("dataLayer.map(x => [...x])")
    assert "private-query" not in str(events) and "page_referrer" in str(events)
    assert doc.evaluate("document.referrer") == ""
    second.reload()
    frame.locator("script[src^='https://www.googletagmanager.com/']").wait_for(state="attached")
    next(f for f in second.frames if f.url == origin + "/analytics/frame").wait_for_function(
        "dataLayer.some(x => x[1] === 'page_view')")
    assert sum(e[1] == "certification_search" for e in measured) == 1

    def measured_once(name, count=1):
        end = monotonic() + 6
        while sum(e[1] == name for e in measured) < count and monotonic() < end:
            second.wait_for_timeout(25)
        assert sum(e[1] == name for e in measured) == count, (name, measured)

    assert second.goto(origin + "/questions/practice-example-1").ok
    assert "correct_choice_ids" not in second.content()
    second.get_by_role("button", name="この問題を解く").click()
    measured_once("practice_start")
    expect(second.locator('a[rel~="sponsored"]')).to_have_count(0)
    answer = second.locator("#question-answer")
    answer.locator(".ui-choices input").first.check()
    values = answer.evaluate("f => [...new FormData(f).entries()]")
    endpoint = answer.get_attribute("action")
    second.get_by_role("button", name="回答する").click()
    measured_once("answer_submit")
    measured_once("practice_complete")
    # Replaying the exact successful form and reloading the result cannot mint another event.
    replay = second.request.post(origin + endpoint, form=dict(values), max_redirects=0)
    assert replay.status == 303, replay.status
    assert "cw_event_" not in replay.headers.get("set-cookie", "")
    question_navigation(second, "bottom").get_by_role("link", name="演習結果を見る").click()
    expect(second.locator('li[data-placement="S011"] > a')).to_have_count(1)
    second.reload()
    second.goto(origin + "/mock-test/setup?certification_code=sample-ai&exam_version_code=2026")
    second.get_by_role("button", name="実力テストを開始").click()
    if second.get_by_role("heading", name="出題数の確認").count():
        second.get_by_role("button", name="問で開始").click()
    measured_once("test_start")
    expect(second.locator('a[rel~="sponsored"]')).to_have_count(0)
    second.get_by_text("提出内容を確認", exact=True).click()
    second.get_by_label("未回答の問題があることを確認しました").check()
    second.get_by_role("button", name="提出する", exact=True).click()
    expect(second.locator('li[data-placement="S014"] > a')).to_have_count(1)
    measured_once("test_submit")
    point = external_icon_point(second.locator('li[data-placement="S014"] > a'))
    second.mouse.click(point["x"], point["y"])
    measured_once("affiliate_click")
    click = next(e[2] for e in measured if e[1] == "affiliate_click")
    assert click["material"] == "fixture-book" and click["certification"] == "sample-ai"
    assert click["placement"] == "S014" and "shop.invalid" not in str(click)
    assert second.goto(detail_url).ok
    official_link = second.locator('li[data-provider="rakuten"] > a')
    second.locator('li[data-provider="rakuten"]').click(position={"x": 1, "y": 1})
    with context.expect_page() as rakuten_popup:
        official_link.click()
    rakuten_popup.value.wait_for_url(RAKUTEN_URL)
    rakuten_popup.value.close()
    measured_once("affiliate_click", 2)
    click = [e[2] for e in measured if e[1] == "affiliate_click"][-1]
    assert {k: click[k] for k in ("material", "certification", "edition", "placement", "provider")} == {
        "material": "fixture-book", "certification": "sample-ai", "edition": "2026",
        "placement": "S005", "provider": "rakuten"}
    assert "hb.afl.rakuten.co.jp" not in str(click) and "shop.invalid" not in str(click)
    assert not any("private-query" in str(e) or "selected_choice" in str(e) for e in measured)
    measured_once("answer_submit")
    measured_once("practice_complete")
    second.goto(origin + "/questions/practice-example-1")
    second.get_by_role("button", name="ブックマーク登録").click()
    second.goto(origin + "/practice/setup?certification_code=sample-ai&exam_version_code=2026&mode=REVIEW_BOOKMARK")
    second.get_by_role("button", name="演習を開始").click()
    second.get_by_role("button", name="1問で開始").click()
    measured_once("review_start")

    second.goto(detail_url)
    second.get_by_role("button", name="クイック演習（全分野から5問）").click()
    correct_option = second.locator("#question-answer .ui-choices input").first
    correct_option.check()
    if correct_option.get_attribute("type") == "checkbox":
        second.locator("#question-answer .ui-choices input").nth(1).check()
    second.get_by_role("button", name="回答する").click()
    measured_once("answer_submit", 2)
    for placement, label in (("top", "次の問題"), ("bottom", "前の問題"), ("top", "次の問題")):
        with second.expect_response(lambda response: response.url.endswith("/navigate")) as navigation:
            question_navigation(second, placement).get_by_role("button", name=label).click()
        assert navigation.value.status == 303 and "cw_event_" not in navigation.value.headers.get("set-cookie", "")
    measured_once("answer_submit", 2)
    measured_once("practice_complete")

    learner.reload()  # The guest identity was created by starting practice in the other tab.
    preference(0)
    expect(second.locator('iframe[src="/analytics/frame"]')).to_have_count(0)
    count = len(requests)
    second.reload()
    assert len(requests) == count
    tag_offline = True
    preference(1)
    assert second.goto(origin + "/certifications/sample-ai").ok
    offer = second.get_by_role("link", name="fixture", exact=True)
    expect(offer).to_have_attribute("target", "_blank")
    expect(offer).to_have_attribute("rel", "sponsored noopener noreferrer")
    expect(offer).to_have_accessible_description("別タブで開きます")
    original = second.url
    with context.expect_page() as popup:
        offer.click()
    popup.value.wait_for_url("https://shop.invalid/book")
    popup.value.close()
    assert second.url == original
    second.goto(origin + "/questions/practice-example-1")
    second.get_by_role("button", name="この問題を解く").click()
    expect(second.locator("#question-answer")).to_be_visible()
    stop(manager, origin, book_path, password)
    assert second.goto(origin + "/certifications/sample-ai").ok
    expect(second.locator('a[rel~="sponsored"]')).to_have_count(0)
    context.close()
    print("PASS DEV-020 S047, approved campaign, stop, sitemap, common pages, contact hold, consent and cross-tab revocation")
