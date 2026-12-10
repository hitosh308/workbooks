"""DEV-020 isolated S047, discovery, public information and consent boundaries."""
from datetime import datetime, timezone
from hashlib import sha256
import os
from pathlib import Path
from time import monotonic
from urllib.parse import urlsplit

from playwright.sync_api import expect

from browser import capture_external_links, external_icon_point, question_navigation, sql


RAKUTEN_URL = "https://hb.afl.rakuten.co.jp/ichiba/dev-021-aff01.fixture/?pc=https%3A%2F%2Fshop.invalid%2Fbook&link_type=text&ut=fixture"
RAKUTEN_HREF = RAKUTEN_URL.replace("&", "&amp;")
RAKUTEN_HTML = (f'<a href="{RAKUTEN_HREF}"  target="_blank" '
                'rel="nofollow sponsored noopener" style="word-wrap:break-word;">隔離教材 &amp; 問題集</a>')


def verify(origin, container, manager, password, learner):
    exam, cert = sql(container, "SELECT e.id,c.id FROM exam_versions e JOIN certifications c "
                     "ON c.id=e.certification_id WHERE c.code='sample-ai' AND e.code='2026'").split()
    scope = f"/admin/exam-versions?cert={cert}&id={exam}"

    def save(action, target, expected=303, **values):
        assert manager.goto(origin + scope).ok
        form = manager.locator(f'form[action$="/actions/{action}"]').filter(
            has=manager.locator(f'input[name="target"][value="{target}"]'))
        fields = form.evaluate("f => Object.fromEntries(new FormData(f))")
        response = manager.request.post(origin + form.get_attribute("action"), max_redirects=0,
                                        form=fields | {"current": password, "reason": "correction"} | values)
        assert response.status == expected, (action, response.status, response.text()[:300])

    cover = Path("webroot/img/questions/dev007-diagram.png").read_bytes()
    asset = sql(container, f"""
        INSERT INTO media_assets (code,media_type,storage_path,alt_text,mime_type,content_hash,rights_notes,status,
            created,modified) VALUES ('fixture-cover','IMAGE','images/prompt.png','検証表紙','image/png',
            UNHEX('{sha256(cover).hexdigest()}'),'架空の許諾','PUBLISHED',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6));
        SELECT LAST_INSERT_ID();
    """).strip()
    save("save-material", 0, image_asset_id=asset, code="fixture-book", title="隔離参考書", status="PUBLISHED")
    book = sql(container, "SELECT id FROM materials WHERE code='fixture-book'").strip()
    offer = {"provider": "fixture", "checked_at": datetime.now(timezone.utc).date().isoformat()}
    for invalid in ["http://shop.invalid/book", "https://shop.invalid.evil.invalid/book",
                    "https://user@shop.invalid/book", "https://shop.invalid/unapproved"]:
        save("save-link", 0, 422, affiliate_url=invalid, **(offer | {"status": "PUBLISHED"}))
    save("save-link", 0, affiliate_url="https://shop.invalid/book", **(offer | {"status": "PUBLISHED"}))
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
    save("save-material", book, material_type="WORKBOOK", image_asset_id="")
    sql(container, f"DELETE FROM media_assets WHERE id={asset}")
    old_scope = scope
    old = sql(container, f"SELECT id FROM exam_versions WHERE certification_id={cert} AND code='2025'").strip()
    scope = f"/admin/exam-versions?cert={cert}&id={old}"
    assert learner.goto(origin + "/certifications/sample-ai/2025").ok
    expect(learner.locator('a[rel~="sponsored"]')).to_have_count(0)
    save("attach-material", 0, code="fixture-book")
    learner.reload()
    expect(learner.locator('a[rel~="sponsored"]')).to_have_count(1)
    save("detach-material", book)
    learner.reload()
    expect(learner.locator('a[rel~="sponsored"]')).to_have_count(0)
    scope = old_scope
    save("save-link", 0, provider="second", checked_at=offer["checked_at"], affiliate_url="https://seller.invalid/book",
         status="PUBLISHED")
    assert learner.goto(origin + "/certifications/sample-ai").ok
    expect(learner.locator('a[rel~="sponsored"]')).to_have_count(2)
    second_link = sql(container, f"SELECT id FROM material_links WHERE material_id={book} AND provider='second'").strip()
    save("save-link", second_link, status="SUSPENDED")

    rakuten = offer | {"provider": "rakuten", "affiliate_format": "html", "status": "DRAFT"}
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
        save("save-link", 0, 422, affiliate_url="", affiliate_html=invalid, **rakuten)
    save("save-link", 0, 422, affiliate_url=RAKUTEN_URL, provider="rakuten", affiliate_format="url")
    save("save-link", 0, 422, affiliate_url=RAKUTEN_URL, provider="fixture", affiliate_format="url")
    save("save-link", 0, 422, affiliate_url="https://shop.invalid/book", affiliate_html=RAKUTEN_HTML, **rakuten)
    save("save-link", 0, 422, affiliate_url="", affiliate_html=RAKUTEN_HTML.replace("ut=fixture", "ut=unapproved"),
         **(rakuten | {"status": "PUBLISHED"}))

    assert manager.goto(origin + scope).ok
    new_link = manager.locator("details").filter(has=manager.get_by_text("販売先を追加", exact=True))
    new_link.locator("summary").click()
    new_link.locator('[name="affiliate_format"]').select_option("html")
    expect(new_link.locator('[name="affiliate_url"]')).to_be_hidden()
    expect(new_link.locator('[name="affiliate_url"]')).to_be_disabled()
    new_link.locator('[name="affiliate_html"]').fill(RAKUTEN_HTML)
    new_link.locator('[name="provider"]').fill("rakuten")
    new_link.locator('[name="checked_at"]').fill(offer["checked_at"])
    new_link.locator('[name="reason"]').select_option("correction")
    new_link.locator('[name="current"]').fill(password)
    new_link.get_by_role("button", name="販売先を追加").click()
    expect(manager.locator("summary").filter(has_text="rakuten の変更・停止")).to_have_count(1)
    assert RAKUTEN_HTML not in learner.request.get(origin + "/certifications/sample-ai").text()

    rakuten_id = sql(container, f"SELECT id FROM material_links WHERE material_id={book} AND provider='rakuten'").strip()
    edit = manager.locator(f'form[action$="/actions/save-link"]:has(input[name="target"][value="{rakuten_id}"])')
    expect(edit.locator('[name="affiliate_format"]')).to_have_value("html")
    expect(edit.locator('[name="affiliate_html"]')).to_have_value(RAKUTEN_HTML)
    edited_html = RAKUTEN_HTML.replace("隔離教材", "隔離参考書 改訂版")
    fields = edit.evaluate("f => Object.fromEntries(new FormData(f))")
    action = origin + edit.get_attribute("action")
    post = fields | {"affiliate_html": edited_html, "status": "PUBLISHED", "reason": "correction", "current": password}
    assert manager.request.post(action, form={k: v for k, v in post.items() if k != "_csrfToken"},
                                max_redirects=0).status == 403
    assert manager.request.post(action, form=post | {"current": ""}, max_redirects=0).status == 401
    sql(container, f"UPDATE material_links SET affiliate_html=UNHEX('{edited_html.encode().hex()}') WHERE id={rakuten_id}")
    assert manager.request.post(action, form=post, max_redirects=0).status == 409
    save("save-link", rakuten_id, affiliate_html=edited_html, status="PUBLISHED")
    assert sql(container, f"SELECT HEX(affiliate_html),affiliate_url FROM material_links WHERE id={rakuten_id}").split() == [
        edited_html.encode().hex().upper(), RAKUTEN_URL]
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
    save("save-link", rakuten_id, status="SUSPENDED")
    assert edited_html not in learner.request.get(detail_url).text()
    save("save-link", rakuten_id, status="PUBLISHED")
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
    save("save-material", book, status="SUSPENDED")
    assert second.goto(origin + "/certifications/sample-ai").ok
    expect(second.locator('a[rel~="sponsored"]')).to_have_count(0)
    context.close()
    print("PASS DEV-020 S047, approved campaign, stop, sitemap, common pages, contact hold, consent and cross-tab revocation")
