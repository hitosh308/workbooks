"""DEV-016 administrator forms and learner projections on the same isolated database."""
from concurrent.futures import ThreadPoolExecutor
import json
import os
from pathlib import Path
import re
import ssl
import subprocess
import threading
import urllib.error
import urllib.parse
import urllib.request

from playwright.sync_api import expect

from browser import api_request, check_external_popup, fictional_metadata, sql, uuid4
from required_badges import check as check_badge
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
        exam_tabs = {"edit-exam": "basic", "test-settings": "practice",
                     "default-exam": "publication", "stop-exam": "publication"}
        if status == 303 and action in exam_tabs:
            location = urllib.parse.urlsplit(response.headers["location"])
            assert location.path == "/admin/exam-versions"
            assert urllib.parse.parse_qs(location.query) == {
                "cert": [data["cert"]], "id": [data["id"]], "tab": [exam_tabs[action]],
            }

    def apply(action, **params):
        send(action, fields(form(action)), 303, **params)

    for section, term in [("certifications", "sample-ai"), ("exam-versions", "2026"), ("questions", code)]:
        show(f"/admin/{section}?q={term}")
        if section in ("exam-versions", "questions"):
            expect(manager.get_by_role("list", name="資格一覧", exact=True)).to_be_visible()
            assert manager.locator(".admin-tree-toggle").count() >= 1
            if section == "questions":
                toggle = manager.locator(f"#exam-{exam}")
                if toggle.get_attribute("aria-expanded") == "false":
                    toggle.click()
                expect(manager.get_by_text(code, exact=True)).to_be_visible()
        else:
            assert manager.locator("li.list-group-item").count() >= 1
        assert learner.request.get(origin + "/admin/" + section).status == 401

    show(question_url)
    expect(manager.get_by_role("navigation", name="問題の管理項目").locator("[aria-current=page]")).to_have_text("問題一覧")
    assert manager.request.get(origin + f"/admin/questions?cert={empty_cert}&id={question}").status == 404
    assert manager.request.post(origin + "/admin/questions/actions/publish").status in (403, 404)
    detail_url = f"/admin/exam-versions?cert={cert}&id={old_exam}"
    show(detail_url)
    tabs = manager.get_by_role("navigation", name="試験版の管理項目")
    expect(tabs.get_by_role("link", name="基本情報", exact=True)).to_have_attribute("aria-current", "page")
    expect(manager.get_by_role("heading", name="出題範囲・知識項目")).to_have_count(0)
    expect(form("edit-exam")).to_be_hidden()
    assert form("edit-exam").locator('input[name="code"]').count() == 0

    query(f"""
        INSERT INTO exam_domains (exam_version_id,code,name,status,created,modified)
        VALUES ({old_exam},'scope-fixture','検証専用の架空分野','PUBLISHED',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6));
        SET @scope_domain = LAST_INSERT_ID();
        INSERT INTO exam_domains (exam_version_id,parent_id,code,name,status,created,modified)
        VALUES ({old_exam},@scope_domain,'scope-child','検証専用の下位分野','DRAFT',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6));
        SET @scope_child = LAST_INSERT_ID();
        INSERT INTO exam_domain_knowledge_items (exam_domain_id,knowledge_item_id)
        SELECT @scope_child,id FROM knowledge_items WHERE code='dev004-example-knowledge';
        INSERT INTO exam_version_sources
            (exam_version_id,exam_domain_id,source_id,reference_location,purpose,created,modified)
        SELECT {old_exam},@scope_child,id,'第1節','SCOPE',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)
        FROM sources WHERE code='dev004-example-source';
        INSERT INTO exam_version_sources
            (exam_version_id,source_id,reference_location,purpose,created,modified)
        SELECT {old_exam},id,'全体の参照箇所','SCOPE',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)
        FROM sources WHERE code='dev004-example-source';
    """)
    qualification_url = f"/admin/certifications?cert={cert}&id={cert}&exam={old_exam}"
    scope_url = origin + detail_url + "&panel=scope"
    for suffix in ("", "&tab=scope", "&tab=practice", "&tab=publication", "&panel=scope", "&panel=materials"):
        assert learner.request.get(origin + detail_url + suffix).status == 401
        wrong = f"/admin/exam-versions?cert={empty_cert}&id={old_exam}"
        assert manager.request.get(origin + wrong + suffix).status == 404

    def scope(page):
        expect(page.get_by_role("heading", name="出題範囲・知識項目")).to_be_visible()
        expect(page.get_by_role("heading", name="検証専用の架空分野")).to_be_visible()
        child = page.locator("section").filter(
            has=page.get_by_role("heading", name="検証専用の下位分野", exact=True)
        )
        expect(child.get_by_text("上位分野 検証専用の架空分野")).to_be_visible()
        expect(child.get_by_text("検証専用の架空知識項目", exact=True)).to_be_visible()
        expect(child.get_by_text("第1節 · SCOPE")).to_be_visible()
        overall = page.locator("section").filter(has=page.get_by_role("heading", name="試験版全体の根拠資料"))
        expect(overall.get_by_text("全体の参照箇所 · SCOPE")).to_be_visible()
        return child.get_by_role("link", name="検証専用の架空根拠資料")

    screens = os.environ.get("IMP_ADM_003_D_SCREENSHOTS")
    if screens:
        Path(screens).mkdir(parents=True, exist_ok=True)

    def capture(screen, width):
        assert manager.evaluate("document.documentElement.scrollWidth <= innerWidth"), (screen, width)
        if screens:
            manager.mouse.move(0, 0)
            manager.screenshot(path=Path(screens) / f"{screen}-{width}.png", full_page=True, animations="disabled")

    original_viewport = manager.viewport_size
    for width in (320, 390, 1280):
        manager.set_viewport_size({"width": width, "height": 800})
        show(f"/admin/exam-versions?q=sample-ai&expanded={cert}")
        edition = manager.get_by_role("link", name="2025年度版の詳細を見る")
        counts = edition.locator("xpath=../..").inner_text()
        included = re.search(r"有効収録 (\d+)問", counts)[1]
        available = re.search(r"演習可能 (\d+)問", counts)[1]
        capture("list", width)
        edition.click()
        expect(tabs.get_by_role("link")).to_have_count(4)
        for key, label, actions in (
            ("basic", "基本情報", ["edit-exam"]),
            ("scope", "出題範囲", []),
            ("practice", "演習設定", ["test-settings"]),
            ("publication", "公開管理", ["default-exam", "stop-exam"]),
        ):
            tab = tabs.get_by_role("link", name=label, exact=True)
            tab.click()
            expect(tab).to_have_attribute("aria-current", "page")
            expect(manager.locator("main h2").first).to_have_text("2025年度版")
            expect(manager.locator("main code").first).to_have_text("sample-ai")
            forms = manager.locator('main form[action*="/actions/"]')
            assert forms.evaluate_all('forms => forms.map(form => form.action.split("/").at(-1))') == actions
            if key == "scope":
                scope(manager)
                expect(manager.get_by_role("link", name="問題管理の一括登録へ")).to_have_attribute(
                    "href", f"/admin/imports?cert={cert}&exam={old_exam}"
                )
            elif key == "practice":
                expect(manager.locator('dt:text-is("有効収録問題数") + dd')).to_have_text(f"{included}問")
                expect(manager.locator('dt:text-is("演習可能問題数") + dd')).to_have_text(f"{available}問")
            elif key == "publication":
                expect(manager.get_by_role("link", name="問題管理の品質・公開管理へ")).to_have_attribute(
                    "href", f"/admin/quality?cert={cert}&exam={old_exam}"
                )
            capture(key, width)

    tabs.get_by_role("link", name="出題範囲", exact=True).click()
    link = manager.get_by_role("link", name="出題範囲を別タブで参照")
    expect(link).to_have_attribute("rel", "noopener noreferrer")
    original_url = manager.url
    with manager.expect_popup() as popup:
        link.click()
    reference = popup.value
    expect(reference).to_have_url(scope_url)
    assert reference.evaluate("window.opener === null")
    expect(reference.get_by_role("navigation", name="試験版の管理項目")).to_have_count(0)
    expect(reference.locator("main form")).to_have_count(0)
    check_external_popup(reference, scope(reference), "https://example.invalid/dev004", rel="noopener noreferrer")
    reference.get_by_role("link", name="出題範囲の管理タブへ戻る").click()
    expect(reference).to_have_url(original_url)
    reference.close()
    expect(manager).to_have_url(original_url)

    question_screens = os.environ.get("IMP_ADM_003_E_SCREENSHOTS")
    if question_screens:
        Path(question_screens).mkdir(parents=True, exist_ok=True)
    question_tabs = manager.get_by_role("navigation", name="問題の管理項目")
    for width in (320, 390, 1280):
        manager.set_viewport_size({"width": width, "height": 800})
        show(detail_url + "&tab=scope")
        manager.get_by_role("link", name="問題管理の一括登録へ").click()
        for panel, label in (("imports", "一括登録"), ("quality", "品質・公開管理"), ("questions", "問題一覧")):
            tab = question_tabs.get_by_role("link", name=label, exact=True)
            if panel != "imports":
                tab.click()
            expect(tab).to_have_attribute("aria-current", "page")
            expect(question_tabs.get_by_role("link")).to_have_count(4)
            sidebar = manager.locator('aside nav [aria-current="page"]')
            assert sidebar.evaluate_all("links => links.map(a => a.pathname)") == ["/admin/questions"] * 2
            if panel == "questions":
                expect(manager.locator(f"#exam-{old_exam}")).to_have_attribute("aria-expanded", "true")
            else:
                expect(manager.get_by_text("対象試験版", exact=True)).to_be_visible()
                assert urllib.parse.parse_qs(urllib.parse.urlsplit(manager.url).query) == {
                    "cert": [cert], "exam": [old_exam],
                }
            assert manager.evaluate("document.documentElement.scrollWidth <= innerWidth"), (panel, width)
            if question_screens:
                manager.screenshot(path=Path(question_screens) / f"{panel}-{width}.png", animations="disabled")

    for panel in ("imports", "quality"):
        scope_params = f"cert={cert}&exam={old_exam}"
        assert learner.request.get(origin + f"/admin/{panel}?{scope_params}").status == 401
        assert manager.request.get(origin + f"/admin/{panel}?cert={empty_cert}&exam={old_exam}").status == 404
        assert manager.request.get(origin + f"/admin/{panel}?exam={old_exam}").status == 422
    show(detail_url + "&tab=publication")
    manager.get_by_role("link", name="問題管理の品質・公開管理へ").click()
    expect(question_tabs.get_by_role("link", name="品質・公開管理")).to_have_attribute("aria-current", "page")
    manager.get_by_role("link", name="対象指定を解除").click()
    expect(manager).to_have_url(origin + "/admin/quality")

    show(detail_url)
    manager.get_by_role("link", name="資格管理の試験指標・日程へ").click()
    expect(manager).to_have_url(origin + qualification_url + "&tab=exam")
    for label, kind in (("試験指標を管理", "metrics"), ("試験日程を管理", "schedule")):
        manager.get_by_role("link", name=label).click()
        expect(manager).to_have_url(origin + f"/admin/catalog/{cert}/{old_exam}/{kind}")
        expect(manager.get_by_role("navigation", name="資格の管理項目")).to_have_count(1)
        expect(tabs).to_have_count(0)
        manager.go_back()
    show(detail_url)
    manager.get_by_role("link", name="資格管理の教材へ").click()
    expect(manager).to_have_url(origin + qualification_url + "&tab=materials")
    manager.get_by_role("link", name="対応教材の関連付け・解除").click()
    expect(manager).to_have_url(origin + detail_url + "&panel=materials")
    expect(manager.get_by_role("navigation", name="資格の管理項目").get_by_role("link", name="教材")).to_have_attribute(
        "aria-current", "page"
    )
    expect(tabs).to_have_count(0)
    manager.get_by_role("link", name="教材・販売先を管理").click()
    expect(manager).to_have_url(origin + f"/admin/catalog/{cert}/{old_exam}/materials")
    expect(tabs).to_have_count(0)

    show(detail_url + "&tab=publication", second)
    expect(form("stop-exam", second)).to_be_hidden()
    manager.set_viewport_size(original_viewport)
    show(detail_url)
    basics = fields(form("edit-exam"))
    check_badge(form("edit-exam").locator('[name="name"]'))
    check_badge(form("edit-exam").locator('[name="valid_from"]'), visible=False)
    check_badge(form("edit-exam").locator('[name="valid_to"]'), visible=False)
    send("edit-exam", basics, 404, cert=empty_cert)
    send("edit-exam", basics, 409, id=exam)
    send("edit-exam", basics, 409, target=exam)
    send("edit-exam", basics, 403, _csrfToken="invalid")
    send("edit-exam", basics, 401, current="invalid")
    send("edit-exam", basics, 422, name="")
    send("edit-exam", basics, 422, valid_from="2025-02-29")
    send("edit-exam", basics, 422, valid_from="2025-12-31", valid_to="2025-01-01")
    send("edit-exam", basics, 303, name="隔離確認版", valid_from="2025-02-01", valid_to="2025-12-31", code="tampered")
    assert query(f"SELECT CONCAT_WS(':',code,name,valid_from,valid_to) FROM exam_versions WHERE id={old_exam}") == (
        "2025:隔離確認版:2025-02-01:2025-12-31"
    )
    send("edit-exam", basics, 409, name="古いフォーム")
    show(detail_url)
    apply("edit-exam", name=basics["name"], valid_from=basics["valid_from"], valid_to=basics["valid_to"])
    show(detail_url)
    assert query(f"SELECT COUNT(*) FROM admin_audit_logs WHERE action='edit-exam' AND result='OK' "
                 f"AND target_type='exam_versions' AND target_id={old_exam}") == "2"
    show(detail_url + "&tab=publication")
    apply("default-exam")
    show(detail_url + "&tab=publication")
    expect(manager.locator('dt:text-is("標準試験版") + dd')).to_have_text("指定あり")
    show(detail_url + "&tab=practice")
    settings = fields(form("test-settings"))
    check_badge(form("test-settings").locator('[name="enabled"]'))
    check_badge(form("test-settings").locator('[name="count"]'))
    send("test-settings", settings, 422, enabled="1", count="7")
    send("test-settings", settings, 303, enabled="1", count="10")
    send("test-settings", settings, 409, enabled="0", count="20")
    assert query(f"SELECT test_enabled,default_test_count FROM exam_versions WHERE id={old_exam}") == "1\t10"
    show(detail_url + "&tab=publication")
    apply("stop-exam")
    show(detail_url + "&tab=publication")
    expect(manager.locator('dt:text-is("試験版の公開状態") + dd')).to_contain_text("停止中")
    expect(manager.locator('form[action$="/actions/stop-exam"]')).to_have_count(0)
    assert query(f"SELECT default_exam_version_id IS NULL FROM certifications WHERE id={cert}") == "1"
    show(f"/admin/exam-versions?cert={cert}&id={exam}&tab=publication")
    apply("default-exam")
    show(f"/admin/certifications?cert={empty_cert}&id={empty_cert}&tab=publication")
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

    show(f"/admin/exam-versions?cert={cert}&id={exam}&tab=practice")
    apply("test-settings", enabled="0", count="10")
    mock_input = codes | {"mode": "MOCK_TEST", "question_count": 10, "accept_adjusted_count": True}
    api("/learning-sessions", "POST", mock_input | {"operation_id": uuid4()}, 409)
    show(f"/admin/exam-versions?cert={cert}&id={exam}&tab=practice")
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
    for name in ("body", "explanation", ref):
        check_badge(edit.locator(f'[name="{name}"]'))
    check_badge(edit.locator('textarea[name^="choices"][name$="[explanation]"]').first, visible=False)
    edit.get_by_label("問題文", exact=True).fill(edited)
    edit.locator(f'input[name="{ref}"]').fill("修正版 第2節")
    edit.get_by_role("button").click()
    dialog = manager.get_by_role("dialog")
    dialog.get_by_label("操作理由").select_option("correction")
    dialog.get_by_label("現在のパスワード").fill(password)
    with manager.expect_response(lambda response: response.request.method == "POST") as saved:
        dialog.get_by_role("button", name="下書きを保存").click()
    assert saved.value.status == 303, saved.value.text()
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
    sample_url = f"/admin/questions?cert={cert}&id={sample}"
    show(sample_url)
    asset = f"/admin/questions/media/{version}/problem-diagram"
    expect(manager.locator(f'img[src="{asset}"]')).to_have_attribute("alt", "問題図")
    check_external_popup(manager, manager.get_by_role("link", name="検証専用の架空根拠資料", exact=True),
                         "https://example.invalid/dev004", "noopener noreferrer")
    source_settings = manager.get_by_role("link", name="公開リンク設定", exact=True).first.get_attribute("href")
    csrf = next(cookie["value"] for cookie in manager.context.cookies(origin)
                if cookie["name"] == "__Host-workbooks-admin-csrf")
    assert learner.request.get(origin + source_settings).status == 401
    show(source_settings)
    expect(manager.get_by_role("link", name="https://example.invalid/dev004")).to_be_visible()
    expect(manager.get_by_label("公開リンクURL", exact=True)).to_have_count(0)
    show(source_settings, second)
    link_form = second.locator(f'form[action="{source_settings}"]')
    original = fields(link_form) | {"reason": "rights", "current": second_password}
    public = original | {"public_url": "https://example.invalid/authorized", "link_conditions": "入口ページのみ",
                         "link_basis": "公式掲載条件を確認"}
    assert manager.request.post(origin + source_settings, form=public | {
        "_csrfToken": csrf, "current": password,
    }, max_redirects=0).status == 403
    assert second.request.post(origin + source_settings, form=original | {"public_url": public["public_url"]},
                               max_redirects=0).status == 422
    assert second.request.post(origin + source_settings, form=public, max_redirects=0).status == 303
    assert second.request.post(origin + source_settings, form=original, max_redirects=0).status == 409
    show(source_settings, second)
    expect(second.get_by_label("公開リンクURL", exact=True)).to_have_value(public["public_url"])
    cleared = original | {"revision": link_form.locator('input[name="revision"]').input_value()}
    assert second.request.post(origin + source_settings, form=cleared, max_redirects=0).status == 303
    show(sample_url)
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
        verify_question_tree(origin, container, tree_manager, tree_owner)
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
        if "status" in params:
            params["status[]"] = params.pop("status")
        return origin + path + ("?" + urllib.parse.urlencode(params, doseq=True) if params else "")

    def show(browser_page=manager, **params):
        response = browser_page.goto(url(**params))
        assert response.ok, (browser_page.url, response.status, response.text()[:300])
        assert "no-store" in response.headers["cache-control"]

    def totals(certs, exams, filtered=True):
        for label, matching, total in (("資格", certs, all_certs), ("試験版", exams, all_exams)):
            suffix = f" / 全 {total}件" if filtered else ""
            expect(manager.get_by_text(f"該当{label} {matching}件{suffix}", exact=True)).to_be_visible()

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
        totals(all_certs, all_exams, filtered=False)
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

        verify_exam_status_filter(manager, query, show, totals, cert, fixture_name, fixture_code)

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
        all_certs, all_exams = int(all_certs) + 52, int(all_exams) + 53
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
        expect(manager).to_have_url(url(q="2027年2月対応版", status=["DRAFT", "PUBLISHED", "SUSPENDED"]))
        expect(toggle).to_have_attribute("aria-expanded", "true")
        expect(leaves).to_have_count(1)
        show(q=batch_name, page=999, expanded=pinned, examPage=999)
        expect(parent_nav).to_contain_text("2 / 2ページ")
        expect(child_nav).to_contain_text("2 / 2ページ")

        query("INSERT INTO exam_versions (certification_id,code,name,status,created,modified) "
              "SELECT id,'s047-page-extra','2027年 演習版','DRAFT',NOW(),NOW() FROM certifications "
              f"WHERE code LIKE 's047-page-%' AND id NOT IN ({pinned},{other})")
        query(f"INSERT INTO exam_versions (certification_id,code,name,status,created,modified) "
              f"VALUES ({pinned},'s047-page-published','公開版','PUBLISHED',NOW(),NOW())")
        all_exams += 51
        show(q=batch_name, status=["DRAFT", "SUSPENDED"])
        totals(52, 103)
        expect(toggles).to_have_count(50)
        parent_nav.get_by_role("link", name="次へ").click()
        expect(toggles).to_have_count(2)
        totals(52, 103)
        pinned_toggle.click()
        expect(pinned_toggle).to_contain_text("該当 52件 / 全 53件")
        expect(leaves).to_have_count(50)
        child_nav.get_by_role("link", name="次へ").click()
        expect(leaves).to_have_count(2)
        expect(parent_nav).to_contain_text("2 / 2ページ")
        expect(child_nav).to_contain_text("2 / 2ページ")
        expect(manager.locator("#q")).to_have_value(batch_name)
        expect(manager.locator("#exam-version-status-filter summary")).to_contain_text("2件選択")
        totals(52, 103)
        pinned_toggle.click()
        expect(opened).to_have_count(0)
        expect(manager.locator("#exam-version-status-filter summary")).to_contain_text("2件選択")
        pinned_toggle.click()
        expect(child_nav).to_contain_text("1 / 2ページ")
        manager.get_by_role("link", name="クリア").click()
        expect(manager).to_have_url(url())
        expect(opened).to_have_count(0)
        expect(parent_nav).to_contain_text("1 / 2ページ")
        expect(manager.locator("#exam-version-status-filter summary")).to_contain_text("すべて")
        measure_exam_tree_queries(batch_name, pinned)
    finally:
        manager.set_viewport_size({"width": 320, "height": 740})
        query("UPDATE certifications SET default_exam_version_id=NULL WHERE code='s047-security';"
              "DELETE e FROM exam_versions e JOIN certifications c ON c.id=e.certification_id "
              "WHERE c.code='s047-security' OR c.code LIKE 's047-page-%';"
              "DELETE FROM certifications WHERE code='s047-security' OR code LIKE 's047-page-%'")
    print("PASS CNT-112-I05 SSR tree, keyword search, URL state, stable 50-row paging and Chromium layouts")


def capture_status_filter(page, prefix, state):
    screenshots = os.environ.get("CNT112_I12_SCREENSHOTS")
    if screenshots:
        destination = Path(screenshots) / f"{prefix}-{state}.png"
        destination.parent.mkdir(parents=True, exist_ok=True)
        page.mouse.move(0, 0)
        page.screenshot(path=destination, full_page=True, animations="disabled")


def verify_exam_status_filter(manager, query, show, totals, cert, fixture_name, fixture_code):
    query(f"UPDATE certifications SET status='SUSPENDED' WHERE id={cert}")
    dropdown = manager.locator("#exam-version-status-filter")
    summary = dropdown.locator("summary")
    boxes = dropdown.locator('input[name="status[]"]')
    search = manager.get_by_role("button", name="検索", exact=True)
    toggle = manager.locator(f"#certification-{cert}")
    leaves = manager.locator(".admin-tree-leaf")
    codes = ["DRAFT", "PUBLISHED", "SUSPENDED"]
    selected_values = lambda: boxes.evaluate_all("inputs => inputs.filter(input => input.checked).map(input => input.value)")
    show()
    initial_url = manager.url
    initial_rows = manager.locator(".admin-tree-toggle").count()
    empty_cert = query("SELECT id FROM certifications WHERE code='sample-stopped'")
    expect(manager.locator(f"#certification-{empty_cert}")).to_contain_text("試験版 0件")
    expect(summary).to_have_text("試験版ステータス すべて")
    assert selected_values() == codes
    summary.focus()
    manager.keyboard.press("Enter")
    expect(dropdown).to_have_attribute("open", "")
    for label in ("下書き（DRAFT）", "公開中（PUBLISHED）", "停止中（SUSPENDED）"):
        expect(dropdown.get_by_role("checkbox", name=label)).to_be_checked()
    manager.keyboard.press("Tab")
    expect(dropdown.get_by_role("button", name="すべて選択")).to_be_focused()
    manager.keyboard.press("Tab")
    expect(dropdown.get_by_role("button", name="絞り込み解除")).to_be_focused()
    manager.keyboard.press("Space")
    assert selected_values() == []
    manager.keyboard.press("Tab")
    expect(boxes.first).to_be_focused()
    manager.keyboard.press("Space")
    assert selected_values() == ["DRAFT"]
    summary.focus()
    manager.keyboard.press("Space")
    expect(dropdown).not_to_have_attribute("open", "")
    expect(summary).to_have_text("試験版ステータス 1件選択")
    assert manager.url == initial_url
    expect(manager.locator(".admin-tree-toggle")).to_have_count(initial_rows)

    for action, values in (("すべて選択", codes), ("絞り込み解除", [])):
        summary.click()
        dropdown.get_by_role("button", name=action).click()
        assert selected_values() == values
        search.click()
        expect(summary).to_have_text("試験版ステータス すべて")
        expect(manager.locator(".admin-tree-toggle")).to_have_count(initial_rows)
        expect(manager.locator(f"#certification-{empty_cert}")).to_be_visible()
        expect(manager.locator('.admin-tree-toggle[aria-expanded="true"]')).to_have_count(0)

    for status, exam in zip(codes, ("s047-draft", "s047-2027", "s047-archive")):
        expected = query(f"SELECT COUNT(DISTINCT certification_id),COUNT(*) FROM exam_versions WHERE status='{status}'")
        certs, exams = expected.split()
        show(status=[status])
        totals(certs, exams)
        expect(manager.locator(f"#certification-{empty_cert}")).to_have_count(0)
        if int(certs) == 1:
            expect(toggle).to_have_attribute("aria-expanded", "true")
        else:
            toggle.click()
        expect(toggle).to_contain_text("停止中（SUSPENDED）")
        expect(leaves).to_have_count(1)
        expect(leaves.first).to_contain_text(exam)
        expect(leaves.first).to_contain_text(f"（{status}）")

    for term in (fixture_name, fixture_code):
        show(q=term, status=["DRAFT", "PUBLISHED"])
        totals(1, 2)
        expect(toggle).to_contain_text("該当 2件 / 全 3件")
        expect(toggle).to_have_attribute("aria-expanded", "true")
        expect(leaves).to_have_count(2)
        expect(leaves.filter(has_text="s047-archive")).to_have_count(0)
    toggle.focus()
    manager.keyboard.press("Space")
    expect(toggle).to_have_attribute("aria-expanded", "false")
    expect(summary).to_contain_text("2件選択")
    expect(manager.locator("#q")).to_have_value(fixture_code)
    manager.keyboard.press("Enter")
    expect(toggle).to_have_attribute("aria-expanded", "true")
    expect(leaves).to_have_count(2)
    show(q="s047-2027", status=["DRAFT", "PUBLISHED"])
    totals(1, 1)
    expect(leaves.first).to_contain_text("s047-2027")
    show(q="s047-2027", status=["DRAFT", "SUSPENDED"])
    totals(0, 0)
    expect(manager.get_by_text("該当する資格・試験版はありません。")).to_be_visible()
    for invalid in ("status=DRAFT", "status[]=REVIEWING", "status[]=draft", "status[]=", "status[key]=DRAFT",
                    "status[1]=DRAFT", "status[][]=DRAFT", "status[]=DRAFT&status[]=PUBLISHED&status[]=SUSPENDED&status[]=DRAFT"):
        response = manager.request.get(initial_url + "?" + invalid)
        assert response.status == 422, invalid
        assert "試験版ステータスを確認してください。" in response.text()

    for prefix, width, height in (("pc", 1366, 900), ("mobile", 390, 844)):
        manager.set_viewport_size({"width": width, "height": height})
        show()
        capture_status_filter(manager, prefix, "initial")
        summary.click()
        capture_status_filter(manager, prefix, "dropdown")
        dropdown.get_by_role("checkbox", name="停止中（SUSPENDED）").uncheck()
        search.click()
        expect(summary).to_have_text("試験版ステータス 2件選択")
        expected = query("SELECT COUNT(DISTINCT certification_id),COUNT(*) FROM exam_versions "
                         "WHERE status IN ('DRAFT','PUBLISHED')")
        totals(*expected.split())
        capture_status_filter(manager, prefix, "multi-status")
        manager.locator("#q").fill(fixture_code)
        search.click()
        totals(1, 2)
        expect(leaves).to_have_count(2)
        capture_status_filter(manager, prefix, "keyword-status")
        assert manager.evaluate("document.documentElement.scrollWidth <= innerWidth"), prefix

    for width in (320, 1366):
        manager.set_viewport_size({"width": width, "height": 900})
        show(q=fixture_code, status=["DRAFT", "PUBLISHED"])
        manager.add_style_tag(content="html { font-size: 200%; }")
        summary.click()
        expect(dropdown.get_by_role("button", name="絞り込み解除")).to_be_visible()
        assert manager.evaluate("document.documentElement.scrollWidth <= innerWidth"), width
    query(f"UPDATE certifications SET status='PUBLISHED' WHERE id={cert}")
    print("PASS CNT-112-I12 exam status controls, OR/AND, totals, validation, keyboard and Chromium layouts")


def measure_exam_tree_queries(keyword, cert):
    result = subprocess.check_output(["php", "-r", r"""
        require 'vendor/autoload.php';
        require 'config/bootstrap.php';
        $db = Cake\Datasource\ConnectionManager::get('default');
        $logger = new class extends Psr\Log\AbstractLogger {
            public array $queries = [];
            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->queries[] = (string)$message;
            }
        };
        $db->getDriver()->setLogger($logger);
        $catalog = new App\Service\Admin\ContentCatalog($db, Cake\Datasource\FactoryLocator::get('Table'));
        $out = [];
        foreach ([[0,1],[(int)$argv[2],1],[(int)$argv[2],2]] as [$cert,$page]) {
            $logger->queries = [];
            $rows = $catalog->examVersionTree($argv[1], 2, $cert, $page, ['DRAFT', 'SUSPENDED']);
            $out[] = [count($logger->queries), count($rows['certifications']), count($rows['exams']), $logger->queries];
        }
        echo json_encode($out, JSON_THROW_ON_ERROR);
    """, keyword, cert], text=True)
    measured = json.loads(result)
    assert [row[:3] for row in measured] == [[2, 2, 0], [5, 2, 50], [5, 2, 2]], measured
    for _, _, leaves, statements in measured:
        assert all("exam_questions" not in sql for sql in statements[:2])
        if leaves:
            assert "LIMIT 50 OFFSET" in statements[2]
            assert "GROUP BY i.exam_version_id" in statements[3]
    print("PASS CNT-112-I12 exam tree SQL counts: collapsed 2, expanded 5 (50 or 2 exams)")


def verify_question_tree(origin, container, manager, owner):
    """S049 uses the same authenticated browser and isolated MySQL as the DEV-016 forms."""
    path = origin + "/admin/questions"
    screenshots = os.environ.get("CNT112_I06_SCREENSHOTS")

    def query(statement):
        return sql(container, statement).strip()

    def show(browser_page=manager, **params):
        if "status" in params:
            params["status[]"] = params.pop("status")
        response = browser_page.goto(path + ("?" + urllib.parse.urlencode(params, doseq=True) if params else ""))
        assert response.ok, (browser_page.url, response.status, response.text()[:300])
        assert "no-store" in response.headers["cache-control"]

    def totals(certifications, exams, questions, filtered=True):
        for label, expected, count, unit in (
            ("資格", certifications, all_certs, "件"),
            ("試験版", exams, all_exams, "件"),
            ("問題", questions, all_questions, "問"),
        ):
            suffix = f" / 全 {count}{unit}" if filtered else ""
            expect(manager.get_by_text(f"該当{label} {expected}{unit}{suffix}", exact=True)).to_be_visible()

    def capture(prefix, state):
        assert manager.evaluate("document.documentElement.scrollWidth <= innerWidth"), manager.viewport_size
        if screenshots:
            destination = Path(screenshots) / f"{prefix}-{state}.png"
            destination.parent.mkdir(parents=True, exist_ok=True)
            manager.mouse.move(0, 0)
            manager.screenshot(path=destination, full_page=state != "paging", animations="disabled")

    statuses = ("DRAFT", "REVIEWING", "REJECTED", "VERIFIED", "APPROVED", "PUBLISHED", "SUSPENDED", "ARCHIVED")
    cert, first, second, other, foreign = query("""
        INSERT INTO certifications (code,name,status,created,modified) VALUES
        ('s049-main','S049 生成AI基礎認定','PUBLISHED',NOW(),NOW()),
        ('s049-other','S049 管理ステータス検証','DRAFT',NOW(),NOW()),
        ('s049-empty','S049 問題未登録資格','SUSPENDED',NOW(),NOW());
        SET @cert=(SELECT id FROM certifications WHERE code='s049-main');
        SET @other=(SELECT id FROM certifications WHERE code='s049-other');
        SET @empty=(SELECT id FROM certifications WHERE code='s049-empty');
        INSERT INTO exam_versions (certification_id,code,name,status,created,modified) VALUES
        (@cert,'s049-2027','S049 2027年2月対応版','PUBLISHED',NOW(),NOW()),
        (@cert,'s049-2026','S049 2026年対応版','SUSPENDED',NOW(),NOW()),
        (@other,'s049-state','S049 状態確認版','DRAFT',NOW(),NOW()),
        (@empty,'s049-none','S049 問題未登録版','DRAFT',NOW(),NOW());
        SET @first=(SELECT id FROM exam_versions WHERE certification_id=@cert AND code='s049-2027');
        SET @second=(SELECT id FROM exam_versions WHERE certification_id=@cert AND code='s049-2026');
        SET @foreign=(SELECT id FROM exam_versions WHERE certification_id=@other AND code='s049-state');
        INSERT INTO questions (certification_id,code,status,created,modified) VALUES
        (@cert,'S049-Q001','PUBLISHED',NOW(),NOW()), (@cert,'S049-Q002','SUSPENDED',NOW(),NOW()),
        (@cert,'S049-Q003','DRAFT',NOW(),NOW()), (@cert,'S049-Q004','PUBLISHED',NOW(),NOW()),
        (@cert,'S049-Q005','DRAFT',NOW(),NOW());
        SET @q1=(SELECT id FROM questions WHERE code='S049-Q001');
        SET @q2=(SELECT id FROM questions WHERE code='S049-Q002');
        SET @q3=(SELECT id FROM questions WHERE code='S049-Q003');
        SET @q4=(SELECT id FROM questions WHERE code='S049-Q004');
        SET @knowledge=(SELECT MIN(id) FROM knowledge_items);
        INSERT INTO question_versions
          (question_id,version_no,knowledge_item_id,question_type,body,explanation,difficulty,shuffle_enabled,
           status,content_hidden,content_hash,management_title,created,modified)
        VALUES
        (@q1,3,@knowledge,'SINGLE','以前の問題文 トークナイザー','解説','BASIC',0,
         'PUBLISHED',0,UNHEX(SHA2('q1v1',256)),'旧版だけの管理タイトル',NOW(),NOW()),
        (@q2,1,@knowledge,'SINGLE','制限された本文の例','解説','BASIC',0,
         'SUSPENDED',1,UNHEX(SHA2('q2v1',256)),'制限されたタイトルの例',NOW(),NOW()),
        (@q3,1,@knowledge,'SINGLE',CONCAT('**未収録の安全な本文** [参照](https://example.invalid/hidden-url) ',
           '&lt;img src=x onerror=alert&gt; ',REPEAT('長いテキスト',80)),'解説','BASIC',0,
         'REVIEWING',0,UNHEX(SHA2('q3v1',256)),NULL,NOW(),NOW()),
        (@q4,1,@knowledge,'SINGLE','## 生成AIの基本的な特徴','解説','BASIC',0,
         'PUBLISHED',0,UNHEX(SHA2('q4v1',256)),'',NOW(),NOW()),
        (@q1,2,@knowledge,'SINGLE','以前の版','解説','BASIC',0,
         'ARCHIVED',0,UNHEX(SHA2('q1v0',256)),NULL,NOW(),NOW());
        SET @v1=(SELECT id FROM question_versions WHERE question_id=@q1 AND version_no=3);
        SET @v2=(SELECT id FROM question_versions WHERE question_id=@q2 AND version_no=1);
        SET @v3=(SELECT id FROM question_versions WHERE question_id=@q3 AND version_no=1);
        SET @v4=(SELECT id FROM question_versions WHERE question_id=@q4 AND version_no=1);
        SET @older=(SELECT id FROM question_versions WHERE question_id=@q1 AND version_no=2);
        INSERT INTO question_versions
          (question_id,version_no,knowledge_item_id,question_type,body,explanation,difficulty,shuffle_enabled,
           status,content_hash,management_title,created,modified)
        VALUES (@q1,4,@knowledge,'SINGLE','新版の問題文','解説','BASIC',0,
         'DRAFT',UNHEX(SHA2('q1v2',256)),'ハルシネーションとは',NOW(),NOW());
        SET @draft=(SELECT id FROM question_versions WHERE question_id=@q1 AND version_no=4);
        INSERT INTO exam_questions
          (exam_version_id,question_id,question_version_id,status,sort_order,created,modified)
        VALUES (@first,@q1,@v1,'ACTIVE',1,NOW(),NOW()), (@first,@q1,@older,'SUPERSEDED',1,NOW(),NOW()),
        (@first,@q1,@draft,'DRAFT',1,NOW(),NOW()), (@second,@q1,@v1,'SUPERSEDED',1,NOW(),NOW()),
        (@second,@q2,@v2,'SUSPENDED',2,NOW(),NOW()), (@first,@q4,@v4,'ACTIVE',2,NOW(),NOW()),
        (@foreign,@q3,@v3,'DRAFT',10,NOW(),NOW());
        SELECT @cert,@first,@second,@other,@foreign;
    """).split()

    query("INSERT INTO questions (certification_id,code,status,created,modified) VALUES " + ",".join(
        f"({other},'S049-STATUS-{status}','DRAFT',NOW(),NOW())" for status in statuses))
    query(f"""
        INSERT INTO question_versions
          (question_id,version_no,knowledge_item_id,question_type,body,explanation,difficulty,shuffle_enabled,
           status,content_hash,created,modified)
        SELECT q.id,1,(SELECT MIN(id) FROM knowledge_items),'SINGLE','ステータス検証','解説','BASIC',0,
           SUBSTRING(q.code,13),UNHEX(SHA2(q.code,256)),NOW(),NOW()
        FROM questions q WHERE q.certification_id={other};
        INSERT INTO exam_questions
          (exam_version_id,question_id,question_version_id,status,sort_order,created,modified)
        SELECT {foreign},q.id,v.id,'DRAFT',q.id,NOW(),NOW()
        FROM questions q JOIN question_versions v ON v.question_id=q.id WHERE q.certification_id={other};
    """)
    all_certs, all_exams, all_questions = query(
        "SELECT (SELECT COUNT(*) FROM certifications),(SELECT COUNT(*) FROM exam_versions),"
        "(SELECT COUNT(*) FROM questions)"
    ).split()
    cert_toggle = manager.locator(f"#certification-{cert}")
    other_toggle = manager.locator(f"#certification-{other}")
    first_toggle = manager.locator(f"#exam-{first}")
    second_toggle = manager.locator(f"#exam-{second}")
    virtual = manager.locator("#exam-unassigned")
    opened = manager.locator('.admin-tree-toggle[aria-expanded="true"]')
    leaves = manager.locator(".admin-tree-leaf")
    dropdown = manager.locator("#question-status-filter")
    status_boxes = dropdown.get_by_role("checkbox")
    search = manager.get_by_role("button", name="検索", exact=True)
    show(owner)
    show()
    if os.environ.get("CNT112_I12_SCREENSHOTS"):
        viewport = manager.viewport_size
        for prefix, width, height in (("pc", 1366, 900), ("mobile", 390, 844)):
            manager.set_viewport_size({"width": width, "height": height})
            show()
            dropdown.locator("summary").click()
            capture_status_filter(manager, prefix, "questions")
        manager.set_viewport_size(viewport)
        show()
    totals(all_certs, all_exams, all_questions, filtered=False)
    expect(opened).to_have_count(0)
    expect(leaves).to_have_count(0)
    expect(cert_toggle).to_contain_text("S049 生成AI基礎認定")
    expect(cert_toggle).to_contain_text("s049-main")
    expect(cert_toggle).to_contain_text("公開中")
    expect(cert_toggle).to_contain_text("問題 " + query(f"SELECT COUNT(*) FROM questions WHERE certification_id={cert}") + "問")

    cert_toggle.focus()
    assert cert_toggle.evaluate("button => getComputedStyle(button).outlineStyle") == "solid"
    manager.keyboard.press("Enter")
    expect(cert_toggle).to_be_focused()
    expect(cert_toggle).to_have_attribute("aria-expanded", "true")
    expect(first_toggle).to_contain_text("S049 2027年2月対応版")
    expect(first_toggle).to_contain_text("s049-2027")
    expect(first_toggle).to_contain_text("公開中")
    expect(first_toggle).to_contain_text("問題 " + query(
        f"SELECT COUNT(DISTINCT question_id) FROM exam_questions WHERE exam_version_id={first}"
    ) + "問")
    expect(second_toggle).to_contain_text("停止中")
    expect(virtual).to_contain_text("問題 2問")
    expect(leaves).to_have_count(0)
    first_toggle.focus()
    manager.keyboard.press("Space")
    expect(first_toggle).to_be_focused()
    expect(first_toggle).to_have_attribute("aria-expanded", "true")
    expect(manager.locator("#" + first_toggle.get_attribute("aria-controls"))).to_be_visible()
    expect(leaves).to_have_count(2)
    split = leaves.filter(has_text="S049-Q001")
    for text in ("ハルシネーションとは", "最新版 第4版", "下書き", "問題版数 3版", "有効収録版 第3版"):
        expect(split).to_contain_text(text)
    expect(leaves.filter(has_text="S049-Q004")).to_contain_text("生成AIの基本的な特徴")
    split.get_by_role("link", name="S049-Q001の詳細を見る").click()
    expect(manager.get_by_role("heading", name=re.compile("S049-Q001"))).to_be_visible()
    manager.go_back()
    expect(first_toggle).to_have_attribute("aria-expanded", "true")
    second_toggle.click()
    expect(opened).to_have_count(2)
    expect(first_toggle).to_have_attribute("aria-expanded", "false")
    expect(split).to_contain_text("有効収録なし")
    hidden = leaves.filter(has_text="S049-Q002")
    expect(hidden).to_contain_text("停止中")
    expect(hidden).to_contain_text("本文非表示")
    expect(hidden).to_contain_text("有効収録なし")
    expect(hidden).not_to_contain_text("制限された")
    other_toggle.click()
    expect(opened).to_have_count(1)
    expect(cert_toggle).to_have_attribute("aria-expanded", "false")
    expect(virtual).to_have_count(0)
    show(expanded=cert, exam=foreign)
    expect(opened).to_have_count(1)
    expect(leaves).to_have_count(0)
    virtual.click()
    expect(virtual).to_have_attribute("aria-expanded", "true")
    expect(leaves).to_have_count(2)
    excerpt = leaves.filter(has_text="S049-Q003")
    expect(excerpt).to_contain_text("未収録の安全な本文")
    expect(excerpt).to_contain_text("…")
    expect(excerpt).not_to_contain_text("**")
    expect(excerpt).not_to_contain_text("example.invalid")
    expect(excerpt.locator("img")).to_have_count(0)
    expect(leaves.filter(has_text="S049-Q005")).to_contain_text("問題版未登録")

    for term in ("S049 生成AI基礎認定", "s049-main"):
        show(q=term)
        totals(1, 2, 5)
        expect(cert_toggle).to_have_attribute("aria-expanded", "true")
        expect(opened).to_have_count(1)
    for term in ("S049 2027年2月対応版", "s049-2027"):
        show(q=term)
        totals(1, 1, 2)
        expect(first_toggle).to_have_attribute("aria-expanded", "true")
        expect(second_toggle).to_have_count(0)
        expect(virtual).to_have_count(0)
        expect(leaves).to_have_count(2)
    first_toggle.click()
    expect(first_toggle).to_have_attribute("aria-expanded", "false")
    expect(leaves).to_have_count(0)
    cert_toggle.click()
    expect(opened).to_have_count(0)
    for term in ("S049-Q001", "ハルシネーションとは", "トークナイザー", "旧版だけの管理タイトル",
                 "S049-Q001 S049 生成AI基礎認定 PUBLISHED"):
        show(q=term)
        totals(1, 2, 1)
        assert first_toggle.count() == second_toggle.count() == 1
        expect(first_toggle).to_contain_text("該当 1問 / 全 2問")
    for status in statuses:
        show(q="S049-STATUS", status=[status])
        totals(1, 1, 1)
        expect(leaves).to_have_count(1)
        expect(leaves.first).to_contain_text(f"S049-STATUS-{status}")
    for term in ("PUBLISHED", "ARCHIVED"):
        show(q=term, status=["DRAFT"], expanded=cert, exam=first)
        expect(split).to_be_visible()
    show(q="s049-2027", status=["DRAFT"])
    totals(1, 1, 1)
    expect(split).to_be_visible()
    show(q="s049-2027", status=["PUBLISHED"])
    totals(1, 1, 1)
    expect(leaves.first).to_contain_text("S049-Q004")
    show(q="S049-Q003", status=["REVIEWING"])
    totals(1, 0, 1)
    expect(virtual).to_have_attribute("aria-expanded", "true")
    show(q="S049-Q005", status=list(statuses))
    totals(1, 0, 1)
    dropdown.locator("summary").click()
    dropdown.get_by_role("button", name="絞り込み解除").click()
    search.click()
    totals(1, 0, 1)
    expect(leaves.first).to_contain_text("問題版未登録")

    for invalid in ("q[]=x", "q=%FF", "q=" + "あ" * 201, "page=0", "page[]=1", "page=1000001",
                    "expanded=-1", "expanded[]=1", "expanded=99999999999999999999",
                    "examPage=0", "examPage=1000001", "exam[]=2", "exam=UNASSIGNED",
                    "questionPage[]=1", "questionPage=1000001", "status=DRAFT", "status[]=INVALID",
                    "status[0][]=DRAFT", "status[4]=DRAFT", "status[]=DRAFT&" * 8 + "status[]=DRAFT"):
        assert manager.request.get(path + "?" + invalid).status == 422, invalid
    show(q="％_ <svg>", expanded=cert, page=9, examPage=2, questionPage=2)
    totals(0, 0, 0)
    expect(manager.get_by_text("該当する問題はありません。")).to_be_visible()
    expect(manager.locator("#q")).to_have_value("％_ <svg>")
    expect(manager.locator("main svg")).to_have_count(0)
    manager.get_by_role("link", name="クリア").click()
    expect(manager).to_have_url(path)
    expect(opened).to_have_count(0)

    for prefix, width, height in (("pc", 1366, 900), ("mobile", 390, 844)):
        manager.set_viewport_size({"width": width, "height": height})
        for state, params in (
            ("initial", {}), ("certification", {"expanded": cert}), ("exam", {"expanded": cert, "exam": first}),
            ("versions", {"expanded": cert, "exam": first, "q": "s049-2027", "status": ["DRAFT"]}),
            ("unassigned", {"expanded": cert, "exam": "unassigned"}), ("empty", {"q": "該当しない問題"}),
        ):
            show(**params)
            if state == "unassigned":
                virtual.scroll_into_view_if_needed()
            capture(prefix, state)
        show(expanded=cert, exam=first)
        dropdown.locator("summary").focus()
        manager.keyboard.press("Enter")
        expect(dropdown).to_have_attribute("open", "")
        expect(status_boxes).to_have_count(8)
        dropdown.get_by_role("button", name="絞り込み解除").click()
        assert not any(box.is_checked() for box in status_boxes.all())
        dropdown.get_by_role("button", name="すべて選択").click()
        assert all(box.is_checked() for box in status_boxes.all())
        capture(prefix, "status")
        dropdown.get_by_role("button", name="絞り込み解除").click()
        draft_box = dropdown.get_by_role("checkbox", name="下書き", exact=False)
        draft_box.focus()
        manager.keyboard.press("Space")
        expect(draft_box).to_be_checked()
        dropdown.get_by_role("checkbox", name="公開中", exact=False).check()
        expect(dropdown.locator("summary")).to_contain_text("2件選択")
        expect(manager.locator("#q")).to_have_value("")
        expect(opened).to_have_count(2)
        manager.locator("#q").fill("s049-2027")
        search.click()
        totals(1, 1, 2)
        expect(first_toggle).to_have_attribute("aria-expanded", "true")
        expect(leaves).to_have_count(2)
        capture(prefix, "search")
        first_toggle.click()
        expect(dropdown.locator("summary")).to_contain_text("2件選択")
        expect(leaves).to_have_count(0)
        manager.go_back()
        expect(leaves).to_have_count(2)
    for width in (320, 1366):
        manager.set_viewport_size({"width": width, "height": 900})
        show(expanded=cert, exam=first)
        dropdown.locator("summary").click()
        manager.add_style_tag(content="html { font-size: 200%; }")
        assert manager.evaluate("document.documentElement.scrollWidth <= innerWidth"), width
        expect(split.get_by_role("link")).to_be_visible()

    verify_question_tree_pages(query, show, capture, manager, leaves, opened)
    print("PASS CNT-112-I06 question tree, totals, history, search, status, disclosures and paging")


def verify_question_tree_pages(query, show, capture, manager, leaves, opened):
    batch = "S049-PAGE"
    query("INSERT INTO certifications (code,name,status,created,modified) VALUES " + ",".join(
        f"('{batch}-C{i:02}','{batch} {min(i, 49):02}','DRAFT',NOW(),NOW())" for i in range(52)
    ))
    parent_ids = query(f"SELECT id FROM certifications WHERE code LIKE '{batch}-C%' ORDER BY name,id").splitlines()
    pinned, other = parent_ids[-2:]
    query("INSERT INTO exam_versions (certification_id,code,name,status,created,modified) VALUES " + ",".join(
        f"({pinned},'{batch}-E{i:02}','{batch} 試験版 {max(i, 2):02}','DRAFT',NOW(),NOW())" for i in range(52)
    ))
    first = query(f"SELECT id FROM exam_versions WHERE certification_id={pinned} AND code='{batch}-E00'")
    last = query(f"SELECT id FROM exam_versions WHERE certification_id={pinned} AND code='{batch}-E01'")
    query(f"""
        INSERT INTO questions (certification_id,code,status,created,modified)
        SELECT c.id,REPLACE(c.code,'-C','-Q'),'DRAFT',NOW(),NOW() FROM certifications c
        WHERE c.code LIKE '{batch}-C%';
    """)
    query("INSERT INTO questions (certification_id,code,status,created,modified) VALUES " + ",".join(
        f"({pinned},'{batch}-L{i:02}','DRAFT',NOW(),NOW())" for i in range(51)
    ))
    query(f"""
        INSERT INTO question_versions
          (question_id,version_no,knowledge_item_id,question_type,body,explanation,difficulty,shuffle_enabled,
           status,content_hash,created,modified)
        SELECT q.id,1,(SELECT MIN(id) FROM knowledge_items),'SINGLE','ページング検証','解説','BASIC',0,
           'DRAFT',UNHEX(SHA2(q.code,256)),NOW(),NOW() FROM questions q WHERE q.code LIKE '{batch}-%';
        INSERT INTO exam_questions
          (exam_version_id,question_id,question_version_id,status,sort_order,created,modified)
        SELECT e.id,q.id,v.id,'DRAFT',q.id,NOW(),NOW()
        FROM exam_versions e JOIN questions q ON q.certification_id=e.certification_id
        JOIN question_versions v ON v.question_id=q.id
        WHERE e.certification_id={pinned} AND (e.id={first} OR q.code='{batch}-Q50');
    """)
    # Use current database totals after seeding the paging data.
    show(q=batch, status=["DRAFT", "REVIEWING"], expanded=pinned, examPage=2, exam=last, questionPage=2)
    expect(manager.get_by_text(re.compile(r"^該当資格 52件 / 全 "))).to_be_visible()
    expect(manager.get_by_text(re.compile(r"^該当試験版 52件 / 全 "))).to_be_visible()
    expect(manager.get_by_text(re.compile(r"^該当問題 103問 / 全 "))).to_be_visible()
    parents = manager.locator(".admin-tree-toggle[name=expanded]")
    folders = manager.locator(".admin-tree-toggle[name=exam]")
    parent_nav = manager.get_by_role("navigation", name="資格のページ切り替え")
    folder_nav = manager.get_by_role("navigation", name="試験版のページ切り替え")
    leaf_nav = manager.get_by_role("navigation", name="問題のページ切り替え")
    expect(parents).to_have_count(50)
    assert parents.evaluate_all("rows => rows.map(row => row.value)") == parent_ids[:50]
    expect(opened).to_have_count(0)
    parent_nav.get_by_role("link", name="次へ").click()
    expect(parents).to_have_count(2)
    assert parents.evaluate_all("rows => rows.map(row => row.value)") == [pinned, other]
    manager.locator(f"#certification-{pinned}").click()
    expect(folders).to_have_count(50)
    expect(folders.first).to_contain_text(f"{batch}-E51")
    expect(folders.last).to_contain_text(f"{batch}-E00")
    manager.locator(f"#exam-{first}").click()
    expect(leaves).to_have_count(50)
    assert leaves.locator("strong").all_text_contents() == [f"{batch}-L{i:02}" for i in range(50)]
    leaf_nav.get_by_role("link", name="次へ").click()
    expect(parent_nav).to_contain_text("2 / 2ページ")
    expect(folder_nav).to_contain_text("1 / 2ページ")
    expect(leaf_nav).to_contain_text("2 / 2ページ")
    expect(manager.locator("#question-status-filter summary")).to_contain_text("2件選択")
    expect(leaves).to_have_count(2)
    assert leaves.locator("strong").all_text_contents() == [f"{batch}-L50", f"{batch}-Q50"]
    for prefix, width, height in (("pc", 1366, 900), ("mobile", 390, 844)):
        manager.set_viewport_size({"width": width, "height": height})
        leaf_nav.scroll_into_view_if_needed()
        capture(prefix, "paging")
    folder_nav.get_by_role("link", name="次へ").click()
    expect(folders).to_have_count(2)
    expect(folders.first).to_contain_text(f"{batch}-E01")
    expect(folders.last).to_contain_text(f"{batch}-E02")
    expect(leaves).to_have_count(0)
    manager.go_back()
    expect(leaf_nav).to_contain_text("2 / 2ページ")
    expect(leaves).to_have_count(2)
    manager.locator(f"#certification-{other}").click()
    expect(opened).to_have_count(1)
    expect(folders).to_have_count(1)
    expect(leaves).to_have_count(0)
    show(q=batch, page=999, expanded=pinned, examPage=999, exam=last, questionPage=999)
    expect(folder_nav).to_contain_text("2 / 2ページ")
    expect(leaves).to_have_count(1)
    expect(manager.locator("#q")).to_have_value(batch)
    manager.get_by_role("link", name="クリア").click()
    expect(opened).to_have_count(0)

    measure_question_tree_queries(batch, pinned, first)


def measure_question_tree_queries(keyword, cert, exam):
    """Count statements at the read service boundary using Cake's existing query logger."""
    result = subprocess.check_output(["php", "-r", """
        require 'vendor/autoload.php';
        require 'config/bootstrap.php';
        $db = Cake\\Datasource\\ConnectionManager::get('default');
        $logger = new class extends Psr\\Log\\AbstractLogger {
            public array $queries = [];
            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->queries[] = (string)$message;
            }
        };
        $db->getDriver()->setLogger($logger);
        $tree = new App\\Service\\Admin\\QuestionTree($db);
        $out = [];
        foreach ([[null,null,1],[(int)$argv[2],null,1],[(int)$argv[2],(int)$argv[3],1],
                  [(int)$argv[2],(int)$argv[3],2]] as [$cert,$exam,$page]) {
            $logger->queries = [];
            $rows = $tree->browse($argv[1], [], 2, $cert, 1, $exam, $page);
            $out[] = [count($logger->queries), count($rows['certifications']), count($rows['exams']),
                      count($rows['questions']), implode("\\n", $logger->queries)];
        }
        echo json_encode($out, JSON_THROW_ON_ERROR);
    """, keyword, cert, exam], text=True)
    measured = json.loads(result)
    assert [row[:4] for row in measured] == [[2, 2, 0, 0], [3, 2, 50, 0], [4, 2, 50, 50], [4, 2, 50, 2]]
    for amount, _, _, leaf_count, statements in measured:
        assert (" question_page AS " in statements) == (leaf_count > 0)
        assert "question_choices" not in statements and "question_version_media" not in statements
        assert "question_version_sources" not in statements and ".explanation" not in statements
    print("PASS CNT-112-I06 catalog SQL counts: collapsed 2, certification 3, exam 4 (50 and 2 questions)")
