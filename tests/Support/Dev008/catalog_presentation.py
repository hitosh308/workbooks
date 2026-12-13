"""Exercise S046 and S047 against the runner's isolated MySQL and active admin session."""
import json
import os
from datetime import datetime
from pathlib import Path
from zoneinfo import ZoneInfo

from playwright.sync_api import expect

from browser import sql


def edit(page, origin, path, fields, password=None):
    assert page.goto(origin + path).ok
    editor = page.locator("#catalog-editor")
    before = editor.evaluate("f => Object.fromEntries(new FormData(f))")
    values = before | fields | {"operation": "preview"}
    action = origin + editor.get_attribute("action")
    preview = page.request.post(action, form=values, max_redirects=0)
    if password is None or preview.status != 200:
        return preview
    after = page.evaluate(
        """html => Object.fromEntries(new FormData(
            new DOMParser().parseFromString(html, 'text/html').querySelector('#catalog-editor')))""",
        preview.text(),
    )
    output = page.request.post(action, form=after | {
        "operation": "save", "reason": "correction", "current": password,
    }, max_redirects=0)
    return output


def stop(page, origin, path, password, offer=None, expected=303):
    assert page.goto(origin + path).ok
    button = page.locator('button[value="stop-offer"]' if offer is not None else 'button[value="stop"]')
    if offer is not None:
        button = page.locator(f'form:has(input[name="offer_id"][value="{offer}"]) button[value="stop-offer"]')
    form = button.locator("..").locator("xpath=ancestor-or-self::form").first
    fields = form.evaluate("f => Object.fromEntries(new FormData(f))")
    response = page.request.post(origin + form.get_attribute("action"), form=fields | {
        "operation": "stop-offer" if offer is not None else "stop", "reason": "rights", "current": password,
    }, max_redirects=0)
    assert response.status == expected, response.text()


def verify(origin, container, page, password, guest):
    exam, cert = sql(container, "SELECT e.id,c.id FROM exam_versions e JOIN certifications c "
                     "ON c.id=e.certification_id WHERE c.code='sample-ai' AND e.code='2026'").split()
    old = sql(container, f"SELECT id FROM exam_versions WHERE certification_id={cert} AND code='2025'").strip()
    wrong = sql(container, f"SELECT id FROM exam_versions WHERE certification_id<>{cert} LIMIT 1").strip()
    profile = f"/admin/catalog/{cert}/0/profile"
    base = f"/admin/catalog/{cert}/{exam}"
    checked = datetime.now(ZoneInfo("Asia/Tokyo")).date().isoformat()
    category = {
        "fields[category]": "PUBLIC", "fields[category_source_url]": "https://exam.invalid/category",
        "fields[category_checked_on]": checked, "fields[category_conditions]": "隔離確認",
    }
    export = page.request.get(origin + "/admin/imports/export")
    assert export.ok
    authoring_before = export.body()
    assert guest.request.get(origin + profile).status == 401
    assert page.request.get(origin + f"/admin/catalog/{cert}/{wrong}/metrics").status == 404
    assert edit(page, origin, profile, category | {"fields[category_checked_on]": "2099-01-01"}).status == 422
    assert edit(page, origin, profile, {}).ok
    assert sql(container, "SELECT COUNT(*) FROM catalog_import_items").strip() == "0"
    output = edit(page, origin, profile, category, password)
    assert output.status == 303, output.text()
    draft_url = output.headers["location"]
    assert page.goto(origin + draft_url).ok
    expect(page.locator('[name="fields[category]"]')).to_have_value("PUBLIC")
    expect(page.get_by_role("link", name="資格紹介情報 #1", exact=False)).to_be_visible()
    editor = page.locator("#catalog-editor")
    original = editor.evaluate("f => Object.fromEntries(new FormData(f))")
    preview = page.request.post(origin + profile, form=original | {"operation": "preview"})
    form = page.evaluate(
        "html => Object.fromEntries(new FormData(new DOMParser().parseFromString(html,'text/html')"
        ".querySelector('#catalog-editor')))", preview.text(),
    )
    form.update(operation="save", reason="correction", current=password)
    assert page.request.post(origin + profile, form={k: v for k, v in form.items() if k != "_csrfToken"},
                             max_redirects=0).status == 403
    assert page.request.post(origin + profile, form=form | {"current": ""}, max_redirects=0).status == 401
    assert page.request.post(origin + profile, form=form, max_redirects=0).status == 303
    assert page.request.post(origin + profile, form=form, max_redirects=0).status == 409
    assert sql(container, "SELECT COUNT(*) FROM certification_profiles").strip() == "0"

    metrics = {
        "fields[difficulty_level]": "3", "fields[difficulty_basis]": "ESTIMATE",
        "fields[difficulty_conditions]": "隔離用の推定根拠", "fields[difficulty_checked_on]": checked,
        "fields[study_hours_min]": "20", "fields[study_hours_max]": "30", "fields[study_basis]": "OFFICIAL",
        "fields[study_source_url]": "https://exam.invalid/hours", "fields[study_checked_on]": checked,
        "fields[pass_rate_pct]": "0", "fields[pass_exam_year]": "2025", "fields[pass_source_url]": "https://exam.invalid/annual",
        "fields[pass_checked_on]": checked, "fields[fee_jpy]": "0",
        "fields[fee_source_url]": "https://exam.invalid/fee", "fields[fee_checked_on]": checked,
    }
    assert edit(page, origin, base + "/metrics", metrics | {"fields[study_hours_min]": "31"}).status == 422
    assert edit(page, origin, base + "/metrics", metrics | {"fields[difficulty_level]": "6"}).status == 422
    output = edit(page, origin, base + "/metrics", metrics, password)
    assert output.status == 303, output.text()
    payload = json.loads(sql(container, "SELECT draft_payload FROM catalog_import_items WHERE kind='EXAM_PROFILE'"))
    assert payload["exam_version_id"] == int(exam)
    assert payload["fields"]["pass_exam_session"] is None and "年度集計" in payload["fields"]["pass_conditions"]
    assert payload["fields"]["fee_jpy"] == 0
    assert sql(container, "SELECT COUNT(*) FROM exam_version_profiles").strip() == "0"
    sql(container, f"""INSERT INTO exam_version_profiles (exam_version_id,status,fee_jpy,fee_checked_on,fee_source_url,
            created,modified) VALUES ({old},'PUBLISHED',300,'{checked}','https://exam.invalid/old',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))""")
    copy_path = f"{base}/metrics?copy={old}"
    assert edit(page, origin, copy_path, {}).status == 422
    copy = edit(page, origin, copy_path, {"copy_confirmed": "1"}, password)
    assert copy.status == 303, copy.text()
    assert sql(container, "SELECT COUNT(*) FROM exam_version_profiles").strip() == "1"
    stop(page, origin, f"/admin/catalog/{cert}/{old}/metrics", password)

    schedule = {
        "code": "sample-first", "fields[title]": "隔離試験 第1回", "fields[kind]": "FIXED",
        "fields[official_url]": "https://exam.invalid/schedule", "fields[checked_on]": checked,
        "fields[exam_starts]": "2026-04-18", "fields[exam_ends]": "2026-04-18",
        "fields[apply_starts]": "2026-03-01", "fields[apply_deadline]": "2026-04-17 00:15",
    }
    path = base + "/schedule"
    assert edit(page, origin, path, schedule | {"fields[exam_starts]": "2025-04-18"}).status == 422
    assert edit(page, origin, path, schedule | {"fields[apply_deadline]": "2026-02-28 22:00"}).status == 422
    assert edit(page, origin, path, schedule | {"fields[kind]": "UNANNOUNCED"}).status == 422
    output = edit(page, origin, path, schedule, password)
    assert output.status == 303, output.text()
    for code, kind, rolling in [("cbt", "CBT", "1"), ("to-be-announced", "UNANNOUNCED", "0")]:
        saved = edit(page, origin, path, {"code": code, "fields[kind]": kind, "fields[rolling]": rolling,
                                        "fields[official_url]": "https://exam.invalid/schedule",
                                        "fields[checked_on]": checked}, password)
        assert saved.status == 303, saved.text()
    assert sql(container, "SELECT COUNT(*) FROM exam_occurrences").strip() == "0"

    youtube = {"code": "fixture-video", "fields[title]": "隔離学習動画", "fields[material_type]": "YOUTUBE",
               "fields[provider_item_key]": "abcdefghijk", "fields[source_url]": "https://exam.invalid/video",
               "fields[checked_on]": checked}
    mpath = base + "/materials"
    assert edit(page, origin, mpath, youtube | {"fields[publisher]": "不可"}).status == 422
    assert edit(page, origin, mpath, youtube | {"offer_enabled": "1", "offer[provider]": "fixture",
                                              "offer[affiliate_url]": "https://shop.invalid/book"}).status == 422
    assert edit(page, origin, mpath, youtube | {"fields[provider_item_key]": "short"}).status == 422
    video = edit(page, origin, mpath, youtube, password)
    assert video.status == 303, video.text()
    assert "https://www.youtube.com/watch?v=abcdefghijk" in sql(
        container, "SELECT draft_payload FROM catalog_import_items WHERE item_key LIKE '%:fixture-video'")
    udemy = youtube | {"code": "fixture-course", "fields[material_type]": "UDEMY",
                       "fields[provider_item_key]": "test-course", "fields[canonical_url]": "https://www.udemy.com/course/test/"}
    assert edit(page, origin, mpath, udemy | {"fields[canonical_url]": "https://exam.invalid/course/test/"}).status == 422
    assert edit(page, origin, mpath, udemy, password).status == 303
    assert sql(container, "SELECT COUNT(*) FROM materials WHERE code IN ('fixture-video','fixture-course')").strip() == "0"

    image_path = base + "/images"
    assert page.goto(origin + image_path).ok
    token = page.locator('form[enctype="multipart/form-data"] input[name="_csrfToken"]').input_value()
    picture = Path("webroot/img/questions/dev007-diagram.png").read_bytes()
    question_rows = sql(container, "SELECT GROUP_CONCAT(CONCAT(id,HEX(content_hash)) ORDER BY id) FROM media_assets")
    upload = {"operation": "upload", "code": "fixture-material-cover", "alt_text": "隔離教材の表紙",
              "rights_notes": "隔離試験で使用する許諾", "reason": "rights", "current": password, "_csrfToken": token,
              "image": {"name": "cover.png", "mimeType": "image/png", "buffer": picture}}
    def send(data):
        return page.request.post(origin + image_path, multipart=data, max_redirects=0)
    assert send(upload).status == 422
    upload["rights_confirmed"] = "1"
    assert send(upload | {"current": "-wrong-"}).status == 401
    sql(container, "CREATE TRIGGER catalog_image_audit_fault BEFORE INSERT ON admin_audit_logs FOR EACH ROW "
                   "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='isolated catalog image audit fault'")
    try:
        assert send(upload).status == 422
        assert sql(container, "SELECT COUNT(*) FROM material_images WHERE code='fixture-material-cover'").strip() == "0"
    finally:
        sql(container, "DROP TRIGGER catalog_image_audit_fault")
    first = send(upload)
    assert first.status == 303, first.text()
    assert send(upload).status == 303
    assert send(upload | {"alt_text": "差し替えは禁止"}).status == 422
    admin_image = origin + "/admin/catalog/images/fixture-material-cover"
    assert guest.request.get(admin_image).status == 401
    response = page.request.get(admin_image)
    assert response.ok and response.body() == picture
    assert sql(container, "SELECT COUNT(*) FROM material_images WHERE code='fixture-material-cover' AND status='DRAFT'").strip() == "1"
    assert sql(container, "SELECT GROUP_CONCAT(CONCAT(id,HEX(content_hash)) ORDER BY id) FROM media_assets") == question_rows
    book = {"code": "fixture-book-candidate", "fields[title]": "隔離教材候補", "fields[material_type]": "REFERENCE",
            "fields[image_code]": "fixture-material-cover", "fields[publisher]": "隔離出版社"}
    assert edit(page, origin, mpath, book, password).status == 303
    stop(page, origin, image_path + "?code=fixture-material-cover", password)
    assert page.request.get(admin_image).status == 404
    assert edit(page, origin, mpath, book).status == 422
    assert sql(container, "SELECT COUNT(*) FROM admin_audit_logs WHERE action='catalog-image-store' AND result='OK'").strip() == "1"
    assert sql(container, "SELECT COUNT(*) FROM admin_audit_logs WHERE action='catalog-draft-save' AND result='OK'").strip() == "10"
    assert not any(s in sql(container, "SELECT COALESCE(GROUP_CONCAT(details),'') FROM admin_audit_logs "
                                             "WHERE action LIKE 'catalog-%'") for s in ["http", "隔離試験で使用"])
    assert page.request.get(origin + "/admin/imports/export").body() == authoring_before
    if folder := os.environ.get("DEV008_SCREENSHOTS"):
        output = Path(folder)
        output.mkdir(parents=True, exist_ok=True)
        targets = {"s046-profile": draft_url, "s047-metrics": base + "/metrics",
                   "s047-schedule": base + "/schedule", "s047-materials": video.headers["location"],
                   "s047-images": image_path + "?code=fixture-material-cover"}
        for name, target in targets.items():
            for suffix, width, height in (("pc", 1440, 1000), ("mobile", 390, 844)):
                page.set_viewport_size({"width": width, "height": height})
                assert page.goto(origin + target).ok
                assert page.evaluate("document.documentElement.scrollWidth === window.innerWidth"), target
                page.screenshot(path=output / f"{name}-{suffix}.png", full_page=True)
        page.set_viewport_size({"width": 320, "height": 740})
    print("PASS IMP-AD-003-B scoped drafts, validation, image admission, reauthentication, audit and conflicts")
