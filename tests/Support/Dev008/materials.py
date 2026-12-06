"""DEV-020 isolated S047, discovery, public information and consent boundaries."""
from datetime import datetime, timezone
from hashlib import sha256
from pathlib import Path
from time import monotonic
from urllib.parse import urlsplit

from playwright.sync_api import expect

from browser import sql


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
        if urlsplit(route.request.url).hostname == "shop.invalid":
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

    def measured_once(name):
        end = monotonic() + 6
        while not any(e[1] == name for e in measured) and monotonic() < end:
            second.wait_for_timeout(25)
        assert sum(e[1] == name for e in measured) == 1, (name, measured)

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
    second.get_by_role("link", name="演習結果を見る").click()
    expect(second.locator('a[data-placement="S011"]')).to_have_count(1)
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
    expect(second.locator('a[data-placement="S014"]')).to_have_count(1)
    measured_once("test_submit")
    second.locator('a[data-placement="S014"]').click()
    measured_once("affiliate_click")
    click = next(e[2] for e in measured if e[1] == "affiliate_click")
    assert click["material"] == "fixture-book" and click["certification"] == "sample-ai"
    assert click["placement"] == "S014" and "shop.invalid" not in str(click)
    assert not any("private-query" in str(e) or "selected_choice" in str(e) for e in measured)
    measured_once("answer_submit")
    measured_once("practice_complete")
    second.goto(origin + "/questions/practice-example-1")
    second.get_by_role("button", name="ブックマーク登録").click()
    second.goto(origin + "/practice/setup?certification_code=sample-ai&exam_version_code=2026&mode=REVIEW_BOOKMARK")
    second.get_by_role("button", name="演習を開始").click()
    second.get_by_role("button", name="1問で開始").click()
    measured_once("review_start")
    learner.reload()  # The guest identity was created by starting practice in the other tab.
    preference(0)
    expect(second.locator('iframe[src="/analytics/frame"]')).to_have_count(0)
    count = len(requests)
    second.reload()
    assert len(requests) == count
    tag_offline = True
    preference(1)
    assert second.goto(origin + "/certifications/sample-ai").ok
    with context.expect_page() as popup:
        second.get_by_role("link", name="fixture", exact=True).click()
    popup.value.wait_for_url("https://shop.invalid/book")
    popup.value.close()
    second.goto(origin + "/questions/practice-example-1")
    second.get_by_role("button", name="この問題を解く").click()
    expect(second.locator("#question-answer")).to_be_visible()
    save("save-material", book, status="SUSPENDED")
    assert second.goto(origin + "/certifications/sample-ai").ok
    expect(second.locator('a[rel~="sponsored"]')).to_have_count(0)
    context.close()
    print("PASS DEV-020 S047, approved campaign, stop, sitemap, common pages, contact hold, consent and cross-tab revocation")
