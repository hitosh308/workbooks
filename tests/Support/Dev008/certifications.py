"""Exercise the certification editor on the isolated MySQL and Chromium runner."""
import json
import os
from pathlib import Path
import subprocess
from urllib.parse import urlencode
from uuid import uuid4

from playwright.sync_api import expect

from browser import api_request, mysql, sql
from required_badges import check as check_badge

CATEGORY_IDS = "category_ids[]"


def fields(page, password):
    values = page.locator("main form").evaluate(f"""form => {{
        const data = new FormData(form);
        return {{...Object.fromEntries(data), "{CATEGORY_IDS}": data.getAll("{CATEGORY_IDS}")}};
    }}""")
    return values | {"current": password, "reason": "correction"}


def post(page, url, data, status):
    response = page.request.post(url, data=urlencode(data, doseq=True),
                                 headers={"Content-Type": "application/x-www-form-urlencoded"}, max_redirects=0)
    assert response.status == status, (url, response.status, response.text()[:1500])
    assert "no-store" in response.headers["cache-control"]
    return response


def concurrently(page, *requests):
    return page.evaluate("""async requests => Promise.all(requests.map(async ([url, body]) => {
        const response = await fetch(url, {method: 'POST', body: new URLSearchParams(body)});
        return response.status;
    }))""", [[url, urlencode(data, doseq=True)] for url, data in requests])


def categories(page, codes):
    return [page.get_by_role("checkbox", name=code).get_attribute("value") for code in codes]


def layout(page, screen):
    for width in (320, 390, 1280):
        page.set_viewport_size({"width": width, "height": 900})
        assert page.evaluate("document.documentElement.scrollWidth <= window.innerWidth"), (screen, width)
        if folder := os.environ.get("DEV008_SCREENSHOTS"):
            page.screenshot(path=Path(folder) / f"imp-adm-003-b-{screen}-{width}.png", full_page=True)


def verify(origin, container, owner, password, admin, anonymous, member):
    base = origin + "/admin/certifications"
    create = base + "/create"
    code = "certification-editor-test"
    public, draft, stopped = ("editor-field-public", "editor-field-draft", "editor-field-stopped")
    sql(container, "INSERT INTO categories (code,name,sort_order,status,icon_key,created,modified) VALUES "
        f"('{public}','隔離公開分野',1,'PUBLISHED','ai',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)),"
        f"('{draft}','隔離下書き分野',2,'DRAFT',NULL,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)),"
        f"('{stopped}','隔離停止分野',3,'SUSPENDED',NULL,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))")
    field_id = sql(container, f"SELECT id FROM categories WHERE code='{public}'").strip()
    sql(container, f"UPDATE categories SET parent_id={field_id} WHERE code='{draft}'")

    assert anonymous.goto(base).status == 401 and anonymous.goto(create).status == 401
    assert anonymous.goto(origin + "/admin/login").ok
    anonymous_csrf = anonymous.locator('[name="_csrfToken"]').first.input_value()
    assert admin.goto(base).ok
    expect(admin.get_by_role("link", name="資格を登録")).to_have_count(0)
    assert admin.goto(create).status == 403
    assert admin.goto(origin + "/admin/imports").ok
    admin_csrf = admin.locator('[name="_csrfToken"]').first.input_value()

    assert owner.goto(base).ok
    expect(owner.locator('aside a[href="/admin/categories"]').first).to_have_text("分野管理")
    layout(owner, "list")
    owner.get_by_role("link", name="資格を登録").click()
    assert owner.url == create
    owner.get_by_label("資格コード").fill(code)
    owner.get_by_label("資格名").fill("隔離試験用 情報活用資格")
    owner.get_by_label("概要").fill("情報の整理と活用に必要な基礎知識を確認する架空の資格です。")
    owner.get_by_label("主催団体").fill("架空資格試験委員会")
    owner.get_by_label("公式サイトURL").fill("https://exam.invalid/guide")
    public_box = owner.get_by_role("checkbox", name=public)
    draft_box = owner.get_by_role("checkbox", name=draft)
    expect(public_box.locator("..").locator("[data-category-icon=ai]")).to_be_visible()
    expect(draft_box.locator("..")).to_contain_text("親分野 隔離公開分野")
    expect(draft_box.locator("..")).to_contain_text("表示順 2")
    expect(draft_box.locator("..")).to_contain_text("下書き")
    expect(owner.get_by_role("checkbox", name=stopped).locator("..")).to_contain_text("公開停止")
    layout(owner, "create")
    owner.set_viewport_size({"width": 320, "height": 900})
    public_box.focus()
    owner.keyboard.press("Space")
    expect(public_box).to_be_checked()
    draft_box.check()
    owner.get_by_role("checkbox", name=stopped).check()
    valid = fields(owner, password)
    post(anonymous, create, valid | {"_csrfToken": anonymous_csrf}, 401)
    post(admin, create, valid | {"_csrfToken": admin_csrf}, 403)
    post(owner, create, {key: value for key, value in valid.items() if key != "_csrfToken"}, 403)
    post(owner, create, valid | {"current": "wrong"}, 401)
    for changes in (
        {"code": "search"}, {"code": "-invalid"}, {"name": "　 "}, {"name": "名" * 256},
        {"description": "説" * 12001}, {"organization": "団" * 256}, {"reason": ""},
        {"official_url": "http://exam.invalid"}, {"official_url": "https://exam.invalid/" + "x" * 2048},
        {"official_url": "https://user@exam.invalid"}, {CATEGORY_IDS: ["0", "complete"]},
        {CATEGORY_IDS: ["abc", "complete"]}, {CATEGORY_IDS: ["9223372036854775808", "complete"]},
        {CATEGORY_IDS: ["99999999", "complete"]}, {CATEGORY_IDS: [field_id, field_id, "complete"]},
        {CATEGORY_IDS: [field_id]}, {CATEGORY_IDS: []},
    ):
        post(owner, create, valid | changes, 422)
    assert sql(container, f"SELECT COUNT(*) FROM certifications WHERE code='{code}'").strip() == "0"

    owner.get_by_role("button", name="下書きで登録").click()
    dialog = owner.get_by_role("dialog")
    dialog.get_by_label("操作理由").select_option("correction")
    dialog.get_by_label("現在のパスワード").fill(password)
    with owner.expect_navigation(wait_until="domcontentloaded") as saved:
        dialog.get_by_role("button", name="下書きで登録").click()
    assert saved.value.ok, owner.locator("main").inner_text()
    detail = owner.url
    assert "/admin/certifications?" in detail
    cert_id = sql(container, f"SELECT id FROM certifications WHERE code='{code}'").strip()

    def row():
        return sql(container, f"SELECT name,description,organization,official_url,status,default_exam_version_id "
                              f"FROM certifications WHERE id={cert_id}").strip()

    def memberships(target=cert_id):
        return sql(container, "SELECT c.code FROM certification_categories cc JOIN categories c ON c.id=cc.category_id "
                              f"WHERE cc.certification_id={target} ORDER BY c.code").splitlines()

    assert row().endswith("DRAFT\tNULL")
    assert memberships() == [draft, public, stopped]
    assert sql(container, f"SELECT COUNT(*) FROM exam_versions WHERE certification_id={cert_id}").strip() == "0"
    assert anonymous.goto(origin + "/certifications/" + code).status == 404
    assert anonymous.goto(origin + "/categories/" + public).ok
    expect(anonymous.locator(f'main a[href="/certifications/{code}"]')).to_have_count(0)
    assert admin.goto(detail).ok
    expect(admin.get_by_role("heading", name="関連分野")).to_be_visible()
    expect(admin.get_by_text("架空資格試験委員会")).to_be_visible()
    expect(admin.get_by_role("link", name="基本情報・関連分野を編集")).to_have_count(0)
    expect(admin.get_by_role("link", name="資格紹介情報を管理")).to_be_visible()
    post(owner, create, valid, 409)

    owner.get_by_role("link", name="基本情報・関連分野を編集").click()
    edit = base + "/edit/" + cert_id
    assert owner.url == edit
    assert anonymous.goto(edit).status == 401 and admin.goto(edit).status == 403
    assert owner.goto(base + "/edit/0").status == 404
    assert owner.goto(edit).ok
    expect(owner.locator('[name="code"]')).to_have_count(0)
    for category in (public, draft, stopped):
        expect(owner.get_by_role("checkbox", name=category)).to_be_checked()
    layout(owner, "edit")
    original = row()
    chosen = categories(owner, [public, stopped])
    updated = fields(owner, password) | {"name": "編集した隔離資格", "description": "<script>隔離</script>",
                                        "organization": "", CATEGORY_IDS: [*chosen, "complete"]}
    post(admin, edit, updated | {"_csrfToken": admin_csrf}, 403)
    post(anonymous, edit, updated | {"_csrfToken": anonymous_csrf}, 401)
    post(owner, edit, updated | {"code": "changed-code"}, 422)
    post(owner, edit, {key: value for key, value in updated.items() if key != "revision"}, 409)
    post(owner, edit, {key: value for key, value in updated.items() if key != "organization"}, 422)
    post(owner, edit, {key: value for key, value in updated.items() if key != CATEGORY_IDS}, 422)
    post(owner, edit, updated | {CATEGORY_IDS: ["complete"]}, 422)
    post(owner, edit, updated | {"confirm_clear": "1"}, 422)
    assert row() == original and memberships() == [draft, public, stopped]

    trigger = "editor_reject_relation_delete"
    sql(container, f"CREATE TRIGGER {trigger} BEFORE DELETE ON certification_categories FOR EACH ROW "
                   "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='isolated relationship write failure'")
    try:
        post(owner, edit, updated, 503)
    finally:
        sql(container, f"DROP TRIGGER {trigger}")
    assert row() == original and memberships() == [draft, public, stopped]
    trigger = "editor_reject_audit"
    sql(container, f"CREATE TRIGGER {trigger} BEFORE INSERT ON admin_audit_logs FOR EACH ROW "
                   "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='isolated audit write failure'")
    try:
        post(owner, edit, updated, 503)
    finally:
        sql(container, f"DROP TRIGGER {trigger}")
    assert row() == original and memberships() == [draft, public, stopped]

    post(owner, edit, updated, 303)
    assert row().startswith("編集した隔離資格\t<script>隔離</script>\tNULL\t")
    assert memberships() == [public, stopped]
    post(owner, edit, updated, 409)
    assert owner.goto(detail).ok
    expect(owner.get_by_text("<script>隔離</script>")).to_be_visible()
    expect(owner.locator("main script")).to_have_count(0)

    assert owner.goto(edit).ok
    clear_checkbox = owner.locator("#confirm-clear")
    check_badge(clear_checkbox, visible=False)
    for category in owner.locator('input[type="checkbox"][name="category_ids[]"]').all():
        if category.is_checked():
            category.uncheck()
    check_badge(clear_checkbox)
    owner.locator('input[type="checkbox"][name="category_ids[]"]').first.check()
    check_badge(clear_checkbox, visible=False)
    owner.reload()
    clear = fields(owner, password) | {"confirm_clear": "1", CATEGORY_IDS: ["complete"]}
    post(owner, edit, clear, 303)
    assert memberships() == []
    assert sql(container, f"SELECT COUNT(*) FROM categories WHERE code IN ('{public}','{draft}','{stopped}')").strip() == "3"
    assert owner.goto(detail).ok
    expect(owner.get_by_text("関連分野は未設定です。")).to_be_visible()

    assert owner.goto(edit).ok
    stale = fields(owner, password)
    # The integrated JSON applies a relation-only change without modifying the certification row.
    import_url = origin + "/admin/catalog/integrated-imports"
    assert owner.goto(import_url).ok
    package = {"format": "certification-catalog-1", "request_id": str(uuid4()), "certification_code": code,
               "certification": {"categories": [draft]}}
    owner.locator("#integrated-json").fill(json.dumps(package))
    with owner.expect_navigation() as preview:
        owner.get_by_role("button", name="Dry Runで確認").click()
    assert preview.value.ok
    confirmation = owner.locator("#integrated-import-confirm").evaluate("form => Object.fromEntries(new FormData(form))")
    post(owner, import_url, confirmation | {"reason": "correction", "current": password}, 200)
    assert memberships() == [draft]
    post(owner, edit, stale, 409)

    assert owner.goto(edit).ok
    race = fields(owner, password)
    results = concurrently(owner, (edit, race | {"name": "競合確認A"}), (edit, race | {"name": "競合確認B"}))
    assert sorted(results) == [200, 409], results
    assert memberships() == [draft]

    assert owner.goto(edit).ok
    race = fields(owner, password)
    assert owner.goto(import_url).ok
    update = package | {"request_id": str(uuid4()), "certification": {"name": "一括登録競合"}}
    owner.locator("#integrated-json").fill(json.dumps(update))
    with owner.expect_navigation() as preview:
        owner.get_by_role("button", name="Dry Runで確認").click()
    assert preview.value.ok
    confirmation = owner.locator("#integrated-import-confirm").evaluate("form => Object.fromEntries(new FormData(form))")
    results = concurrently(owner, (edit, race | {"name": "画面編集競合"}),
                           (import_url, confirmation | {"reason": "correction", "current": password}))
    assert sorted(results) == [200, 409], results

    assert owner.goto(edit).ok
    current = fields(owner, password)
    stopped_id = categories(owner, [stopped])[0]
    master_edit = origin + "/admin/categories/edit/" + stopped_id
    assert owner.goto(master_edit).ok
    master = owner.locator("main form").evaluate("form => Object.fromEntries(new FormData(form))")
    results = concurrently(owner, (edit, current | {CATEGORY_IDS: [*current[CATEGORY_IDS][:-1], stopped_id, "complete"]}),
                           (master_edit, master | {"icon_key": "law", "reason": "correction", "current": password}))
    assert results == [200, 200], results
    assert memberships() == [draft, stopped]
    assert owner.goto(detail).ok
    expect(owner.locator("main [data-category-icon=law]")).to_be_visible()
    assert anonymous.goto(origin + "/categories/" + stopped).status == 404

    assert owner.goto(base + "?" + urlencode({"q": code, "page": 2})).ok
    expect(owner.get_by_text("該当する項目はありません。")).to_be_visible()
    owner.get_by_role("link", name="前へ", exact=True).click()
    expect(owner.locator(f'main a[href="/admin/certifications?cert={cert_id}&id={cert_id}"]')).to_be_visible()

    # Link a pre-existing unclassified public qualification and verify live catalog visibility.
    sample = sql(container, "SELECT id FROM certifications WHERE code='sample-empty'").strip()
    sample_edit = base + "/edit/" + sample
    assert owner.goto(sample_edit).ok
    draft_id = categories(owner, [draft])[0]
    post(owner, sample_edit, fields(owner, password) | {CATEGORY_IDS: [field_id, draft_id, "complete"]}, 303)
    assert memberships(sample) == [draft, public]
    assert anonymous.goto(origin + "/categories/" + public).ok
    expect(anonymous.locator('main a[href="/certifications/sample-empty"]').first).to_be_visible()
    assert anonymous.goto(origin + "/categories/" + draft).status == 404
    assert anonymous.goto(origin + "/certifications/sample-empty").ok
    expect(anonymous.get_by_text("隔離下書き分野")).to_have_count(0)
    expect(anonymous.get_by_role("heading", name="関連資格")).to_have_count(0)

    # Editing an established qualification leaves full rows and linked history intact.
    sample_ai = sql(container, "SELECT id FROM certifications WHERE code='sample-ai'").strip()
    scope = {"certification_code": "sample-ai", "exam_version_code": "2026"}
    assert member.goto(origin + "/practice/setup?" + urlencode(scope)).ok
    actor = member.locator("input[name=actor]").input_value()
    started = api_request(member.context, origin, "/learning-sessions", "POST", scope | {
        "mode": "SINGLE_QUESTION", "question_code": "practice-example-1", "question_count": 1,
        "operation_id": str(uuid4()),
    }, actor)
    assert started.ok, started.text()
    session = "/learning-sessions/" + started.json()["data"]["session_id"]
    item = api_request(member.context, origin, session + "/items/1", actor=actor).json()["data"]["item"]
    answer = api_request(member.context, origin, session + "/answers", "POST", {
        "answer_id": str(uuid4()), "position": 1, "revision": item["revision"],
        "selected_choice_ids": [item["choices"][0]["id"]], "confidence": "HIGH",
    }, actor)
    assert answer.ok, answer.text()
    protected = (
        f"SELECT status,default_exam_version_id FROM certifications WHERE id={sample_ai};"
        f"SELECT * FROM certification_aliases WHERE certification_id={sample_ai} ORDER BY id;"
        f"SELECT * FROM exam_versions WHERE certification_id={sample_ai} ORDER BY id;"
        f"SELECT * FROM certification_profiles WHERE certification_id={sample_ai};"
        "SELECT * FROM exam_version_profiles ORDER BY exam_version_id;"
        "SELECT * FROM exam_occurrences ORDER BY id; SELECT * FROM materials ORDER BY id;"
        "SELECT * FROM material_exam_versions ORDER BY material_id,exam_version_id;"
        "SELECT * FROM questions ORDER BY id; SELECT * FROM question_versions ORDER BY id;"
        "SELECT * FROM exam_questions ORDER BY id; SELECT * FROM learning_sessions ORDER BY id;"
        "SELECT * FROM learning_session_items ORDER BY id; SELECT * FROM answers ORDER BY id;"
    )
    def protected_rows():
        return subprocess.check_output(mysql(container), input=protected.encode())

    snapshot = protected_rows()
    sample_ai_edit = base + "/edit/" + sample_ai
    assert owner.goto(sample_ai_edit).ok
    current = fields(owner, password)
    post(owner, sample_ai_edit, current | {"description": "隔離編集の概要",
        CATEGORY_IDS: [*current[CATEGORY_IDS][:-1], field_id, "complete"]}, 303)
    assert protected_rows() == snapshot
    assert anonymous.goto(origin + "/certifications/sample-empty").ok
    related = anonymous.get_by_role("heading", name="関連資格").locator("..")
    expect(related.locator('a[href="/certifications/sample-ai"]')).to_be_visible()
    assert owner.goto(sample_ai_edit).ok
    post(owner, sample_ai_edit, fields(owner, password) | {
        "description": current["description"], CATEGORY_IDS: current[CATEGORY_IDS]}, 303)
    assert protected_rows() == snapshot
    assert anonymous.goto(origin + "/certifications/sample-empty").ok
    expect(anonymous.get_by_role("heading", name="関連資格")).to_have_count(0)
    assert owner.goto(sample_edit).ok
    post(owner, sample_edit, fields(owner, password) | {"confirm_clear": "1", CATEGORY_IDS: ["complete"]}, 303)
    assert memberships(sample) == []

    audit = sql(container, "SELECT action,result,target_type,target_id,details "
                            "FROM admin_audit_logs WHERE action LIKE 'catalog-certification-%' ORDER BY id")
    assert f"catalog-certification-create\tOK\tcertifications\t{cert_id}\t" in audit
    assert f"catalog-certification-edit\tOK\tcertifications\t{cert_id}\t" in audit
    assert "catalog-certification-edit\tDENIED\tNULL\tNULL" in audit
    assert '"categories_removed": 2' in audit and '"reason": "correction"' in audit and password not in audit
    owner.set_viewport_size({"width": 320, "height": 740})
    print("PASS IMP-ADM-003-B certification editing, permissions, concurrency, rollback and public catalog")


def verify_guest(origin, container, owner, password):
    base = origin + "/admin/certifications"
    create = base + "/create"
    assert owner.goto(create).ok
    field = categories(owner, ["ai-example"])[0]
    data = fields(owner, password) | {"code": "guest-editor-fixture", "name": "ゲスト公開での隔離資格",
                                     CATEGORY_IDS: [field, "complete"]}
    post(owner, create, data | {CATEGORY_IDS: ["99999999", "complete"]}, 422)
    response = post(owner, create, data, 303)
    assert owner.goto(origin + response.headers["location"]).ok
    owner.get_by_role("link", name="基本情報・関連分野を編集").click()
    edit = owner.url
    post(owner, edit, fields(owner, password) | {"organization": "検証団体"}, 303)
    assert sql(container, "SELECT COUNT(*) FROM admin_audit_logs WHERE action LIKE 'catalog-certification-%' "
                          "AND result='OK' AND target_type='certifications'").strip() == "2"
    assert owner.goto(origin + "/certifications/guest-editor-fixture").status == 404
    print("PASS IMP-ADM-003-B editor in guest release mode")


def verify_workspace(origin, container, owner, admin, anonymous):
    cert, exam = sql(container, "SELECT c.id,e.id FROM certifications c JOIN exam_versions e ON e.certification_id=c.id "
                               "WHERE c.code='sample-ai' AND e.code='2026'").split()
    old = sql(container, f"SELECT id FROM exam_versions WHERE certification_id={cert} AND code='2025'").strip()
    foreign, other_exam = sql(container, "SELECT c.id,e.id FROM certifications c JOIN exam_versions e ON e.certification_id=c.id "
                                         "WHERE c.code='integrated-browser-fixture' AND e.code='first'").split()
    empty = sql(container, "SELECT id FROM certifications WHERE code='certification-editor-test'").strip()
    base = f"/admin/certifications?cert={cert}&id={cert}"
    catalog = f"/admin/catalog/{cert}/{exam}"
    history = f"/admin/catalog/drafts?cert={cert}"
    tabs = owner.get_by_role("navigation", name="資格の管理項目", exact=True)

    def show(path, page=owner, status=200):
        response = page.goto(origin + path)
        assert response.status == status, (path, response.status)
        assert "no-store" in response.headers["cache-control"]

    show("/admin/certifications")
    shortcuts = owner.get_by_role("navigation", name="資格管理の操作")
    for label, path in [
        ("資格を登録", "/admin/certifications/create"),
        ("資格情報の一括登録", "/admin/catalog/integrated-imports"),
        ("表示情報の一括登録", "/admin/catalog/imports"),
        ("下書き・登録履歴", "/admin/catalog/drafts"),
    ]:
        shortcuts.get_by_role("link", name=label, exact=True).click()
        expect(owner).to_have_url(origin + path)
        owner.get_by_role("navigation", name="パンくずリスト").get_by_role("link", name="資格管理", exact=True).click()
    owner.locator(f'a[href="{base}"]').click()
    expect(tabs.get_by_role("link", name="基本情報", exact=True)).to_have_attribute("aria-current", "page")
    tabs.get_by_role("link", name="試験情報", exact=True).click()
    expect(owner.get_by_label("管理対象の試験版", exact=True)).to_have_value(exam)
    expect(owner.get_by_text("0円", exact=True)).to_be_visible()
    expect(owner.locator(f'a[href="{catalog}/schedule?code=bulk-first"]')).to_be_visible()
    owner.get_by_label("管理対象の試験版", exact=True).select_option(old)
    owner.get_by_role("button", name="表示する").click()
    expect(owner.get_by_text("300円", exact=True)).to_be_visible()
    expect(owner.get_by_text("0円", exact=True)).to_have_count(0)
    expect(owner.locator(f'a[href="{catalog}/schedule?code=bulk-first"]')).to_have_count(0)
    tabs.get_by_role("link", name="教材", exact=True).click()
    expect(owner.get_by_label("管理対象の試験版", exact=True)).to_have_value(old)
    owner.get_by_role("link", name="対応教材の関連付け・解除", exact=True).click()
    expect(tabs.get_by_role("link", name="教材", exact=True)).to_have_attribute("aria-current", "page")
    assert f"cert={cert}&id={old}&panel=materials" in owner.url
    show(f"{base}&tab=exam&exam={other_exam}", admin, 404)
    show(f"/admin/certifications?cert={cert}&id={foreign}", admin, 404)
    show(f"{base}&tab=publication", anonymous, 401)
    show(history, anonymous, 401)
    for tab in ("exam", "materials"):
        show(f"/admin/certifications?cert={empty}&id={empty}&tab={tab}", admin)
        expect(admin.get_by_text("試験版が登録されていません。")).to_be_visible()
    show(f"{base}&tab=publication", admin)
    expect(admin.get_by_role("link", name="問題管理の品質・公開管理へ", exact=True)).to_have_attribute(
        "href", f"/admin/quality?cert={cert}&exam={exam}"
    )
    expect(admin.get_by_role("link", name="この資格の下書きをすべて表示")).to_have_attribute("href", history + "&status=DRAFT")

    show(catalog + "/metrics")
    expect(tabs.get_by_role("link", name="試験情報", exact=True)).to_have_attribute("aria-current", "page")
    owner.get_by_role("navigation", name="パンくずリスト").locator('a[href*="tab=exam"]').click()
    expect(owner.get_by_label("管理対象の試験版", exact=True)).to_have_value(exam)
    response = owner.request.get(origin + f"/admin/catalog/{cert}/{other_exam}/metrics")
    assert response.status == 404
    item = sql(container, f"SELECT i.id FROM catalog_import_items i JOIN catalog_import_batches b ON b.id=i.batch_id "
                          f"WHERE b.certification_id={cert} AND i.kind='EXAM_PROFILE' AND i.status='DRAFT' LIMIT 1").strip()
    show(f"/admin/catalog/{foreign}/{other_exam}/metrics?draft={item}", admin, 404)
    show(f"/admin/catalog/{cert}/{old}/metrics?draft={item}", admin, 404)
    show(f"/admin/catalog/drafts/{item}", admin)
    expect(admin.locator("#catalog-approve")).to_have_count(0)
    expect(admin.get_by_role("link", name="この資格の下書き・登録履歴")).to_have_attribute("href", history)

    targets = {
        "list": "/admin/certifications", "basic": base,
        "exam": f"{base}&tab=exam&exam={exam}", "materials": f"{base}&tab=materials&exam={exam}",
        "publication": f"{base}&tab=publication", "history": history,
    }
    for width in (320, 390, 1280):
        owner.set_viewport_size({"width": width, "height": 900})
        for label, path in targets.items():
            show(path)
            assert owner.evaluate("document.documentElement.scrollWidth <= window.innerWidth"), (label, width)
            if folder := os.environ.get("DEV008_SCREENSHOTS"):
                owner.screenshot(path=Path(folder) / f"imp-adm-003-c-{label}-{width}.png",
                                 full_page=label not in ("list", "history"))
        owner.get_by_label("状態", exact=True).select_option("APPLIED")
        owner.get_by_role("button", name="絞り込む").click()
        expect(owner.get_by_label("資格", exact=True)).to_have_value(cert)
        expect(owner.get_by_role("article").first).to_contain_text("承認・反映済み")

    # Build enough isolated records to exercise both keyset cursors and their filter parameters.
    numbers = ",".join(str(n) for n in range(51))
    sql(container, f"""INSERT INTO catalog_import_items (batch_id,item_key,kind,draft_payload,base_hash,status,modified)
        SELECT i.batch_id,CONCAT('pagination-',n.ordinal),i.kind,i.draft_payload,i.base_hash,'DRAFT',UTC_TIMESTAMP(6)
        FROM catalog_import_items i JOIN JSON_TABLE('[{numbers}]', '$[*]' COLUMNS (ordinal FOR ORDINALITY)) n
        WHERE i.id={item}""")
    batch = sql(container, f"SELECT batch_id FROM catalog_import_items WHERE id={item}").strip()
    show(history + f"&batch={batch}&status=DRAFT")
    expect(owner.get_by_role("article")).to_have_count(50)
    owner.get_by_role("link", name="次の明細").click()
    expect(owner.get_by_label("資格", exact=True)).to_have_value(cert)
    expect(owner.get_by_label("状態", exact=True)).to_have_value("DRAFT")
    assert f"batch={batch}" in owner.url
    expect(owner.get_by_role("article").first).to_be_visible()
    expect(owner.get_by_role("link", name="次の明細")).to_have_count(0)
    show(f"/admin/catalog/drafts?cert={foreign}&batch={batch}")
    expect(owner.get_by_role("article")).to_have_count(0)
    show(f"/admin/catalog/drafts?cert={foreign}&view=receipts")
    expect(owner.get_by_text("表示情報の明細なし", exact=False).first).to_be_visible()
    sql(container, f"""INSERT INTO catalog_import_batches (request_uuid,certification_id,format,payload_hash,plan_hash,created_by,created)
        SELECT UUID(),b.certification_id,b.format,b.payload_hash,b.plan_hash,b.created_by,UTC_TIMESTAMP(6)
        FROM catalog_import_batches b JOIN JSON_TABLE('[{numbers}]', '$[*]' COLUMNS (ordinal FOR ORDINALITY)) n
        WHERE b.id={batch}""")
    show(history + "&view=receipts")
    expect(owner.get_by_role("article")).to_have_count(50)
    owner.get_by_role("link", name="次の受付").click()
    expect(owner.get_by_label("資格", exact=True)).to_have_value(cert)
    expect(owner.get_by_role("article").first).to_contain_text("sample-ai")
    expect(owner.get_by_role("link", name="次の受付")).to_have_count(0)
    print("PASS IMP-ADM-003-C qualification tabs, exact editions, navigation, scoped history and viewport checks")
