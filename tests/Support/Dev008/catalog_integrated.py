"""Exercise the integrated catalog editor with fictional data in the admin browser suite."""
import base64
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime, timedelta
import fcntl
import json
import os
from pathlib import Path
import ssl
import subprocess
from threading import Barrier
from urllib.error import HTTPError
from urllib.parse import unquote, urlencode
from urllib.request import build_opener, HTTPRedirectHandler, HTTPSHandler, Request
from uuid import uuid4
from zoneinfo import ZoneInfo

from playwright.sync_api import expect

from browser import mysql, sql
from catalog_presentation import catalog_post, decision_form


def verify(origin, container, owner, password, admin, anonymous, certificate, bulk_owner, bulk_password):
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

    def confirm(page, status=200, secret=password, twice=False):
        label = "確認した内容で確定登録"
        page.get_by_role("button", name=label, exact=True).click()
        dialog = page.get_by_role("dialog")
        dialog.get_by_label("操作理由").select_option("correction")
        dialog.get_by_label("現在のパスワード").fill(secret)
        button = dialog.get_by_role("button", name=label, exact=True)
        with page.expect_navigation(wait_until="domcontentloaded") as navigation:
            if twice:
                button.evaluate("button => { button.click(); button.click(); }")
            else:
                button.click()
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
        trigger = owner.get_by_role("button", name="確認した内容で確定登録")
        trigger.click()
        dialog = owner.get_by_role("dialog", name="操作の再認証")
        expect(dialog).to_contain_text(code)
        assert dialog.evaluate("""el => {
            const rect = el.getBoundingClientRect();
            return rect.left >= 0 && rect.right <= innerWidth && rect.top >= 0 && rect.bottom <= innerHeight;
        }""")
        dialog.get_by_role("button", name="キャンセル").click()
        expect(dialog).not_to_be_visible()
    owner.set_viewport_size({"width": 320, "height": 740})
    assert snapshot() == before

    approved = confirmation(owner)
    catalog_post(admin, url, approved | {"_csrfToken": admin_csrf}, 403)
    catalog_post(owner, url, {key: value for key, value in approved.items() if key != "_csrfToken"}, 403)
    catalog_post(owner, url, approved | {"reason": ""}, 422)
    wrong = "invalid-browser-only-reauthentication-password"
    confirm(owner, 401, wrong)
    assert wrong not in owner.content() and "パスワード" in owner.locator("main").inner_text()
    assert sql(container, f"SELECT COUNT(*) FROM certifications WHERE code='{code}'").strip() == "0"
    paste(owner, raw)
    approved = confirmation(owner)
    requests = []

    def submitted(request):
        if request.method == "POST" and request.url == url:
            requests.append(request.url)

    owner.on("request", submitted)
    confirm(owner, twice=True)
    owner.remove_listener("request", submitted)
    assert requests == [url]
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
    expect(detail(owner, "/profile")).to_contain_text("公開には表示情報の下書きの承認が必要です")
    sql(container, f"UPDATE certifications SET description='先行更新' WHERE id={cert_id};")
    conflict = catalog_post(owner, url, confirmation(owner), 409).text()
    assert "対象の状態が変更されています" in conflict and patch["request_id"] in conflict
    paste(owner, source(patch))
    expect(detail(owner, "/certification").locator("pre")).to_have_text(['"先行更新"', "null"])
    fields = confirmation(owner)
    confirm(owner)
    expect(owner.locator("main")).to_contain_text(patch["request_id"])
    expect(owner.locator("main")).to_contain_text("1件")
    listed = owner.get_by_role("link", name="この受付の下書きを一括承認").get_attribute("href")
    expect(owner.get_by_role("link", name="個別承認", exact=False)).to_have_count(0)
    assert owner.goto(origin + listed).ok
    direct = owner.get_by_role("link", name="個別確認・承認").get_attribute("href")
    assert sql(container, f"SELECT COUNT(*) FROM certification_profiles WHERE certification_id={cert_id}").strip() == "0"
    approval = decision_form(owner, origin + direct, password)
    catalog_post(owner, origin + direct, approval, 303)
    assert sql(container, f"SELECT status FROM certification_profiles WHERE certification_id={cert_id}").strip() == "PUBLISHED"
    replay = catalog_post(owner, url, fields, 200).text()
    assert listed in replay and direct not in replay and "同じ入力の再送" in replay

    collision = patch | {"certification": {"name": "同じ受付IDで異なるデータ"}}
    paste(owner, source(collision))
    conflict = catalog_post(owner, url, confirmation(owner), 409).text()
    assert "新しいUUID" in conflict and "同じ受付IDで異なるデータ" in conflict
    assert sql(container, f"SELECT COUNT(*) FROM catalog_import_batches WHERE certification_id={cert_id}").strip() == "2"
    print("PASS IMP-ADM-002-C integrated catalog preview, confirmation, replay and individual approval")
    verify_receipt_approval(origin, container, bulk_owner, bulk_password, admin, paste, confirm)

    v2 = json.loads(Path("resources/catalog/certification-catalog-2.create.example.json").read_text())
    v2["request_id"] = str(uuid4())
    paste(admin, source(v2))
    expect(admin.locator(confirm_selector)).to_have_count(0)
    expect(admin.locator('[data-path="/aut_production/1"]')).to_contain_text("予約不可")
    paste(owner, source(v2))
    expect(owner.locator('[data-path="/aut_production/0"]')).to_contain_text("承認済みの作問設定")
    confirm(owner)
    expect(owner.locator("main")).to_contain_text("作問設定 第1版 承認済み")
    expect(owner.locator("main")).to_contain_text("未承認（この候補は予約不可）")

    candidate = dict(v2["aut_production"][0], official_references=[{"status": "UNAVAILABLE"}])
    pending = {key: v2[key] for key in ("format", "certification_code")}
    pending.update(request_id=str(uuid4()), aut_production=[candidate])
    paste(owner, source(pending))
    expect(owner.locator('[data-path="/aut_production/0"]')).to_contain_text("有効な設定版を維持")
    confirm(owner)
    expect(owner.locator("main")).to_contain_text("有効な設定 第1版を維持")
    print("PASS AUT-017-08A integrated catalog preview, owner confirmation and preservation of the active revision")


    settings = owner.get_by_role("link", name="この資格の作問準備状況と設定を確認")
    settings.click()
    expect(owner.get_by_text("作問準備不足")).to_be_visible()
    expect(owner.get_by_text("出題配分を指定してください。", exact=True)).to_be_visible()
    expect(owner.get_by_text("有効な作問設定 第1版（承認済み）")).to_be_visible()

    def approve_next_revision():
        updated = json.loads(source(v2["aut_production"][0]))
        updated["formats"][0]["weight"] += 1
        patch = {key: v2[key] for key in ("format", "certification_code")}
        paste(owner, source(patch | dict(request_id=str(uuid4()), aut_production=[updated])))
        confirm(owner)
        expect(owner.get_by_role("link", name="この試験版の作問を予約")).to_have_count(1)

    verify_aut_reservations(origin, container, owner, password, admin, anonymous, approve_next_revision, certificate)



def verify_receipt_approval(origin, container, owner, password, admin, paste, confirm):
    """Exercise the same receipt controls and durable decisions against the isolated database."""
    checked = datetime.now(ZoneInfo("Asia/Tokyo")).date().isoformat()
    large_code = "receipt-large-fixture"
    foreign_code = "receipt-other-fixture"
    large_occurrences = list(range(1, 53))
    original_viewport = owner.viewport_size

    def query(statement):
        return sql(container, statement).strip()

    def occurrence(number):
        return {"exam_version_code": "v1", "code": f"date-{number}", "title": f"試験日程 {number}",
                "kind": "CBT", "rolling": 1, "official_url": "https://example.invalid/calendar", "checked_on": checked}

    def register(code, occurrences, create=False, materials=()):
        document = {"format": "certification-catalog-1", "request_id": str(uuid4()), "certification_code": code,
                    "occurrences": occurrences, "materials": list(materials)}
        if create:
            document |= {
                "certification": {"name": "隔離試験用の新規資格 " + code},
                "exam_versions": [{"exam_version_code": "v1", "name": "隔離試験版"}],
            }
        paste(owner, json.dumps(document))
        confirm(owner, secret=password)
        path = owner.get_by_role("link", name="この受付の下書きを一括承認").get_attribute("href")
        return origin + path, int(path.split("/")[-2])

    video = {"code": "receipt-bulk-video", "type": "YOUTUBE", "title": "隔離の学習動画",
             "canonical_url": "https://www.youtube.com/watch?v=BULKRECEIPT", "source_url": "https://example.invalid/video",
             "checked_on": checked, "editions": [{"exam_version_code": "v1", "sort_order": 4}]}
    large, batch = register(large_code, [occurrence(n) for n in large_occurrences], create=True, materials=[video])
    hold = {"code": "receipt-bulk-hold", "type": "REFERENCE", "title": "公開保留の教材",
            "canonical_url": "https://publisher.invalid/held-book", "source_url": "https://publisher.invalid/held-source",
            "editions": [{"exam_version_code": "v1", "sort_order": 4}]}
    partial, partial_batch = register(large_code, [occurrence(60), occurrence(61), occurrence(62)], materials=[hold])
    foreign, foreign_batch = register(foreign_code, [occurrence(1), occurrence(2)], create=True)
    assert owner.goto(partial).ok
    cancel = owner.locator("[data-approval-item]").filter(has_text="試験日程 62").get_attribute("data-approval-item")
    cancel_url = origin + "/admin/catalog/drafts/" + cancel
    catalog_post(owner, cancel_url, decision_form(owner, cancel_url, password, operation="cancel"), 303)

    form_selector = "#catalog-receipt-approval"
    def open_receipt(url):
        assert owner.goto(url).ok
        form = owner.locator(form_selector)
        assert form.evaluate("form => form.action") == url
        return form

    def ids(form):
        return form.locator("[data-approval-select]").evaluate_all("rows => rows.map(row => row.value)")

    def fields(form):
        data = form.evaluate("form => Object.fromEntries(new FormData(form))")
        return data | {"current": password, "reason": "correction", "impact_confirmed": "1"}

    def post(page, url, data, selected, status):
        body = urlencode(list(data.items()) + [("selected[]", value) for value in selected])
        result = page.request.post(url, data=body, headers={"Content-Type": "application/x-www-form-urlencoded"})
        assert result.status == status, (result.status, result.text()[-1800:])
        return result.text()

    other_items = open_receipt(foreign)
    other_id = ids(other_items)[0]
    foreign_fields = fields(other_items)
    partial_items = open_receipt(partial)
    same_id = ids(partial_items)[0]
    same_fields = fields(partial_items)
    bulk = open_receipt(large)
    all_ids = ids(bulk)
    assert len(all_ids) == 53
    video_id = bulk.locator("[data-approval-item]").filter(has_text=video["title"]).get_attribute("data-approval-item")
    last = str(max(map(int, all_ids)))
    allowed = fields(bulk) | {f"items[{video_id}][video_confirmed]": "1"}
    assert admin.goto(large).ok
    expect(admin.locator(form_selector)).to_have_count(0)
    token = unquote(next(c["value"] for c in admin.context.cookies() if c["name"] == "__Host-workbooks-admin-csrf"))
    post(admin, large, allowed | {"_csrfToken": token}, all_ids, 403)
    post(owner, large, {k: v for k, v in allowed.items() if k != "_csrfToken"}, all_ids, 403)
    post(owner, large, allowed | {"current": "incorrect-isolated-owner-secret"}, all_ids, 401)
    post(owner, large, allowed | {"cert": foreign_fields["cert"]}, all_ids, 409)
    for outside_id, outside in ((same_id, same_fields), (other_id, foreign_fields)):
        prefix = f"items[{outside_id}]"
        data = allowed | {k: v for k, v in outside.items() if k.startswith(prefix)}
        invalid = post(owner, large, data, [all_ids[-1], outside_id], 409)
        assert f"明細 #{outside_id}" in invalid and "受付に属していません" in invalid
    post(owner, large, allowed | {"impact_confirmed": "0"}, all_ids, 422)
    invalid = post(owner, large, allowed | {f"items[{last}][plan_hash]": "0" * 64}, all_ids, 409)
    assert f"明細 #{last}" in invalid and "最新の変更差分" in invalid
    sql(container, f"UPDATE catalog_import_items SET revision=revision+1 WHERE id={last}")
    stale = post(owner, large, allowed, all_ids, 409)
    assert f"明細 #{last}" in stale and "改訂" in stale
    allowed = fields(open_receipt(large)) | {f"items[{video_id}][video_confirmed]": "1"}
    missing = post(owner, large, allowed | {f"items[{video_id}][video_confirmed]": "0"}, all_ids, 422)
    assert f"明細 #{video_id}" in missing and "YouTube動画" in missing

    def assert_unpublished():
        assert query(f"SELECT COUNT(*) FROM catalog_import_items WHERE batch_id={batch} AND status='APPLIED'") == "0"
        assert query(f"SELECT COUNT(*) FROM exam_occurrences o JOIN exam_versions e ON e.id=o.exam_version_id "
                     f"WHERE e.certification_id={allowed['cert']}") == "0"
        assert query(f"SELECT COUNT(*) FROM certification_profiles WHERE certification_id={allowed['cert']}") == "0"
        assert query(f"SELECT COUNT(*) FROM admin_audit_logs a JOIN catalog_import_items i ON i.id=a.target_id "
                     f"WHERE i.batch_id={batch} AND a.target_type='catalog_import_items' AND a.result='OK'") == "0"

    assert_unpublished()
    for table, condition in (
        ("catalog_import_items", f"NEW.id={last} AND NEW.status='APPLIED'"),
        ("admin_audit_logs", f"NEW.target_id={last} AND NEW.action='catalog-draft-approve' AND NEW.result='OK'"),
    ):
        event = "UPDATE" if table == "catalog_import_items" else "INSERT"
        sql(container, f"""DELIMITER //
            CREATE TRIGGER bulk_fixture_failure BEFORE {event} ON {table} FOR EACH ROW
            BEGIN IF {condition} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture failed'; END IF; END//
            DELIMITER ;""")
        try:
            failure = post(owner, large, allowed, all_ids, 503)
            assert f"明細 #{last}" in failure and "fixture failed" not in failure
            assert_unpublished()
        finally:
            sql(container, "DROP TRIGGER bulk_fixture_failure")

    def click_confirm(form, count, twice=False):
        label = f"選択した{count}件を一括承認"
        form.get_by_label("選択した明細の差分と影響範囲を確認した").check()
        form.get_by_role("button", name=label, exact=True).click()
        dialog = owner.get_by_role("dialog", name="操作の再認証")
        dialog.get_by_label("操作理由").select_option("correction")
        dialog.get_by_label("現在のパスワード").fill(password)
        button = dialog.get_by_role("button", name=label, exact=True)
        with owner.expect_navigation(wait_until="domcontentloaded") as navigation:
            if twice:
                button.evaluate("el => { el.click(); el.click(); }")
            else:
                button.click()
        assert navigation.value.ok, (navigation.value.status, navigation.value.url, owner.locator("body").inner_text()[:1500])
        expect(owner.get_by_role("status").filter(has_text=f"{count}件を承認・公開しました")).to_be_visible()

    owner.set_viewport_size({"width": 390, "height": 844})
    bulk = open_receipt(large)
    replay_data = fields(bulk) | {f"items[{video_id}][video_confirmed]": "1"}
    bulk.get_by_role("button", name="全件選択").click()
    expect(bulk.locator("[data-approval-count]")).to_have_text("53件選択中")
    expect(bulk.locator("[data-approval-select]:checked")).to_have_count(53)
    assert owner.evaluate("document.documentElement.scrollWidth <= innerWidth")
    bulk.get_by_role("button", name="全件解除").click()
    expect(bulk.locator("[data-approval-count]")).to_have_text("0件選択中")
    bulk.get_by_role("button", name="全件選択").click()
    bulk.get_by_role("button", name="選択した明細の差分を開く").click()
    expect(bulk.locator("details[open][data-approval-details]")).to_have_count(53)
    bulk.get_by_label("この明細のYouTube動画が現在公開されていることを確認した").check()
    posts = []

    def capture(request):
        if request.method == "POST" and request.url == large:
            posts.append(request.url)

    owner.on("request", capture)
    click_confirm(bulk, 53, twice=True)
    owner.remove_listener("request", capture)
    assert posts == [large]
    assert query(f"SELECT COUNT(*) FROM catalog_import_items WHERE batch_id={batch} AND status='APPLIED'") == "53"
    assert query(f"SELECT COUNT(*) FROM exam_occurrences o JOIN exam_versions e ON e.id=o.exam_version_id "
                 f"WHERE e.certification_id={allowed['cert']} AND o.status='PUBLISHED'") == "52"
    assert query(f"SELECT CONCAT(c.status, '/', e.status) FROM certifications c JOIN exam_versions e "
                 f"ON e.certification_id=c.id WHERE c.id={allowed['cert']}") == "DRAFT/DRAFT"
    assert "確定済みの結果" in post(owner, large, replay_data, list(reversed(all_ids)), 200)
    post(owner, large, replay_data, all_ids[:-1], 409)
    post(owner, large, replay_data | {"reason": "rights"}, all_ids, 409)
    assert query(f"SELECT COUNT(*) FROM admin_audit_logs WHERE action='catalog-batch-approve' AND "
                 f"target_id={batch} AND result='OK'") == "1"
    assert query(f"SELECT COUNT(*) FROM admin_audit_logs a JOIN catalog_import_items i ON i.id=a.target_id "
                 f"WHERE i.batch_id={batch} AND a.action='catalog-draft-approve' AND a.result='OK' AND "
                 f"JSON_UNQUOTE(JSON_EXTRACT(a.details,'$.bulk_decision_id'))='{replay_data['decision_id']}'") == "53"

    owner.set_viewport_size({"width": 1280, "height": 800})
    bulk = open_receipt(foreign)
    bulk.get_by_role("button", name="全件選択").click()
    click_confirm(bulk, 2)
    assert query(f"SELECT COUNT(*) FROM catalog_import_items WHERE batch_id={foreign_batch} AND status='APPLIED'") == "2"

    bulk = open_receipt(partial)
    bulk.get_by_role("button", name="全件選択").click()
    expect(bulk.locator("[data-approval-select]:checked")).to_have_count(2)
    for state in ("公開保留の教材", "試験日程 62"):
        expect(bulk.locator("[data-approval-item]").filter(has_text=state).get_by_role("checkbox").first).to_be_disabled()
    bulk.get_by_role("button", name="全件解除").click()
    bulk.locator("[data-approval-select]").first.check()
    click_confirm(bulk, 1)
    assert query(f"SELECT status,COUNT(*) FROM catalog_import_items WHERE batch_id={partial_batch} "
                 "GROUP BY status ORDER BY status") == "APPLIED\t1\nCANCELLED\t1\nDRAFT\t2"

    sql(container, f"UPDATE exam_occurrences o JOIN exam_versions e ON e.id=o.exam_version_id "
                   f"SET o.status='SUSPENDED' WHERE e.certification_id={allowed['cert']} AND o.code='date-1'")
    republish, _ = register(large_code, [occurrence(1) | {"title": "隔離の再公開"}])
    bulk = open_receipt(republish)
    target = ids(bulk)
    missing = post(owner, republish, fields(bulk), target, 422)
    assert "停止済み情報を再公開" in missing
    bulk.get_by_role("button", name="全件選択").click()
    bulk.get_by_role("button", name="選択した明細の差分を開く").click()
    bulk.get_by_label("この明細の停止済み情報を再公開する").check()
    click_confirm(bulk, 1)
    expect(owner.get_by_text("承認・反映済み", exact=False)).to_be_visible()
    owner.set_viewport_size(original_viewport)
    print("PASS IMP-ADM-BULK-APPROVAL-01 full and selective approvals, 53 items, roles, scope, confirmations, "
          "atomic failures, audit, duplicate submission, replay and Chromium layouts")

def verify_aut_reservations(origin, container, owner, password, admin, anonymous, approve_next_revision, certificate):
    """Verify the booking transaction and the three admin tabs against runner-owned MySQL."""
    path = "/admin/aut-production"
    url = origin + path
    settings = url + "?tab=settings"
    jst = datetime.now(ZoneInfo("Asia/Tokyo")).date()
    days = [(jst + timedelta(days=i)).isoformat() for i in range(1, 12)]

    def scalar(statement):
        return sql(container, statement).strip()

    def token(page):
        return unquote(next(c["value"] for c in page.context.cookies() if c["name"] == "__Host-workbooks-admin-csrf"))

    def post(page, action, status, fields):
        response = page.request.post(url + "/" + action, form=fields | {"_csrfToken": token(page)}, max_redirects=0)
        assert response.status == status, (action, response.status, response.text()[:2500])
        return response.text()

    def booking(profile, start, count, end=""):
        return dict(profile=profile, reservation=str(uuid4()), **{"from": start, "to": end, "count": count})

    def audit(action, result):
        return int(scalar("SELECT COUNT(*) FROM admin_audit_logs WHERE "
                          f"action='aut-production-{action}' AND result='{result}'"))

    def job(profile, date):
        return int(scalar(f"SELECT id FROM aut_jobs WHERE profile_id={profile} AND scheduled_on='{date}' "
                          "AND status='RESERVED'"))

    assert anonymous.goto(url).status == 401
    assert owner.goto(settings).ok and admin.goto(settings).ok
    expect(owner.get_by_text("未設定", exact=True)).to_have_count(2)
    expect(admin.locator("main form")).to_have_count(0)
    expect(admin.get_by_role("link", name="資格情報の一括登録へ")).to_have_attribute(
        "href", "/admin/catalog/integrated-imports")
    for width in (320, 390, 1280):
        admin.set_viewport_size({"width": width, "height": 800})
        for tab in ("reservations", "history", "settings"):
            assert admin.goto(url + "?tab=" + tab).ok
            assert admin.locator("html").evaluate("el => el.scrollWidth <= innerWidth"), (width, tab)
    a, pending = [int(value) for value in scalar(
        "SELECT p.id FROM aut_profiles p JOIN exam_versions e ON e.id=p.exam_version_id "
        "JOIN certifications c ON c.id=e.certification_id WHERE c.code='example-sky-observation' ORDER BY e.code").split()]
    assert scalar(f"SELECT status FROM exam_versions WHERE id=(SELECT exam_version_id FROM aut_profiles WHERE id={a})") == "DRAFT"
    sql(container, f"""
        INSERT INTO certifications (code,name,status,created,modified)
        VALUES ('aut-booking-other','予約試験用の別資格','DRAFT',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6));
        INSERT INTO exam_versions (certification_id,code,name,status,created,modified)
        VALUES (LAST_INSERT_ID(),'other','予約試験用の別試験版','DRAFT',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6));
        INSERT INTO aut_profiles (exam_version_id) VALUES (LAST_INSERT_ID());
        SET @other=LAST_INSERT_ID();
        INSERT INTO aut_profile_revisions (profile_id,revision_no,settings,settings_hash,approval_status,
            approved_by,approved_at,created)
        SELECT @other,1,r.settings,r.settings_hash,r.approval_status,r.approved_by,r.approved_at,UTC_TIMESTAMP(6)
        FROM aut_profiles p JOIN aut_profile_revisions r ON r.id=p.active_revision_id WHERE p.id={a};
        UPDATE aut_profiles SET active_revision_id=LAST_INSERT_ID() WHERE id=@other;
    """)
    b = int(scalar("SELECT p.id FROM aut_profiles p JOIN exam_versions e ON e.id=p.exam_version_id WHERE e.code='other'"))

    assert owner.request.post(url + "/stop", form={"expected": "1"}).status == 403
    post(admin, "resume", 403, dict(expected=0, current=password))
    for action, fields in (("reserve", booking(a, days[0], 1)), ("stop", dict(expected=0)),
                           ("limit", dict(expected=50, limit=40, current=password))):
        post(admin, action, 403, fields)
    assert "停止中" in post(owner, "reserve", 409, booking(a, days[0], 10))
    post(owner, "enable", 401, dict(profile=a, expected=0))
    post(owner, "resume", 401, dict(expected=0))
    post(owner, "resume", 303, dict(expected=0, current=password))
    assert "承認済み" in post(owner, "reserve", 409, booking(pending, days[0], 1))
    post(owner, "enable", 409, dict(profile=pending, expected=0, current=password))
    assert "無効" in post(owner, "reserve", 409, booking(a, days[0], 1))
    for profile in (a, b):
        post(owner, "enable", 303, dict(profile=profile, expected=0, current=password))
    # The daily limit is an integer from 1 to 500. A fresh reservation uses the smaller of 50 and that limit.
    assert owner.goto(settings).ok
    limit_input = owner.locator("#aut-limit")
    expect(limit_input).to_have_value("50")
    expect(limit_input).to_have_attribute("min", "1")
    expect(limit_input).to_have_attribute("max", "500")
    for limit, validity in ((0, "rangeUnderflow"), (501, "rangeOverflow"), (1.5, "stepMismatch")):
        limit_input.fill(str(limit))
        assert limit_input.evaluate(f"el => el.validity.{validity}")
        assert "日次制作上限は1〜500問" in post(owner, "limit", 422, dict(expected=50, limit=limit, current=password))
    assert scalar("SELECT daily_question_limit FROM aut_system_settings WHERE id=1") == "50"
    limit_input.fill("1")
    owner.get_by_role("button", name="上限を変更").click()
    dialog = owner.get_by_role("dialog")
    expect(dialog).to_contain_text("自動作問の日次制作上限（問） ／ 1")
    dialog.get_by_label("現在のパスワード").fill(password)
    dialog.get_by_role("button", name="上限を変更").click()
    expect(owner.get_by_text("日次制作上限を変更しました。")).to_be_visible()
    assert owner.goto(url).ok
    expect(owner.locator("#aut-count")).to_have_value("1")
    expect(owner.locator("#aut-count")).to_have_attribute("max", "1")
    post(owner, "limit", 303, dict(expected=1, limit=500, current=password))
    assert owner.goto(url).ok
    expect(owner.locator("#aut-count")).to_have_value("50")
    expect(owner.locator("#aut-count")).to_have_attribute("max", "500")
    post(owner, "limit", 303, dict(expected=500, limit=50, current=password))
    excess = booking(a, days[0], 51)
    assert "日次上限（50問）" in post(owner, "reserve", 409, excess)
    assert scalar(f"SELECT COUNT(*) FROM aut_jobs WHERE reservation_group_uuid='{excess['reservation']}'") == "0"
    assert owner.goto(url + f"?profile={a}&count=51").status == 422
    expect(owner.get_by_role("alert").filter(has_text="1日当たりの問題数")).to_be_visible()
    expect(owner.locator("#aut-count")).to_have_value("51")
    expect(owner.locator("#aut-reserve")).to_have_count(0)
    post(owner, "reserve", 422, booking(a, jst.isoformat(), 1))
    post(owner, "reserve", 422, booking(a, "2030-02-30", 1))
    post(owner, "reserve", 422, booking(a, days[1], 1, days[0]))

    # Exercise the actual preview and confirmation form on mobile, then replay its exact submission.
    owner.set_viewport_size({"width": 390, "height": 844})
    assert owner.goto(url).ok
    expect(owner.locator("#aut-count")).to_have_value("50")
    owner.locator("#aut-edition").select_option(str(a))
    owner.locator("#aut-from").fill(days[0])
    owner.locator("#aut-count").fill("18")
    owner.get_by_role("button", name="日別の予約枠を確認").click()
    reserve = owner.locator("#aut-reserve")
    expect(reserve).to_contain_text("1依頼18問")
    fields = reserve.evaluate("f => Object.fromEntries(new FormData(f))")
    owner.get_by_role("button", name="予約を確定").click()
    expect(owner.get_by_text("作問を予約しました。")).to_be_visible()
    assert owner.locator("html").evaluate("el => el.scrollWidth <= innerWidth")
    assert "送信済み" in post(owner, "reserve", 409, fields)
    for profile in (a, b, pending):
        assert "すでに通常予約があります" in post(owner, "reserve", 409, booking(profile, days[0], 1))
    assert owner.goto(url + f"?profile={b}&count=1").ok
    expect(owner.get_by_role("row").filter(has_text=days[0])).to_contain_text("18問")
    expect(owner.get_by_role("row").filter(has_text=days[0])).to_contain_text("予約済み")
    expect(owner.locator("#aut-reserve")).to_have_count(0)

    # A conflict on a later day must leave every row in the proposed period uncommitted.
    post(owner, "reserve", 303, booking(a, days[2], 45))
    rejected = booking(b, days[1], 10, days[2])
    body = post(owner, "reserve", 409, rejected)
    assert days[2] in body and "すでに通常予約があります" in body
    assert scalar(f"SELECT COUNT(*) FROM aut_jobs WHERE reservation_group_uuid='{rejected['reservation']}'") == "0"
    period = booking(a, days[3], 8, days[4])
    post(owner, "reserve", 303, period)
    post(owner, "reserve", 303, booking(b, days[1], 30))
    assert scalar(f"SELECT COUNT(*) FROM aut_jobs WHERE reservation_group_uuid='{period['reservation']}'") == "2"
    assert owner.goto(url).ok
    group = owner.locator("summary").filter(has_text=days[3]).filter(has_text=days[4])
    group.click()
    row = owner.get_by_role("listitem").filter(has_text=days[3]).filter(has_text="依頼 #")
    row.get_by_text("変更・取消", exact=True).click()
    update = row.locator('form[action$="/change"]').evaluate("f => Object.fromEntries(new FormData(f))")
    cancel = row.locator('form[action$="/cancel"]').evaluate("f => Object.fromEntries(new FormData(f))")
    post(admin, "change", 403, update | {"date": days[5], "count": 9})
    post(admin, "cancel", 403, cancel)
    assert owner.locator("html").evaluate("el => el.scrollWidth <= innerWidth")
    assert days[1] in post(owner, "change", 409, update | {"date": days[1], "count": 9})
    assert scalar(f"SELECT CONCAT(scheduled_on,':',question_count) FROM aut_jobs WHERE id={int(update['job'])}") == days[3] + ":8"
    post(owner, "change", 303, update | {"date": days[3], "count": 9})
    update["expected"] = cancel["expected"] = scalar(
        f"SELECT SHA2(CONCAT(request_uuid,':',scheduled_on,':',question_count),256) FROM aut_jobs WHERE id={int(update['job'])}")
    post(owner, "change", 303, update | {"date": days[5], "count": 9})
    post(owner, "change", 409, update | {"date": days[5], "count": 9})
    post(owner, "cancel", 409, cancel)
    assert scalar(f"SELECT CONCAT(scheduled_on,':',question_count) FROM aut_jobs WHERE id={int(update['job'])}") == days[5] + ":9"
    post(owner, "reserve", 303, booking(a, days[3], 8))

    # Simultaneous requests use independent HTTP connections to the existing runner.
    class NoRedirect(HTTPRedirectHandler):
        def redirect_request(self, req, fp, code, msg, headers, newurl):
            return None

    cookies = "; ".join(c["name"] + "=" + c["value"] for c in owner.context.cookies())
    csrf = token(owner)

    def race(action_forms):
        barrier = Barrier(len(action_forms))

        def send(item):
            action, data = item
            opener = build_opener(NoRedirect(), HTTPSHandler(context=ssl.create_default_context(cafile=certificate)))
            request = Request(url + "/" + action, data=urlencode(data | {"_csrfToken": csrf}).encode(),
                              headers={"Cookie": cookies})
            barrier.wait(timeout=10)
            try:
                with opener.open(request, timeout=30) as response:
                    return response.status
            except HTTPError as error:
                return error.code

        with ThreadPoolExecutor(len(action_forms)) as executor:
            return sorted(executor.map(send, action_forms))

    assert race([("reserve", booking(a, days[6], 35)), ("reserve", booking(b, days[6], 30))]) == [303, 409]
    repeated = booking(a, days[7], 3)
    assert race([("reserve", repeated), ("reserve", repeated)]) == [303, 409]
    assert scalar(f"SELECT COUNT(*) FROM aut_jobs WHERE scheduled_on='{days[6]}'") == "1"
    assert scalar(f"SELECT COUNT(*) FROM aut_jobs WHERE request_uuid='{repeated['reservation']}'") == "1"

    # Registration and execution details reflect recorded state, including after a separate retry.
    issued = job(b, days[1])
    assert owner.goto(url).ok
    expect(owner.get_by_text("この日別予約を取り消す").first).to_have_count(1)
    expected = scalar(f"SELECT SHA2(CONCAT(request_uuid,':',scheduled_on,':',question_count),256) "
                      f"FROM aut_jobs WHERE id={issued}")
    sql(container, f"""
        INSERT INTO aut_registration_results (request_id,zip_sha256,status,actor,processed_at,duration_ms,result)
        VALUES ('isolated-booking-result',UNHEX(SHA2(UUID(),256)),'HELD','content-drive',UTC_TIMESTAMP(6),1,
                JSON_OBJECT('counts',JSON_OBJECT('registered',0),'error','synthetic_result_error'));
        UPDATE aut_jobs j JOIN aut_profiles p ON p.id=j.profile_id
           SET j.status='FAILED',j.issued_revision_id=p.active_revision_id,j.issued_conditions=JSON_OBJECT(),
               j.registration_result_id=LAST_INSERT_ID() WHERE j.id={issued};
        INSERT INTO aut_job_attempts (job_id,attempt_uuid,attempt_no,status,started_at,finished_at,error_details)
        VALUES ({issued},UUID(),1,'FAILED',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),JSON_OBJECT('code','synthetic_attempt_error'));
    """)
    snapshot = (f"SELECT * FROM aut_jobs WHERE id={issued}; SELECT * FROM aut_job_attempts WHERE job_id={issued}; "
                f"SELECT r.* FROM aut_registration_results r JOIN aut_jobs j ON j.registration_result_id=r.id WHERE j.id={issued};")
    before = subprocess.check_output(mysql(container), input=snapshot.encode())
    post(owner, "cancel", 409, dict(job=issued, expected=expected))
    post(owner, "change", 409, dict(job=issued, expected=expected, date=days[8], count=8))
    post(owner, "cancel", 404, dict(job=999999999, expected=expected))
    post(owner, "reserve", 409, booking(a, days[1], 1))
    assert owner.goto(url + f"?tab=history&job={issued}").ok
    expect(owner.locator("main")).to_contain_text("synthetic_result_error")
    expect(owner.get_by_text("0問", exact=True)).to_be_visible()
    owner.get_by_text("試行エラーの詳細").click()
    expect(owner.get_by_text("synthetic_attempt_error", exact=False)).to_be_visible()
    expect(owner.get_by_role("link", name="問題公開管理（S051）へ")).to_have_attribute("href", "/admin/quality?panel=aut")
    assert owner.request.get(origin + "/admin/quality?panel=aut").ok
    retry = owner.get_by_role("link", name="この依頼から再予約")
    retry.click()
    expect(owner.get_by_text(f"元の依頼 #{issued}", exact=False)).to_be_visible()
    expect(owner.locator("#aut-count")).to_have_value("30")
    assert owner.goto(url + f"?retry={issued}&count=4").ok
    expect(owner.locator("#aut-count")).to_have_value("4")
    post(admin, "retry", 403, booking(a, days[8], 4) | {"job": issued})
    post(owner, "retry", 303, booking(a, days[8], 4) | {"job": issued})
    assert job(b, days[8])
    assert before == subprocess.check_output(mysql(container), input=snapshot.encode())
    sql(container, f"UPDATE aut_jobs SET status='PARTIALLY_COMPLETED' WHERE id={issued}")
    post(owner, "retry", 303, booking(b, days[9], 2) | {"job": issued})
    assert scalar(f"SELECT status FROM aut_jobs WHERE id={issued}") == "PARTIALLY_COMPLETED"

    approval_target = job(a, days[0])
    approve_next_revision()
    assert scalar(f"SELECT r.revision_no FROM aut_profiles p JOIN aut_profile_revisions r ON r.id=p.active_revision_id "
                  f"WHERE p.id={a}") == "3"
    assert scalar(f"SELECT issued_revision_id IS NULL FROM aut_jobs WHERE id={approval_target}") == "1"

    post(owner, "limit", 401, dict(expected=50, limit=49))
    assert days[2] in post(owner, "limit", 409, dict(expected=50, limit=44, current=password))
    post(owner, "limit", 303, dict(expected=50, limit=45, current=password))
    post(owner, "stop", 303, dict(expected=1))
    assert scalar(f"SELECT COUNT(*) FROM aut_jobs WHERE id={approval_target} AND status='RESERVED'") == "1"
    assert "停止中" in post(owner, "reserve", 409, booking(a, days[10], 1))
    assert owner.goto(url).ok
    body = post(owner, "cancel", 303, dict(job=approval_target, expected=scalar(
        f"SELECT SHA2(CONCAT(request_uuid,':',scheduled_on,':',question_count),256) FROM aut_jobs WHERE id={approval_target}")))
    assert body == ""
    post(owner, "resume", 303, dict(expected=0, current=password))
    assert owner.goto(url).ok
    expect(owner.get_by_role("row").filter(has_text=days[0])).to_contain_text("予約可能")
    post(owner, "reserve", 303, booking(a, days[0], 18))
    post(owner, "disable", 303, dict(profile=b, expected=1))
    assert "無効" in post(owner, "reserve", 409, booking(b, days[10], 1))
    assert scalar(f"SELECT COUNT(*) FROM aut_jobs WHERE id={issued} AND issued_revision_id IS NOT NULL") == "1"
    for action in ("reserve", "change", "cancel", "retry", "stop", "resume", "enable", "disable", "limit"):
        assert audit(action, "OK") > 0
    assert audit("reserve", "OK") == 8
    assert audit("reserve", "DENIED") >= 8
    assert scalar(f"SELECT JSON_EXTRACT(details,'$.source_job_id') FROM admin_audit_logs WHERE "
                  f"action='aut-production-retry' AND result='OK' AND target_id={job(b, days[9])}") == str(issued)
    post(admin, "skill", 403, dict(deployment="a" * 40, expected="", current=password))
    assert "配備済みコミット" in post(
        owner, "skill", 409, dict(deployment="a" * 40, expected="", current=password))
    assert scalar("SELECT skill_version IS NULL FROM aut_system_settings") == "1"
    old_request = str(uuid4())
    sql(container, f"""
        INSERT INTO aut_jobs (request_uuid,reservation_group_uuid,profile_id,scheduled_on,question_count,
            issued_revision_id,issued_conditions,status)
        SELECT '{old_request}','{old_request}',id,'{jst - timedelta(days=2)}',3,active_revision_id,
            JSON_OBJECT('confirmed_at','2020-01-01T00:00:00Z','recovery_check',
                JSON_OBJECT('state','ABSENT','at','2020-01-02T00:00:00Z')),'ISSUED'
        FROM aut_profiles WHERE id={a};
    """)
    old_job = int(scalar(f"SELECT id FROM aut_jobs WHERE request_uuid='{old_request}'"))
    detail = url + f"?tab=history&job={old_job}"
    assert owner.goto(detail).ok and admin.goto(detail).ok
    expect(admin.get_by_text("未配布または提出なしを確認", exact=False)).to_be_visible()
    expect(admin.get_by_role("button", name="この依頼を終了")).to_have_count(0)
    expect(owner.get_by_role("button", name="この依頼を終了")).to_be_visible()
    post(admin, "close", 403, dict(job=old_job, reason="回収不可", current=password))
    post(owner, "close", 422, dict(job=old_job, reason="", current=password))
    post(owner, "close", 303, dict(job=old_job, reason="提出なしを確認し終了", current=password))
    assert owner.goto(detail).ok
    expect(owner.locator("section[aria-labelledby=aut-job-heading]")).to_contain_text("終了処置済み")
    expect(owner.get_by_text("提出なしを確認し終了", exact=False)).to_be_visible()
    expect(owner.get_by_role("link", name="この依頼から再予約")).to_be_visible()
    assert audit("close", "OK") == 1
    assert scalar(f"SELECT status,question_count,JSON_EXTRACT(issued_conditions,'$.confirmed_at') "
                  f"FROM aut_jobs WHERE id={old_job}") == 'ABANDONED\t3\t"2020-01-01T00:00:00Z"'
    print("PASS AUT-017-08F history recovery, OWNER closure, audit, retry link and deployment trust")
    print("PASS AUT-017-08B JST scheduling, contention, atomic booking, result readback, roles, reauthentication and links")

    start = jst + timedelta(days=40)
    last = (start + timedelta(days=30)).isoformat()
    overflow = (start + timedelta(days=31)).isoformat()
    assert owner.goto(url + f"?profile={a}&count=2").ok
    from_input, to_input = owner.locator("#aut-from"), owner.locator("#aut-to")
    from_input.fill(start.isoformat())
    expect(to_input).to_have_attribute("min", start.isoformat())
    expect(to_input).to_have_attribute("max", last)
    to_input.fill(overflow)
    assert to_input.evaluate("el => el.validity.rangeOverflow")
    to_input.fill(last)
    assert to_input.evaluate("el => el.checkValidity()")
    owner.get_by_role("button", name="日別の予約枠を確認").click()
    expect(owner.locator("#aut-count")).to_have_value("2")
    expect(owner.locator("#aut-reserve")).to_be_visible()

    overlong = booking(a, start.isoformat(), 2, overflow)
    assert "最大31日間" in post(owner, "reserve", 422, overlong)
    assert scalar(f"SELECT COUNT(*) FROM aut_jobs WHERE reservation_group_uuid='{overlong['reservation']}'") == "0"
    assert owner.goto(url + "?" + urlencode(dict(overlong))).status == 422
    expect(owner.get_by_role("alert").filter(has_text="最大31日間")).to_be_visible()
    expect(owner.locator("#aut-to")).to_have_value(overflow)
    expect(owner.locator("#aut-count")).to_have_value("2")
    expect(owner.locator("#aut-reserve")).to_have_count(0)
    longest = booking(a, start.isoformat(), 2, last)
    post(owner, "reserve", 303, longest)
    assert scalar("SELECT CONCAT_WS(':',COUNT(*),MIN(scheduled_on),MAX(scheduled_on)) FROM aut_jobs "
                  f"WHERE reservation_group_uuid='{longest['reservation']}'") == f"31:{start}:{last}"
    print("PASS AUT-017-08B-FIX01 reservation date boundaries, daily limit boundaries and count defaults")

    yesterday = (jst - timedelta(days=1)).isoformat()
    warning = f"{yesterday}（JST）分の発行確認が完了していないため"
    try:
        sql(container, f"UPDATE aut_jobs SET status='ISSUING',scheduled_on='{yesterday}' WHERE id={issued}")
        assert owner.goto(url).ok and admin.goto(url + "?tab=history").ok
        for page in (owner, admin):
            expect(page.get_by_role("alert").filter(has_text=warning)).to_be_visible()
        sql(container, f"UPDATE aut_jobs SET status='ISSUED' WHERE id={issued}")
        assert owner.reload().ok
        expect(owner.get_by_role("alert").filter(has_text=warning)).to_have_count(0)
    finally:
        sql(container, f"UPDATE aut_jobs SET status='PARTIALLY_COMPLETED',scheduled_on='{days[1]}' WHERE id={issued}")
    print("PASS AUT-017-08C-FIX01 unresolved prior issuance warning and cleared warning after confirmation")
    verify_aut_adhoc(origin, container, owner, password, admin, anonymous, a, jst.isoformat())


def verify_aut_adhoc(origin, container, owner, password, admin, anonymous, profile, date):
    """Exercise actual OWNER POST, stable intents, and result pages with an isolated CLI response fixture."""
    url = origin + "/admin/aut-production"
    adhoc = url + "?tab=adhoc"
    screenshots = os.environ.get("DEV008_SCREENSHOTS")

    def capture(name):
        if screenshots:
            path = Path(screenshots) / f"aut017-imp01-b-{name}.png"
            path.parent.mkdir(parents=True, exist_ok=True)
            owner.screenshot(path=str(path), full_page=True)

    def scalar(statement):
        return sql(container, statement).strip()

    def fields():
        return owner.locator("#aut-adhoc-issue").evaluate("f => Object.fromEntries(new FormData(f))")

    def send(page, data, status=303):
        csrf = unquote(next(c["value"] for c in page.context.cookies() if c["name"] == "__Host-workbooks-admin-csrf"))
        result = page.request.post(url, form=data | {"_csrfToken": csrf, "current": password}, max_redirects=0)
        assert result.status == status, (result.status, result.text()[:2500])
        return result.headers.get("location")

    def form(count):
        assert owner.goto(adhoc).ok
        owner.get_by_label("資格・試験版").select_option(str(profile))
        owner.get_by_label("作問数").fill(str(count))
        owner.get_by_role("button", name="発行内容を確認").click()
        expect(owner.locator("#aut-adhoc-issue")).to_be_visible()
        return fields()

    def detail(job):
        return f"{url}?tab=history&job={job}"

    def settle(job, status, requested, registered):
        # Insert the same immutable receipt counters used by the production writer.
        receipt_status = "REGISTERED" if registered else "REJECTED"
        documents = "JSON_OBJECT()" if registered else "NULL"
        sql(container, f"""
            INSERT INTO aut_registration_results
                (package_id,request_id,zip_sha256,status,actor,processed_at,duration_ms,result,reviews,evidence)
            SELECT UUID(),request_uuid,UNHEX(SHA2(UUID(),256)),'{receipt_status}','content-drive',UTC_TIMESTAMP(6),1,
                JSON_OBJECT('aut017','aut017-registration-1','request_id',request_uuid,'job_state','{status}',
                    'counts',JSON_OBJECT('requested',{requested},'registered',{registered},'unproduced',1),
                    'registered',JSON_EXTRACT('{json.dumps([{"question_code": "fixture", "version_no": 1}] * registered)}','$')),
                {documents},{documents}
            FROM aut_jobs WHERE id={job};
            UPDATE aut_jobs SET status='{status}',registration_result_id=LAST_INSERT_ID() WHERE id={job};
            INSERT INTO aut_job_attempts (job_id,attempt_uuid,attempt_no,status,started_at,finished_at)
            VALUES ({job},UUID(),1,'{status}',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6));
        """)

    def current_jobs():
        return int(scalar(f"SELECT COUNT(*) FROM aut_jobs WHERE scheduled_on='{date}'"))

    sql(container, "UPDATE aut_system_settings SET daily_question_limit=12 WHERE id=1")
    assert anonymous.goto(adhoc).status == 401
    assert admin.goto(adhoc).ok
    expect(admin.get_by_text("随時作問はOWNERが実行できます。")).to_be_visible()
    expect(admin.locator("#aut-adhoc-profile")).to_have_count(0)
    owner.set_viewport_size({"width": 1280, "height": 900})
    assert owner.goto(adhoc).ok
    capture("form-pc")
    first = form(3)
    canonical = owner.url
    assert "intent=" in canonical
    assert owner.reload().ok and first["intent"] == fields()["intent"]
    before = current_jobs()
    assert owner.request.post(url, form={"intent": first["intent"], "current": password}).status == 403
    assert send(admin, first, 403) is None
    send(owner, first | {"intent": first["intent"] + "z"}, 422)
    assert current_jobs() == before
    with (Path(os.environ["MEMBER_LOGIN_SESSION_BASE"]) / "aut017-web.lock").open("a") as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        assert owner.goto(origin + send(owner, first)).ok
        assert "発行・受信または保全が実行中" in owner.locator("main").inner_text(), owner.locator("main").inner_text()
        expect(owner.get_by_text("Driveへの配布を確認しました。")).to_have_count(0)
        assert current_jobs() == before and fields()["intent"] == first["intent"]

    owner.get_by_role("button", name="追加依頼を発行").click()
    dialogue = owner.get_by_role("dialog")
    dialogue.get_by_label("現在のパスワード").fill(password)
    dialogue.get_by_role("button", name="追加依頼を発行").click()
    expect(owner.get_by_text("Driveへの配布を確認しました。")).to_be_visible()
    assert current_jobs() == before + 1
    owner.get_by_role("link", name="この依頼の実行履歴").click()
    first_id = int(owner.url.split("job=")[1])
    expect(owner.get_by_text("開始の記録なし", exact=False)).to_be_visible()
    assert owner.goto(origin + send(owner, first)).ok and current_jobs() == before + 1
    settle(first_id, "FAILED", 3, 0)

    second = form(2)
    assert owner.goto(origin + send(owner, second)).ok
    expect(owner.get_by_text("発行処理の応答を確認できませんでした", exact=False)).to_be_visible()
    expect(owner.get_by_text("Driveへの配布を確認しました。")).to_have_count(0)
    assert owner.reload().ok and fields()["intent"] == second["intent"] and current_jobs() == before + 2
    capture("pending-pc")
    owner.get_by_role("link", name="この依頼の実行履歴").click()
    second_id = int(owner.url.split("job=")[1])
    expect(owner.get_by_role("link", name="当日に不足分を再作問", exact=False)).to_have_count(0)
    owner.locator("section").first.get_by_role("link", name="Drive配布を再照合").click()
    assert owner.goto(origin + send(owner, fields())).ok
    expect(owner.get_by_text("Driveへの配布を確認しました。")).to_be_visible()
    assert current_jobs() == before + 2
    settle(second_id, "PARTIALLY_COMPLETED", 2, 1)

    for job, count in ((first_id, 3), (second_id, 1)):
        assert owner.goto(detail(job)).ok
        expect(owner.get_by_role("link", name="この依頼から再予約")).to_be_visible()
        owner.locator("section").first.get_by_role("link", name=f"当日に不足分を再作問（{count}問）").click()
        expect(owner.get_by_role("button", name="不足分を発行")).to_be_visible()
        if job == second_id:
            owner.set_viewport_size({"width": 390, "height": 844})
            assert owner.locator("html").evaluate("el => el.scrollWidth <= innerWidth")
            capture("retry-mobile")
        data = fields()
        assert owner.goto(origin + send(owner, data | {"count": 99})).ok
        expect(owner.get_by_text("Driveへの配布を確認しました。")).to_be_visible()
        owner.get_by_role("link", name="この依頼の実行履歴").click()
        child = int(owner.url.split("job=")[1])
        assert scalar(f"SELECT question_count FROM aut_jobs WHERE id={child}") == str(count)
        expect(owner.get_by_role("link", name=f"依頼 #{job}", exact=True)).to_be_visible()
        assert owner.goto(detail(job)).ok
        expect(owner.get_by_role("link", name=f"依頼 #{child}（発行済み）")).to_be_visible()
        expect(owner.get_by_role("link", name=f"再作問依頼 #{child}", exact=True)).to_be_visible()
        expect(owner.locator("section").first.get_by_role("link", name="当日に不足分を再作問",
                                                        exact=False)).to_have_count(0)
    assert current_jobs() == before + 4
    limit = form(5)
    assert owner.goto(origin + send(owner, limit)).ok
    expect(owner.get_by_text("当日の予約と日次制作上限を確認してください。", exact=False)).to_be_visible()
    assert current_jobs() == before + 4
    assert scalar("SELECT COUNT(*) FROM admin_audit_logs WHERE action='aut-production-authorize-issue' AND result='OK'") != "0"
    assert owner.goto(detail(second_id)).ok
    assert owner.locator("html").evaluate("el => el.scrollWidth <= innerWidth")
    assert owner.get_by_role("link", name=f"依頼 #{second_id} の詳細").evaluate(
        "el => el.getBoundingClientRect().right <= innerWidth"
    )
    capture("history-mobile")
    # Earlier reservation tests may have used most of this account's reauthentication attempts.
    # Check password denial after all operations that need the same authenticated OWNER.
    assert owner.request.post(url, form=limit | {"current": "invalid"}, max_redirects=0).status == 401
    assert current_jobs() == before + 4
    sql(container, "UPDATE aut_system_settings SET daily_question_limit=48 WHERE id=1")
    print("PASS AUT-017-IMP01-B owner and CSRF, immediate issue, same-day retry counts, stable UUID, "
          "unknown response, contention, daily limit and desktop/mobile history")
