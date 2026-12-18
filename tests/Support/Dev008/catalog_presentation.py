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
    assert page.goto(origin + image_path + "?edit=1").ok
    image_form = page.locator('form[enctype="multipart/form-data"]')
    for field in ("code", "alt_text", "rights_notes"):
        image_form.locator(f'[name="{field}"]').fill(upload[field])
    file = image_form.locator('[name="image"]')
    file.set_input_files({"name": "cover.png", "mimeType": "image/png", "buffer": picture})
    image_form.locator('[name="rights_confirmed"]').check()
    trigger = image_form.get_by_role("button", name="画像を下書き登録")
    trigger.click()
    dialog = page.get_by_role("dialog")
    expect(dialog).to_contain_text(upload["code"])
    dialog.get_by_role("button", name="キャンセル").click()
    assert file.evaluate("field => field.files[0].name") == upload["image"]["name"]
    trigger.click()
    dialog.get_by_label("操作理由").select_option("rights")
    dialog.get_by_label("現在のパスワード").fill(password)
    with page.expect_response(lambda response: response.request.method == "POST") as sent:
        dialog.get_by_role("button", name="画像を下書き登録").click()
    assert sent.value.status == 303, sent.value.text()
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


def import_preview(page, origin, payload, expected=200, upload=False, headers=None):
    path = origin + "/admin/catalog/imports"
    assert page.goto(path).ok
    token = page.locator('#catalog-import input[name="_csrfToken"]').input_value()
    source = payload if isinstance(payload, str) else json.dumps(payload, ensure_ascii=False)
    if upload:
        response = page.request.post(path, headers=headers, multipart={
            "_csrfToken": token, "operation": "dry-run",
            "catalog_file": {"name": "fixture.json", "mimeType": "application/json", "buffer": source.encode()},
        })
    else:
        response = page.request.post(path, headers=headers, form={
            "_csrfToken": token, "operation": "dry-run", "catalog_json": source,
        })
    assert response.status == expected, (response.status, response.text()[:1800])
    return response


def response_form(page, response, selector):
    return page.evaluate(
        """([html, selector]) => Object.fromEntries(new FormData(new DOMParser()
            .parseFromString(html,'text/html').querySelector(selector)))""",
        [response.text(), selector],
    )


def bulk_save(page, preview, password):
    form = response_form(page, preview, "#catalog-batch-save")
    return form | {"operation": "save-batch", "reason": "correction", "current": password}


def catalog_post(page, url, fields, expected, **options):
    response = page.request.post(url, form=fields, max_redirects=0, **options)
    assert response.status == expected, (url, response.status, response.text()[-2500:])
    return response


def decision_form(page, url, password, operation="approve"):
    assert page.goto(url).ok, page.locator("body").inner_text()
    form = page.locator("#catalog-" + operation).evaluate("f => Object.fromEntries(new FormData(f))")
    return form | {"operation": operation, "current": password, "impact_confirmed": "1", "reason": "correction"}


def parallel_post(page, url, form):
    from concurrent.futures import ThreadPoolExecutor
    from http.client import HTTPSConnection
    from ssl import _create_unverified_context
    from urllib.parse import urlencode, urlsplit

    address = urlsplit(url)
    cookies = "; ".join(f"{cookie['name']}={cookie['value']}" for cookie in page.context.cookies())
    body = urlencode(form)

    def send():
        connection = HTTPSConnection(address.hostname, address.port, context=_create_unverified_context(), timeout=25)
        try:
            connection.request("POST", address.path, body, {
                "Cookie": cookies, "Content-Type": "application/x-www-form-urlencoded",
            })
            response = connection.getresponse()
            response.read()
            return response.status, response.getheader("location")
        finally:
            connection.close()

    with ThreadPoolExecutor(max_workers=2) as executor:
        outcomes = list(executor.map(lambda _: send(), range(2)))
    assert outcomes[0] == outcomes[1] and outcomes[0][0] == 303, outcomes
    return outcomes[0][1]


def verify_bulk(origin, container, manager, manager_password, owner, owner_password, learner):
    from uuid import uuid4

    checked = datetime.now(ZoneInfo("Asia/Tokyo")).date().isoformat()
    exam, cert = sql(container, "SELECT e.id,c.id FROM exam_versions e JOIN certifications c "
                     "ON c.id=e.certification_id WHERE c.code='sample-ai' AND e.code='2026'").split()
    old = sql(container, f"SELECT id FROM exam_versions WHERE certification_id={cert} AND code='2025'").strip()
    foreign = sql(container, f"SELECT id FROM exam_versions WHERE certification_id<>{cert} LIMIT 1").strip()
    imports = origin + "/admin/catalog/imports"
    drafts = origin + "/admin/catalog/drafts"
    export = owner.request.get(origin + "/admin/imports/export").body()

    def item(key, batch=None):
        condition = f"AND batch_id={batch}" if batch else ""
        return sql(container, f"SELECT id FROM catalog_import_items WHERE item_key LIKE '%{key}' "
                              f"{condition} ORDER BY id DESC LIMIT 1").strip()

    def present(**sections):
        return {"format": "certification-presentation-1", "request_id": str(uuid4()),
                "certification_code": "sample-ai"} | sections

    def materials(*values):
        return {"format": "certification-materials-1", "request_id": str(uuid4()),
                "certification_code": "sample-ai", "materials": list(values)}

    fee = {"fee_jpy": 0, "fee_source_url": "https://exam.invalid/fee", "fee_checked_on": checked}
    round_one = {"exam_version_code": "2026", "code": "bulk-first", "kind": "FIXED",
                 "official_url": "https://exam.invalid/calendar", "checked_on": checked,
                 "exam_starts": {"date": "2026-04-18"}, "apply_deadline": {"at": "2026-04-17T23:59:59+09:00"}}
    presentation = present(exam_profiles=[{"exam_version_code": "2026"} | fee,
                                           {"exam_version_code": "2025"} | fee | {"fee_jpy": 1200}],
                           occurrences=[round_one, round_one | {"code": "bulk-second", "exam_starts": {"date": "2026-05-01"}}])
    assert "入力エラー" in import_preview(manager, origin, json.dumps(presentation).replace(
        '"fee_jpy": 0', '"fee_jpy": 0, "fee_\\u006apy": 1', 1), 422).text()
    for invalid in [
        presentation | {"unknown": True},
        presentation | {"certification_code": "missing-catalog-fixture"},
        present(exam_profiles=[{"exam_version_code": "other-cert-exam"} | fee]),
        present(exam_profiles=[{"exam_version_code": "2026"} | fee | {"fee_jpy": "1"}]),
        present(occurrences=[round_one | {"exam_starts": {"date": "2026-04-18", "extra": 1}}]),
        present(occurrences=[round_one, round_one]),
        present(exam_profiles=[{"exam_version_code": "2026"} | fee] * 100, occurrences=[round_one]),
    ]:
        expected = 413 if len(invalid.get("exam_profiles", [])) == 100 else 422
        assert "入力エラー" in import_preview(manager, origin, invalid, expected).text()
    import_preview(manager, origin, " " * (1048576 + 1), 413)

    legacy = drafts + "/" + item("PROFILE:0")
    legacy_form = decision_form(owner, legacy, owner_password)
    catalog_post(owner, legacy, legacy_form, 303)
    assert sql(container, f"SELECT category FROM certification_profiles WHERE certification_id={cert}").strip() == "PUBLIC"

    book = {"code": "bulk-book", "type": "REFERENCE", "title": "隔離の資格対策書籍",
            "description": "一括登録した紹介文", "canonical_url": "https://publisher.invalid/study",
            "source_url": "https://publisher.invalid/reference", "checked_on": checked,
            "isbn": "9780000000002", "edition": "隔離版",
            "editions": [{"exam_version_code": "2026", "sort_order": 1}, {"exam_version_code": "2025", "sort_order": 2,
                                                                        "learning_purpose": "旧版の基礎復習"}],
            "offers": [{"provider": "fixture", "affiliate_url": "https://shop.invalid/bulk-book", "checked_at": checked},
                       {"provider": "second", "affiliate_url": "https://seller.invalid/bulk-book", "checked_at": checked,
                        "sort_order": 2}]}
    video = {"code": "bulk-video", "type": "YOUTUBE", "title": "無料学習動画の候補",
             "canonical_url": "https://www.youtube.com/watch?v=BLKEXAMPLE1", "source_url": "https://example.invalid/video",
             "checked_on": checked, "editions": [{"exam_version_code": "2026", "sort_order": 4}]}
    course = video | {"code": "bulk-course", "type": "UDEMY", "title": "Udemy講座の候補",
                      "canonical_url": "https://www.udemy.com/course/isolated-example/", "provider_item_key": "course-fixture"}
    packet = materials(book, course, video)
    import_preview(manager, origin, materials(video, video | {"code": "video-duplicate"}), 422)
    import_preview(manager, origin, materials(book | {"editions": [book["editions"][0]] * 2}), 422)
    import_preview(manager, origin, materials(book | {"offers": [book["offers"][0]] * 2}), 422)
    import_preview(manager, origin, materials(video | {"offers": book["offers"]}), 422)

    assert manager.goto(imports).ok
    tokens = manager.locator('#catalog-import input[name="_csrfToken"]').input_value()
    read_state = ("SELECT (SELECT COUNT(*) FROM catalog_import_batches),"
                  "(SELECT COUNT(*) FROM catalog_import_items),(SELECT COUNT(*) FROM materials),"
                  "(SELECT COUNT(*) FROM admin_audit_logs),"
                  "(SELECT MAX(modified) FROM admin_sessions)")
    before = sql(container, read_state)
    dry = catalog_post(manager, imports, {"_csrfToken": tokens, "operation": "dry-run",
                                         "catalog_json": json.dumps(packet)}, 200)
    assert sql(container, read_state) == before
    assert "掲載条件を満たす広告リンクはありません" in dry.text()
    assert "公開には掲載条件を満たす販売先が必要です" not in dry.text()
    assert "未設定の任意項目" in dry.text()

    form = bulk_save(manager, dry, manager_password)
    catalog_post(manager, imports, {k: v for k, v in form.items() if k != "_csrfToken"}, 403)
    catalog_post(manager, imports, form | {"current": "incorrect"}, 401)
    sql(container, "CREATE TRIGGER catalog_batch_fault BEFORE INSERT ON catalog_import_items FOR EACH ROW "
                   "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='isolated batch fault'")
    try:
        catalog_post(manager, imports, form, 503)
        assert sql(container, f"SELECT COUNT(*) FROM catalog_import_batches WHERE request_uuid='{packet['request_id']}'").strip() == "0"
    finally:
        sql(container, "DROP TRIGGER catalog_batch_fault")
    sheet = parallel_post(manager, imports, form)
    assert catalog_post(manager, imports, form, 303).headers["location"] == sheet
    catalog_post(manager, imports, form | {"catalog_json": form["catalog_json"] + " "}, 409)
    batch = sheet.split("batch=")[1].split("&")[0]
    first = drafts + "/" + item("bulk-book", batch)
    assert manager.goto(origin + f"/admin/catalog/{cert}/{old}/materials").ok
    assert manager.locator(f'a[href="{first.removeprefix(origin)}"]').count() == 1
    assert sql(container, f"SELECT COUNT(*) FROM catalog_import_items WHERE batch_id={batch} AND status='DRAFT'").strip() == "3"
    assert sql(container, "SELECT COUNT(*) FROM materials WHERE code LIKE 'bulk-%'").strip() == "0"

    presentation_preview = import_preview(manager, origin, presentation, upload=True)
    saved_pres = catalog_post(manager, imports, bulk_save(manager, presentation_preview, manager_password), 303)
    pres_batch = saved_pres.headers["location"].split("batch=")[1].split("&")[0]
    pres_id = item("bulk-first", pres_batch)
    catalog_post(owner, drafts + "/" + pres_id, decision_form(owner, drafts + "/" + pres_id, owner_password), 303)
    assert sql(container, f"SELECT exam_starts_at FROM exam_occurrences WHERE exam_version_id={exam} AND code='bulk-first'").strip().startswith("2026-04-17 15:00:00")
    assert sql(container, f"SELECT COUNT(*) FROM catalog_import_items WHERE batch_id={pres_batch} AND status='DRAFT'").strip() == "3"
    assert manager.goto(origin + f"/admin/exam-versions?cert={cert}&id={exam}").ok
    basics = manager.locator('form[action$="/actions/edit-exam"]')
    fields = basics.evaluate("f => Object.fromEntries(new FormData(f))")
    before_period = sql(container, f"SELECT CONCAT_WS(':',name,valid_from,valid_to) FROM exam_versions WHERE id={exam}")
    catalog_post(manager, origin + basics.get_attribute("action"), fields | {
        "valid_from": "2026-04-19", "reason": "correction", "current": manager_password,
    }, 409)
    assert sql(container, f"SELECT CONCAT_WS(':',name,valid_from,valid_to) FROM exam_versions WHERE id={exam}") == before_period
    metrics_path = drafts + "/" + item(f"EXAM_PROFILE:{exam}", pres_batch)
    catalog_post(owner, metrics_path, decision_form(owner, metrics_path, owner_password), 303)
    assert sql(container, f"SELECT fee_jpy FROM exam_version_profiles WHERE exam_version_id={exam}").strip() == "0"

    pre_edit = decision_form(owner, first, owner_password)
    image_path = origin + f"/admin/catalog/{cert}/{exam}/images"
    assert manager.goto(image_path).ok
    img_form = manager.locator('form[enctype="multipart/form-data"]')
    picture = Path("webroot/img/questions/dev007-diagram.png").read_bytes()
    assert manager.request.post(image_path, max_redirects=0, multipart={
        "_csrfToken": img_form.locator('input[name="_csrfToken"]').input_value(), "operation": "upload",
        "code": "bulk-approved-cover", "alt_text": "一括承認した表紙", "rights_notes": "隔離試験の許諾",
        "rights_confirmed": "1", "reason": "rights", "current": manager_password,
        "image": {"name": "fixture.png", "mimeType": "image/png", "buffer": picture},
    }).status == 303
    editor = f"/admin/catalog/{cert}/{exam}/materials?draft=" + item("bulk-book", batch)
    changed = edit(manager, origin, editor, {
        "fields[image_code]": "bulk-approved-cover",
        f"material_group[editions][{old}][sort_order]": "12",
        "material_group[offers][1][sort_order]": "15",
    }, manager_password)
    assert changed.status == 303, changed.text()
    catalog_post(owner, first, pre_edit, 409)
    approve = decision_form(owner, first, owner_password)
    assert "旧版の基礎復習" in owner.locator("main").inner_text()
    assert "https://seller.invalid/bulk-book" in owner.locator("main").inner_text()
    assert manager.goto(first).ok
    assert manager.locator("#catalog-approve").count() == 0
    worker_csrf = manager.locator('#catalog-cancel input[name="_csrfToken"]').input_value()
    catalog_post(manager, first, approve | {"current": manager_password, "_csrfToken": worker_csrf}, 403)
    catalog_post(owner, first, approve | {"_csrfToken": "invalid"}, 403)
    catalog_post(owner, first, approve | {"current": "incorrect"}, 401)
    catalog_post(owner, first, approve, 409, headers={"X-Catalog-Fixture-Revoked": "1"})

    if folder := os.environ.get("IMP_AD_003_C_SCREENSHOTS"):
        output = Path(folder)
        output.mkdir(parents=True, exist_ok=True)
        for suffix, width, height in (("pc", 1440, 1000), ("mobile", 390, 844)):
            owner.set_viewport_size({"width": width, "height": height})
            for name, url in (("import", imports), ("drafts", origin + sheet), ("approval", first)):
                assert owner.goto(url).ok
                assert owner.evaluate("document.documentElement.scrollWidth === window.innerWidth"), url
                owner.screenshot(path=output / f"{name}-{suffix}.png", full_page=True)
            assert owner.goto(imports).ok
            owner.locator('textarea[name="catalog_json"]').fill(json.dumps(packet, ensure_ascii=False, indent=2))
            owner.get_by_role("button", name="Dry Runで確認").click()
            expect(owner.get_by_role("heading", name="Dry Run", exact=True)).to_be_visible()
            assert owner.evaluate("document.documentElement.scrollWidth === window.innerWidth")
            owner.screenshot(path=output / f"dry-run-{suffix}.png", full_page=True)
        owner.set_viewport_size({"width": 1280, "height": 900})

    sql(container, "CREATE TRIGGER catalog_approval_audit_fault BEFORE INSERT ON admin_audit_logs FOR EACH ROW "
                   "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='isolated approval audit fault'")
    try:
        catalog_post(owner, first, approve, 503)
        assert sql(container, "SELECT COUNT(*) FROM materials WHERE code='bulk-book'").strip() == "0"
        assert sql(container, "SELECT status FROM material_images WHERE code='bulk-approved-cover'").strip() == "DRAFT"
        assert sql(container, f"SELECT status FROM catalog_import_items WHERE id={item('bulk-book', batch)}").strip() == "DRAFT"
    finally:
        sql(container, "DROP TRIGGER catalog_approval_audit_fault")
    parallel_post(owner, first, approve)
    assert sql(container, f"SELECT COUNT(*) FROM catalog_import_items WHERE batch_id={batch} AND status='DRAFT'").strip() == "2"
    book_id = sql(container, "SELECT id FROM materials WHERE code='bulk-book'").strip()
    assert sql(container, f"SELECT sort_order FROM material_exam_versions WHERE material_id={book_id} AND exam_version_id={old}").strip() == "12"
    assert sql(container, f"SELECT GROUP_CONCAT(sort_order ORDER BY sort_order) FROM material_links WHERE material_id={book_id}").strip() == "0,15"
    public_image = origin + f"/materials/{exam}/{book_id}/image"
    assert learner.request.get(public_image).body() == picture
    assert learner.request.get(public_image, headers={"X-Catalog-Fixture-Revoked": "1"}).ok
    # A valid second offer keeps the book visible when the first campaign is withdrawn.
    listing = learner.request.get(origin + "/certifications/sample-ai", headers={"X-Catalog-Fixture-Revoked": "1"})
    assert "seller.invalid/bulk-book" in listing.text() and "shop.invalid/bulk-book" not in listing.text()

    sql(container, f"INSERT INTO material_exam_versions (material_id,exam_version_id,sort_order) VALUES ({book_id},{foreign},99)")
    update = {k: v for k, v in book.items() if k not in {"image_code", "description", "offers"}}
    update |= {"title": "更新候補の書籍", "image_code": None}
    update["editions"] = update["editions"][:1]
    preview = import_preview(manager, origin, materials(update))
    assert "影響する資格・試験版" in preview.text() and "更新" in preview.text()
    update_saved = catalog_post(manager, imports, bulk_save(manager, preview, manager_password), 303)
    update_batch = update_saved.headers["location"].split("batch=")[1].split("&")[0]
    stale_url = drafts + "/" + item("bulk-book", update_batch)
    stale_form = decision_form(owner, stale_url, owner_password)
    assert sql(container, f"SELECT title FROM materials WHERE id={book_id}").strip() == book["title"]

    stop(manager, origin, f"/admin/catalog/{cert}/{exam}/images?code=bulk-approved-cover", manager_password)
    assert learner.request.get(public_image).status == 404
    fallback = learner.request.get(origin + "/certifications/sample-ai")
    assert book["title"] in fallback.text() and "一括承認した表紙" not in fallback.text()
    stop(manager, origin, f"/admin/catalog/{cert}/{exam}/materials?code=bulk-book", manager_password)
    catalog_post(owner, stale_url, stale_form, 409)
    catalog_post(owner, first, approve, 303)
    assert sql(container, f"SELECT status FROM materials WHERE id={book_id}").strip() == "SUSPENDED"

    repub = import_preview(manager, origin, materials(update))
    repub_batch = catalog_post(manager, imports, bulk_save(manager, repub, manager_password), 303)
    repub_id = repub_batch.headers["location"].split("batch=")[1].split("&")[0]
    repub_url = drafts + "/" + item("bulk-book", repub_id)
    confirmation = decision_form(owner, repub_url, owner_password)
    catalog_post(owner, repub_url, confirmation, 422)
    catalog_post(owner, repub_url, confirmation | {"republish": "1"}, 303)
    assert sql(container, f"SELECT CONCAT(title,':',description,':',material_image_id IS NULL) FROM materials WHERE id={book_id}").strip() == "更新候補の書籍:一括登録した紹介文:1"
    assert sql(container, f"SELECT COUNT(*) FROM material_exam_versions WHERE material_id={book_id}").strip() == "3"
    assert sql(container, f"SELECT COUNT(*) FROM material_links WHERE material_id={book_id}").strip() == "2"
    assert "変更なし" in import_preview(manager, origin, materials(update)).text()

    video_url = drafts + "/" + item("bulk-video", batch)
    video_form = decision_form(owner, video_url, owner_password)
    catalog_post(owner, video_url, video_form, 422)
    catalog_post(owner, video_url, video_form | {"video_confirmed": "1"}, 303)
    assert sql(container, "SELECT COUNT(*) FROM material_links l JOIN materials m ON m.id=l.material_id "
                          "WHERE m.code='bulk-video'").strip() == "0"

    course_id = item("bulk-course", batch)
    course_edit = f"/admin/catalog/{cert}/{exam}/materials?draft={course_id}"
    supplement = edit(manager, origin, course_edit, {
        "offer_enabled": "1", "offer[provider]": "fixture", "offer[checked_at]": checked,
        "offer[affiliate_url]": "https://shop.invalid/unapproved-course",
    }, manager_password)
    assert supplement.status == 303, supplement.text()
    cancel_url = drafts + "/" + course_id
    assert owner.goto(cancel_url).ok
    assert owner.locator("#catalog-approve").count() == 0
    cancel = decision_form(manager, cancel_url, manager_password, "cancel")
    catalog_post(manager, cancel_url, cancel | {"decision_id": approve["decision_id"]}, 409)
    catalog_post(manager, cancel_url, cancel, 303)
    catalog_post(manager, cancel_url, cancel, 303)
    catalog_post(manager, cancel_url, cancel | {"reason": "rights"}, 409)
    assert manager.goto(cancel_url).ok and "取消済み" in manager.locator("main").inner_text()

    # Existing draft payloads can be approved directly with the campaign registry empty.
    direct_book = {k: v for k, v in book.items() if k not in {"offers", "isbn"}} | {
        "code": "bulk-direct-book", "title": "広告なしの参考書", "canonical_url": "https://publisher.invalid/books/direct",
    }
    direct_course = course | {"code": "bulk-direct-course", "title": "広告なしのUdemy講座"}
    assert "正規" in import_preview(manager, origin, materials(direct_book | {
        "canonical_url": "https://hb.afl.rakuten.co.jp/ichiba/fixture/",
    }), 422).text()
    no_campaigns = {"X-Catalog-Fixture-Revoked": "all"}
    for actor in (manager, owner, learner):
        actor.context.set_extra_http_headers(no_campaigns)
    try:
        # A known URL still cannot be used after its campaign has been removed.
        assert "正規URL" in import_preview(manager, origin, materials(direct_book | {
            "canonical_url": "https://shop.invalid/bulk-book/",
        }), 422, headers=no_campaigns).text()
        plain = import_preview(manager, origin, materials(direct_book, direct_course), headers=no_campaigns)
        assert "公開保留理由" not in plain.text()
        direct_batch = catalog_post(manager, imports, bulk_save(manager, plain, manager_password), 303, headers=no_campaigns)
        batch_id = direct_batch.headers["location"].split("batch=")[1].split("&")[0]
        for material in (direct_book, direct_course):
            path = drafts + "/" + item(material["code"], batch_id)
            form = decision_form(owner, path, owner_password)
            expect(owner.get_by_text("掲載条件を満たす広告リンクはありません", exact=False)).to_be_visible()
            catalog_post(owner, path, form, 303, headers=no_campaigns)
        assert sql(container, "SELECT COUNT(*) FROM materials WHERE code LIKE 'bulk-direct-%' "
                              "AND status='PUBLISHED'").strip() == "2"
        assert sql(container, "SELECT COUNT(*) FROM material_links l JOIN materials m ON m.id=l.material_id "
                              "WHERE m.code LIKE 'bulk-direct-%'").strip() == "0"
        for suffix in ("", "/2026"):
            assert learner.goto(origin + "/certifications/sample-ai" + suffix).ok
            for material in (direct_book, direct_course):
                card = learner.locator(".catalog-material").filter(has_text=material["title"])
                expect(card.get_by_role("link")).to_have_attribute("href", material["canonical_url"])
                expect(card.locator("[data-material], a[rel~=sponsored]")).to_have_count(0)
                expect(card.get_by_text("広告・アフィリエイトリンク")).to_have_count(0)
                expect(card.locator("img")).to_have_attribute("src", "/img/material-placeholder.png")
    finally:
        for actor in (manager, owner, learner):
            actor.context.set_extra_http_headers({})
    assert owner.request.get(origin + "/admin/imports/export").body() == export
    assert "https" not in sql(container, "SELECT COALESCE(GROUP_CONCAT(details),'') FROM admin_audit_logs "
                                       "WHERE action IN ('catalog-batch-save','catalog-draft-approve','catalog-draft-cancel')")
    print("PASS IMP-AD-003-C bulk formats, dry run, grouped completion, approval, replay, rollback and stopped targets")


def verify_guest_bulk(origin, container, owner, password):
    from uuid import uuid4

    checked = datetime.now(ZoneInfo("Asia/Tokyo")).date().isoformat()
    document = {"format": "certification-presentation-1", "certification_code": "sample-ai",
                "request_id": str(uuid4()), "profile": {"category": "PUBLIC",
                "category_source_url": "https://exam.invalid/source", "category_checked_on": checked}}
    response = import_preview(owner, origin, document)
    saved = catalog_post(owner, origin + "/admin/catalog/imports", bulk_save(owner, response, password), 303)
    batch = saved.headers["location"].split("batch=")[1].split("&")[0]
    item = sql(container, f"SELECT id FROM catalog_import_items WHERE batch_id={batch}").strip()
    url = origin + "/admin/catalog/drafts/" + item
    catalog_post(owner, url, decision_form(owner, url, password), 303)
    assert owner.goto(origin + "/admin").ok
    print("PASS IMP-AD-003-C guest catalog inventory after bulk registration and approval")
