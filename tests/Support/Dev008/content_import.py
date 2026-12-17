"""Validate and commit packages through the authenticated HTTP entry points on the isolated database."""
from concurrent.futures import ThreadPoolExecutor
import copy
import hashlib
import http.client
import io
import json
import signal
import ssl
import subprocess
import time
import urllib.error
import urllib.request
from urllib.parse import urlsplit
from pathlib import Path
from uuid import uuid4
import zipfile

from playwright.sync_api import expect

from browser import sql


def verify(origin, container, directory, manager, other):
    def query(statement):
        return sql(container, statement).strip()

    assert manager.goto(origin + "/admin/imports").ok
    csrf = manager.locator("input[name=_csrfToken]").first.input_value()
    headers = {"X-CSRF-Token": csrf}
    base = origin + "/admin/api/v1/imports"
    sample = json.loads(Path("resources/content/genai-example.json").read_text())
    manifest = sample["manifest"]
    uuid = manifest["package_id"]

    def upload(package, files=None, expected=200, page=manager, token=csrf):
        data = json.dumps(package, ensure_ascii=False).encode()
        filename = "content.json"
        if files is not None:
            archive = io.BytesIO()
            with zipfile.ZipFile(archive, "w", zipfile.ZIP_DEFLATED) as z:
                z.writestr("content.json", data)
                for path, blob in files.items():
                    z.writestr(path, blob)
            data = archive.getvalue()
            filename = "upload.zip"
        result = page.request.post(base + "/validate", headers={"X-CSRF-Token": token}, multipart={
            "file": {"name": filename, "mimeType": "application/octet-stream", "buffer": data}})
        assert result.status == expected, (result.status, result.text()[:300])
        if expected == 200:
            return result.json()["data"]

    def commit(info, operation=None, expected=200):
        response = manager.request.post(base + "/" + info["batch_id"] + "/commit", headers=headers, data={
            "operation_id": operation or str(uuid4()), "package_hash": info["package_hash"]})
        assert response.status == expected, (response.status, response.text()[:300])
        if expected == 200:
            return response.json()["data"]

    missing = upload(sample)
    assert missing["status"] == "INVALID" and "未登録の分野" in missing["issues"][0]["message"]
    query("INSERT INTO categories (code,name,status,created,modified) "
          "VALUES ('ai-example','AI（例）','DRAFT',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))")
    initial = upload(sample)
    assert initial["status"] == "VALIDATED"
    assert query("SELECT COUNT(*) FROM certifications WHERE code='genai-example'") == "0"
    assert other.request.get(base + "/" + initial["batch_id"]).status == 404
    assert manager.request.get(origin + "/admin/imports/" + initial["batch_id"]).ok
    changed = copy.deepcopy(sample)
    changed["categories"][0]["name"] += "2"
    upload(changed, expected=409)
    image = Path("webroot/img/questions/dev007-diagram.png").read_bytes()
    sample = copy.deepcopy(sample)
    sample["manifest"]["package_id"] = uuid = str(uuid4())
    code = "Q-" + hashlib.sha256((uuid + "/sample-q1").encode()).hexdigest()[:32]
    image_path = "images/example.png"
    files = {image_path: image}
    sample["manifest"]["files"].append(image_path)
    sample["manifest"]["expected_counts"]["media_assets"] = 1
    sample["media_assets"] = [{"code": "import-figure", "file": image_path, "rights_notes": "検証用図",
                               "alt_text": "検証図"}]
    sample["questions"][0]["media"] = ["import-figure"]
    upload(sample, {"notes.txt": b"unused"}, 422)
    upload(sample, {"images/../example.png": b"unused"}, 422)
    upload(sample, {f"images/{i}.png": b"" for i in range(101)}, 413)
    bad_rights = copy.deepcopy(sample)
    bad_rights["media_assets"][0]["rights_notes"] = " "
    upload(bad_rights, files, 422)
    bad_alt = copy.deepcopy(sample)
    del bad_alt["media_assets"][0]["alt_text"]
    upload(bad_alt, files, 422)
    upload(sample, {image_path: b"not an image"}, 422)
    upload(sample, {image_path: b"0" * 65536}, 413)
    info = upload(sample, files)
    assert info["status"] == "VALIDATED", info
    assert info["counts"]["created"] == 8 and info["counts"]["skipped"] == 1, info
    root = directory / "media"
    target = root / "images" / ("import-" + hashlib.sha256(image).hexdigest() + ".png")
    assert not target.exists()
    query("CREATE TRIGGER reject_import BEFORE INSERT ON question_choices FOR EACH ROW "
          "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='isolated import test'")
    try:
        failed = commit(info)
        assert failed["status"] == "FAILED" and failed["counts"]["created"] == failed["counts"]["updated"] == 0
    finally:
        query("DROP TRIGGER reject_import")
    assert not target.exists()
    assert query("SELECT COUNT(*) FROM certifications WHERE code='genai-example'") == "0"
    info = upload(sample, files)
    # Kill a real transaction-owning process after image publication and business inserts but before COMMIT.
    worker = subprocess.run(["php", "-r", r"""
        require 'vendor/autoload.php';
        require 'config/bootstrap.php';
        $db = Cake\Datasource\ConnectionManager::get('default');
        $files = new App\Service\Content\ImportFiles($db);
        $files->acquire();
        $db->begin();
        $batches = new App\Service\Content\ImportBatches($db, $files);
        $result = $batches->commit($argv[1], (int)$argv[2], $argv[3], $argv[4]);
        if ($result['status'] !== 'COMMITTED') { exit(2); }
        posix_kill(getmypid(), SIGKILL);
    """, info["batch_id"], query("SELECT id FROM admins WHERE login_id='worker'"), info["package_hash"], str(uuid4())])
    assert worker.returncode == -signal.SIGKILL and target.exists()
    assert query("SELECT COUNT(*) FROM certifications WHERE code='genai-example'") == "0"
    assert manager.goto(origin + "/admin/imports").ok and not target.exists()

    operation = str(uuid4())
    cookie = "; ".join(c["name"] + "=" + c["value"] for c in manager.context.cookies())
    def confirm(_):
        request = urllib.request.Request(base + "/" + info["batch_id"] + "/commit",
            data=json.dumps({"operation_id": operation, "package_hash": info["package_hash"]}).encode(),
            headers=headers | {"Content-Type": "application/json", "Cookie": cookie})
        with urllib.request.urlopen(request, context=ssl.create_default_context(cafile=directory / "cert.pem")) as response:
            return json.load(response)["data"]

    with ThreadPoolExecutor(2) as pool:
        first, committed = pool.map(confirm, range(2))
    assert first == committed == commit(info, operation) == upload(sample, files)
    assert target.read_bytes() == image
    assert not (root / "imports" / (uuid + ".upload")).exists()
    assert query(f"SELECT COUNT(*) FROM questions WHERE code='{code}'") == "1"
    assert query(f"SELECT v.status,v.approved_quality_review_id IS NULL FROM question_versions v "
                 f"JOIN questions q ON q.id=v.question_id WHERE q.code='{code}'") == "DRAFT\t1"
    assert manager.request.get(base + "/" + info["batch_id"]).json()["data"] == committed
    frozen = query(f"SELECT JSON_UNQUOTE(JSON_EXTRACT(validation_result,'$.version_hashes.\"{code}/1\"')) "
                   f"FROM import_batches WHERE package_uuid='{uuid}'")
    assert len(frozen) == 64

    def single(section, rows):
        return {"manifest": manifest | {"package_id": str(uuid4()), "expected_counts": {section: len(rows)}},
                section: rows}

    # Drop the socket after sending the complete request and before reading any HTTP response.
    disconnected = upload(single("knowledge_items", [{"code": "lost-import-result", "name": "再送確認"}]))
    lost_operation = str(uuid4())
    endpoint = urlsplit(base + "/" + disconnected["batch_id"] + "/commit")
    connection = http.client.HTTPSConnection(endpoint.hostname, endpoint.port,
        context=ssl.create_default_context(cafile=directory / "cert.pem"))
    connection.request("POST", endpoint.path,
        json.dumps({"operation_id": lost_operation, "package_hash": disconnected["package_hash"]}),
        headers | {"Content-Type": "application/json", "Cookie": cookie})
    connection.close()
    for _ in range(50):
        if query("SELECT COUNT(*) FROM knowledge_items WHERE code='lost-import-result'") == "1":
            break
        time.sleep(0.1)
    else:
        raise AssertionError("Disconnected import did not commit")
    assert commit(disconnected, lost_operation)["status"] == "COMMITTED"
    assert query("SELECT COUNT(*) FROM knowledge_items WHERE code='lost-import-result'") == "1"

    # A legacy unreferenced image may lack its optional hash and storage path.
    query("INSERT INTO media_assets (code,media_type,rights_notes,status,created,modified) "
          "VALUES ('legacy-figure','IMAGE','legacy','DRAFT',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))")
    replacement_media = single("media_assets", [sample["media_assets"][0] | {"code": "legacy-figure", "update": True}])
    replacement_media["manifest"]["files"] = ["content.json", image_path]
    assert commit(upload(replacement_media, files))["counts"]["updated"] == 1
    assert query("SELECT HEX(content_hash) FROM media_assets WHERE code='legacy-figure'").lower() == hashlib.sha256(image).hexdigest()
    anonymous = manager.context.browser.new_context(ignore_https_errors=True)
    try:
        for path in ["/admin/imports", "/admin/imports/export", "/admin/api/v1/imports/" + info["batch_id"]]:
            assert anonymous.request.get(origin + path).status == 401
    finally:
        anonymous.close()

    # Exercise both HTML form submissions, including the built-in admin CSRF token.
    form_data = single("knowledge_items", [{"code": "dev017-form", "name": "フォーム登録"}])
    assert manager.goto(origin + "/admin/imports").ok
    manager.locator("input[type=file]").set_input_files({"name": "form.json", "mimeType": "application/json",
                                                          "buffer": json.dumps(form_data).encode()})
    manager.get_by_role("button", name="Dry Run").click()
    manager.get_by_role("button", name="再検証して全件登録").click()
    assert "COMMITTED" in manager.locator("main").inner_text()
    assert manager.request.post(base + "/validate", headers={"X-CSRF-Token": "invalid"}).status == 403
    assert query("SELECT COUNT(*) FROM knowledge_items WHERE code='dev017-form'") == "1"

    category = sample["categories"][0]
    repeat = upload(single("categories", [category]))
    assert repeat["counts"]["skipped"] == 1
    commit(repeat, operation, 409)
    assert upload(single("categories", [category | {"update": True}]))["counts"]["skipped"] == 1
    for changes, diagnostic in [
        ({"name": "新版分野", "update": True}, "name"),
        ({"parent": "sample-it"}, "parent"),
        ({"sort_order": 1}, "sort_order"),
        ({"code": "missing-category"}, "未登録の分野"),
    ]:
        invalid = upload(single("categories", [category | changes]))
        assert invalid["status"] == "INVALID" and diagnostic in invalid["issues"][0]["message"]
    invalid = upload(single("certifications", [{"code": "missing-link", "name": "未登録関連",
                                               "categories": ["missing-category"]}]))
    assert invalid["status"] == "INVALID" and "未登録の分野" in invalid["issues"][0]["message"]
    proposed = upload(single("categories", [category]))
    query("UPDATE categories SET name='別編集' WHERE code='ai-example'")
    commit(proposed, expected=409)
    assert query("SELECT name FROM categories WHERE code='ai-example'") == "別編集"

    # Independent valid previews over the same editable knowledge item must not both overwrite it.
    other.goto(origin + "/admin/imports")
    other_csrf = other.locator("input[name=_csrfToken]").first.input_value()
    item = {"code": "dev017-form", "update": True}
    left = upload(single("knowledge_items", [item | {"name": "並行A"}]))
    right = upload(single("knowledge_items", [item | {"name": "並行B"}]), page=other, token=other_csrf)
    requests = []
    for page, token, batch in [(manager, csrf, left), (other, other_csrf, right)]:
        cookies = "; ".join(c["name"] + "=" + c["value"] for c in page.context.cookies())
        requests.append(urllib.request.Request(base + "/" + batch["batch_id"] + "/commit",
            data=json.dumps({"operation_id": str(uuid4()), "package_hash": batch["package_hash"]}).encode(),
            headers={"Content-Type": "application/json", "X-CSRF-Token": token, "Cookie": cookies}))
    def submit(request):
        try:
            with urllib.request.urlopen(request, context=ssl.create_default_context(cafile=directory / "cert.pem")) as r:
                return r.status
        except urllib.error.HTTPError as error:
            return error.code
    with ThreadPoolExecutor(2) as pool:
        assert sorted(pool.map(submit, requests)) == [200, 409]
    original = sample["questions"][0].copy()
    original.pop("local_id")
    original["code"] = code
    assert upload(single("questions", [original]))["counts"]["skipped"] == 1
    warning = upload(single("questions", [sample["questions"][0] | {"sources": []}]))
    assert warning["status"] == "VALIDATED" and warning["issues"][0]["severity"] == "WARN"
    assert manager.request.get(origin + "/admin/imports/" + warning["batch_id"]).ok
    query(f"UPDATE question_versions v JOIN questions q ON q.id=v.question_id SET v.status='PUBLISHED' "
          f"WHERE q.code='{code}'")
    approved = query(f"SELECT HEX(v.content_hash) FROM question_versions v JOIN questions q ON q.id=v.question_id "
                     f"WHERE q.code='{code}'")
    assert upload(single("questions", [original | {"body": "別内容", "update": True}]))["status"] == "INVALID"
    new = original | {"body": "新版の本文", "version_no": 2, "update": True, "change_type": "SCORING",
                      "change_reason": "採点対象を変更"}
    repeated_version = upload(single("questions", [new, new]))
    assert repeated_version["status"] == "INVALID" and repeated_version["issues"][-1]["path"] == "questions/1"
    assert commit(upload(single("questions", [new])))["status"] == "COMMITTED"
    assert query(f"SELECT HEX(v.content_hash) FROM question_versions v JOIN questions q ON q.id=v.question_id "
                 f"WHERE q.code='{code}' AND v.version_no=1") == approved
    # Distinct local IDs in one package and different packages must not create identical questions.
    supplied = sample["questions"][0]
    version_count = query("SELECT COUNT(*) FROM question_versions")
    # Simulate an older approved hash format on the non-latest published version.
    query(f"UPDATE question_versions v JOIN questions q ON q.id=v.question_id "
          f"SET v.content_hash=UNHEX(REPEAT('42',32)) WHERE q.code='{code}' AND v.version_no=1")
    duplicate = upload(single("questions", [supplied | {"local_id": "copy-existing"}]))
    assert duplicate["status"] == "INVALID", duplicate
    assert any(i["severity"] == "ERROR" and i["path"] == "questions/0" and code + "/1" in i["message"]
               for i in duplicate["issues"])
    commit(duplicate, expected=409)
    assert query(f"SELECT HEX(v.content_hash) FROM question_versions v JOIN questions q ON q.id=v.question_id "
                 f"WHERE q.code='{code}' AND v.version_no=1") == "42" * 32
    query(f"UPDATE question_versions v JOIN questions q ON q.id=v.question_id "
          f"SET v.content_hash=UNHEX('{approved}') WHERE q.code='{code}' AND v.version_no=1")
    intra = supplied | {"local_id": "first", "body": "パッケージ内の別問題"}
    pair = upload(single("questions", [intra, intra | {"local_id": "second"}]))
    assert pair["status"] == "INVALID" and pair["issues"][-1]["path"] == "questions/1", pair
    commit(pair, expected=409)
    assert query("SELECT COUNT(*) FROM question_versions") == version_count

    # Earlier planned versions produce warnings too. Versions of the same question are not their own candidates.
    within = upload(single("questions", [intra, intra | {"local_id": "other", "explanation": "別の解説"}]))
    assert within["status"] == "VALIDATED" and within["counts"]["warnings"] == 1
    assert within["issues"][0]["path"] == "questions/1"
    own = new | {"version_no": 3, "explanation": "新版の解説"}
    own_preview = upload(single("questions", [own]))
    assert own_preview["status"] == "VALIDATED" and own_preview["issues"] == []

    # A same-body candidate may be saved as a draft after the warning is shown and revalidated.
    changed_choice = dict(supplied["choices"][0], body="別の選択肢")
    similar = supplied | {"local_id": "similar", "choices": [changed_choice, *supplied["choices"][1:]]}
    similar_package = single("questions", [similar])
    warned = upload(similar_package)
    assert warned["status"] == "VALIDATED" and warned["counts"]["warnings"] == 1, warned
    issue = warned["issues"][0]
    assert issue["severity"] == "WARN" and issue["path"] == "questions/0" and code + "/1" in issue["message"]
    manager.goto(origin + "/admin/imports/" + warned["batch_id"])
    assert issue["message"] in manager.locator("main").inner_text()
    cert, exam = query("SELECT c.id,e.id FROM certifications c JOIN exam_versions e ON e.certification_id=c.id "
                       "WHERE c.code='genai-example' ORDER BY e.id LIMIT 1").split()
    context = f"cert={cert}&exam={exam}"
    assert manager.goto(origin + f"/admin/imports?{context}").ok
    manager.locator('input[type="file"]').set_input_files({
        "name": "content.json", "mimeType": "application/json", "buffer": json.dumps(similar_package).encode(),
    })
    manager.get_by_role("button", name="Dry Run", exact=True).click()
    expect(manager).to_have_url(origin + f"/admin/imports/validate?{context}")
    expect(manager.get_by_role("heading", name="検証・登録結果")).to_be_visible()
    manager.get_by_role("button", name="再検証して全件登録").click()
    expect(manager).to_have_url(origin + f"/admin/imports/{warned['batch_id']}/commit?{context}")
    expect(manager.get_by_role("navigation", name="問題の管理項目").locator("[aria-current=page]")).to_have_text("一括登録")
    manager.get_by_role("link", name="登録履歴へ").click()
    expect(manager.get_by_role("heading", name="自分の登録履歴（最新100件）")).to_be_visible()
    manager.get_by_role("link", name=similar_package["manifest"]["package_id"], exact=True).click()
    expect(manager).to_have_url(origin + f"/admin/imports/{warned['batch_id']}?{context}")
    saved = manager.request.get(base + "/" + warned["batch_id"]).json()["data"]
    assert saved["status"] == "COMMITTED" and saved["issues"] == warned["issues"]
    seed = similar_package["manifest"]["package_id"] + "/similar"
    similar_code = "Q-" + hashlib.sha256(seed.encode()).hexdigest()[:32]
    assert query(f"SELECT v.status FROM question_versions v JOIN questions q ON q.id=v.question_id "
                 f"WHERE q.code='{similar_code}'") == "DRAFT"
    assert manager.request.get(base + "/" + saved["batch_id"]).json()["data"] == saved

    # Two clean previews. A new match after validation must force a fresh preview even if only a warning.
    fresh_body = "照合の再検証用"
    fresh = supplied | {"body": fresh_body}
    race = single("questions", [fresh])
    would_warn = single("questions", [similar | {"body": fresh_body}])
    exact_preview = upload(race)
    similar_preview = upload(would_warn)
    assert exact_preview["issues"] == similar_preview["issues"] == []
    assert commit(upload(single("questions", [fresh | {"local_id": "other"}])))["status"] == "COMMITTED"
    commit(exact_preview, expected=409)
    commit(similar_preview, expected=409)
    assert upload(race)["status"] == "INVALID"
    reviewed = upload(would_warn)
    assert reviewed["batch_id"] != similar_preview["batch_id"] and reviewed["counts"]["warnings"] == 1
    commit(similar_preview, expected=404)
    assert commit(reviewed)["status"] == "COMMITTED"

    orphan = root / "images" / ("import-" + "0" * 64 + ".png")
    orphan.write_bytes(image)
    assert manager.goto(origin + "/admin/imports").ok and not orphan.exists() and target.is_file()
    assert frozen == approved.lower()
    assert manager.request.get(origin + "/admin/imports/" + info["batch_id"]).ok
    export = manager.request.get(origin + "/admin/imports/export").json()
    assert any(q["code"] == code and q["version_no"] == 2 for q in export["questions"])
    for forbidden in ["password_hash", "token_hash", "storage_path", "member_id", "operation_uuid", "admin_id"]:
        assert forbidden not in json.dumps(export)
    assert query("SELECT COUNT(*) FROM admin_audit_logs WHERE action='import-commit' AND result='OK' "
                 "AND target_type='import_batch'") != "0"
    print("PASS DEV-017 JSON/ZIP, dry run, scoped API, rollback, replay, conflict, draft, recovery, export and cross-ID duplicates")
