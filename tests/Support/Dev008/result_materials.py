"""Exercise result recommendations on the isolated MySQL and Chromium runner."""
import json
import os
from pathlib import Path
import sys
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright

from browser import api_request, sql, uuid4
from catalog_details import BOOKS, COURSES, VIDEOS, campaigns as detail_campaigns, seed
from materials import RAKUTEN_HTML, RAKUTEN_URL

SECTION = 'section[aria-labelledby="result-material-heading"]'
PLACEHOLDER = "/img/material-placeholder.png"
RESULT_SCREENS = ["S011", "S014"]
SECOND_SELLER = "https://seller.example.invalid/book-1"
VIDEO = "https://www.youtube.com/watch?v=FixtureAd01"
BOOK_URL = "https://publisher.example.invalid/books/book-1"
COURSE_URL = "https://www.udemy.com/course/course-1/"
BOOK_LINK = "出版社・商品ページで詳細を見る"
COURSE_LINK = "Udemyで講座の詳細を見る"


def campaigns():
    fixture = detail_campaigns()
    for campaign in fixture.values():
        for placement in campaign["placements"]:
            placement["screens"] += (["S011"] if placement["material_code"] == "detail-course-1"
                                     else RESULT_SCREENS)
    fixture["rakuten"] = {"hosts": [urlsplit(RAKUTEN_URL).hostname], "placements": [{
        "url": RAKUTEN_URL, "material_code": "detail-book-1", "screens": ["S005", "S006", *RESULT_SCREENS],
    }]}
    return fixture


def learner(browser, origin, token=None):
    context = browser.new_context(viewport={"width": 1440, "height": 1000})
    if token:
        context.add_cookies([{"name": "cw_member", "value": token, "url": origin}])
    page = context.new_page()
    assert page.goto(origin + "/practice/setup?certification_code=sample-ai&exam_version_code=2026").ok
    actor = page.locator('input[name="actor"]').input_value()
    return page, actor


def exercise_api(learner, origin, path, method="GET", data=None, status=200):
    page, actor = learner
    if data is not None:
        data.setdefault("answer_id" if path.endswith("/answers") else "operation_id", uuid4())
    response = api_request(page.context, origin, "/learning-sessions" + path, method, data, actor)
    assert response.status == status, (path, response.status, response.text())
    return response.json().get("data")


def start(learner, origin, mode, version="2026"):
    settings = {"certification_code": "sample-ai", "exam_version_code": version, "mode": mode}
    if mode == "SINGLE_QUESTION":
        settings.update(question_code="practice-example-1", question_count=1)
    elif mode == "PRACTICE":
        settings.update(question_count=5)
    else:
        settings.update(question_count=20)
        exercise_api(learner, origin, "", "POST", settings, status=409)
        settings["accept_adjusted_count"] = True
    return exercise_api(learner, origin, "", "POST", settings)


def answer(learner, origin, query, state, correct, mock=False):
    path = "/" + state["session_id"]
    item = exercise_api(learner, origin, path + "/items/1")["item"]
    choices = query(f"""
        SELECT qc.id FROM question_choices qc JOIN question_versions qv ON qv.id=qc.question_version_id
        JOIN questions q ON q.id=qv.question_id WHERE q.code='{item["question_code"]}'
        AND qv.version_no={item["question_version"]} AND qc.is_correct={int(correct)} ORDER BY qc.id
    """).splitlines()
    data = {"revision": state["revision"], "selected_choice_ids": choices, "confidence": None}
    if mock:
        return exercise_api(learner, origin, path + "/drafts/1", "PUT", data)
    return exercise_api(learner, origin, path + "/answers", "POST", data | {"position": 1})["session"]


def submit(learner, origin, state):
    return exercise_api(learner, origin, "/" + state["session_id"] + "/submit", "POST", {
        "revision": state["revision"], "confirmed_unanswered": True,
    })


def result_path(state):
    kind = "mock-test" if state["mode"] == "MOCK_TEST" else "practice"
    return f'/{kind}/{state["session_id"]}/result'


def assert_private(response):
    assert response.headers.get("cache-control") == "private, no-store"
    assert response.headers.get("x-robots-tag") == "noindex"
    assert response.headers.get("x-content-type-options") == "nosniff"


def assert_result(page, origin, path, titles=(), status=200):
    response = page.goto(origin + path)
    assert response.status == status, (path, response.status)
    assert_private(response)
    expect(page.locator(SECTION)).to_have_count(int(bool(titles)))
    if status == 200:
        assert response.headers.get("content-security-policy") == "default-src 'self'; object-src 'none'; base-uri 'none'"
        expect(page.locator(".result-material-grid h3")).to_have_text(list(titles))
        expect(page.locator(SECTION + " details")).to_have_count(0)


def plain_link(page, label, url):
    link = page.get_by_role("link", name=label, exact=True).first
    expect(link).to_have_attribute("href", url)
    expect(link).not_to_have_attribute("rel", "sponsored")
    card = link.locator("xpath=ancestor::article")
    expect(card.locator("[data-material], a[rel~=sponsored]")).to_have_count(0)
    expect(card.get_by_text("広告・アフィリエイトリンク")).to_have_count(0)
    return link


def check_cards(page, width):
    assert page.evaluate("document.documentElement.scrollWidth === innerWidth")
    for card in page.locator(SECTION + " article").all():
        image = card.locator("img")
        image.scroll_into_view_if_needed()
        page.wait_for_function("(img) => img.complete && img.naturalWidth > 0", arg=image.element_handle())
        assert image.bounding_box()["x"] < card.locator(".catalog-material-body").bounding_box()["x"]
    cards = [card.bounding_box() for card in page.locator(SECTION + " article").all()]
    assert len({card["y"] for card in cards}) == (1 if width == 1440 else 3)
    assert len({card["x"] for card in cards}) == (3 if width == 1440 else 1)


def capture(page, output, name):
    if not output:
        return
    viewport = page.viewport_size
    page.evaluate("window.scrollTo(0, 0)")
    if viewport["width"] < 768:
        # Keep the sticky bottom navigation at the bottom of a full-page capture.
        page.set_viewport_size({"width": viewport["width"], "height": page.evaluate("document.documentElement.scrollHeight")})
    page.screenshot(path=output / f"{name}.png", full_page=True, animations="disabled")
    page.set_viewport_size(viewport)


def check_tracking(page, origin, practice_url, mock_url):
    requests, events = [], []
    tag_offline = False
    context = page.context
    context.expose_binding("recordMeasurement", lambda _source, event: events.append(event))
    script = """const capture = args => { if (args[0] === 'event') window.recordMeasurement([...args]); };
        dataLayer.forEach(capture);
        const push = dataLayer.push.bind(dataLayer);
        dataLayer.push = args => { capture(args); return push(args); };"""

    def intercept(route):
        if route.request.url.startswith(origin + "/"):
            return route.continue_()
        requests.append(route.request.url)
        if urlsplit(route.request.url).hostname == "www.googletagmanager.com":
            return route.abort() if tag_offline else route.fulfill(content_type="application/javascript", body=script)
        return route.fulfill(content_type="text/plain", body="isolated destination")

    context.route("**/*", intercept)

    def consent(value):
        assert page.goto(origin + "/privacy").ok
        page.locator(f'input[name="analytics_enabled"][value="{value}"]').check()
        page.get_by_role("button", name="設定を保存").click()
        expect(page.locator("#analytics-result")).to_have_text("解析設定を保存しました。")

    def popup(link, url):
        with context.expect_page() as opened:
            link.click()
        opened.value.wait_for_url(url)
        assert opened.value.evaluate("window.opener === null")
        opened.value.close()

    for path in (practice_url, mock_url):
        assert page.goto(origin + path).ok
        expect(page.locator("iframe")).to_have_count(0)
        assert not requests
    consent(1)
    for path, surface in ((practice_url, "S011"), (mock_url, "S014")):
        page.set_extra_http_headers({"X-Result-Fixture-Revoke": "all"})
        assert page.goto(origin + path).ok
        popup(plain_link(page, BOOK_LINK, BOOK_URL), BOOK_URL)
        popup(plain_link(page, COURSE_LINK, COURSE_URL), COURSE_URL)
        page.set_extra_http_headers({})
        assert page.goto(origin + path).ok
        metric = page.frame_locator('iframe[src="/analytics/frame"]')
        expect(metric.locator("script[src^='https://www.googletagmanager.com/']")).to_have_count(1)
        book = page.locator(f'li[data-placement="{surface}"][data-provider="fixture-books"] a')
        expect(book).to_have_attribute("rel", "sponsored noopener noreferrer")
        popup(book, "https://books.example.invalid/book-1")
        popup(page.get_by_role("link", name="YouTubeで視聴（無料）"), VIDEO)
        if surface == "S014":
            popup(plain_link(page, COURSE_LINK, COURSE_URL), COURSE_URL)
        # A later affiliate event sent through the same frame confirms preceding clicks have been processed.
        popup(page.locator(f'li[data-placement="{surface}"][data-provider="fixture-seller"] a'), SECOND_SELLER)
        expect(metric.locator("script[src^='https://www.googletagmanager.com/']")).to_have_count(1)
        frame = next(frame for frame in page.frames if frame.url == origin + "/analytics/frame")
        frame.wait_for_function("p => dataLayer.some(e => e[1] === 'affiliate_click' && "
                                "e[2].placement === p && e[2].provider === 'fixture-seller')", arg=surface)
    clicks = [event[2] for event in events if event[1] == "affiliate_click"]
    assert [(click["placement"], click["provider"]) for click in clicks] == [
        (surface, provider) for surface in RESULT_SCREENS for provider in ("fixture-books", "fixture-seller")
    ], clicks
    assert all(click["material"] == "detail-book-1" and click["edition"] == "2026" for click in clicks)
    assert requests.count(VIDEO) == 2
    assert requests.count(BOOK_URL) == 2 and requests.count(COURSE_URL) == 3
    consent(0)
    requests.clear()
    assert page.goto(origin + practice_url).ok
    expect(page.locator("iframe")).to_have_count(0)
    assert not requests
    popup(page.locator('li[data-provider="fixture-seller"] a'), SECOND_SELLER)
    assert requests == [SECOND_SELLER] and len([e for e in events if e[1] == "affiliate_click"]) == 4
    tag_offline = True
    consent(1)
    assert page.goto(origin + mock_url).ok
    popup(page.locator('li[data-provider="fixture-seller"] a'), SECOND_SELLER)
    assert len([e for e in events if e[1] == "affiliate_click"]) == 4


def verify(origin, container, executable, member_fixture, output):
    def query(statement):
        return sql(container, statement).strip()

    tokens = json.loads(Path(member_fixture).read_text())
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=executable, args=["--no-sandbox"])
        cert, standard, old, today = seed(container, browser)
        book, alternate = query("SELECT id FROM materials WHERE code IN ('detail-book-1','detail-book-2') ORDER BY code").split()
        query(f"""
            UPDATE materials SET canonical_url='{BOOK_URL}' WHERE id={book};
            INSERT INTO material_links (material_id,provider,affiliate_url,affiliate_html,status,checked_at,created,modified)
            VALUES ({book},'rakuten','{RAKUTEN_URL}',UNHEX('{RAKUTEN_HTML.encode().hex()}'),'PUBLISHED',
                UTC_DATE(),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6));
            INSERT INTO material_exam_versions (material_id,exam_version_id) VALUES ({alternate},{old});
            INSERT INTO exam_questions (exam_version_id,question_id,question_version_id,status,sort_order,
                suitability_verified_at,created,modified)
            SELECT {old},eq.question_id,eq.question_version_id,eq.status,eq.sort_order,
                eq.suitability_verified_at,eq.created,eq.modified FROM exam_questions eq
            JOIN questions q ON q.id=eq.question_id
            WHERE eq.exam_version_id={standard} AND q.code='practice-example-1';
            UPDATE exam_versions SET test_enabled=1 WHERE id={old};
        """)
        guest = learner(browser, origin)
        member = learner(browser, origin, tokens["owner"])
        other_member = learner(browser, origin, tokens["other"])
        other_guest = learner(browser, origin)
        page, _ = guest
        member_page, _ = member
        practice = start(guest, origin, "SINGLE_QUESTION")
        mock = start(member, origin, "MOCK_TEST")
        practice_url, mock_url = result_path(practice), result_path(mock)
        for owner, url in ((page, practice_url), (member_page, mock_url)):
            assert_result(owner, origin, url, status=409)
            assert owner.request.get(f"{origin}{url}/materials/{book}/image").status == 409

        assert answer(guest, origin, query, practice, correct=True)["status"] == "COMPLETED"
        mock_score = submit(member, origin, answer(member, origin, query, mock, correct=True, mock=True))
        assert mock_score["accuracy"] > 0 and mock_score["domains"]
        assert query(f"SELECT COUNT(*) FROM test_results WHERE learning_session_id='{mock['session_id']}'") == "1"
        book_title, video_title = BOOKS[0][2], VIDEOS[0][2]
        practice_titles = (book_title, COURSES[0][2], video_title)
        mock_titles = practice_titles
        for owner, url, titles, surface, after in (
            (page, practice_url, practice_titles, "S011", "次の学習"),
            (member_page, mock_url, mock_titles, "S014", "分野別成績"),
        ):
            assert_result(owner, origin, url, titles)
            summary = owner.locator(".dashboard-summary").bounding_box()
            section = owner.locator(SECTION).bounding_box()
            next_heading = owner.get_by_role("heading", name=after).bounding_box()
            assert summary["y"] < section["y"] < next_heading["y"]
            expect(owner.locator(f'li[data-placement="{surface}"][data-material="detail-book-1"]')).to_have_count(2)
            expect(owner.locator(f'li[data-placement="{surface}"]')).to_have_count(3 if surface == "S011" else 2)
            if surface == "S014":
                plain_link(owner, COURSE_LINK, COURSE_URL)
            expect(owner.locator('li[data-provider="rakuten"]')).to_have_count(0)
            video = owner.locator(SECTION + " article").last
            expect(video).not_to_contain_text("広告・アフィリエイトリンク")
            expect(video.locator("li[data-material], iframe")).to_have_count(0)
            expect(video.locator("a")).to_have_attribute("href", VIDEO)
            image = f"{url}/materials/{book}/image"
            for method in ("GET", "HEAD"):
                response = owner.request.fetch(origin + image, method=method)
                assert response.ok, (method, image, response.status)
                assert_private(response)
                assert response.headers["content-type"] == "image/png"
                if method == "GET":
                    assert response.body().startswith(b"\x89PNG")
                else:
                    assert response.body() == b""
            another_mode = image.replace("/practice/", "/mock-test/") if surface == "S011" else image.replace("/mock-test/", "/practice/")
            assert owner.request.get(origin + another_mode).status == 404
            for outsider in (other_guest[0], other_member[0], member_page if owner == page else page):
                assert_result(outsider, origin, url, status=404)
                failure = outsider.request.get(origin + image)
                assert failure.status == 404
                assert_private(failure)
            assert owner.request.get(f"{origin}{url}/materials/{alternate}/image").status == 404
            assert owner.request.get(f"{origin}/materials/{standard}/{book}/image?surface={surface}").status == 404
            check_cards(owner, 1440)
            capture(owner, output, f"{surface.lower()}-materials-pc")
            owner.set_viewport_size({"width": 390, "height": 844})
            check_cards(owner, 390)
            capture(owner, output, f"{surface.lower()}-materials-mobile")
            owner.set_viewport_size({"width": 1440, "height": 1000})

        zero_practice = start(guest, origin, "SINGLE_QUESTION")
        answer(guest, origin, query, zero_practice, correct=False)
        zero_mock = start(guest, origin, "MOCK_TEST")
        assert submit(guest, origin, zero_mock)["accuracy"] == 0
        for case, titles in ((zero_practice, practice_titles), (zero_mock, mock_titles)):
            assert_result(page, origin, result_path(case), titles)
            expect(page.locator(".dashboard-score dd")).to_have_text("0%")
        check_tracking(page, origin, practice_url, result_path(zero_mock))

        no_campaigns = {"X-Result-Fixture-Revoke": "all"}
        for width, height, device in ((1440, 1000, "pc"), (390, 844, "mobile")):
            page.set_viewport_size({"width": width, "height": height})
            page.set_extra_http_headers(no_campaigns)
            for route, name in (("/certifications/sample-ai", "s005"),
                                ("/certifications/sample-ai/2026", "s006"), (practice_url, "s011")):
                assert page.goto(origin + route).ok
                plain_link(page, BOOK_LINK, BOOK_URL)
                plain_link(page, COURSE_LINK, COURSE_URL)
                expect(page.locator("a[rel~=sponsored], li[data-material]")).to_have_count(0)
                assert page.evaluate("document.documentElement.scrollWidth === innerWidth")
                page.evaluate("Promise.all([...document.images].map(image => { "
                              "image.loading = 'eager'; return image.decode().catch(() => {}); }))")
                capture(page, output, f"{name}-canonical-{device}")
        page.set_viewport_size({"width": 1440, "height": 1000})
        page.set_extra_http_headers({})
        assert other_guest[0].request.get(f"{origin}{practice_url}/materials/{book}/image",
                                         headers=no_campaigns).status == 404

        for mode in ("PRACTICE", "MOCK_TEST"):
            case = start(guest, origin, mode)
            if mode == "PRACTICE":
                case = answer(guest, origin, query, case, correct=True)
            ended = exercise_api(guest, origin, "/" + case["session_id"] + "/terminate", "POST", {
                "revision": case["revision"],
            })
            assert ended["status"] == "TERMINATED"
            assert_result(page, origin, result_path(case))
            assert page.request.get(f"{origin}{result_path(case)}/materials/{book}/image").status == 404
            if mode == "PRACTICE":
                expect(page.locator(".dashboard-score dd")).to_have_text("100%")
        expect(page.get_by_text("提出されなかったため成績はありません。")).to_be_visible()

        for mode in ("SINGLE_QUESTION", "MOCK_TEST"):
            case = start(guest, origin, mode, "2025")
            if mode == "MOCK_TEST":
                submit(guest, origin, case)
            else:
                answer(guest, origin, query, case, correct=True)
            old_result = result_path(case)
            assert_result(page, origin, old_result, (BOOKS[1][2],))
            assert page.request.get(f"{origin}{old_result}/materials/{alternate}/image").ok
            assert page.request.get(f"{origin}{old_result}/materials/{book}/image").status == 404
        print("IMP-AD-005 result states, ownership, pinned edition, offers and consent passed")

        assert page.goto(origin + practice_url).ok
        book_image = f"{practice_url}/materials/{book}/image"
        public_image = f"/materials/{standard}/{book}/image?surface=S005"
        response = other_guest[0].request.get(origin + public_image)
        assert response.ok and response.headers["cache-control"] == "no-store"
        assert other_guest[0].request.get(origin + public_image.replace("S005", "S006")).ok
        cover_filter = "code='detail-cover-book-1'"
        stored = query(f"SELECT storage_path FROM material_images WHERE {cover_filter}")
        path = Path(os.environ["QUESTION_MEDIA_ROOT"]) / stored
        missing = path.with_suffix(".missing")
        for mutation, restore in (
            (f"UPDATE material_images SET status='SUSPENDED' WHERE {cover_filter}",
             f"UPDATE material_images SET status='PUBLISHED' WHERE {cover_filter}"),
            (f"UPDATE material_images SET rights_notes='' WHERE {cover_filter}",
             f"UPDATE material_images SET rights_notes='架空の許諾' WHERE {cover_filter}"),
        ):
            query(mutation)
            try:
                assert_result(page, origin, practice_url, practice_titles)
                expect(page.locator(SECTION + " img").first).to_have_attribute("src", PLACEHOLDER)
                assert page.request.get(origin + book_image).status == 404
                assert other_guest[0].request.get(origin + public_image).status == 404
            finally:
                query(restore)
        path.rename(missing)
        try:
            assert_result(page, origin, practice_url, practice_titles)
            expect(page.locator(SECTION + " img").first).to_have_attribute("src", PLACEHOLDER)
            assert page.request.get(origin + book_image).status == 404
        finally:
            missing.rename(path)
        page.route(origin + book_image, lambda route: route.fulfill(status=404))
        assert_result(page, origin, practice_url, practice_titles)
        expect(page.locator(SECTION + " img").first).to_have_attribute("src", PLACEHOLDER)
        page.unroute(origin + book_image)

        query(f"UPDATE material_links SET status='SUSPENDED' WHERE material_id={book}")
        assert_result(page, origin, practice_url, practice_titles)
        plain_link(page, BOOK_LINK, BOOK_URL)
        assert page.request.get(origin + book_image).ok
        # Encoding and a trailing slash do not bypass a suspended seller's URL.
        encoded_seller = SECOND_SELLER.replace("/book-1", "/%62ook-1")
        query(f"UPDATE material_links SET affiliate_url='{encoded_seller}' WHERE affiliate_url='{SECOND_SELLER}'")
        query(f"UPDATE materials SET canonical_url='{SECOND_SELLER}/' WHERE id={book}")
        assert_result(page, origin, practice_url, (BOOKS[1][2], *practice_titles[1:]))
        assert page.request.get(origin + book_image).status == 404
        assert other_guest[0].request.get(origin + public_image).status == 404
        query(f"UPDATE materials SET canonical_url='{BOOK_URL}' WHERE id={book}")
        query(f"UPDATE material_links SET affiliate_url='{SECOND_SELLER}' WHERE affiliate_url='{encoded_seller}'")
        query(f"UPDATE material_links SET status='PUBLISHED' WHERE material_id={book}")
        revoked = {"X-Result-Fixture-Revoke": "fixture-courses"}
        course = query("SELECT id FROM materials WHERE code='detail-course-1'")
        assert page.request.get(f"{origin}{practice_url}/materials/{course}/image").ok
        assert page.request.get(f"{origin}{practice_url}/materials/{course}/image", headers=revoked).ok
        for owner, url in ((page, practice_url), (member_page, mock_url)):
            owner.set_extra_http_headers(revoked)
            assert_result(owner, origin, url, practice_titles)
            plain_link(owner, COURSE_LINK, COURSE_URL)
            owner.set_extra_http_headers({})
        query(f"UPDATE materials SET canonical_url=NULL WHERE id={course}")
        assert_result(page, origin, practice_url, practice_titles)
        expect(page.locator('li[data-provider="fixture-courses"]')).to_have_count(1)
        assert_result(member_page, origin, mock_url, (book_title, COURSES[1][2], video_title))
        query(f"UPDATE materials SET canonical_url='{COURSE_URL}' WHERE id={course}")
        query(f"UPDATE materials SET checked_on=DATE_ADD('{today}', INTERVAL 1 DAY) WHERE code='detail-video-1'")
        assert_result(page, origin, practice_url, (*practice_titles[:2], VIDEOS[1][2]))
        query(f"UPDATE materials SET checked_on='{today}' WHERE code='detail-video-1'")

        active_practice = start(guest, origin, "SINGLE_QUESTION")
        active_mock = start(guest, origin, "MOCK_TEST")
        for table, clause in (("certifications", f"id={cert}"), ("exam_versions", f"id={standard}"),
                              ("questions", f"certification_id={cert}")):
            query(f"UPDATE {table} SET status='SUSPENDED' WHERE {clause} AND status='PUBLISHED'")
            try:
                assert_result(page, origin, practice_url)
                assert_result(member_page, origin, mock_url)
                expect(member_page.get_by_role("heading", name="分野別成績")).to_be_visible()
                assert exercise_api(member, origin, "/" + mock["session_id"] + "/result") == mock_score
                assert_result(page, origin, result_path(active_practice))
                expect(page.get_by_text("対象の公開が停止されたため演習を終了しました。")).to_be_visible()
                assert_result(page, origin, result_path(active_mock))
                expect(page.get_by_text("対象の公開が停止されたためテストを終了しました。")).to_be_visible()
                for owner, url in ((page, practice_url), (member_page, mock_url)):
                    assert owner.request.get(f"{origin}{url}/materials/{book}/image").status == 404
            finally:
                query(f"UPDATE {table} SET status='PUBLISHED' WHERE {clause} AND status='SUSPENDED'")

        query(f"DELETE FROM material_exam_versions WHERE exam_version_id={standard}")
        for width, name in ((1440, "pc"), (390, "mobile")):
            page.set_viewport_size({"width": width, "height": 844})
            assert_result(page, origin, practice_url)
            assert page.evaluate("document.documentElement.scrollWidth === innerWidth")
            expect(page.get_by_role("button", name="もう一度演習")).to_be_visible()
            expect(page.get_by_role("link", name="復習メニュー")).to_be_visible()
            capture(page, output, f"s011-no-materials-{name}")
        assert_result(member_page, origin, mock_url)
        print("IMP-AD-005 publication stops, material and image withdrawal, UI reflow and fallback passed")


if __name__ == "__main__":
    if sys.argv[1] == "--campaigns":
        print(json.dumps(campaigns()))
    else:
        destination = Path(sys.argv[5]) if sys.argv[5] else None
        if destination:
            destination.mkdir(parents=True, exist_ok=True)
        verify(*sys.argv[1:5], destination)
