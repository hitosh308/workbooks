"""DEV-016 administrator forms and learner projections on the same isolated database."""
from concurrent.futures import ThreadPoolExecutor
import json
import os
from pathlib import Path
import re
import ssl
import threading
import urllib.error
import urllib.parse
import urllib.request

from playwright.sync_api import expect

from browser import api_request, check_external_popup, fictional_metadata, sql, uuid4
from rev02 import setup_media


def verify(origin, container, directory, manager, password, learner, second, second_password):
    def query(statement):
        return sql(container, statement).strip()

    code = "practice-example-6"
    cert, question, old, exam, inclusion = query(f"""
        SELECT q.certification_id,q.id,i.question_version_id,i.exam_version_id,i.id FROM questions q
        JOIN exam_questions i ON i.question_id=q.id WHERE q.code='{code}' AND i.status='ACTIVE'
    """).split()
    question_url = f"/admin/questions?cert={cert}&id={question}"
    empty_cert = query("SELECT id FROM certifications WHERE code='sample-empty'")
    old_exam = query(f"SELECT id FROM exam_versions WHERE certification_id={cert} AND code='2025'")

    def show(path, page=manager):
        response = page.goto(origin + path)
        assert response.ok, (path, response.status)
        assert "no-store" in response.headers["cache-control"]

    def form(action, page=manager, target=None):
        forms = page.locator(f'form[action$="/actions/{action}"]')
        if target:
            forms = forms.filter(has=page.locator(f'input[name="target"][value="{target}"]'))
        assert forms.count() == 1, (action, forms.count())
        return forms

    def fields(form):
        return form.evaluate("f => Object.fromEntries(new FormData(f))")

    def send(action, data, status, page=manager, **override):
        url = form(action, page, data["target"]).get_attribute("action")
        response = page.request.post(origin + url, form=data | {"reason": "correction", "current": password} | override,
                                     max_redirects=0)
        assert response.status == status, (action, response.status, status)

    def apply(action, **params):
        send(action, fields(form(action)), 303, **params)

    for section, term in [("certifications", "sample-ai"), ("exam-versions", "2026"), ("questions", code)]:
        show(f"/admin/{section}?q={term}")
        if section == "exam-versions":
            expect(manager.get_by_role("list", name="資格一覧", exact=True)).to_be_visible()
            assert manager.locator(".admin-tree-toggle").count() >= 1
        else:
            assert manager.locator("li.list-group-item").count() >= 1
        assert learner.request.get(origin + "/admin/" + section).status == 401

    show(question_url)
    assert manager.request.get(origin + f"/admin/questions?cert={empty_cert}&id={question}").status == 404
    assert manager.request.post(origin + "/admin/questions/actions/publish").status in (403, 404)
    show(f"/admin/exam-versions?cert={cert}&id={old_exam}")
    apply("default-exam")
    show(f"/admin/exam-versions?cert={cert}&id={old_exam}")
    settings = fields(form("test-settings"))
    send("test-settings", settings, 422, enabled="1", count="7")
    send("test-settings", settings, 303, enabled="1", count="10")
    send("test-settings", settings, 409, enabled="0", count="20")
    assert query(f"SELECT test_enabled,default_test_count FROM exam_versions WHERE id={old_exam}") == "1\t10"
    show(f"/admin/exam-versions?cert={cert}&id={old_exam}")
    apply("stop-exam")
    assert query(f"SELECT default_exam_version_id IS NULL FROM certifications WHERE id={cert}") == "1"
    show(f"/admin/exam-versions?cert={cert}&id={exam}")
    apply("default-exam")
    show(f"/admin/certifications?cert={empty_cert}&id={empty_cert}")
    apply("stop-certification")

    # Use a separate member and the normal signed practice entry point.
    learning_origin = "http://127.0.0.1:" + os.environ.get("DEV008_HTTP_PORT", "8769")
    learner.context.add_cookies([{"url": learning_origin, "name": "cw_member",
                                  "value": json.loads((directory / "members.json").read_text())["other"]}])
    codes = {"certification_code": "sample-ai", "exam_version_code": "2026"}
    scope = "?" + urllib.parse.urlencode(codes)
    assert learner.goto(learning_origin + "/practice/setup" + scope).ok
    actor = learner.locator("input[name=actor]").input_value()

    def api(path, method="GET", payload=None, status=200):
        result = api_request(learner.context, learning_origin, path, method, payload, actor)
        assert result.status == status, (path, result.status, status, result.json().get("error"))
        return result.json().get("data")

    def start():
        session = api("/learning-sessions", "POST", codes | {"mode": "SINGLE_QUESTION", "question_code": code,
                                                            "question_count": 1, "operation_id": uuid4()})
        return "/learning-sessions/" + session["session_id"]

    def projection(answers, incorrect):
        assert api("/review/summary" + scope)["incorrect"] == incorrect
        assert learner.goto(learning_origin + "/mypage/statistics/sample-ai/2026").ok
        count = learner.locator("dt:text-is('累計回答数') + dd").first.inner_text().splitlines()[0]
        assert count == f"{answers} 件", count

    show(f"/admin/exam-versions?cert={cert}&id={exam}")
    apply("test-settings", enabled="0", count="10")
    mock_input = codes | {"mode": "MOCK_TEST", "question_count": 10, "accept_adjusted_count": True}
    api("/learning-sessions", "POST", mock_input | {"operation_id": uuid4()}, 409)
    show(f"/admin/exam-versions?cert={cert}&id={exam}")
    apply("test-settings", enabled="1", count="10")
    assert learner.goto(learning_origin + "/mock-test/setup" + scope).ok
    expect(learner.locator('[name="question_count"]')).to_have_value("10")
    adjusted = codes | {"mode": "MOCK_TEST", "question_count": 10, "operation_id": uuid4()}
    api("/learning-sessions", "POST", adjusted, 409)
    adjusted["accept_adjusted_count"] = True
    mock = api("/learning-sessions", "POST", adjusted)
    mock_path = "/learning-sessions/" + mock["session_id"]
    position = next(n for n in range(1, mock["question_count"] + 1)
                    if api(mock_path + f"/items/{n}")["item"]["question_code"] == code)
    choices = api(mock_path + f"/items/{position}")["item"]["choices"]
    correct = next(choice["id"] for choice in choices if choice["body"] == "正しい")
    state = api(mock_path + f"/drafts/{position}", "PUT", {"operation_id": uuid4(), "revision": mock["revision"],
                "selected_choice_ids": [correct], "confidence": "HIGH"})
    score = api(mock_path + "/submit", "POST", {"operation_id": uuid4(), "revision": state["revision"],
                                                "confirmed_unanswered": True})
    assert score["correct_count"] == 1 and score["domains"]
    pinned = start()
    item = api(pinned + "/items/1")["item"]
    assert item["question_version"] == 1
    show(question_url)
    show(question_url, second)
    new_form = fields(form("new-version"))
    params = {"change_type": "MINOR", "change_reason": "表記修正"}
    member_csrf = learner.locator('input[name="_csrfToken"]').first.input_value()
    send("new-version", new_form, 403, _csrfToken=member_csrf, **params)
    send("new-version", new_form, 401, current="invalid", **params)
    send("new-version", new_form, 409, exam=old_exam, **params)
    send("new-version", new_form, 404, cert=empty_cert, **params)
    # Submit the same displayed revision from independent administrator sessions.
    barrier = threading.Barrier(2)
    def submit(args):
        cookie, data = args
        request = urllib.request.Request(origin + "/admin/questions/actions/new-version",
                                         data=urllib.parse.urlencode(data).encode(), headers={"Cookie": cookie})
        barrier.wait(timeout=10)
        try:
            with urllib.request.urlopen(request, context=ssl.create_default_context(cafile=directory / "cert.pem")) as r:
                return r.status
        except urllib.error.HTTPError as error:
            return error.code

    requests = []
    for page, secret in [(manager, password), (second, second_password)]:
        cookie = "; ".join(c["name"] + "=" + c["value"] for c in page.context.cookies())
        data = fields(form("new-version", page)) | params | {"current": secret, "reason": "correction"}
        requests.append((cookie, data))
    with ThreadPoolExecutor(2) as pool:
        results = sorted(pool.map(submit, requests))
    assert results == [200, 409], results
    new, predecessor, state, inherits, reviewed = query(f"""SELECT id,predecessor_version_id,status,inherits_history,
        approved_quality_review_id IS NOT NULL FROM question_versions WHERE question_id={question} AND version_no=2""").split()
    assert (predecessor, state, inherits, reviewed) == (old, "DRAFT", "0", "0")
    assert query(f"SELECT COUNT(*) FROM exam_questions WHERE question_version_id={new}") == "0"
    show(question_url)
    draft = fields(form("edit-draft"))
    send("edit-draft", draft, 409, target=old, body="immutable")
    send("edit-draft", draft, 422, body="<b>不許可</b>")
    sql(container, "CREATE TRIGGER dev016_audit_fault BEFORE INSERT ON admin_audit_logs FOR EACH ROW "
                   "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='isolated audit fault'")
    try:
        send("edit-draft", draft, 503, body="rollback")
    finally:
        sql(container, "DROP TRIGGER dev016_audit_fault")
    assert query(f"SELECT body='rollback' FROM question_versions WHERE id={new}") == "0"
    edited = "検証用の架空問題（第2版）"
    ref = next(name for name in draft if name.startswith("references["))
    send("edit-draft", draft, 422, **{ref: ""})
    edit = form("edit-draft")
    edit.locator("..").locator("summary").click()
    edit.get_by_label("問題文", exact=True).fill(edited)
    edit.locator(f'input[name="{ref}"]').fill("修正版 第2節")
    edit.get_by_label("操作理由").select_option("correction")
    edit.get_by_label("本人のパスワード", exact=False).fill(password)
    edit.get_by_role("button").click()
    expect(manager.get_by_role("heading", name="版履歴・プレビュー")).to_be_visible()
    assert query(f"SELECT reference_location FROM question_version_sources WHERE question_version_id={new}") == "修正版 第2節"
    assert query(f"SELECT reference_location FROM question_version_sources WHERE question_version_id={old}") != "修正版 第2節"
    send("edit-draft", draft, 409, body="stale")
    assert query(f"SELECT body FROM question_versions WHERE id={new}") == edited
    assert edited not in learner.request.get(learning_origin + "/questions/" + code).text()
    assert api(pinned + "/items/1")["item"] == item

    # Simulate a subsequent approved minor release ONLY in the disposable fixture.
    # The application has no publish or replace action.
    sql(container, "START TRANSACTION;" + fictional_metadata(f"v.id={new}") + f"""
        UPDATE question_versions SET status='PUBLISHED',inherits_history=1 WHERE id={new};
        UPDATE exam_questions SET status='SUPERSEDED' WHERE id={inclusion};
        INSERT INTO exam_questions (exam_version_id,question_id,question_version_id,status,sort_order,
            suitability_verified_at,created,modified) SELECT exam_version_id,question_id,{new},'ACTIVE',sort_order,
            UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6) FROM exam_questions WHERE id={inclusion}; COMMIT;
    """)
    assert api(pinned + "/items/1")["item"] == item
    wrong = next(c["id"] for c in item["choices"] if c["body"] == "誤り")
    grade = api(pinned + "/answers", "POST", {"answer_id": uuid4(), "position": 1, "revision": item["revision"],
                                              "selected_choice_ids": [wrong], "confidence": "HIGH"})
    assert not grade["explanation"]["is_correct"]
    projection(2, 1)
    current = start()
    assert api(current + "/items/1")["item"]["question_version"] == 2
    show(question_url)
    # The selected exam now points at V2. The new scoring draft must not jump back to V1.
    active_form = fields(form("new-version"))
    send("new-version", active_form, 409, target=inclusion, **params)
    send("new-version", active_form, 303, change_type="SCORING", change_reason="採点条件の見直し")
    assert query(f"SELECT predecessor_version_id,change_type,inherits_history,status FROM question_versions "
                 f"WHERE question_id={question} AND version_no=3") == new + "\tSCORING\t0\tDRAFT"
    show(question_url)
    stop = fields(form("stop-version", target=old))
    send("stop-version", stop, 303, reason="serious")
    projection(0, 0)
    assert api(mock_path + "/result") == score
    assert learner.goto(learning_origin + "/mypage/history?session=" + pinned.split("/")[-1]).ok
    expect(learner.get_by_text("本文・選択肢・解説は表示できません", exact=False)).to_be_visible()
    assert query(f"SELECT COUNT(*),SUM(is_correct) FROM answers WHERE question_version_id={old}") == "2\t1"
    assert api(current + "/items/1")["item"]["question_version"] == 2
    show(question_url)
    current_inclusion = query(f"SELECT id FROM exam_questions WHERE question_version_id={new}")
    send("stop-inclusion", fields(form("stop-inclusion", target=current_inclusion)), 303)
    response = api_request(learner.context, learning_origin, current + "/items/1", actor=actor)
    assert response.status == 410 and edited not in response.text(), response.status
    assert not learner.request.get(learning_origin + "/questions/" + code).ok
    show(question_url)
    send("stop-version", fields(form("stop-version", target=new)), 303, reason="rights")
    assert query(f"SELECT content_hidden,score_invalidated_at IS NULL FROM question_versions WHERE id={new}") == "1\t1"
    show(question_url)
    send("stop-version", fields(form("stop-version", target=new)), 303, reason="serious")
    assert query(f"SELECT score_invalidated_at IS NOT NULL FROM question_versions WHERE id={new}") == "1"
    show(question_url)
    apply("stop-question")
    assert query(f"SELECT status FROM questions WHERE id={question}") == "SUSPENDED"
    assert query(f"SELECT COUNT(*) FROM admin_audit_logs WHERE action='edit-draft' AND result='OK' "
                 f"AND target_type='question_versions' AND target_id={new}") == "1"
    setup_media(container)
    sample, version = query("SELECT q.id,v.id FROM questions q JOIN question_versions v ON v.question_id=q.id "
                            "WHERE q.code='practice-example-1' AND v.version_no=1").split()
    show(f"/admin/questions?cert={cert}&id={sample}")
    asset = f"/admin/questions/media/{version}/problem-diagram"
    expect(manager.locator(f'img[src="{asset}"]')).to_have_attribute("alt", "問題図")
    check_external_popup(manager, manager.get_by_role("link", name="検証専用の架空根拠資料", exact=True),
                         "https://example.invalid/dev004", "noopener noreferrer")
    image = manager.request.get(origin + asset)
    assert image.ok and image.body() == (directory / "media/images/prompt.png").read_bytes()
    assert learner.request.get(origin + asset).status == 401
    for rejected in ("foreign-diagram", "stopped-diagram", "unapproved-video"):
        assert manager.request.get(origin + f"/admin/questions/media/{version}/{rejected}").status == 404
    print("PASS DEV-016 content forms, concurrent drafts, audit rollback, pinned answers, review, history and statistics")
    tree_manager = manager.context.new_page()
    tree_owner = second.context.new_page()
    try:
        verify_exam_tree(origin, container, tree_manager, tree_owner)
    finally:
        tree_manager.close()
        tree_owner.close()


def verify_exam_tree(origin, container, manager, owner):
    """CNT-112-I05 covers both paging levels, browser history and accessible SSR disclosures."""
    path = "/admin/exam-versions"
    fixture_code = "s047-security"
    fixture_name = "情報セキュリティ基礎認定"
    screenshots = os.environ.get("CNT112_I05_SCREENSHOTS")

    def query(statement):
        return sql(container, statement).strip()

    def url(**params):
        return origin + path + ("?" + urllib.parse.urlencode(params) if params else "")

    def show(browser_page=manager, **params):
        response = browser_page.goto(url(**params))
        assert response.ok, (browser_page.url, response.status, response.text()[:300])
        assert "no-store" in response.headers["cache-control"]

    def totals(certs, exams):
        expect(manager.get_by_text(f"該当資格 {certs}件", exact=True)).to_be_visible()
        expect(manager.get_by_text(f"該当試験版 {exams}件", exact=True)).to_be_visible()

    def no_overflow(page):
        assert page.evaluate("document.documentElement.scrollWidth <= innerWidth"), page.viewport_size

    def capture(page, prefix, state):
        if screenshots:
            destination = Path(screenshots) / f"{prefix}-{state}.png"
            destination.parent.mkdir(parents=True, exist_ok=True)
            page.mouse.move(0, 0)
            page.screenshot(path=destination, full_page=state in ("initial", "expanded", "paging"), animations="disabled")

    cert = query(f"""
        INSERT INTO certifications (code,name,status,created,modified)
        VALUES ('{fixture_code}','{fixture_name}','PUBLISHED',UTC_TIMESTAMP(),UTC_TIMESTAMP());
        SET @cert = LAST_INSERT_ID();
        INSERT INTO exam_versions (certification_id,code,name,status,test_enabled,created,modified) VALUES
        (@cert,'s047-2027','2027年2月対応版','PUBLISHED',1,UTC_TIMESTAMP(),UTC_TIMESTAMP()),
        (@cert,'s047-draft','次期試験版（準備中）','DRAFT',0,UTC_TIMESTAMP(),UTC_TIMESTAMP()),
        (@cert,'s047-archive','2026年度対応版','SUSPENDED',0,UTC_TIMESTAMP(),UTC_TIMESTAMP());
        UPDATE certifications SET default_exam_version_id=
            (SELECT id FROM exam_versions WHERE certification_id=@cert AND code='s047-2027') WHERE id=@cert;
        SELECT @cert;
    """)
    try:
        all_certs, all_exams = query(
            "SELECT (SELECT COUNT(*) FROM certifications),(SELECT COUNT(*) FROM exam_versions)"
        ).split()
        show(owner)
        show()
        totals(all_certs, all_exams)
        toggles = manager.locator(".admin-tree-toggle")
        opened = manager.locator('.admin-tree-toggle[aria-expanded="true"]')
        toggle = manager.locator(f"#certification-{cert}")
        leaves = manager.locator(".admin-tree-leaf")
        expect(opened).to_have_count(0)
        expect(leaves).to_have_count(0)
        expect(toggle).to_contain_text(fixture_code)
        expect(toggle).to_contain_text("公開中")
        expect(toggle).to_contain_text("試験版 3件")
        assert toggles.evaluate_all("rows => rows.map(row => row.value)") == query(
            "SELECT id FROM certifications ORDER BY name,id"
        ).splitlines()
        toggle.focus()
        expect(toggle).to_be_focused()
        assert toggle.evaluate("button => getComputedStyle(button).outlineStyle") == "solid"
        manager.keyboard.press("Enter")
        expect(toggle).to_have_attribute("aria-expanded", "true")
        expect(toggle).to_be_focused()
        panel = manager.locator("#" + toggle.get_attribute("aria-controls"))
        expect(panel.get_by_role("listitem")).to_have_count(3)
        published = panel.get_by_role("listitem").filter(has_text="s047-2027")
        for text in ("2027年2月対応版", "公開中", "標準版", "有効収録 0問", "演習可能 0問", "実力テスト 提供（20問）"):
            expect(published).to_contain_text(text)
        expect(panel.get_by_text("下書き（DRAFT）", exact=True)).to_be_visible()
        expect(panel.get_by_text("停止中（SUSPENDED）", exact=True)).to_be_visible()
        expect(panel.get_by_text("実力テスト 停止", exact=True)).to_have_count(2)
        manager.keyboard.press("Space")
        expect(toggle).to_have_attribute("aria-expanded", "false")
        expect(panel).to_be_hidden()
        toggle.click()
        toggles.filter(has_text="sample-ai").click()
        expect(opened).to_have_count(1)
        expect(toggle).to_have_attribute("aria-expanded", "false")
        seeded = leaves.filter(has_text="2026年度版")
        active_count = query("SELECT COUNT(*) FROM exam_questions i JOIN exam_versions e ON e.id=i.exam_version_id "
                             "JOIN certifications c ON c.id=e.certification_id "
                             "WHERE c.code='sample-ai' AND e.code='2026' AND i.status='ACTIVE'")
        expect(seeded).to_contain_text(f"有効収録 {active_count}問")
        available = re.search(r"演習可能 (\d+)問", seeded.inner_text())
        assert 0 < int(available[1]) < int(active_count)
        manager.go_back()
        expect(toggle).to_have_attribute("aria-expanded", "true")
        detail = published.get_by_role("link", name="2027年2月対応版の詳細を見る")
        detail_url = detail.get_attribute("href")
        detail.click()
        expect(manager.get_by_role("heading", name="2027年2月対応版", exact=True)).to_be_visible()
        manager.go_back()
        expect(detail).to_be_visible()
        foreign = query("SELECT id FROM certifications WHERE code='sample-ai'")
        assert manager.request.get(origin + detail_url.replace(f"cert={cert}&", f"cert={foreign}&")).status == 404

        for term in (fixture_name, fixture_code):
            show(q=term)
            totals(1, 3)
            expect(toggle).to_have_attribute("aria-expanded", "true")
            expect(leaves).to_have_count(3)
        for term in ("2027年2月対応版", "s047-2027", "s047-2027 2027年2月対応版",
                     "2027年2月対応版 " + fixture_name):
            show(q=term)
            totals(1, 1)
            expect(toggle).to_contain_text("該当 1件 / 全 3件")
            expect(leaves).to_have_count(1)
            expect(published).to_be_visible()
        toggle.click()
        expect(opened).to_have_count(0)
        expect(leaves).to_have_count(0)
        show(q="2027年2月対応版", expanded=foreign, examPage=2)
        expect(toggle).to_have_attribute("aria-expanded", "true")
        expect(leaves).to_have_count(1)
        for term in ("PUBLISHED", "停止中", "SUSPENDED", "DRAFT", "非公開"):
            show(q=term, expanded=cert)
            expect(toggle).to_have_attribute("aria-expanded", "true")
            expect(leaves).to_have_count(1)
        show(q="2026")
        assert toggles.count() > 1
        expect(opened).to_have_count(0)
        for invalid in ("?q[]=x", "?q=%FF", "?q=" + "あ" * 201, "?page=0", "?page[]=1", "?page=1000001",
                        "?expanded=-1", "?expanded[]=1", "?expanded=99999999999999999999",
                        "?examPage=0", "?examPage=1000001", "?examPage[]=2"):
            assert manager.request.get(url() + invalid).status == 422, invalid
        show(expanded=9223372036854775807, examPage=2)
        expect(opened).to_have_count(0)
        show(q="％_ <svg>", expanded=cert, page=9, examPage=2)
        totals(0, 0)
        expect(manager.get_by_text("該当する資格・試験版はありません。")).to_be_visible()
        expect(manager.locator("#q")).to_have_value("％_ <svg>")
        expect(manager.locator("main svg")).to_have_count(0)
        manager.get_by_role("link", name="クリア").click()
        expect(manager).to_have_url(url())
        expect(manager.locator("#q")).to_have_value("")
        expect(opened).to_have_count(0)

        for prefix, width, height in (("pc", 1366, 900), ("mobile", 390, 844)):
            manager.set_viewport_size({"width": width, "height": height})
            for state, params in (
                ("initial", {}), ("expanded", {"expanded": cert}),
                ("search", {"q": "2027年2月対応版"}), ("empty", {"q": "該当しない試験版"}),
            ):
                show(**params)
                no_overflow(manager)
                capture(manager, prefix, state)
        for width in (320, 1366):
            manager.set_viewport_size({"width": width, "height": 900})
            show(expanded=cert)
            manager.add_style_tag(content="html { font-size: 200%; }")
            no_overflow(manager)
            expect(published.get_by_role("link")).to_be_visible()

        batch_name = "S047 ページング検証"
        cert_values = ",".join(
            f"('s047-page-{i:02}', '{batch_name} {min(i, 50):02}', 'DRAFT', NOW(), NOW())" for i in range(52)
        )
        query("INSERT INTO certifications (code,name,status,created,modified) VALUES " + cert_values)
        parent_ids = query("SELECT id FROM certifications WHERE code LIKE 's047-page-%' ORDER BY name,id").splitlines()
        pinned, other = parent_ids[-2:]
        exam_values = ",".join(
            f"({pinned},'s047-child-{i:02}','2027年 演習版 {max(i, 1):02}','DRAFT',NOW(),NOW())" for i in range(52)
        )
        query("INSERT INTO exam_versions (certification_id,code,name,status,created,modified) VALUES " + exam_values)
        query(f"INSERT INTO exam_versions (certification_id,code,name,status,created,modified) "
              f"VALUES ({other},'s047-other','2026年 演習版','DRAFT',NOW(),NOW())")
        parent_nav = manager.get_by_role("navigation", name="資格のページ切り替え")
        child_nav = manager.get_by_role("navigation", name="試験版のページ切り替え")
        pinned_toggle = manager.locator(f"#certification-{pinned}")
        show(q=batch_name, expanded=pinned, examPage=2)
        totals(52, 53)
        expect(toggles).to_have_count(50)
        expect(opened).to_have_count(0)
        parent_nav.get_by_role("link", name="次へ").click()
        expect(toggles).to_have_count(2)
        assert toggles.evaluate_all("rows => rows.map(row => row.value)") == [pinned, other]
        expect(opened).to_have_count(0)
        pinned_toggle.click()
        expect(leaves).to_have_count(50)
        expect(leaves.first).to_contain_text("s047-child-51")
        expect(leaves.last).to_contain_text("s047-child-02")
        child_nav.get_by_role("link", name="次へ").click()
        expect(parent_nav).to_contain_text("2 / 2ページ")
        expect(child_nav).to_contain_text("2 / 2ページ")
        expect(pinned_toggle).to_have_attribute("aria-expanded", "true")
        expect(leaves).to_have_count(2)
        expect(leaves.first).to_contain_text("s047-child-00")
        expect(leaves.last).to_contain_text("s047-child-01")
        expect(manager.locator("#q")).to_have_value(batch_name)
        for prefix, width, height in (("pc", 1366, 900), ("mobile", 390, 844)):
            manager.set_viewport_size({"width": width, "height": height})
            no_overflow(manager)
            capture(manager, prefix, "paging")
        manager.go_back()
        expect(leaves).to_have_count(50)
        parent_nav.get_by_role("link", name="前へ").click()
        expect(toggles).to_have_count(50)
        expect(opened).to_have_count(0)
        manager.locator("#q").fill("2027年2月対応版")
        manager.get_by_role("button", name="検索", exact=True).click()
        expect(manager).to_have_url(url(q="2027年2月対応版"))
        expect(toggle).to_have_attribute("aria-expanded", "true")
        expect(leaves).to_have_count(1)
        show(q=batch_name, page=999, expanded=pinned, examPage=999)
        expect(parent_nav).to_contain_text("2 / 2ページ")
        expect(child_nav).to_contain_text("2 / 2ページ")
    finally:
        manager.set_viewport_size({"width": 320, "height": 740})
        query("UPDATE certifications SET default_exam_version_id=NULL WHERE code='s047-security';"
              "DELETE e FROM exam_versions e JOIN certifications c ON c.id=e.certification_id "
              "WHERE c.code='s047-security' OR c.code LIKE 's047-page-%';"
              "DELETE FROM certifications WHERE code='s047-security' OR code LIKE 's047-page-%'")
    print("PASS CNT-112-I05 SSR tree, keyword search, URL state, stable 50-row paging and Chromium layouts")
