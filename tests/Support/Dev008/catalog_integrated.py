"""Exercise the integrated catalog editor with fictional data in the admin browser suite."""
import base64
import json
from pathlib import Path
import subprocess
from uuid import uuid4

from playwright.sync_api import expect

from browser import mysql, sql
from catalog_presentation import catalog_post, decision_form


def verify(origin, container, owner, password, admin, anonymous):
    url = origin + "/admin/catalog/integrated-imports"
    max_bytes = 2 * 1024 * 1024
    code = "integrated-browser-fixture"
    injected = '</textarea><img data-catalog-xss src=x onerror="window.catalogXss=1">'
    long_url = "https://example.invalid/" + "a" * 1500
    confirm_selector = "#integrated-import-confirm"
    input_selector = "#integrated-import-input"

    def document(**sections):
        return {"format": "certification-catalog-1", "request_id": str(uuid4()), "certification_code": code} | sections

    def source(value):
        return json.dumps(value, ensure_ascii=False)

    def form(page, selector):
        return page.locator(selector).evaluate("f => Object.fromEntries(new FormData(f))")

    def snapshot():
        tables = ("certifications", "exam_versions", "certification_aliases",
                  "catalog_import_batches", "catalog_import_items", "admin_sessions", "admin_audit_logs")
        query = "".join(f"SELECT * FROM {table} ORDER BY id;" for table in tables)
        query += "SELECT * FROM certification_profiles ORDER BY certification_id;"
        return subprocess.check_output(mysql(container), input=query.encode())

    def submit(page, name, status):
        with page.expect_navigation(wait_until="domcontentloaded") as navigation:
            page.get_by_role("button", name=name, exact=True).click()
        assert navigation.value.status == status, page.locator("main").inner_text()[:2000]
        assert "no-store" in navigation.value.headers["cache-control"]

    def paste(page, raw, status=200, reload=True):
        if reload:
            assert page.goto(url).ok
        page.locator("#integrated-json").fill(raw)
        submit(page, "Dry Runで確認", status)

    def counts(page, new=0, update=0, unchanged=0, errors=0, warnings=0):
        for key, number in dict(new=new, update=update, unchanged=unchanged, errors=errors, warnings=warnings).items():
            expect(page.locator(f'[data-count="{key}"]')).to_have_text(f"{number}件")

    def detail(page, pointer):
        row = page.locator(f'details[data-path="{pointer}"]')
        row.locator("summary").click()
        return row

    def confirmation(page):
        return form(page, confirm_selector) | {"reason": "correction", "current": password}

    assert anonymous.goto(url).status == 401
    assert anonymous.goto(origin + "/admin/login").ok
    anon_csrf = anonymous.locator('[name="_csrfToken"]').first.input_value()
    catalog_post(anonymous, url, {"operation": "dry-run", "_csrfToken": anon_csrf, "catalog_json": "{}"}, 401)
    for kind in ("create", "patch"):
        for version, suffix in ((1, ""), (2, "-v2")):
            sample = f"certification-catalog-{version}.{kind}.example.json"
            response = admin.request.get(url + "/examples/" + kind + suffix)
            assert response.ok and sample in response.headers["content-disposition"]
            assert response.body() == (Path("resources/catalog") / sample).read_bytes()

    sql(container, "INSERT INTO categories (code,name,status,created,modified) "
        "VALUES ('integrated-browser-category','隔離分野','DRAFT',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))")
    raw = source(document(
        certification={"name": "隔離の統合資格", "description": injected, "official_url": long_url},
        categories=[{"code": "integrated-browser-category", "name": "隔離分野"}],
        exam_versions=[{"exam_version_code": "first", "name": "隔離 第1版"},
                       {"exam_version_code": "second", "name": "隔離 第2版", "test_enabled": True}],
    ))
    assert admin.goto(url).ok and owner.goto(url).ok
    admin_csrf = form(admin, input_selector)["_csrfToken"]
    owner_csrf = form(owner, input_selector)["_csrfToken"]
    before = snapshot()
    paste(admin, raw, reload=False)
    counts(admin, new=3, unchanged=1)
    expect(admin.locator(confirm_selector)).to_have_count(0)
    expect(admin.get_by_text("確定登録はOWNERが行います。")).to_be_visible()
    assert snapshot() == before
    submit(admin, "入力に戻る", 200)
    expect(admin.locator("#integrated-json")).to_have_value(raw)

    # Both transport checks and the application use the same raw JSON byte ceiling.
    catalog_post(owner, url, {"operation": "dry-run", "catalog_json": raw}, 403)
    oversized = " " * (max_bytes + 1)
    assert owner.request.post(url, multipart={
        "operation": "dry-run", "_csrfToken": owner_csrf, "catalog_json": oversized,
    }).status == 413
    assert owner.request.post(url, multipart={
        "operation": "dry-run", "_csrfToken": owner_csrf,
        "catalog_file": {"name": "oversized.json", "mimeType": "application/json", "buffer": oversized.encode()},
    }).status == 413
    assert owner.request.post(url, multipart={
        "operation": "edit", "_csrfToken": owner_csrf, "catalog_payload": "A" * (4 * ((max_bytes + 2) // 3) + 4),
    }).status == 413
    paste(owner, '{"format":', 422)
    counts(owner, errors=1)
    expect(owner.locator("main")).to_contain_text("JSONの構文")
    expect(owner.locator("#integrated-json")).to_have_value('{"format":')
    invalid = source(document(exam_versions=[{"exam_version_code": "missing"}]))
    paste(owner, invalid, 422)
    expect(owner.locator('[data-path="/exam_versions/0"]')).to_contain_text("エラー")
    expect(owner.locator(confirm_selector)).to_have_count(0)

    assert owner.goto(url).ok
    upload = (raw + "\r\n").encode().ljust(max_bytes, b" ")
    owner.locator("#integrated-file").set_input_files({
        "name": "integrated.json", "mimeType": "application/json", "buffer": upload,
    })
    submit(owner, "Dry Runで確認", 200)
    counts(owner, new=3, unchanged=1)
    assert base64.b64decode(confirmation(owner)["catalog_payload"]) == upload
    row = detail(owner, "/certification")
    expect(row).to_contain_text(source(injected))
    expect(row).to_contain_text(long_url)
    expect(owner.locator("img[data-catalog-xss]")).to_have_count(0)
    assert owner.evaluate("window.catalogXss === undefined")
    edition = detail(owner, "/exam_versions/0")
    for field, value in (("test_enabled", "false"), ("default_test_count", "20"), ("valid_from", "null")):
        expect(edition.locator(f'section:has(h4 > code:text-is("{field}")) pre')).to_have_text(value)
    category_group = owner.locator('section:has(> h3:text-is("変更なしの明細")) > details')
    category_group.locator(":scope > summary").click()
    category = category_group.locator('[data-path="/categories/0"]')
    expect(category.locator("summary")).to_contain_text("変更なし")
    expect(category.locator("summary")).to_contain_text("隔離分野")
    for width in (320, 1280):
        owner.set_viewport_size({"width": width, "height": 740})
        assert owner.evaluate("document.documentElement.scrollWidth <= window.innerWidth")
        expect(owner.get_by_role("button", name="確認した内容で確定登録")).to_be_visible()
    owner.set_viewport_size({"width": 320, "height": 740})
    assert snapshot() == before

    approved = confirmation(owner)
    catalog_post(admin, url, approved | {"_csrfToken": admin_csrf}, 403)
    catalog_post(owner, url, {key: value for key, value in approved.items() if key != "_csrfToken"}, 403)
    catalog_post(owner, url, approved | {"reason": ""}, 422)
    wrong = "invalid-browser-only-reauthentication-password"
    rejected = catalog_post(owner, url, approved | {"current": wrong}, 401)
    assert wrong not in rejected.text() and "パスワード" in rejected.text()
    assert sql(container, f"SELECT COUNT(*) FROM certifications WHERE code='{code}'").strip() == "0"
    owner.locator("#integrated-reason").select_option("correction")
    owner.locator("#integrated-current").fill(password)
    submit(owner, "確認した内容で確定登録", 200)
    expect(owner.locator("main")).to_contain_text("表示情報の下書きはありません")
    receipt = catalog_post(owner, url, approved | {"draft_count": "999"}, 200).text()
    assert "同じ入力の再送" in receipt and "999件" not in receipt and password not in receipt
    catalog_post(owner, url, approved | {"confirmation": "0" * 64}, 422)
    changed_source = base64.b64encode((raw + " ").encode()).decode()
    catalog_post(owner, url, approved | {"catalog_payload": changed_source}, 422)

    cert_id = sql(container, f"SELECT id FROM certifications WHERE code='{code}'").strip()
    sql(container, f"UPDATE certifications SET status='PUBLISHED', description='' WHERE id={cert_id};")
    patch = document(
        certification={"description": None, "aliases": ["統合画面の別名"]},
        exam_versions=[{"exam_version_code": "first", "test_enabled": False},
                       {"exam_version_code": "second", "test_enabled": False}],
        profile={"category": "PRIVATE", "category_source_url": "https://example.invalid/qualification",
                 "category_checked_on": "2026-12-01"},
    )
    paste(owner, source(patch))
    counts(owner, new=2, update=2, unchanged=1, warnings=4)
    expect(owner.locator('section:has(> h3:text-is("変更なしの明細")) > details')).not_to_have_attribute("open", "")
    changed = detail(owner, "/certification")
    expect(changed).to_contain_text("公開中のマスターを更新します")
    expect(changed.locator("pre")).to_have_text(['""', "null"])
    expect(detail(owner, "/certification/aliases/0")).to_contain_text("別名による資格検索")
    expect(detail(owner, "/profile")).to_contain_text("公開には表示情報の個別承認が必要です")
    sql(container, f"UPDATE certifications SET description='先行更新' WHERE id={cert_id};")
    conflict = catalog_post(owner, url, confirmation(owner), 409).text()
    assert "対象の状態が変更されています" in conflict and patch["request_id"] in conflict
    paste(owner, source(patch))
    expect(detail(owner, "/certification").locator("pre")).to_have_text(['"先行更新"', "null"])
    fields = confirmation(owner)
    owner.locator("#integrated-reason").select_option("correction")
    owner.locator("#integrated-current").fill(password)
    submit(owner, "確認した内容で確定登録", 200)
    expect(owner.locator("main")).to_contain_text(patch["request_id"])
    expect(owner.locator("main")).to_contain_text("1件")
    listed = owner.get_by_role("link", name="この受付の下書き一覧").get_attribute("href")
    direct = owner.get_by_role("link", name="個別承認", exact=False).get_attribute("href")
    assert owner.goto(origin + listed).ok
    expect(owner.locator(f'a[href="{direct}"]')).to_be_visible()
    assert sql(container, f"SELECT COUNT(*) FROM certification_profiles WHERE certification_id={cert_id}").strip() == "0"
    approval = decision_form(owner, origin + direct, password)
    catalog_post(owner, origin + direct, approval, 303)
    assert sql(container, f"SELECT status FROM certification_profiles WHERE certification_id={cert_id}").strip() == "PUBLISHED"
    replay = catalog_post(owner, url, fields, 200).text()
    assert direct in replay and "同じ入力の再送" in replay

    collision = patch | {"certification": {"name": "同じ受付IDで異なるデータ"}}
    paste(owner, source(collision))
    conflict = catalog_post(owner, url, confirmation(owner), 409).text()
    assert "新しいUUID" in conflict and "同じ受付IDで異なるデータ" in conflict
    assert sql(container, f"SELECT COUNT(*) FROM catalog_import_batches WHERE certification_id={cert_id}").strip() == "2"
    print("PASS IMP-ADM-002-C integrated catalog preview, confirmation, replay and individual approval")

    v2 = json.loads(Path("resources/catalog/certification-catalog-2.create.example.json").read_text())
    v2["request_id"] = str(uuid4())
    paste(admin, source(v2))
    expect(admin.locator(confirm_selector)).to_have_count(0)
    expect(admin.locator('[data-path="/aut_production/1"]')).to_contain_text("予約不可")
    paste(owner, source(v2))
    expect(owner.locator('[data-path="/aut_production/0"]')).to_contain_text("承認済みの作問設定")
    owner.locator("#integrated-reason").select_option("correction")
    owner.locator("#integrated-current").fill(password)
    submit(owner, "確認した内容で確定登録", 200)
    expect(owner.locator("main")).to_contain_text("作問設定 第1版 承認済み")
    expect(owner.locator("main")).to_contain_text("未承認（この候補は予約不可）")

    candidate = dict(v2["aut_production"][0], official_references=[{"status": "UNAVAILABLE"}])
    pending = {key: v2[key] for key in ("format", "certification_code")}
    pending.update(request_id=str(uuid4()), aut_production=[candidate])
    paste(owner, source(pending))
    expect(owner.locator('[data-path="/aut_production/0"]')).to_contain_text("有効な設定版を維持")
    owner.locator("#integrated-reason").select_option("correction")
    owner.locator("#integrated-current").fill(password)
    submit(owner, "確認した内容で確定登録", 200)
    expect(owner.locator("main")).to_contain_text("有効な設定 第1版を維持")
    print("PASS AUT-017-08A integrated catalog preview, owner confirmation and preservation of the active revision")
