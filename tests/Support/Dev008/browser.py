"""Exercise guest learning through Chromium and concurrent HTTP requests on an isolated MySQL catalog."""
import argparse
from datetime import datetime, timedelta
import fcntl
import json
import os
from pathlib import Path
import re
import time
import subprocess
import tempfile
import uuid
from urllib.parse import unquote

from playwright.sync_api import expect, sync_playwright


def uuid4():
    return str(uuid.uuid4())


_contexts = {}


def signed_update(ctx, origin, path, method, payload, actor):
    """Prepare one intent before its first send, preserving the issued pair on every replay."""
    csrf = next(cookie["value"] for cookie in ctx.cookies() if cookie["name"] == "csrfToken")
    headers = {"X-CSRF-Token": unquote(csrf), "X-Actor-Context": actor}
    if method == "GET" or payload is None:
        return headers, None
    key = "answer_id" if path.endswith("/answers") else "operation_id"
    attempt = payload.get(key)
    if attempt is None:
        return headers, None
    issued = _contexts.get(attempt)
    if issued is None:
        parts = path.split("/")
        if path == "/learning-sessions":
            operation = "start"
            target = {k: payload[k] for k in
                      ("certification_code", "exam_version_code", "mode", "question_code") if k in payload}
        elif parts[1] == "learning-preferences":
            operation = "preferences"
            target = {"certification_code": payload["certification_code"], "exam_version_code": parts[2]}
        elif parts[1] == "bookmarks":
            operation = "register" if method == "PUT" else "remove"
            target = {"question_code": parts[2]}
        else:
            operation = "answer" if key == "answer_id" else parts[3]
            target = {"session_id": parts[2]}
            if key == "answer_id" or operation == "navigate":
                target["position"] = payload["position"]
            if operation == "drafts":
                operation = "draft"
                target["position"] = int(parts[4])
        response = ctx.request.post(origin + "/api/v1/operation-contexts", headers=headers, data={
            "operation": operation, "target": target,
        })
        if not response.ok:
            return headers, response
        issued = response.json()["data"]
        _contexts[attempt] = _contexts[issued["operation_id"]] = issued
    payload[key] = issued["operation_id"]
    headers["X-Operation-Context"] = issued["operation_context"]
    return headers, None


def api_request(ctx, origin, path, method="GET", payload=None, actor=None):
    headers, failure = signed_update(ctx, origin, path, method, payload, actor)
    if failure is not None:
        return failure
    return ctx.request.fetch(origin + "/api/v1" + path, method=method, data=payload, headers=headers,
                             fail_on_status_code=False)


def mysql_command(container, program, options):
    if not container:
        config = os.environ["DEV008_NATIVE_MYSQL_CONFIG"]
        socket = Path(os.environ["DEV004_MYSQL_SOCKET"])
        if (os.environ.get("APP_ENV") != "dev004-isolated" or not socket.is_socket()
                or Path(config).parent != socket.parent.parent):
            raise RuntimeError("The native browser runner requires its own isolated MySQL socket.")
        binary = Path(os.environ["WORKBOOKS_MYSQL_ROOT"]) / "usr/bin" / program
        return [str(binary), f"--defaults-file={config}", "--no-login-paths", *options, "dev004_sandbox"]
    return [
        "docker", "exec", "-i", container, "sh", "-c",
        'test "$MYSQL_DATABASE" = dev004_sandbox && MYSQL_PWD="$MYSQL_PASSWORD" '
        '"$@" -S /dev008/mysql.sock -u "$MYSQL_USER" "$MYSQL_DATABASE"',
        program, program, *options,
    ]


def mysql(container):
    return mysql_command(container, "mysql", [
        "--default-character-set=utf8mb4", "--batch", "--skip-column-names", "--unbuffered", "--protocol=socket",
    ])


def mysqldump(container):
    return mysql_command(container, "mysqldump", [
        "--single-transaction", "--hex-blob", "--no-tablespaces", "--set-gtid-purged=OFF", "--skip-add-locks",
    ])


def sql(container, statement):
    result = subprocess.run(mysql(container), input=statement, text=True, capture_output=True)
    if result.returncode:
        raise RuntimeError(result.stderr)
    return result.stdout


def fictional_metadata(condition):
    """Populate quality metadata only for synthetic versions made by this browser suite."""
    return f"""
        INSERT INTO question_version_sources
            (question_version_id, source_id, reference_location, purpose, created, modified)
        SELECT v.id, s.id, CONCAT('検証フィクスチャ v', v.version_no), 'ANSWER', UTC_TIMESTAMP(), UTC_TIMESTAMP()
        FROM question_versions v CROSS JOIN sources s
        WHERE s.code = 'dev004-example-source' AND ({condition});
        INSERT INTO quality_reviews
            (question_version_id, review_type, rule_version, content_hash, reviewed_at, result, created)
        SELECT v.id, 'INDEPENDENT_AI', 'REV02-FIXTURE', v.content_hash,
            '2026-12-01 00:00:00.123456', 'PASS', UTC_TIMESTAMP()
        FROM question_versions v WHERE {condition};
        INSERT INTO quality_review_items (quality_review_id, check_code, result, created, modified)
        SELECT r.id, 'ANSWER', 'PASS', UTC_TIMESTAMP(), UTC_TIMESTAMP()
        FROM quality_reviews r JOIN question_versions v ON v.id=r.question_version_id WHERE {condition};
        UPDATE question_versions v JOIN quality_reviews r ON r.question_version_id=v.id
        SET v.approved_quality_review_id=r.id WHERE {condition};
    """


def bulk_catalog(container, count=101, test_enabled=False):
    values = ",".join(f"(@cert, 'dev008-bulk-{i:03}', 'PUBLISHED', UTC_TIMESTAMP(), UTC_TIMESTAMP())"
                      for i in range(1, count + 1))
    sql(container, f"""START TRANSACTION;
    SET @cert = (SELECT id FROM certifications WHERE code='sample-ai');
    SET @knowledge = (SELECT id FROM knowledge_items LIMIT 1);
    INSERT INTO exam_versions (certification_id, code, name, status, test_enabled, created, modified)
    VALUES (@cert, 'bulk', '件数検証版', 'PUBLISHED', {int(test_enabled)}, UTC_TIMESTAMP(), UTC_TIMESTAMP());
    SET @bulk = LAST_INSERT_ID();
    INSERT INTO questions (certification_id, code, status, created, modified) VALUES {values};
    INSERT INTO question_versions
      (question_id, version_no, knowledge_item_id, question_type, body, explanation, difficulty,
       required_selection_count, shuffle_enabled, status, content_hash, created, modified)
    SELECT id, 1, @knowledge, 'SINGLE', '件数検証用の架空問題', '架空の解説', 'BASIC', 1, 0,
           'PUBLISHED', UNHEX(SHA2(code,256)), UTC_TIMESTAMP(), UTC_TIMESTAMP()
    FROM questions WHERE certification_id=@cert AND code LIKE 'dev008-bulk-%';
    INSERT INTO question_choices (question_version_id, code, body, is_correct, explanation, sort_order, created, modified)
    SELECT qv.id, n.code, n.body, n.correct, '検証用選択肢', n.sort_order, UTC_TIMESTAMP(), UTC_TIMESTAMP()
    FROM question_versions qv JOIN questions q ON q.id=qv.question_id
    CROSS JOIN (SELECT 'a' code, '選択肢A' body, 1 correct, 1 sort_order UNION ALL
                SELECT 'b','選択肢B',0,2) n
    WHERE q.certification_id=@cert AND q.code LIKE 'dev008-bulk-%';
    INSERT INTO exam_questions (exam_version_id, question_id, question_version_id, status, sort_order, created, modified)
    SELECT @bulk, q.id, qv.id, 'ACTIVE', CAST(RIGHT(q.code,3) AS UNSIGNED), UTC_TIMESTAMP(), UTC_TIMESTAMP()
    FROM question_versions qv JOIN questions q ON q.id=qv.question_id
    WHERE q.certification_id=@cert AND q.code LIKE 'dev008-bulk-%';
    {fictional_metadata("v.question_id IN (SELECT id FROM questions WHERE code LIKE 'dev008-bulk-%')")}
    COMMIT;""")


def check_reflow(page):
    """Check the current SSR state without reloading or submitting its forms."""
    original = page.viewport_size
    root = page.locator("html")
    original_font = root.evaluate("el => el.style.fontSize")
    for width, height, scale in ((320, 640, 100), (640, 320, 200)):
        page.set_viewport_size({"width": width, "height": height})
        root.evaluate("(el, size) => el.style.fontSize = size", f"{scale}%")
        expect(root).to_have_css("font-size", "32px" if scale == 200 else "16px")
        assert page.evaluate("document.documentElement.scrollWidth === innerWidth"), (page.title(), width, scale)
        expect(page.get_by_role("heading", level=1)).to_be_visible()
    root.evaluate("(el, size) => el.style.fontSize = size", original_font)
    page.set_viewport_size(original)


def choice_order(inputs):
    return inputs.evaluate_all("inputs => inputs.map(input => [input.value, input.type])")


def question_navigation(page, placement):
    return page.locator(f'[data-question-navigation="{placement}"]')


def check_navigation(page, previous, following):
    """Assert matching endpoints, order, and button styles in both navigation regions."""
    for placement in ("top", "bottom"):
        nav = question_navigation(page, placement)
        expect(nav).to_have_count(int(previous is not None or following is not None))
        expect(nav.locator(".btn")).to_have_count(sum(target is not None for target in (previous, following)))
        for label, target in (("前の問題", previous), ("次の問題", following if following != "result" else None),
                              ("演習結果を見る", following if following == "result" else None)):
            control = nav.get_by_text(label, exact=True)
            if target is None:
                expect(control).to_have_count(0)
                continue
            style = "btn-primary" if target == "result" else "btn-outline-secondary"
            expect(control).to_have_class(f"btn {style}")
            bounds = control.bounding_box()
            region = nav.bounding_box()
            if label == "前の問題":
                assert abs(bounds["x"] - region["x"]) < 1, (placement, label, bounds, region)
            else:
                assert abs(bounds["x"] + bounds["width"] - region["x"] - region["width"]) < 1, (
                    placement, label, bounds, region)
            if isinstance(target, int):
                expect(control).to_be_enabled()
                expect(control.locator("..").locator('input[name="position"]')).to_have_value(str(target))
            else:
                suffix = "/result" if target == "result" else f"/explanation/{target}"
                expect(control).to_have_attribute("href", re.compile(re.escape(suffix) + "$"))


def capture_navigation(page, output, name):
    original = page.viewport_size
    for device, width, height in (("pc", 1280, 900), ("mobile", 390, 844)):
        page.set_viewport_size({"width": width, "height": height})
        bookmark = page.locator(".practice-bookmark-button")
        for placement in ("top", "bottom"):
            controls = question_navigation(page, placement).locator(".btn").all()
            if len(controls) == 2:
                left, right = [control.bounding_box() for control in controls]
                assert left["x"] + left["width"] <= right["x"], (device, placement, left, right)
        if bookmark.count():
            bookmark.hover()
            tip = page.get_by_role("tooltip").bounding_box()
            top_controls = question_navigation(page, "top").locator(".btn").all()
            if top_controls:
                for control in top_controls:
                    assert tip["y"] + tip["height"] <= control.bounding_box()["y"], (device, name, tip)
            else:
                assert tip["y"] + tip["height"] <= bookmark.bounding_box()["y"], (device, name, tip)
            page.mouse.move(0, 0)
        check_reflow(page)
        page.evaluate("window.scrollTo(0, 0)")
        page.mouse.move(0, 0)
        page.screenshot(path=output / f"navigation-{name}-{device}.png", full_page=True)
    page.set_viewport_size(original)


def external_icon_point(link):
    link.scroll_into_view_if_needed()
    return link.evaluate("""el => {
        const icon = getComputedStyle(el, '::after');
        const fontSize = parseFloat(icon.fontSize);
        const size = parseFloat(icon.maskSize);
        if (!icon.maskImage.endsWith('/img/external-link.png")') || Math.abs(size / fontSize - .85) > .01
            || icon.backgroundColor !== getComputedStyle(el).color) {
            throw new Error('Expected the common icon in the link color and font size');
        }
        const range = document.createRange();
        range.selectNodeContents(el);
        const text = Array.from(range.getClientRects()).at(-1);
        const x = text.right + parseFloat(icon.paddingInlineEnd) - size / 2;
        const y = (text.top + text.bottom) / 2;
        if (document.elementFromPoint(x, y)?.closest('a') !== el) {
            throw new Error('The icon must follow the text on the same line and be clickable');
        }
        return {x, y};
    }""")


def capture_external_links(page, output, name, zoom_width=320):
    original = page.viewport_size
    root = page.locator("html")
    original_font = root.evaluate("el => el.style.fontSize")
    for device, width, height, scale in (("pc", 1280, 900, 100), ("mobile", 390, 844, 100),
                                         ("mobile-200", zoom_width, 844, 200)):
        page.set_viewport_size({"width": width, "height": height})
        root.evaluate("(el, size) => el.style.fontSize = size", f"{scale}%")
        assert page.evaluate("document.documentElement.scrollWidth === innerWidth"), (name, device)
        links = page.locator("a.ui-external-link:visible").all()
        assert links, (name, device)
        for link in links:
            external_icon_point(link)
        page.evaluate("window.scrollTo(0, 0)")
        page.screenshot(path=output / f"external-links-{name}-{device}.png", full_page=True)
    root.evaluate("(el, size) => el.style.fontSize = size", original_font)
    page.set_viewport_size(original)


def check_external_popup(page, link, url, rel="noopener", keyboard=False):
    expect(link).to_have_attribute("target", "_blank")
    expect(link).to_have_attribute("rel", rel)
    expect(link).to_have_accessible_description("別タブで開きます")
    point = external_icon_point(link)
    original = page.url
    page.context.route(url, lambda route: route.fulfill(status=200, content_type="text/html", body="fixture"))
    try:
        with page.expect_popup() as popup:
            if keyboard:
                link.focus()
                page.keyboard.press("Shift+Tab")
                page.keyboard.press("Tab")
                expect(link).to_be_focused()
                expect(link).to_have_css("outline-style", "solid")
                page.keyboard.press("Enter")
            else:
                page.mouse.click(point["x"], point["y"])
        popup.value.wait_for_url(url)
        assert popup.value.evaluate("window.opener === null")
        popup.value.close()
        assert page.url == original
    finally:
        page.context.unroute(url)


def check_answer_choices(page, order, selected, correct):
    rows = page.locator(".question-choice-result")
    assert choice_order(rows.locator("input")) == order
    for index, (choice_id, _) in enumerate(order):
        row = rows.nth(index)
        control = row.locator("input")
        is_correct = choice_id in correct
        is_selected = choice_id in selected
        expect(control).to_be_disabled()
        assert control.is_checked() == is_selected
        expect(row.get_by_text("あなたの回答", exact=True)).to_have_count(int(is_selected))
        expect(row.get_by_text("○ 正解" if is_correct else "× 不正解", exact=True)).to_be_visible()
        classes = row.get_attribute("class").split()
        assert ("bg-success-subtle" in classes) == is_correct
        assert ("bg-danger-subtle" in classes) == (is_selected and not is_correct)


def bookmark_button(page, bookmarked):
    button = page.locator(".practice-question-actions").get_by_role(
        "button", name="登録済み" if bookmarked else "ブックマーク", exact=True)
    expect(button).to_have_attribute("aria-pressed", str(bookmarked).lower())
    check = expect(button.locator(".practice-bookmark-check"))
    if bookmarked:
        check.to_be_visible()
    else:
        check.to_be_hidden()
    return button


def check_completed_bookmark_recovery(browser, page, origin):
    explanation = page.url
    bookmark = origin + page.locator("[data-practice-bookmark]").get_attribute("data-bookmark-url")
    attempts = []

    def lose_first_response(route):
        attempts.append(route.request.post_data_json["operation_id"])
        if len(attempts) == 1:
            assert route.fetch(max_redirects=0).ok
            route.abort("connectionreset")
        else:
            route.continue_()

    page.clock.install()
    page.evaluate("""(explanation) => {
        const fetchResponse = window.fetch;
        window.fetch = async (url, options) => {
            const response = await fetchResponse(url, options);
            if (new URL(url, location.href).href !== explanation || window.reviewHeadersReceived) {
                return response;
            }
            window.reviewHeadersReceived = response.ok;
            void response.body.cancel();
            const body = new ReadableStream({start(stream) {
                stream.enqueue(new TextEncoder().encode('<html>'));
                options.signal.addEventListener('abort', () => {
                    window.reviewBodyAborted = true;
                    stream.error(options.signal.reason);
                }, {once: true});
            }});
            return new Response(body, {status: response.status, headers: {'Content-Type': 'text/html'}});
        };
    }""", explanation)
    page.route(bookmark, lose_first_response)
    bookmark_button(page, False).click()
    page.wait_for_function("window.reviewHeadersReceived === true")
    page.clock.fast_forward(10_001)
    assert page.evaluate("window.reviewBodyAborted === true"), "HTML body outlived the request timeout"
    error = page.locator("#practice-bookmark-error")
    expect(error).to_contain_text("ブックマークの状態を確認できませんでした")
    expect(bookmark_button(page, False)).to_be_enabled()
    bookmark_button(page, False).click()
    bookmark_button(page, True)
    expect(error).to_be_empty()
    assert page.url == explanation and len(attempts) == 2 and attempts[0] == attempts[1]
    page.unroute(bookmark, lose_first_response)

    with browser.new_context(java_script_enabled=False, storage_state=page.context.storage_state()) as fallback:
        no_js = fallback.new_page()
        assert no_js.goto(explanation).ok
        bookmark_button(no_js, True).click()
        assert no_js.url == explanation
        bookmark_button(no_js, False)


def check_bookmark_order(page, origin, item_path, actor):
    context = page.context
    before = api_request(context, origin, item_path, actor=actor).json()["data"]
    assert not before["item"]["bookmarked"]
    endpoint = "/bookmarks/" + before["item"]["question_code"]
    delayed = {"operation_id": uuid4()}
    _, failure = signed_update(context, origin, endpoint, "PUT", delayed, actor)
    assert failure is None

    second = context.new_page()
    assert second.goto(page.url).ok
    with second.expect_request(lambda request: request.method == "PUT" and request.url.endswith(endpoint)) as recorded:
        bookmark_button(second, False).locator("svg").click()
    bookmark_button(second, True).locator("[data-bookmark-label]").click()
    bookmark_button(second, False)
    sent = recorded.value
    assert context.request.put(sent.url, data=sent.post_data_json, headers={
        name: value for name, value in sent.headers.items() if name.startswith("x-")
    }).ok
    conflict = api_request(context, origin, endpoint, "PUT", delayed, actor)
    assert conflict.status == 409, conflict.text()
    assert api_request(context, origin, item_path, actor=actor).json()["data"] == before
    assert second.reload().ok
    bookmark_button(second, False)
    second.close()


def check_bookmark_interruption(page, base_url):
    error = page.locator("#practice-bookmark-error")
    form = page.locator("[data-practice-bookmark]")
    bookmark_url = base_url + form.get_attribute("data-bookmark-url")
    context_url = base_url + form.get_attribute("data-context-url")
    item_url = base_url + form.get_attribute("data-item-url")

    def blocked(route):
        route.abort("connectionreset")

    def stored():
        response = page.request.get(item_url, headers={"X-Actor-Context": form.locator("[name=actor]").input_value()})
        assert response.ok, response.text()
        return response.json()["data"]["item"]["bookmarked"]

    def record(route):
        request = route.request
        sent.append((request.method, request.post_data_json, {
            name: value for name, value in request.headers.items() if name.startswith("x-")
        }))

    page.route(context_url, blocked)
    bookmark_button(page, True).click()
    expect(error).to_contain_text("もう一度お試しください")
    bookmark_button(page, True)
    page.unroute(context_url, blocked)

    sent = []

    def miss_first_write(route):
        record(route)
        assert stored() is True
        if len(sent) == 1:
            blocked(route)
        else:
            route.continue_()

    page.route(bookmark_url, miss_first_write)
    bookmark_button(page, True).click()
    bookmark_button(page, False)
    expect(error).to_be_empty()
    assert len(sent) == 2 and sent[0] == sent[1] and stored() is False
    page.unroute(bookmark_url, miss_first_write)

    sent.clear()

    def lose_committed_response(route):
        record(route)
        if len(sent) == 1:
            assert route.fetch().ok and stored() is True
            blocked(route)
        else:
            route.continue_()

    page.route(bookmark_url, lose_committed_response)
    page.route(item_url, blocked)
    bookmark_button(page, False).click()
    expect(error).to_contain_text("再確認してください")
    bookmark_button(page, False)
    page.unroute(item_url, blocked)
    with page.expect_request(lambda request: request.url == item_url and request.method == "GET"):
        bookmark_button(page, False).click()
    bookmark_button(page, True)
    expect(error).to_be_empty()
    assert len(sent) == 2 and sent[0] == sent[1] and stored() is True
    page.unroute(bookmark_url, lose_committed_response)

    sent.clear()
    delayed = []
    page.clock.install()

    def delay_until_after_read(route):
        record(route)
        if len(sent) == 1:
            delayed.append(route)
        elif len(sent) == 2:
            blocked(route)
        else:
            route.continue_()

    page.route(bookmark_url, delay_until_after_read)
    with page.expect_request(bookmark_url):
        bookmark_button(page, True).click()
    with page.expect_response(item_url) as early_read:
        page.clock.fast_forward(10001)
    assert early_read.value.json()["data"]["item"]["bookmarked"] is True
    expect(error).to_contain_text("同じ操作を再試行してください")
    bookmark_button(page, True)
    [original] = delayed
    original.abort("timedout")
    method, payload, headers = sent[0]
    assert page.request.fetch(bookmark_url, method=method, data=payload, headers=headers).ok
    assert stored() is False
    expect(error).to_contain_text("同じ操作を再試行してください")
    bookmark_button(page, True).click()
    bookmark_button(page, False)
    expect(error).to_be_empty()
    assert len(sent) == 3 and sent[0] == sent[1] == sent[2] and stored() is False
    page.unroute(bookmark_url, delay_until_after_read)
    print("CNT-112-I03-REV01 F01 PASS: write not delivered, response lost after commit, commit after state read")


def check_catalog_home(browser, origin, screenshots):
    context = browser.new_context(java_script_enabled=False, has_touch=True)
    page = context.new_page()
    assert page.goto(origin + "/?ignored=fixture").ok
    expect(page.locator('link[rel="canonical"]')).to_have_attribute("href", origin + "/")
    expect(page.locator('meta[property="og:url"]')).to_have_attribute("content", origin + "/")

    intro = page.locator(".catalog-intro")
    heading = intro.get_by_role("heading", level=1, name="資格試験の無料問題集で、合格を目指そう。", exact=True)
    character = page.locator(".catalog-character")
    expect(intro.locator("p")).to_have_text([
        "スキマ時間を、合格への一歩に。",
        "問題演習・解説・復習・実力テスト。会員登録なしでも無料で学習できます。",
    ])
    assert intro.locator(":scope > *").evaluate_all("els => els.map(el => el.tagName)") == ["H1", "P", "P", "FORM"]
    for width, scale, single_line in ((1280, 100, True), (1407, 100, True), (390, 100, False), (320, 200, False)):
        page.set_viewport_size({"width": width, "height": 900 if width >= 768 else 844})
        page.locator("html").evaluate("(el, scale) => el.style.fontSize = `${scale}%`", scale)
        page.evaluate("() => document.fonts.ready")
        assert page.evaluate("document.documentElement.scrollWidth === innerWidth"), (width, scale)
        assert heading.evaluate("el => getComputedStyle(el).whiteSpace") == "normal"
        text_rects = heading.evaluate("""el => {
            const range = document.createRange();
            range.selectNodeContents(el);
            return Array.from(range.getClientRects(), rect => rect.toJSON());
        }""")
        assert (len({rect["top"] for rect in text_rects}) == 1) == single_line, (width, scale, text_rects)
        image = character.bounding_box()
        assert image and image["width"] > 0 and image["height"] > 0
        for rect in text_rects + intro.locator("p, form").evaluate_all(
            "els => els.map(el => el.getBoundingClientRect().toJSON())"
        ):
            assert (rect["right"] <= image["x"] or rect["bottom"] <= image["y"]
                    or rect["top"] >= image["y"] + image["height"]), (width, scale, rect, image)
        if width in (1280, 390) and not os.environ.get("DEV021_GUEST_RELEASE"):
            assert character.evaluate("el => el.complete && el.naturalWidth > 0")
            page.screenshot(path=screenshots / f"catalog-home-{width}.png", animations="disabled")
        search = intro.get_by_role("search")
        search.get_by_role("searchbox").fill("サンプル検定")
        submit = search.get_by_role("button", name="検索")
        if scale == 200:
            submit.press("Enter")
        else:
            submit.click()
        expect(page.get_by_role("heading", level=1, name="資格検索結果")).to_be_visible()
        expect(page.locator('meta[name="robots"]')).to_have_attribute("content", "noindex,follow")
        expect(page.locator('link[rel="canonical"]')).to_have_attribute("href", origin + "/certifications/search")
        expect(page.locator('a[href="/certifications/sample-ai"]').first).to_be_visible()
        assert page.goto(origin + "/").ok
    context.close()
    print("IMP-UI-010 PASS: home hero at 1280/1407/390px and 320px at 200%, character, search and canonical URLs")


def check_catalog_search(browser, origin):
    url = origin + "/certifications/search?category=sample-it"
    context = browser.new_context(viewport={"width": 390, "height": 680}, has_touch=True)
    page = context.new_page()
    assert page.goto(url).ok
    trigger = page.get_by_role("button", name=re.compile("^検索条件"))
    dialog = page.get_by_role("dialog", name="検索条件")
    panel = page.locator("[data-search-panel]")
    close = dialog.get_by_role("button", name="閉じる")
    expect(trigger).to_be_visible()
    expect(panel).to_be_hidden()
    trigger.focus()
    page.keyboard.press("Enter")
    expect(close).to_be_focused()
    assert page.locator(".catalog-search-drawer").evaluate("el => getComputedStyle(el).transitionDuration") == "0.44s"
    page.wait_for_function("""() => {
        const { x } = document.querySelector('dialog[open]').getBoundingClientRect();
        return x > 100 && x < innerWidth - 10;
    }""")
    expect(dialog).to_have_css("transform", "matrix(1, 0, 0, 1, 0, 0)")
    page.keyboard.press("Shift+Tab")
    expect(dialog.get_by_role("link", name="クリア")).to_be_focused()
    page.keyboard.press("Tab")
    expect(close).to_be_focused()
    assert "dialog \"検索条件\"" in dialog.aria_snapshot()
    page.keyboard.press("Escape")
    expect(dialog).to_be_visible()
    page.wait_for_function("""() => {
        const drawer = document.querySelector('dialog[open]');
        return drawer && drawer.getBoundingClientRect().x > 100;
    }""")
    expect(dialog).to_be_hidden()
    expect(trigger).to_be_focused()

    for width in (320, 390, 767, 768, 769, 1024, 1280):
        page.set_viewport_size({"width": width, "height": 650})
        for zoom in (100, 200):
            page.locator("html").evaluate("(el, zoom) => { el.style.fontSize = zoom + '%' }", zoom)
            if width < 768:
                expect(trigger).to_be_visible()
                trigger.tap()
                expect(dialog).to_be_visible()
                expect(page.locator("html")).to_have_css("overflow", "hidden")
            else:
                expect(trigger).to_be_hidden()
                expect(panel).to_be_visible()
                assert panel.bounding_box()["x"] < page.get_by_role("heading", name="該当する資格").bounding_box()["x"]
            assert page.evaluate("document.documentElement.scrollWidth === innerWidth"), (width, zoom)
            expect(panel.locator("summary").first).to_be_visible()
            if width < 768:
                expect(dialog).to_have_css("transform", "matrix(1, 0, 0, 1, 0, 0)")
                assert dialog.evaluate("el => el.scrollWidth === el.clientWidth"), (width, zoom)
                page.touchscreen.tap(3, 220)
                expect(dialog).to_be_hidden()

    page.set_viewport_size({"width": 390, "height": 460})
    page.locator("html").evaluate("el => { el.style.fontSize = '' }")
    trigger.focus()
    for _ in range(3):
        page.keyboard.press("Enter")
        page.keyboard.press("Escape")
        expect(trigger).to_be_focused()
    trigger.tap()
    expect(dialog).to_have_css("transform", "matrix(1, 0, 0, 1, 0, 0)")
    for summary in panel.locator("summary").all():
        summary.tap()
    expect(panel.get_by_role("group", name="分野（複数選択可）")).to_be_visible()
    category = panel.locator('input[name="category[]"][value="sample-it"]')
    expect(category).to_be_checked()
    assert panel.locator(".category-icon").count() >= 2
    expect(panel.locator('input[name="qualification[]"][value="UNKNOWN"]')).not_to_be_checked()
    panel.locator('input[name="qualification[]"][value="UNKNOWN"]').check()
    panel.locator('input[name="difficulty[]"][value="UNKNOWN"]').check()
    assert dialog.evaluate("el => el.scrollHeight > el.clientHeight && el.scrollTop > 0")
    expect(panel.locator("summary").nth(2)).to_contain_text("1件選択中")
    page.set_viewport_size({"width": 768, "height": 700})
    expect(dialog).to_be_hidden()
    expect(panel).to_be_visible()
    expect(category).to_be_checked()
    page.set_viewport_size({"width": 390, "height": 680})
    expect(trigger).to_be_visible()
    trigger.tap()
    dialog.get_by_role("button", name="検索", exact=True).tap()
    expect(dialog).to_be_hidden()
    expect(trigger).to_contain_text("3件適用中")
    assert "qualification%5B%5D=UNKNOWN" in page.url and "difficulty%5B%5D=UNKNOWN" in page.url
    trigger.tap()
    dialog.get_by_role("link", name="クリア").tap()
    expect(trigger).to_have_text("検索条件")
    assert page.url == origin + "/certifications/search"

    page.emulate_media(reduced_motion="reduce")
    trigger.tap()
    expect(dialog).to_have_css("transition-duration", "0s")
    close.tap()
    expect(dialog).to_be_hidden()
    context.close()

    context = browser.new_context(java_script_enabled=False, viewport={"width": 390, "height": 680})
    page = context.new_page()
    assert page.goto(url).ok
    panel = page.get_by_role("complementary", name="検索条件")
    panel.locator("summary").nth(1).click()
    panel.get_by_role("checkbox", name="未確認").check()
    panel.get_by_role("button", name="検索", exact=True).click()
    assert "category%5B%5D=sample-it" in page.url and "qualification%5B%5D=UNKNOWN" in page.url
    panel.get_by_role("link", name="クリア").click()
    assert page.url == origin + "/certifications/search"
    context.close()
    print("IMP-UI-002〜005 PASS: 7幅・文字拡大、モーダル、キーボード・タップ、フォーム・JS無効")


def check_catalog_exercise(browser, origin, screenshots, container):
    context = browser.new_context(viewport={"width": 390, "height": 844}, has_touch=True)
    page = context.new_page()
    path = origin + "/certifications/sample-ai"
    assert page.goto(path).ok
    section = page.get_by_role("region", name="無料問題演習")
    quick = section.get_by_role("button", name="クイック演習（全分野から5問）")
    actions = section.locator(".catalog-exercise-actions > a")
    expect(actions).to_have_text(["通常演習", "実力テスト", "復習"])
    expect(section.get_by_text("ログインなしでも利用できます。", exact=True)).to_have_count(0)
    expect(section.locator('a[href="#catalog-learning"]')).to_have_count(0)
    for title in ("学習状況", "出題分野"):
        expect(page.get_by_role("heading", name=title, exact=True)).to_be_visible()

    for width in (320, 390, 768, 1280):
        page.set_viewport_size({"width": width, "height": 900 if width == 1280 else 844})
        for scale in (100, 200):
            page.locator("html").evaluate("(el, size) => el.style.fontSize = size", f"{scale}%")
            assert page.evaluate("document.documentElement.scrollWidth === innerWidth"), (width, scale)
            buttons = [quick, *actions.all()]
            top, *lower = section.locator(".catalog-exercise-button").evaluate_all(
                "buttons => buttons.map(button => button.getBoundingClientRect().toJSON())"
            )
            assert top["bottom"] < lower[0]["top"], (width, scale, top, lower)
            assert abs(top["x"] - lower[0]["x"]) < 1
            assert abs(top["x"] + top["width"] - lower[-1]["x"] - lower[-1]["width"]) < 1
            assert all(abs(box["height"] - top["height"]) < 1 for box in lower)
            assert all(box["y"] == lower[0]["y"] and abs(box["width"] - lower[0]["width"]) < 1 for box in lower)
            assert all(left["x"] + left["width"] < right["x"] for left, right in zip(lower, lower[1:]))
            assert top["height"] >= 52 * scale / 100
            if scale == 100:
                assert top["height"] == 52
            for button in buttons:
                expect(button.locator("svg[aria-hidden=true] path")).to_have_count(1)
                assert button.evaluate("""el => {
                    const bounds = el.getBoundingClientRect();
                    const range = document.createRange();
                    range.selectNodeContents(el.querySelector('span'));
                    const icon = el.querySelector('svg').getBoundingClientRect();
                    return [...range.getClientRects()].every(rect =>
                        rect.left >= bounds.left && rect.right <= bounds.right &&
                        rect.top >= bounds.top - 1 && rect.bottom <= bounds.bottom + 1 &&
                        (icon.right <= rect.left || icon.bottom <= rect.top + 1));
                }"""), (width, scale, button.inner_text())
            expect(quick).to_have_css("background-color", "rgb(0, 104, 188)")
            for button in buttons[1:]:
                expect(button).to_have_css("background-color", "rgb(255, 255, 255)")
                expect(button).to_have_css("border-top-color", "rgb(115, 129, 154)")
                expect(button).to_have_css("border-top-width", "1px")
            if scale == 100 and width in (390, 1280):
                section.scroll_into_view_if_needed()
                section.evaluate("el => el.scrollIntoView({block: 'center', behavior: 'instant'})")
                page.screenshot(path=screenshots / f"catalog-exercise-{width}.png")

    page.set_viewport_size({"width": 390, "height": 844})
    page.locator("html").evaluate("el => el.style.removeProperty('font-size')")
    quick.focus()
    for action in actions.all():
        page.keyboard.press("Tab")
        expect(action).to_be_focused()
        expect(action).to_have_css("outline-style", "solid")
    page.keyboard.press("Shift+Tab")
    page.keyboard.press("Enter")
    expect(page).to_have_url(origin + "/mock-test/setup?certification_code=sample-ai&exam_version_code=2026")
    expect(page.get_by_role("heading", name="実力テスト設定")).to_be_visible()
    assert page.goto(path).ok
    section.get_by_role("link", name="復習", exact=True).tap(position={"x": 5, "y": 5})
    expect(page).to_have_url(origin + "/review?certification_code=sample-ai")
    expect(page.get_by_role("heading", name="復習メニュー")).to_be_visible()

    assert page.goto(path + "/2025").ok
    expect(quick).to_have_count(0)
    expect(actions).to_have_text(["復習"])
    expect(actions.first).to_have_attribute("href", "/review?certification_code=sample-ai&exam_version_code=2025")
    expect(section.get_by_role("link", name="資格詳細へ")).to_have_attribute("href", "/certifications/sample-ai")

    def set_test_enabled(value):
        sql(container, f"""UPDATE exam_versions e JOIN certifications c ON c.default_exam_version_id=e.id
            SET e.test_enabled={value} WHERE c.code='sample-ai'""")

    set_test_enabled(0)
    try:
        assert page.goto(path).ok
        expect(quick).to_be_visible()
        expect(actions).to_have_text(["通常演習", "復習"])
        assert abs(actions.first.bounding_box()["width"] - actions.last.bounding_box()["width"]) < 1
        expect(section.get_by_text("この試験版では実力テストを提供していません。", exact=True)).to_be_visible()
    finally:
        set_test_enabled(1)

    assert page.goto(origin + "/certifications/sample-empty").ok
    expect(quick).to_have_count(0)
    expect(actions).to_have_text(["復習"])
    expect(section.get_by_text("収録問題は準備中です。演習は開始できません。", exact=True)).to_be_visible()
    sql(container, "UPDATE certifications SET default_exam_version_id=NULL WHERE code='sample-empty'")
    try:
        assert page.reload().ok
        expect(section.get_by_text("演習は準備中です。", exact=True)).to_be_visible()
        expect(section.get_by_role("button")).to_have_count(0)
        expect(section.get_by_role("link")).to_have_count(0)
    finally:
        sql(container, """UPDATE certifications c JOIN exam_versions e ON e.certification_id=c.id AND e.code='2026'
            SET c.default_exam_version_id=e.id WHERE c.code='sample-empty'""")
    context.close()
    print("IMP-UI-006 PASS: 4 widths × 2 text sizes, keyboard/focus/touch, alternate catalog actions")


def run(origin, screenshots, executable, container):
    screenshots.mkdir(parents=True, exist_ok=True)
    with sync_playwright() as playwright, tempfile.TemporaryDirectory(prefix="dev008-browser-") as profile:
        chromium = playwright.chromium
        viewport = {"width": 390, "height": 844}
        launch = {"executable_path": executable, "args": ["--no-sandbox"]}
        search_browser = chromium.launch(**launch)
        check_catalog_home(search_browser, origin, screenshots)
        check_catalog_search(search_browser, origin)
        check_catalog_exercise(search_browser, origin, screenshots, container)
        search_browser.close()
        persistent = chromium.launch_persistent_context(profile, viewport={"width": 320, "height": 844}, **launch)
        page = persistent.pages[0]
        page.set_default_timeout(7000)
        storage = Path(__file__).resolve().parents[3] / "tmp" / "sessions" / "guest-practice"
        previous_files = set(storage.glob("sess_*"))
        page.goto(origin + "/")
        expect(page.get_by_role("heading", name="最近利用した資格")).to_have_count(0)
        expect(page.get_by_role("heading", name="演習を続ける")).to_have_count(0)
        assert not any(cookie["name"] == "cw_guest" for cookie in persistent.cookies())
        check_reflow(page)
        page.locator("input[name=q]").fill("サンプル検定")
        page.get_by_role("button", name="検索").click()
        page.locator('a[href="/certifications/sample-ai"]').first.click()
        check_reflow(page)
        official = page.get_by_role("link", name="公式サイト", exact=True)
        check_external_popup(page, official, "https://example.invalid/")
        check_external_popup(page, official, "https://example.invalid/", keyboard=True)
        capture_external_links(page, screenshots, "certification")
        internal = page.get_by_role("link", name="通常演習", exact=True)
        assert internal.get_attribute("target") is None
        assert internal.evaluate("el => getComputedStyle(el, '::after').maskImage") == "none"
        internal.click()
        assert len(persistent.pages) == 1
        expect(page.get_by_role("heading", name="演習設定", exact=True)).to_be_visible()
        expect(page.locator('select[name="question_count"]')).to_have_value("10")
        page.locator('select[name="question_count"]').select_option("5")
        page.locator('select[name="order"]').select_option("REGISTERED")
        page.locator('input[name="domain_codes[]"][value="basics"]').check()
        page.locator('input[name="shuffle_choices"][type=checkbox]').uncheck()
        check_reflow(page)
        page.screenshot(path=screenshots / "01-setup.png", full_page=True)
        page.get_by_role("button", name="演習を開始").click()
        expect(page.get_by_role("heading", name="問題演習")).to_be_visible()
        practice_url = page.url
        path = "/learning-sessions/" + practice_url.rsplit("/", 1)[-1]
        actor = page.locator("#question-answer input[name=actor]").input_value()
        before = api_request(persistent, origin, path + "/items/1", actor=actor)
        assert before.ok, before.text()
        assert before.json()["data"]["explanation"] is None
        assert page.request.get(practice_url + "/explanation/1").status == 404
        assert page.request.get(origin + "/learning").status in (404, 405)
        assert not page.locator(".ui-bottom-nav, iframe, [data-ad-slot]").count()
        check_reflow(page)
        page.screenshot(path=screenshots / "02-question.png", full_page=True)
        check_navigation(page, None, None)
        capture_navigation(page, screenshots, "question")
        check_bookmark_order(page, origin, path + "/items/1", actor)
        expect(page.get_by_role("button", name="回答する")).to_have_class("btn btn-primary")
        narrow_boxes = {}
        for width in (320, 365, 390):
            page.set_viewport_size({"width": width, "height": 844})
            narrow_boxes[width] = bookmark_button(page, False).bounding_box()
            assert min(narrow_boxes[width]["height"], narrow_boxes[width]["width"]) >= 44
            check_reflow(page)
        page.set_viewport_size({"width": 1280, "height": 900})
        button = bookmark_button(page, False)
        desktop_box = button.bounding_box()
        heading = page.locator(".practice-question-heading").bounding_box()
        assert abs(desktop_box["x"] + desktop_box["width"] - heading["x"] - heading["width"]) < 1
        assert page.locator("form[action*='/learning-bookmarks/']").count() == 1
        assert not page.locator(".practice-tools form[action*='/learning-bookmarks/']").count()
        button.hover()
        tooltip = page.get_by_role("tooltip")
        expect(tooltip).to_have_text("ブックマークに登録する")
        button.focus()
        page.keyboard.press("Shift+Tab")
        page.keyboard.press("Tab")
        expect(button).to_be_focused()
        expect(button).to_have_css("outline-style", "solid")
        expect(tooltip).to_be_visible()
        page.keyboard.press("Escape")
        expect(tooltip).to_be_hidden()
        answer = page.locator("#question-answer .ui-choices").first
        assert "question-choice-result" not in page.content()
        order = choice_order(answer.locator("input"))
        answer.locator("input").first.check()
        selected = [order[0][0]]
        page.locator('input[name=confidence][value=HIGH]').check()
        page.evaluate("window.scrollTo(0, 0)")
        page.mouse.move(0, 0)
        expect(button).to_have_css("background-color", "rgba(0, 0, 0, 0)")
        expect(button).to_have_css("border-width", "0px")
        assert button.evaluate("el => getComputedStyle(el, '::before').content") == "none"
        page.screenshot(path=screenshots / "desktop-unregistered.png")
        page.set_viewport_size({"width": 1280, "height": 500})
        form = page.locator("[data-practice-bookmark]")
        writes = []

        def check_pending(route):
            expect(page.locator(".practice-bookmark-button")).to_have_attribute("aria-disabled", "true")
            bookmark_button(page, False)
            form.evaluate("form => form.requestSubmit()")
            assert route.request.method == "PUT"
            assert set(route.request.post_data_json) == {"operation_id"}
            writes.append(route.request)
            route.continue_()

        mutation = origin + form.get_attribute("data-bookmark-url")
        page.route(mutation, check_pending)
        page.evaluate("window.scrollTo(0, 150)")
        scroll = page.evaluate("window.scrollY")
        assert scroll > 0
        form.evaluate("form => form.requestSubmit()")
        bookmark_button(page, True)
        assert len(writes) == 1 and page.url == practice_url and page.evaluate("window.scrollY") == scroll
        page.unroute(mutation, check_pending)
        expect(answer.locator("input").first).to_be_checked()
        expect(page.locator('input[name=confidence][value=HIGH]')).to_be_checked()
        assert api_request(persistent, origin, path + "/items/1", actor=actor).json()["data"]["item"] == (
            before.json()["data"]["item"] | {"bookmarked": True})
        page.set_viewport_size({"width": 1280, "height": 900})
        page.evaluate("window.scrollTo(0, 0)")
        assert bookmark_button(page, True).bounding_box() == desktop_box
        registered = bookmark_button(page, True)
        expect(registered).to_have_css("background-color", "rgba(0, 0, 0, 0)")
        expect(registered).to_have_css("border-width", "0px")
        capture_navigation(page, screenshots, "question-registered")
        page.screenshot(path=screenshots / "desktop-registered.png")
        # Drop the first response after the server has saved this exact form.
        answer_action = page.locator("#question-answer").evaluate("form => form.action")

        def lose_response(route):
            response = route.fetch(max_redirects=0)
            assert response.status in (302, 303), response.status
            route.abort("connectionreset")

        page.route(answer_action, lose_response)
        try:
            failed = page.locator("#question-answer").evaluate("""async form => {
                try {
                    await fetch(form.action, {method: 'POST', body: new FormData(form)});
                    return false;
                } catch (error) { return error.name === 'TypeError'; }
            }""")
            assert failed
        finally:
            page.unroute(answer_action, lose_response)
        committed = api_request(persistent, origin, path, actor=actor).json()["data"]
        assert committed["answered_count"] == 1
        page.get_by_role("button", name="回答する").click()
        expect(page.get_by_role("heading", name="正解・解説")).to_be_visible()
        api_item = api_request(persistent, origin, path + "/items/1", actor=actor).json()["data"]
        assert api_request(persistent, origin, path, actor=actor).json()["data"] == committed
        assert api_item["item"]["confidence"] == "HIGH"
        assert api_item["explanation"]["is_correct"] is True
        check_answer_choices(page, order, selected, selected)
        explanation_url = page.url
        assert bookmark_button(page, True).bounding_box() == desktop_box
        for width, box in narrow_boxes.items():
            page.set_viewport_size({"width": width, "height": 844})
            page.evaluate("window.scrollTo(0, 0)")
            assert bookmark_button(page, True).bounding_box() == box
            check_reflow(page)
        mobile_box = narrow_boxes[390]
        page.screenshot(path=screenshots / "mobile-registered.png")
        check_bookmark_interruption(page, origin)
        assert page.url == explanation_url and bookmark_button(page, False).bounding_box() == mobile_box
        page.mouse.move(0, 0)
        page.screenshot(path=screenshots / "mobile-unregistered.png")
        bookmark_button(page, False).click()
        bookmark_button(page, True)
        page.reload()
        bookmark_button(page, True)
        assert api_request(persistent, origin, path, actor=actor).json()["data"] == committed
        check_answer_choices(page, order, selected, selected)
        check_reflow(page)
        page.screenshot(path=screenshots / "03-explanation.png", full_page=True)
        check_navigation(page, None, 2)
        capture_navigation(page, screenshots, "explanation")
        page.get_by_role("button", name="中断", exact=True).click()
        expect(page.get_by_role("heading", name="演習を続ける")).to_be_visible()
        persistent.close()

        persistent = chromium.launch_persistent_context(profile, viewport={"width": 320, "height": 844}, **launch)
        page = persistent.pages[0]
        page.set_default_timeout(7000)
        page.goto(origin + "/")
        recent = page.get_by_role("heading", name="最近利用した資格").locator("..")
        expect(recent.get_by_role("link")).to_have_attribute("href", "/certifications/sample-ai")
        expect(page.get_by_role("button", name="検索")).to_be_visible()
        page.get_by_role("button", name="再開", exact=True).click()
        assert page.url == explanation_url
        check_answer_choices(page, order, selected, selected)
        question_navigation(page, "top").get_by_role("button", name="次の問題").click()
        check_navigation(page, 1, None)
        capture_navigation(page, screenshots, "second-question")
        assert page.request.get(practice_url + "/explanation/2").status == 404
        assert api_request(persistent, origin, path + "/items/3", actor=actor).status == 404
        second_item = api_request(persistent, origin, path + "/items/2", actor=actor).json()["data"]
        assert second_item["explanation"] is None
        skip = {"operation_id": uuid4(), "position": 3, "revision": second_item["item"]["revision"]}
        headers, failure = signed_update(persistent, origin, path + "/navigate", "POST", skip, actor)
        assert failure is None, failure.text() if failure else ""
        assert page.request.post(origin + "/learning/" + practice_url.rsplit("/", 1)[-1] + "/navigate",
                                 form=skip | {"actor": actor, "_csrfToken": headers["X-CSRF-Token"],
                                              "operation_context": headers["X-Operation-Context"]},
                                 max_redirects=0).status == 409

        answer_form = page.locator("#question-answer")
        second_choice = answer_form.locator(".ui-choices input").first
        second_choice.check()
        confidence = answer_form.locator('input[name=confidence][value="LOW"]')
        confidence.check()
        page.once("dialog", lambda dialog: dialog.dismiss())
        question_navigation(page, "top").get_by_role("button", name="前の問題").click()
        assert page.url == practice_url
        expect(second_choice).to_be_checked()
        expect(confidence).to_be_checked()

        previous = question_navigation(page, "bottom").locator("form")
        retry_url = origin + previous.get_attribute("action")
        retry = previous.evaluate("form => Object.fromEntries(new FormData(form))")
        stale = question_navigation(page, "top").locator("form").evaluate(
            "form => Object.fromEntries(new FormData(form))")
        page.once("dialog", lambda dialog: dialog.accept())
        previous.get_by_role("button").click()
        assert page.url == explanation_url
        expect(answer_form).to_have_count(0)
        check_answer_choices(page, order, selected, selected)
        reviewed = api_request(persistent, origin, path + "/items/1", actor=actor).json()["data"]
        assert reviewed["explanation"] == api_item["explanation"]
        assert reviewed["item"] == api_item["item"] | {"revision": reviewed["item"]["revision"]}
        same_navigation = page.request.post(retry_url, form=retry, max_redirects=0)
        assert same_navigation.status == 303 and same_navigation.headers["location"] == unquote(
            explanation_url.removeprefix(origin))
        assert page.request.post(retry_url, form=stale, max_redirects=0).status == 409
        assert api_request(persistent, origin, path + "/items/1", actor=actor).json()["data"] == reviewed
        question_navigation(page, "bottom").get_by_role("button", name="次の問題").click()
        expect(answer_form.locator("input:checked")).to_have_count(0)
        later = api_request(persistent, origin, path + "/items/2", actor=actor).json()["data"]
        assert later["item"] == second_item["item"] | {"revision": later["item"]["revision"]}

        for position in range(2, 6):
            answer = page.locator("#question-answer .ui-choices").first
            inputs = answer.locator("input")
            inputs.first.check()
            if inputs.first.get_attribute("type") == "checkbox":
                inputs.nth(1).check()
            order = choice_order(inputs)
            selected = inputs.evaluate_all("inputs => inputs.filter(input => input.checked).map(input => input.value)")
            page.get_by_role("button", name="回答する").click()
            expect(page.get_by_role("heading", name="正解・解説")).to_be_visible()
            check_answer_choices(page, order, selected, selected)
            if position == 2:
                question_navigation(page, "top").get_by_role("button", name="前の問題").click()
                assert page.url == explanation_url
                capture_navigation(page, screenshots, "returned")
                question_navigation(page, "bottom").get_by_role("button", name="次の問題").click()
                assert page.url == practice_url + "/explanation/2"
                check_answer_choices(page, order, selected, selected)
            next_item = question_navigation(page, "top").get_by_role("button", name="次の問題")
            if position < 5:
                next_item.click()
        check_navigation(page, "4", "result")
        capture_navigation(page, screenshots, "final")
        final_explanation = page.url
        [active_guest_file] = set(storage.glob("sess_*")) - previous_files
        saved_completion = active_guest_file.read_bytes()
        state = api_request(persistent, origin, path, actor=actor).json()["data"]
        question_navigation(page, "top").get_by_role("link", name="前の問題").click()
        assert page.url.endswith("/explanation/4")
        check_navigation(page, "3", "5")
        assert api_request(persistent, origin, path + "/items/4", actor=actor).status == 404
        question_navigation(page, "bottom").get_by_role("link", name="次の問題").click()
        assert page.url == final_explanation
        assert page.request.get(explanation_url).ok
        assert api_request(persistent, origin, path, actor=actor).json()["data"] == state
        assert active_guest_file.read_bytes() == saved_completion
        assert page.goto(practice_url + "/explanation/4").ok
        with chromium.launch(**launch) as fallback_browser:
            check_completed_bookmark_recovery(fallback_browser, page, origin)
        assert page.goto(final_explanation).ok
        question_navigation(page, "bottom").get_by_role("link", name="演習結果を見る").click()
        expect(page.get_by_role("heading", name="演習結果")).to_be_visible()
        result = api_request(persistent, origin, path + "/result", actor=actor).json()["data"]
        assert (result["correct_count"], result["answered_count"], result["accuracy"]) == (5, 5, 100)
        check_reflow(page)
        page.screenshot(path=screenshots / "04-result.png", full_page=True)
        print("CNT-112-I02 PASS: guest navigation, discard and cancel, signed skip rejection, replay and read-only review")
        [guest_file] = set(storage.glob("sess_*")) - previous_files
        saved = json.loads(subprocess.check_output(
            ["php", str(Path(__file__).with_name("guest-state.php")), str(guest_file)], text=True))
        answers = saved["sessions"][practice_url.rsplit("/", 1)[-1]]["answers"]
        assert [answers[str(i)]["guest_order"] for i in range(1, 6)] == list(range(1, 6))
        assert all(datetime.fromisoformat(row["answered_at"]).utcoffset() == timedelta(0) for row in answers.values())
        before_bookmark_redirect = guest_file.read_bytes()
        page.goto(origin + "/review/bookmarks?certification_code=sample-ai&exam_version_code=2026")
        check_reflow(page)
        expect(page.locator("[data-mypage-bookmarks]")).to_contain_text("登録総数 1件")
        assert guest_file.read_bytes() == before_bookmark_redirect
        page.goto(origin + "/review?certification_code=sample-ai&exam_version_code=2026")
        page.get_by_role("link", name="復習する（ブックマーク）").click()
        page.get_by_role("button", name="演習を開始").click()
        page.get_by_role("button", name="1問で開始").click()
        review_id = page.url.rsplit("/", 1)[-1]
        review_item = api_request(persistent, origin, f"/learning-sessions/{review_id}/items/1", actor=actor)
        assert review_item.json()["data"]["item"]["question_code"] == api_item["item"]["question_code"]
        bookmark_button(page, True).click()
        bookmark_button(page, False).click()
        bookmark_button(page, True)
        page.goto(origin + "/mypage")
        check_reflow(page)
        expect(page.get_by_role("link", name="演習結果へ")).to_have_attribute(
            "href", practice_url.removeprefix(origin) + "/result")
        expect(page.get_by_role("link", name="続きから")).to_have_attribute("href", "/practice/" + review_id)
        persistent.close()
        print("GAP-016 PASS: recent certification, lost response and replay, UTC/JST, review and My Page")
        print("A/B PASS: 通常演習・採点・ブックマーク・ブラウザ再起動後の解説復元")
        print("CNT-112-I03 PASS: PC・モバイル、選択・スクロール維持、再確認、ゲストの複数タブと復習")

        browser = chromium.launch(**launch)
        ctx = browser.new_context(viewport=viewport)
        page = ctx.new_page()
        page.goto(origin + "/")
        expect(page.get_by_role("heading", name="最近利用した資格")).to_have_count(0)
        expect(page.get_by_role("heading", name="演習を続ける")).to_have_count(0)
        page.goto(origin + "/certifications/sample-ai")
        previous_files = set(storage.glob("sess_*"))
        page.get_by_role("button", name="クイック演習（全分野から5問）").click()
        [guest_file] = set(storage.glob("sess_*")) - previous_files
        for _ in range(5):
            choices = page.locator("#question-answer .ui-choices").first.locator("input")
            choices.first.check()
            if choices.first.get_attribute("type") == "checkbox":
                choices.nth(1).check()
            page.get_by_role("button", name="回答する").click()
            next_item = question_navigation(page, "top").get_by_role("button", name="次の問題")
            if next_item.count() and next_item.is_enabled():
                next_item.click()
        question_navigation(page, "bottom").get_by_role("link", name="演習結果を見る").click()
        expect(page.get_by_role("heading", name="演習結果")).to_be_visible()
        print("C PASS: クイック演習5問・結果")

        page.goto(origin + "/questions/practice-example-1")
        assert page.request.get(page.url).headers["x-robots-tag"] == "noindex"
        assert not page.get_by_text("正しい選択肢です。", exact=True).count()
        page.get_by_role("button", name="この問題を解く").click()
        check_navigation(page, None, None)
        practice_url = page.url
        path = "/learning-sessions/" + practice_url.rsplit("/", 1)[-1]
        actor = page.locator("#question-answer input[name=actor]").input_value()

        # Two actual Chromium tabs issue overlapping network requests with the same revision.
        second = ctx.new_page()
        second.goto(practice_url)
        item = api_request(ctx, origin, path + "/items/1", actor=actor).json()["data"]["item"]
        csrf = page.locator("#question-answer input[name=_csrfToken]").input_value()
        candidate = {"position": 1, "revision": item["revision"], "confidence": "NORMAL",
                     "selected_choice_ids": [item["choices"][0]["id"]]}
        a = candidate | {"answer_id": uuid4()}
        b = candidate | {"answer_id": uuid4()}
        send = """([url, body, actor, csrf, operation]) => fetch(url, {
          method: 'POST', headers: {
            'Content-Type': 'application/json', 'X-Actor-Context': actor, 'X-CSRF-Token': csrf,
            'X-Operation-Context': operation
          }, body: JSON.stringify(body)
        }).then(async r => [r.status, await r.json()])"""
        url = origin + "/api/v1" + path + "/answers"
        for payload in (a, b):
            _, failure = signed_update(ctx, origin, path + "/answers", "POST", payload, actor)
            assert failure is None, failure.text()
        purge = ["php", "bin/cake.php", "purge_guest_sessions"]
        with guest_file.with_name("lock_" + guest_file.name[5:7]).open("rb") as held:
            fcntl.flock(held, fcntl.LOCK_EX)
            sweep = subprocess.Popen([*purge, "--apply"])
            for tab, payload in ((page, a), (second, b)):
                tab.evaluate("() => { window.sendAnswer = " + send + "; }")
                tab.evaluate("""(args) => {
                    window.finished = false;
                    window.pending = window.sendAnswer(args).finally(() => { window.finished = true; });
                }""", [url, payload, actor, csrf, _contexts[payload["answer_id"]]["operation_context"]])
            assert not page.evaluate("window.finished") and not second.evaluate("window.finished")
            assert sweep.poll() is None
        # Releasing the file lock lets maintenance and both writes inspect the latest revision.
        assert sweep.wait(timeout=10) == 0
        first_result = page.evaluate("() => window.pending")
        second_result = second.evaluate("() => window.pending")
        assert sorted([first_result[0], second_result[0]]) == [200, 409], (first_result, second_result)
        winning = a if first_result[0] == 200 else b
        repeat = api_request(ctx, origin, path + "/answers", "POST", winning, actor)
        assert repeat.ok and repeat.json()["data"]["session"]["answered_count"] == 1, repeat.text()
        conflicting = winning | {"selected_choice_ids": [item["choices"][1]["id"]]}
        assert api_request(ctx, origin, path + "/answers", "POST", conflicting, actor).status == 409
        print("D PASS: Chromiumの2タブによる同時送信・同一ID再送・異内容拒否")
        page.goto(practice_url + "/explanation/1")
        expect(page.get_by_role("heading", name="正解・解説")).to_be_visible()
        check_navigation(page, None, "result")
        question_navigation(page, "bottom").get_by_role("link", name="演習結果を見る").click()
        finished_url = page.url
        finished_path = path
        page.get_by_role("link", name="資格詳細に戻る").click()
        assert page.url.endswith("/certifications/sample-ai")
        page.goto(origin + "/questions/practice-example-3")
        page.screenshot(path=screenshots / "05-individual.png", full_page=True)
        print("F PASS: 個別問題・1問開始・確定済み解説・資格詳細")

        page.set_viewport_size({"width": 1280, "height": 960})
        page.goto(origin + "/questions/practice-example-2")
        page.get_by_role("button", name="この問題を解く").click()
        answer = page.locator("#question-answer .ui-choices").first
        inputs = answer.locator('input[type="checkbox"]')
        bodies = answer.locator(".question-markdown").all_inner_texts()
        order = choice_order(inputs)
        selected = []
        correct = []
        for index, ((choice_id, _), body) in enumerate(zip(order, bodies, strict=True)):
            value = body.strip()
            if value in ("2", "4"):
                correct.append(choice_id)
            if value in ("2", "5"):
                inputs.nth(index).check()
                selected.append(choice_id)
        assert len(correct) == len(selected) == 2 and correct != selected
        page.get_by_role("button", name="回答する").click()
        check_answer_choices(page, order, selected, correct)
        check_reflow(page)
        page.screenshot(path=screenshots / "06-explanation-multiple-desktop.png", full_page=True)
        page.set_viewport_size(viewport)

        setup = origin + "/practice/setup?certification_code=sample-ai&exam_version_code=2026"
        page.goto(setup)
        page.locator('select[name="question_count"]').select_option("50")
        page.locator('select[name="order"]').select_option("REGISTERED")
        page.locator('input[name="shuffle_choices"][type=checkbox]').uncheck()
        page.get_by_role("button", name="演習を開始").click()
        expect(page.get_by_role("heading", name="出題数の確認")).to_be_visible()
        page.get_by_role("button", name="7問で開始").click()
        practice_url = page.url
        path = "/learning-sessions/" + practice_url.rsplit("/", 1)[-1]
        actor = page.locator("#question-answer input[name=actor]").input_value()
        item = api_request(ctx, origin, path + "/items/1", actor=actor).json()["data"]["item"]
        assert item["question_code"] == "sample-1"

        try:
            sql(container, "UPDATE questions SET status='SUSPENDED' WHERE code='sample-1';")
            unavailable = api_request(ctx, origin, path + "/items/1", actor=actor)
            assert unavailable.status in (404, 410), unavailable.text()
            assert "基礎の架空問題。偶数を選んでください。" not in unavailable.text()
            stored = guest_file.read_bytes()
            revision = item["revision"]
            sql(container, "UPDATE questions SET status='SUSPENDED' WHERE code='practice-example-1';")
            result = api_request(ctx, origin, finished_path + "/result", actor=actor)
            assert result.ok, result.text()
            assert result.json()["data"]["excluded_count"] == 1 and result.json()["data"]["accuracy"] is None
            result_saved = guest_file.read_bytes() != stored
            assert page.request.get(finished_url).ok
            assert page.request.get(finished_url.removesuffix("/result") + "/explanation/1").status in (404, 410)
            sql(container, "UPDATE questions SET status='PUBLISHED' WHERE code='practice-example-1';")
            before_state = guest_file.read_bytes()
            state = api_request(ctx, origin, path, actor=actor)
            assert state.ok and state.json()["data"]["current_position"] == 2, state.text()
            state_saved = guest_file.read_bytes() != before_state
            assert not (result_saved or state_saved), f"GET saved guest session: result={result_saved}, state={state_saved}"
            assert state.json()["data"]["revision"] == revision
            next_item = api_request(ctx, origin, path + "/items/2", actor=actor)
            assert next_item.ok and next_item.json()["data"]["item"]["revision"] == revision, next_item.text()
            stopped_item = api_request(ctx, origin, path + "/items/1", actor=actor)
            assert stopped_item.status == 410 and stopped_item.json()["error"]["code"] == "CONTENT_SUSPENDED"
            writes = []
            page.on("request", lambda request: writes.append(request.url) if request.method == "POST" else None)
            assert page.reload().ok
            expect(page.locator("main")).to_contain_text("第2問 / 7問")
            assert page.request.get(origin + "/").ok
            assert not writes and guest_file.read_bytes() == stored
            page.locator("#question-answer .ui-choices").first.locator("input").first.check()
            with page.expect_response(lambda response: response.request.method == "POST") as reconciled:
                page.get_by_role("button", name="回答する").click()
            assert reconciled.value.status == 409
            assert guest_file.read_bytes() != stored
            latest = api_request(ctx, origin, path, actor=actor).json()["data"]
            assert latest["revision"] == revision + 1 and latest["answered_count"] == 0
            page.locator("#question-answer .ui-choices").first.locator("input").first.check()
            page.get_by_role("button", name="回答する").click()
            page.get_by_role("button", name="途中終了").click()
            result = api_request(ctx, origin, path + "/result", actor=actor).json()["data"]
            assert result["excluded_count"] == 1 and result["answered_count"] == 1 and result["unanswered_count"] == 5
            assert result["denominator"] == 1 and result["status"] == "TERMINATED"
        finally:
            sql(container, "UPDATE questions SET status='PUBLISHED' WHERE code IN ('sample-1','practice-example-1');")
        print("E PASS: 公開停止で本文遮断・出題除外・残りの回答・途中終了の集計")
        page.goto(origin + "/questions/practice-example-1")
        page.get_by_role("button", name="この問題を解く").click()
        practice_url = page.url
        path = "/learning-sessions/" + practice_url.rsplit("/", 1)[-1]
        actor = page.locator("#question-answer input[name=actor]").input_value()
        item = api_request(ctx, origin, path + "/items/1", actor=actor).json()["data"]["item"]
        response = {"position": 1, "revision": item["revision"], "confidence": None,
                    "selected_choice_ids": [item["choices"][0]["id"]], "answer_id": uuid4()}
        stored = guest_file.read_bytes()
        original_permissions = storage.stat().st_mode & 0o777
        try:
            storage.chmod(0o500)
            failure = api_request(ctx, origin, path + "/answers", "POST", response, actor)
            assert failure.status == 503 and "correct_choice_ids" not in failure.text(), failure.text()
        finally:
            storage.chmod(original_permissions)
        assert guest_file.read_bytes() == stored
        assert page.request.get(practice_url + "/explanation/1").status == 404
        retry = api_request(ctx, origin, path + "/answers", "POST", response, actor)
        assert retry.ok and retry.json()["data"]["session"]["answered_count"] == 1, retry.text()
        print("保存失敗 PASS: 実ファイルの書込失敗で回答と解説を保留し、同じIDで再送")

        page.goto(origin + "/questions/practice-example-1")
        page.get_by_role("button", name="この問題を解く").click()
        path = "/learning-sessions/" + page.url.rsplit("/", 1)[-1]
        actor = page.locator("#question-answer input[name=actor]").input_value()
        csrf = page.locator("#question-answer input[name=_csrfToken]").input_value()
        item = api_request(ctx, origin, path + "/items/1", actor=actor).json()["data"]["item"]
        response |= {"revision": item["revision"], "selected_choice_ids": [item["choices"][0]["id"]],
                     "answer_id": uuid4()}
        proof, failure = signed_update(ctx, origin, path + "/answers", "POST", response, actor)
        assert failure is None, failure.text()
        with subprocess.Popen(mysql(container), text=True, stdin=subprocess.PIPE, stdout=subprocess.PIPE) as stop:
            try:
                stop.stdin.write("START TRANSACTION; UPDATE questions SET status='SUSPENDED' "
                                 "WHERE code='practice-example-1'; SELECT 'locked';\n")
                stop.stdin.flush()
                assert stop.stdout.readline().strip() == "locked"
                saved = guest_file.read_bytes()
                observed = api_request(ctx, origin, path, actor=actor).json()["data"]
                assert observed["revision"] == response["revision"] and observed["excluded_count"] == 0
                assert guest_file.read_bytes() == saved
                page.evaluate("() => { window.sendAnswer = " + send + "; }")
                page.evaluate("""(args) => {
                    window.finished = false;
                    window.pending = window.sendAnswer(args).finally(() => { window.finished = true; });
                }""", [origin + "/api/v1" + path + "/answers", response, actor, csrf, proof["X-Operation-Context"]])
                page.wait_for_timeout(150)
                assert not page.evaluate("window.finished")
                stop.stdin.write("COMMIT;\n")
                stop.stdin.close()
                assert stop.wait(timeout=5) == 0
                rejected = page.evaluate("() => window.pending")
                assert rejected[0] == 410 and "data" not in rejected[1], rejected
                result = api_request(ctx, origin, path + "/result", actor=actor).json()["data"]
                assert result["status"] == "TERMINATED" and result["excluded_count"] == 1
                assert result["answered_count"] == 0 and result["accuracy"] is None
            finally:
                if stop.poll() is None:
                    stop.kill()
                sql(container, "UPDATE questions SET status='PUBLISHED' WHERE code='practice-example-1';")
        print("公開停止競合 PASS: 停止トランザクションが先行した同時回答を遮断")

        saved = guest_file.read_bytes()
        near_expiry = saved
        for field, limit in [(b"created_at", 604800), (b"activity_at", 86400)]:
            near_expiry = re.sub(
                rb'(s:\d+:"' + field + rb'";i:)\d+(;)',
                lambda found: found[1] + str(int(time.time()) - limit + 60).encode() + found[2],
                near_expiry, count=1,
            )
        guest_file.write_bytes(near_expiry)
        try:
            os.utime(guest_file, (1, 1))
            subprocess.run([*purge, "--apply"], check=True)
            assert guest_file.read_bytes() == near_expiry, "File mtime must not expire a valid session"
        finally:
            guest_file.write_bytes(saved)

        # Reuse the same real record format to stop the CLI between two bucket-locked retirements.
        repair = [
            storage / ("sess_" + "00" * 32),
            storage / ("sess_" + "ff" * 32),
        ]
        expired_payload, changes = re.subn(
            rb'(s:\d+:"activity_at";i:)\d+(;)',
            lambda found: found[1] + str(int(time.time()) - 86400).encode() + found[2],
            saved, count=1,
        )
        assert changes == 1
        if os.environ.get("DEV021_GUEST_RELEASE") != "1":
            expired_payload += b'GuestMigration|a:1:{s:7:"fixture";b:1;}'
        for record in repair:
            assert not record.exists()
            record.write_bytes(expired_payload)
        try:
            dry = subprocess.run(purge, check=True, capture_output=True, text=True)
            assert "Eligible guest session records: 2" in dry.stdout
            assert all(record.read_bytes() == expired_payload for record in repair)
            lock_path = storage / "lock_ff"
            with lock_path.open("a+b") as lock:
                fcntl.flock(lock, fcntl.LOCK_EX)
                with subprocess.Popen([*purge, "--apply"], stdout=subprocess.DEVNULL) as worker:
                    try:
                        deadline = time.monotonic() + 10
                        while repair[0].read_bytes() == expired_payload and worker.poll() is None:
                            assert time.monotonic() < deadline, "Maintenance did not process the first bucket"
                            time.sleep(0.01)
                        assert worker.poll() is None and repair[1].read_bytes() == expired_payload
                        first = repair[0].read_bytes()
                        assert re.fullmatch(rb'GuestLearning\|a:2:{s:7:"expired";b:1;s:8:"purge_at";i:\d+;}', first)
                        # A pre-existing writer can refresh this record while holding the same lock.
                        repair[1].write_bytes(saved)
                    finally:
                        if worker.poll() is None:
                            worker.kill()
                        worker.wait()
            subprocess.run([*purge, "--apply"], check=True)
            assert repair[0].read_bytes() == first and repair[1].read_bytes() == saved
            repair[1].write_bytes(expired_payload)
            subprocess.run([*purge, "--apply"], check=True)
            assert repair[1].read_bytes() == first
            repair[0].write_bytes(first.replace(re.search(rb'i:\d+;', first)[0], b'i:1;'))
            subprocess.run([*purge, "--apply"], check=True)
            assert not repair[0].exists()
        finally:
            for record in repair:
                record.unlink(missing_ok=True)
        assert guest_file.read_bytes() == saved
        print("ゲスト保守 PASS: 無訪問の期限切れ、現行Session維持、排他、強制終了後の再試行")

        update = [
            (b"activity_at", int(time.time()) - 86400),
            (b"created_at", int(time.time()) - 604800),
            (b"schema_version", 99),
        ]
        for field, value in update:
            ctx = browser.new_context()
            page = ctx.new_page()
            page.goto(origin + "/questions/practice-example-1")
            existing_files = set(storage.glob("sess_*"))
            form = page.locator('form[action="/learning"]')
            first_operation = form.locator('input[name=operation_id]').input_value()
            first_actor = form.locator('input[name=actor]').input_value()
            _contexts[first_operation] = {
                "operation_id": first_operation,
                "operation_context": form.locator('input[name=operation_context]').input_value(),
            }
            page.get_by_role("button", name="この問題を解く").click()
            [expired] = set(storage.glob("sess_*")) - existing_files
            original = expired.read_bytes()
            revised, changes = re.subn(
                rb'(s:\d+:"' + field + rb'";i:)\d+(;)',
                lambda found: found[1] + str(value).encode() + found[2], original, count=1,
            )
            assert changes == 1
            expired.write_bytes(revised)
            if field != b"schema_version":
                subprocess.run([*purge, "--apply"], check=True)
                assert b'"expired";b:1' in expired.read_bytes()
                assert b'"source_id"' not in expired.read_bytes()
            path = "/learning-sessions/" + page.url.rsplit("/", 1)[-1]
            payload = {"operation_id": first_operation, "certification_code": "sample-ai",
                       "exam_version_code": "2026", "mode": "SINGLE_QUESTION", "question_count": 1,
                       "question_code": "practice-example-1"}
            old_cookie = next(value for value in ctx.cookies() if value["name"] == "cw_guest")
            assert page.goto(origin + "/").ok
            expect(page.get_by_role("heading", name="最近利用した資格")).to_have_count(0)
            expect(page.get_by_role("heading", name="演習を続ける")).to_have_count(0)
            expect(page.get_by_role("button", name="検索")).to_be_visible()
            ctx.add_cookies([old_cookie])
            stale = api_request(ctx, origin, "/learning-sessions", "POST", payload, first_actor)
            assert stale.status == 410, stale.text()
            if field != b"schema_version":
                ctx.add_cookies([old_cookie])
                again = api_request(ctx, origin, "/learning-sessions", "POST", payload, first_actor)
                assert again.status == 410 and b'"source_id"' not in expired.read_bytes(), again.text()
            ctx.add_cookies([old_cookie])
            assert page.goto(origin + "/questions/practice-example-1").ok
            with page.expect_response(origin + "/learning-bookmarks/practice-example-1") as expired_form:
                page.get_by_role("button", name="ブックマーク登録", exact=True).click()
            assert expired_form.value.status == 410
            page.goto(origin + "/questions/practice-example-1")
            mismatch = api_request(ctx, origin, "/learning-sessions", "POST", payload, first_actor)
            assert mismatch.status == 403 and b'"expired";b:1' in expired.read_bytes()
            ctx.close()
        print("期限・互換性 PASS: 無操作24時間・最大7日・非互換データ・古い操作の拒否")
        print("実測: 複数の確定・終了済み演習を含む検証用Session", guest_file.stat().st_size, "bytes")
        ctx = browser.new_context()
        page = ctx.new_page()
        small_exam = origin + "/certifications/sample-ai"
        set_standard = """UPDATE certifications c JOIN exam_versions e ON e.certification_id=c.id
            SET c.default_exam_version_id=e.id WHERE c.code='sample-ai' AND e.code='{}'"""
        sql(container, set_standard.format("2025"))
        try:
            page.goto(small_exam)
            page.get_by_role("button", name="クイック演習（全分野から5問）").click()
            expect(page.get_by_role("heading", name="出題数の確認")).to_be_visible()
            page.get_by_role("button", name="1問で開始").click()
            expect(page.locator("main")).to_contain_text("第1問 / 1問")
        finally:
            sql(container, set_standard.format("2026"))

        page.goto(origin + "/practice/setup?certification_code=sample-empty&exam_version_code=2026")
        expect(page.get_by_text("演習は準備中です。", exact=False)).to_be_visible()
        expect(page.get_by_role("button", name="演習を開始")).to_have_count(0)
        print("不足・0問 PASS: クイック1問の調整確認、0問開始拒否")

        def begin_individual():
            page.goto(origin + "/questions/practice-example-1")
            page.get_by_role("button", name="この問題を解く").click()
            return ("/learning-sessions/" + page.url.rsplit("/", 1)[-1],
                    page.locator("#question-answer input[name=actor]").input_value())

        statement = [
            ("certifications", "code='sample-ai'"),
            ("exam_versions", "code='2026'"),
            ("question_versions", "question_id=(SELECT id FROM questions WHERE code='practice-example-1')"),
            ("exam_questions", "question_id=(SELECT id FROM questions WHERE code='practice-example-1')"),
        ]
        for table, condition in statement:
            scope, actor = begin_individual()
            initial = "ACTIVE" if table == "exam_questions" else "PUBLISHED"
            sql(container, f"UPDATE {table} SET status='SUSPENDED' WHERE {condition};")
            try:
                outcome = api_request(ctx, origin, scope + "/result", actor=actor)
                assert outcome.ok and outcome.json()["data"]["excluded_count"] == 1, outcome.text()
                if table == "exam_versions":
                    sid = scope.rsplit("/", 1)[-1]
                    assert page.goto(origin + "/").ok
                    expect(page.locator(f'a[href="/practice/{sid}"]')).to_have_count(0)
                    assert page.goto(origin + f"/practice/{sid}/result").ok
                    expect(page.get_by_text("対象の公開が停止されたため演習を終了しました。")).to_be_visible()
                stopped = page.request.get(origin + "/questions/practice-example-1")
                assert stopped.status == 404 and "検証用の架空問題" not in stopped.text()
            finally:
                sql(container, f"UPDATE {table} SET status='{initial}' WHERE {condition};")
        print("公開状態 PASS: 資格・試験版・問題版・収録の停止をそれぞれ確認")

        scope, actor = begin_individual()
        item = api_request(ctx, origin, scope + "/items/1", actor=actor).json()["data"]["item"]
        assert item["question_version"] == 1
        try:
            sql(container, f"""START TRANSACTION;
            SET @question = (SELECT id FROM questions WHERE code='practice-example-1');
            SET @old = (SELECT id FROM question_versions WHERE question_id=@question AND version_no=1);
            SET @exam = (SELECT exam_version_id FROM exam_questions WHERE question_version_id=@old);
            UPDATE exam_questions SET status='SUPERSEDED' WHERE question_version_id=@old;
            INSERT INTO question_versions
              (question_id, version_no, knowledge_item_id, question_type, body, explanation, difficulty,
               required_selection_count, shuffle_enabled, status, content_hash, created, modified)
            SELECT question_id, 2, knowledge_item_id, question_type, '通常の新版', explanation, difficulty,
               required_selection_count, shuffle_enabled, status, content_hash, created, modified
            FROM question_versions WHERE id=@old;
            SET @new = LAST_INSERT_ID();
            INSERT INTO question_choices (question_version_id, code, body, is_correct, explanation, sort_order, created, modified)
            SELECT @new, code, body, is_correct, explanation, sort_order, created, modified
            FROM question_choices WHERE question_version_id=@old;
            INSERT INTO exam_questions (exam_version_id, question_id, question_version_id, status, sort_order, created, modified)
            VALUES (@exam, @question, @new, 'ACTIVE', 11, UTC_TIMESTAMP(), UTC_TIMESTAMP());
            {fictional_metadata('v.id = @new')}
            COMMIT;""")
            pinned = api_request(ctx, origin, scope + "/items/1", actor=actor).json()["data"]["item"]
            assert item["choices"] == pinned["choices"] and pinned["question_version"] == 1
            fresh = page.request.get(origin + "/questions/practice-example-1")
            assert fresh.ok and "通常の新版" in fresh.text(), fresh.text()[:3000]
        finally:
            sql(container, """START TRANSACTION;
            SET @question = (SELECT id FROM questions WHERE code='practice-example-1');
            SET @new = (SELECT id FROM question_versions WHERE question_id=@question AND version_no=2);
            DELETE FROM exam_questions WHERE question_version_id=@new;
            DELETE FROM question_choices WHERE question_version_id=@new;
            SET @review = (SELECT approved_quality_review_id FROM question_versions WHERE id=@new);
            UPDATE question_versions SET approved_quality_review_id=NULL WHERE id=@new;
            DELETE FROM quality_review_items WHERE quality_review_id=@review;
            DELETE FROM quality_reviews WHERE id=@review;
            DELETE FROM question_version_sources WHERE question_version_id=@new;
            DELETE FROM question_versions WHERE id=@new;
            UPDATE exam_questions SET status='ACTIVE' WHERE question_id=@question; COMMIT;""")
        print("通常の版更新 PASS: 演習中の問題版・選択肢順固定と個別問題の新版反映")
        ctx.close()
        ctx = browser.new_context()
        page = ctx.new_page()
        bulk_catalog(container)
        # Get the actor from the standard SSR entry; the JSON API accepts the explicit bulk edition.
        settings_url = origin + "/practice/setup?certification_code=sample-ai"
        page.goto(settings_url)
        actor = page.locator('input[name="actor"]').input_value()
        csrf = page.locator('input[name="_csrfToken"]').input_value()
        before_files = set(storage.glob("sess_*"))
        first = {"operation_id": uuid4(), "certification_code": "sample-ai", "exam_version_code": "bulk",
                 "mode": "PRACTICE", "order": "REGISTERED", "question_count": 5}
        second = ctx.new_page()
        second.goto(settings_url)
        proof, failure = signed_update(ctx, origin, "/learning-sessions", "POST", first, actor)
        assert failure is None, failure.text()
        with subprocess.Popen(mysql(container), text=True, stdin=subprocess.PIPE, stdout=subprocess.PIPE) as hold:
            hold.stdin.write("START TRANSACTION; SELECT 'locked' FROM exam_versions WHERE code='bulk' FOR UPDATE;\n")
            hold.stdin.flush()
            assert hold.stdout.readline().strip() == "locked"
            for tab in (page, second):
                tab.evaluate("() => { window.sendAnswer = " + send + "; }")
                tab.evaluate("""(args) => {
                    window.finished = false;
                    window.pending = window.sendAnswer(args).finally(() => { window.finished = true; });
                }""", [origin + "/api/v1/learning-sessions", first, actor, csrf, proof["X-Operation-Context"]])
            page.wait_for_timeout(100)
            assert not page.evaluate("window.finished") and not second.evaluate("window.finished")
            hold.stdin.write("COMMIT;\n")
            hold.stdin.close()
            assert hold.wait(timeout=5) == 0
        a, b = [tab.evaluate("() => window.pending") for tab in (page, second)]
        assert a[0] == b[0] == 200 and a[1]["data"]["session_id"] == b[1]["data"]["session_id"], (a, b)
        [bulk_file] = set(storage.glob("sess_*")) - before_files
        first_scope = "/learning-sessions/" + a[1]["data"]["session_id"]
        for count in (10, 20, 50):
            request = first | {"operation_id": uuid4(), "question_count": count}
            opened = api_request(ctx, origin, "/learning-sessions", "POST", request, actor)
            assert opened.ok and opened.json()["data"]["question_count"] == count, opened.text()
        pinned = re.findall(rb's:8:"question";i:(\d+);', bulk_file.read_bytes())
        assert len(pinned) == 85 and len(set(pinned[-50:])) == 50
        print("満数出題・開始再送 PASS: 5/10/20/50問、同一出題内の重複なし、初回同時開始は同じUUID")

        first_registration = {"operation_id": uuid4()}
        for i in range(1, 101):
            operation = first_registration if i == 1 else {"operation_id": uuid4()}
            saved = api_request(ctx, origin, f"/bookmarks/dev008-bulk-{i:03}", "PUT", operation, actor)
            assert saved.ok, saved.text()
        full = api_request(ctx, origin, "/bookmarks/dev008-bulk-101", "PUT", {"operation_id": uuid4()}, actor)
        assert full.status == 409, full.text()
        page.goto(origin + "/questions/dev008-bulk-101")
        page.get_by_role("button", name="この問題を解く").click()
        full_url = page.url
        bookmark_button(page, False).click()
        expect(page.locator("#practice-bookmark-error")).to_contain_text("ブックマークは100件までです")
        bookmark_button(page, False)
        assert page.url == full_url
        removed = api_request(ctx, origin, "/bookmarks/dev008-bulk-001", "DELETE", {"operation_id": uuid4()}, actor)
        assert removed.ok, removed.text()
        received = api_request(ctx, origin, "/bookmarks/dev008-bulk-001", "PUT", first_registration, actor)
        assert received.ok and not api_request(ctx, origin, first_scope + "/items/1", actor=actor).json()["data"]["item"]["bookmarked"]
        assert api_request(ctx, origin, "/bookmarks/dev008-bulk-101", "PUT", {"operation_id": uuid4()}, actor).ok
        with browser.new_context(java_script_enabled=False, storage_state=ctx.storage_state()) as fallback:
            no_js = fallback.new_page()
            assert no_js.goto(full_url).ok
            with no_js.expect_response(lambda response: response.request.method == "POST"
                                       and "/learning-bookmarks/" in response.url) as submission:
                bookmark_button(no_js, True).click()
            assert submission.value.status == 303
            bookmark_button(no_js, False).click()
            bookmark_button(no_js, True)
        review_url = origin + "/review/bookmarks?certification_code=sample-ai&exam_version_code=bulk"
        page.goto(origin + "/review?certification_code=sample-ai&exam_version_code=bulk")
        expect(page.locator('[data-review-mode="REVIEW_BOOKMARK"] .review-count')).to_have_text("100 問")
        page.goto(review_url)
        expect(page.locator("[data-mypage-bookmarks]")).to_contain_text("登録総数 100件")
        bookmark_links = page.locator("[data-mypage-bookmarks] tbody a[href^='/questions/']")
        first_page = [link.get_attribute("href") for link in bookmark_links.all()]
        assert len(first_page) == 20
        page.get_by_role("link", name="次へ").click()
        second_page = [link.get_attribute("href") for link in bookmark_links.all()]
        assert len(second_page) == 20 and not set(first_page) & set(second_page)
        page.get_by_role("link", name="前へ").click()
        assert first_page == [link.get_attribute("href") for link in bookmark_links.all()]
        for count in (5, 10, 20, 50):
            review = first | {"operation_id": uuid4(), "mode": "REVIEW_BOOKMARK",
                              "order": "RANDOM", "question_count": count}
            opened = api_request(ctx, origin, "/learning-sessions", "POST", review, actor)
            assert opened.ok and opened.json()["data"]["question_count"] == count, opened.text()
        review_slots = re.findall(rb's:8:"question";i:(\d+);', bulk_file.read_bytes())
        assert len(set(review_slots[-50:])) == 50
        print("DEV-012 PASS: 100件の一覧ページング、5/10/20/50問のブックマーク復習と重複出題防止")
        settings = {"operation_id": uuid4(), "certification_code": "sample-ai", "domain_codes": [],
                    "question_count": 5, "order": "REGISTERED", "shuffle_choices": False}
        later = settings | {"operation_id": uuid4(), "question_count": 20}
        for operation in (settings, later, settings):
            assert api_request(ctx, origin, "/learning-preferences/bulk", "PUT", operation, actor).ok
        sql(container, set_standard.format("bulk"))
        try:
            assert page.goto(settings_url).ok
            expect(page.locator('select[name="question_count"]')).to_have_value("20")
        finally:
            sql(container, set_standard.format("2026"))
        print("ブックマーク・設定 PASS: 100件上限、解除後登録、古い操作の再送で逆戻りなし")
        print("実測: 通常・復習各4演習、計170枠、100件ブックマーク", bulk_file.stat().st_size, "bytes")
        ctx.close()
        browser.close()


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("origin")
    parser.add_argument("screenshots", type=Path)
    parser.add_argument("--executable", default="/usr/bin/chromium")
    parser.add_argument("--container", required=True)
    args = parser.parse_args()
    run(args.origin.rstrip("/"), args.screenshots, args.executable, args.container)
