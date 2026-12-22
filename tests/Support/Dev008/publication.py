"""Exercise publication using synthetic independent-review records, never production evidence."""
import copy
import hashlib
import json
import os
import subprocess
from datetime import datetime, timezone
from io import BytesIO
from pathlib import Path
from urllib.parse import parse_qs, urlsplit
from uuid import uuid4
from zipfile import ZipFile

from playwright.sync_api import expect

from browser import api_request, sql
from required_badges import check as check_badge


def question_figure(page, drawing):
    page.set_content(f'<svg width="480" height="180" viewBox="0 0 480 180" '
                     f'style="background:white" aria-hidden="true">{drawing}</svg>')
    return page.locator("svg").screenshot(animations="disabled")


def training_chart(page, color):
    return question_figure(page, '<path d="M40 25V144H445" fill="none" stroke="#222"/>'
                           f'<path d="M95 105h65v39H95z M205 68h65v76h-65z M315 30h65v114h-65z" fill="{color}"/>'
                           '<text x="120" y="164">A</text><text x="230" y="164">B</text><text x="340" y="164">C</text>')


def content_file(data, images=None):
    content = json.dumps(data).encode()
    if not images:
        return {"name": "payload.json", "mimeType": "application/json", "buffer": content}
    archive = BytesIO()
    with ZipFile(archive, "w") as bundle:
        bundle.writestr("content.json", content)
        for path, image in images.items():
            bundle.writestr(path, image)
    return {"name": "figures.zip", "mimeType": "application/zip", "buffer": archive.getvalue()}


def check_figure_modes(page, origin, code, sibling_code):
    assert page.goto(origin + "/practice/setup?certification_code=sample-ai").ok
    actor = page.locator("input[name=actor]").input_value()

    def api(path, method="GET", data=None):
        response = api_request(page.context, origin, path, method, data, actor)
        assert response.ok, (path, response.status, response.text()[:500])
        return response.json()["data"]

    def start(mode, count, **settings):
        data = {"operation_id": str(uuid4()), "mode": mode, "certification_code": "publication-test",
                "exam_version_code": "first", "question_count": count} | settings
        offer = api_request(page.context, origin, "/learning-sessions", "POST", data, actor)
        assert offer.status == 409 and offer.json()["error"]["code"] == "INSUFFICIENT_QUESTIONS", offer.text()
        started = api("/learning-sessions", "POST", data | {"accept_adjusted_count": True})
        return started, "/learning-sessions/" + started["session_id"]

    def answer(path, item):
        correct = next(choice["id"] for choice in item["choices"] if choice["body"].startswith("訓練データ"))
        result = api(path + "/answers", "POST", {"answer_id": str(uuid4()), "position": item["position"],
                     "revision": item["revision"], "selected_choice_ids": [correct], "confidence": "HIGH"})
        assert result["explanation"]["is_correct"]

    def rendered(url, explanation=False):
        assert page.goto(origin + url).ok
        expect(page.locator(".question-markdown table").first).to_be_visible()
        expect(page.locator(".question-markdown math").first).to_be_visible()
        expect(page.locator(".question-markdown code.language-python").first).to_be_visible()
        expect(page.locator(".question-markdown code.language-text").first).to_be_visible()
        expect(page.get_by_role("img", name="データ量の棒グラフ").first).to_be_visible()
        if explanation:
            expect(page.get_by_role("img", name="学習処理の模式図").first).to_be_visible()
        else:
            expect(page.get_by_role("img", name="学習処理の模式図")).to_have_count(0)
        assert page.evaluate("document.documentElement.scrollWidth === innerWidth")

    session, path = start("PRACTICE", 5, order="REGISTERED", shuffle_choices=False)
    regular = "/practice/" + session["session_id"]
    assert session["question_count"] >= 2
    item = api(path + "/items/1")["item"]
    assert item["question_code"] == code
    rendered(regular)
    assert page.request.get(origin + regular + "/media/1/step1-flow").status == 404
    answer(path, item)
    rendered(regular + "/explanation/1", explanation=True)

    api("/bookmarks/" + code, "PUT", {"operation_id": str(uuid4())})
    session, path = start("REVIEW_BOOKMARK", 5)
    review = "/practice/" + session["session_id"]
    item = api(path + "/items/1")["item"]
    assert item["question_code"] == code
    rendered(review)
    answer(path, item)
    rendered(review + "/explanation/1", explanation=True)

    session, path = start("MOCK_TEST", 10)
    test = "/mock-test/" + session["session_id"]
    items = {item["question_code"]: item["position"] for item in
             (api(path + f"/items/{pos}")["item"] for pos in range(1, session["question_count"] + 1))}
    assert code in items and sibling_code in items
    public_media = f"/practice/{session['session_id']}/media/{items[code]}/"
    sibling_media = f"/practice/{session['session_id']}/media/{items[sibling_code]}/"
    primary_response = page.request.get(origin + public_media + "step1-chart")
    sibling_response = page.request.get(origin + sibling_media + "step1-chart")
    assert primary_response.ok and sibling_response.ok and primary_response.body() == sibling_response.body()
    assert page.request.get(origin + public_media + "step1-flow").status == 404
    assert page.goto(origin + test).ok
    if items[code] != 1:
        page.get_by_role("button", name=f"{items[code]}問目 未回答", exact=True).click()
    expect(page.locator(".question-markdown math").first).to_be_visible()
    expect(page.get_by_role("img", name="データ量の棒グラフ").first).to_be_visible()
    state = api(path)
    result = api(path + "/submit", "POST", {"operation_id": str(uuid4()), "revision": state["revision"],
                 "confirmed_unanswered": True})
    assert result["answered_count"] == 0
    rendered(test + f"/explanation/{items[code]}", explanation=True)


def verify(origin, container, manager, password, learner, directory, guest_release=False, groups_only=False):
    query = lambda statement: sql(container, statement).strip()
    response = manager.goto(origin + "/admin/quality?panel=manual")
    assert response.ok, (response.status, response.text()[-1500:])
    csrf = manager.locator("input[name=_csrfToken]").first.input_value()
    headers = {"X-CSRF-Token": csrf}
    api = origin + "/admin/api/v1/"

    def preview(kind, data, images=None):
        response = manager.request.post(api + kind + "/validate", headers=headers, multipart={
            "file": content_file(data, images)})
        assert response.ok, response.text()
        return response.json()["data"]

    def commit(kind, batch, op=None, status=200):
        response = manager.request.post(api + kind + "/" + batch["batch_id"] + "/commit", headers=headers,
                                        data={"operation_id": op or str(uuid4()), "package_hash": batch["package_hash"]})
        assert response.status == status, response.text()
        if response.ok:
            assert response.json()["data"]["status"] == "COMMITTED", response.text()

    def action(name, data, status=303, context=""):
        response = manager.request.post(origin + "/admin/quality/actions/" + name + context, headers=headers, max_redirects=0,
            data={"reason": "隔離試験の確認", "current": password} | data)
        assert response.status == status, (name, response.status, response.text()[-1400:])
        return response

    def selection(review_id):
        response = manager.goto(origin + "/admin/quality?panel=manual")
        assert response.ok, response.text()
        revision = manager.locator(f'input[name="revision[{review_id}]"]').input_value()
        return {"selected": [review_id], "revision": {str(review_id): revision}}

    sample = json.loads(Path("resources/content/genai-example.json").read_text())
    blank = json.loads(Path("resources/content/review-example.json").read_text())
    if groups_only:
        fixture = {
            "certifications": [{"code": "publication-test", "name": "大問の隔離検証"}],
            "exam_versions": [{"certification": "publication-test", "code": "first", "name": "架空の試験版"}],
            "knowledge_items": sample["knowledge_items"],
            "sources": sample["sources"],
        }
        fixture["manifest"] = sample["manifest"] | {"package_id": str(uuid4()),
            "expected_counts": {key: len(rows) for key, rows in fixture.items()}}
        prepared = preview("imports", fixture)
        assert prepared["status"] == "VALIDATED", prepared
        commit("imports", prepared)
        public = "http://127.0.0.1:" + os.environ.get("DEV008_HTTP_PORT", "8769")
        tokens = json.loads((directory / "members.json").read_text())
        inclusion = sample["exam_questions"][0] | {"certification": "publication-test", "exam": "first", "domains": []}
        verify_question_groups(origin, public, query, preview, commit, action, manager, learner, sample["manifest"],
                               sample["questions"][0], inclusion, blank, tokens)
        return
    package_id = str(uuid4())
    manifest = sample["manifest"] | {"package_id": package_id, "expected_counts": {"questions": 1, "exam_questions": 1}}
    question = sample["questions"][0] | {"certification": "publication-test", "body": "隔離試験で訓練に使うデータは？"}
    inclusion = sample["exam_questions"][0] | {"certification": "publication-test", "exam": "first", "domains": []}
    code = "Q-" + hashlib.sha256((package_id + "/sample-q1").encode()).hexdigest()[:32]
    doc = {"manifest": manifest, "questions": [question], "exam_questions": [inclusion]}
    sibling = question | {"local_id": "sibling", "body": "同じ承認セットの別問題", "media": ["import-figure"]}
    excluded = question | {"local_id": "excluded", "body": "不合格としてセット外に残す問題"}
    question["media"] = ["import-figure"]
    edited = sibling | {"local_id": "edited", "body": "個別編集前の別問題"}
    doc["questions"] += [sibling, excluded, edited]
    doc["exam_questions"] += [inclusion | {"question": row["local_id"]} for row in [sibling, excluded, edited]]
    doc["manifest"] = manifest | {"expected_counts": {"questions": 4, "exam_questions": 4}}
    doc["certifications"] = [sample["certifications"][0] | {"code": "publication-test"}]
    doc["exam_versions"] = [sample["exam_versions"][0] | {"certification": "publication-test", "code": "first"}]
    doc["manifest"]["expected_counts"].update(certifications=1, exam_versions=1)
    images = None
    if not guest_release:
        learner.set_viewport_size({"width": 800, "height": 600})
        chart = training_chart(learner, "#2767a7")
        diagram = question_figure(learner, '<rect x="30" y="55" width="160" height="60" fill="#d7e9ff"/>'
                                  '<rect x="290" y="55" width="160" height="60" fill="#e0f0dc"/>'
                                  '<path d="M194 85h86l-12-8m12 8-12 8" fill="none" stroke="#222"/>'
                                  '<text x="75" y="92">Input</text><text x="340" y="92">Model</text>')
        images = {"images/training-chart.png": chart, "images/training-flow.png": diagram}
        doc["manifest"]["files"] = ["content.json", *images]
        doc["manifest"]["expected_counts"]["media_assets"] = len(images)
        doc["media_assets"] = [
            {"code": key, "file": path, "alt_text": alt, "rights_notes": "隔離検証用の自作図"}
            for key, path, alt in zip(["step1-chart", "step1-flow"], images, ["データ量の棒グラフ", "学習処理の模式図"])
        ]
        shared = ("![データ量](media:step1-chart)\n\n|区分|件数|\n|---|---:|\n|A|10|\n|B|20|\n|C|30|")
        rich = ("\n\n" + shared + "\n\n`math: 10+20+30=60`\n\n"
                "```python\ntotal = sum([10, 20, 30])\n```\n\n```text\n各区分の件数を合計へ加える\n```")
        question.update(body="図表のデータをモデルの学習に使用します。何と呼びますか？" + rich,
                        explanation="学習に使用するので訓練データです。\n\n![処理](media:step1-flow)" + rich,
                        media=["step1-chart", "step1-flow", "import-figure"],
                        choices=[sample["questions"][0]["choices"][0] | {"body": "訓練データ" + rich,
                                 "explanation": "モデルへの入力です。\n\n![処理](media:step1-flow)" + rich},
                                 *sample["questions"][0]["choices"][1:]])
        sibling.update(body="図表の件数で最も少ない区分はどれですか？\n\n" + shared,
                       explanation="区分Aは10件で最小です。", media=["step1-chart", "import-figure"],
                       choices=[row | {"body": value, "explanation": f"比較した区分は{value}です。"}
                                for row, value in zip(sibling["choices"], ["A", "B", "C", "全区分が同数"])])
        edited.update(question | {"local_id": "edited", "body": edited["body"]})
    content = preview("imports", doc, images)
    assert content["status"] == "VALIDATED", content
    if images:
        assert manager.goto(origin + "/admin/imports").ok
        manager.locator('input[type=file]').set_input_files(content_file(doc, images))
        manager.get_by_role("button", name="Dry Run", exact=True).click()
        manager.get_by_role("button", name="再検証して全件登録").click()
        expect(manager.get_by_role("heading", name="検証・登録結果")).to_be_visible()
        result = manager.request.get(api + "imports/" + content["batch_id"]).json()["data"]
        assert result["status"] == "COMMITTED", result
    else:
        commit("imports", content)
    version, digest = query(f"SELECT v.id,LOWER(HEX(content_hash)) FROM question_versions v JOIN questions q "
                            f"ON q.id=v.question_id WHERE q.code='{code}'").split("\t")
    def review_doc(version_no, digest, registration):
        check = {"check_code": "ANSWER", "result": "PASS", "findings": "試験専用", "evidence": ["fixture"]}
        at = datetime.now(timezone.utc).isoformat()
        review = blank["reviews"][0] | {"question_code": code, "version_no": version_no, "content_hash": digest,
            "blind_answered_at": at, "reviewed_at": at, "registration_package_id": registration, "score": 90, "suitability_evidence": "隔離試験版の基礎分野", "certification": "publication-test", "exam": "first",
            "blind_answer_ids": ["A"], "checks": [check, check | {"check_code": "SCOPE", "result": "WARN"}]}
        return blank | {"package_id": str(uuid4()), "rule_version": "ISOLATED-TEST", "reviews": [review]}

    def ingest(doc):
        batch = preview("reviews", doc)
        assert batch["status"] == "VALIDATED", batch
        token = str(uuid4())
        commit("reviews", batch, token)
        commit("reviews", batch, token)
        assert manager.request.get(api + "reviews/" + batch["batch_id"]).ok
        assert manager.request.get(api + "imports/" + batch["batch_id"]).status == 404
        return query(f"SELECT r.id FROM quality_reviews r JOIN import_batches b ON b.id=r.import_batch_id "
                     f"WHERE b.package_uuid='{doc['package_id']}'")

    review = review_doc(1, digest, package_id)
    action("publish", {"group": str(uuid4())}, 409)
    for field, value in [("content_hash", "0" * 64), ("exam", "another-exam"), ("registration_package_id", str(uuid4()))]:
        bad = copy.deepcopy(review)
        bad["reviews"][0][field] = value
        assert preview("reviews", bad)["status"] == "INVALID"
        review["package_id"] = str(uuid4())
    for score, defects, result in [(89, [], "PASS"), (100, ["試験専用の重大不備"], "PASS"),
                                   (100, [], "FAIL"), (100, [], "NOT_CHECKED")]:
        bad = copy.deepcopy(review)
        bad["package_id"] = str(uuid4())
        at = datetime.now(timezone.utc).isoformat()
        bad["reviews"][0].update(score=score, major_defects=defects, reviewed_at=at, blind_answered_at=at)
        bad["reviews"][0]["checks"][1]["result"] = result
        rid = ingest(bad)
        assert query(f"SELECT status FROM question_versions WHERE id={version}") == "REJECTED"
        action("verify", selection(rid), 409)
        action("draft", selection(rid))
    def related(local):
        related_code = "Q-" + hashlib.sha256((package_id + "/" + local).encode()).hexdigest()[:32]
        v, digest = query(f"SELECT v.id,LOWER(HEX(content_hash)) FROM question_versions v JOIN questions q "
                          f"ON q.id=v.question_id WHERE q.code='{related_code}'").split("\t")
        result = review_doc(1, digest, package_id)
        result["reviews"][0]["question_code"] = related_code
        return v, result

    rejected_version, rejected = related("excluded")
    if not guest_release:
        fixture = directory / "cnt122-review.json"
        fixture.write_text(json.dumps(rejected), encoding="utf-8")
        subprocess.run(["php", "tests/Support/Dev008/cnt122-review.php", str(fixture)], check=True)
    rejected["reviews"][0]["score"] = 0
    rejected_review = ingest(rejected)
    sibling_version, other = related("sibling")
    other["reviews"][0]["checks"][1]["result"] = "PASS"
    # An otherwise complete submission cannot supply its own authorization rules.
    unknown = other | {"package_id": str(uuid4()), "rule_version": "UNKNOWN"}
    action("verify", selection(ingest(unknown)), 409)
    missing = copy.deepcopy(other)
    missing["package_id"] = str(uuid4())
    missing["reviews"][0]["checks"].pop()
    action("verify", selection(ingest(missing)), 409)
    other["reviews"][0]["checks"].append({"check_code": "fixture_optional", "result": "N/A",
        "findings": "", "evidence": [], "reason": "この試験例では適用外"})
    other["reviews"][0]["checks"][1]["result"] = "WARN"
    other_review = ingest(other)
    other_selection = selection(other_review)
    review_checkbox = manager.locator(f'input[name="selected[]"][value="{other_review}"]')
    warning_badge = review_checkbox.locator("..").locator("..").locator("legend .admin-required-badge")
    assert not warning_badge.is_visible()
    review_checkbox.check()
    assert warning_badge.is_visible()
    review_checkbox.uncheck()
    assert not warning_badge.is_visible()
    other_warn = query(f"SELECT id FROM quality_review_items WHERE quality_review_id={other_review} AND result='WARN'")
    acceptance = other_selection | {"item": {other_review: other_warn}}
    action("verify", other_selection, 409)
    if guest_release:
        action("accept-warn", acceptance | {"current": "wrong test password"}, 401)
        action("verify", other_selection, 409)
    action("accept-warn", acceptance)
    assert query(f"SELECT result,resolved_by IS NOT NULL,resolved_at IS NOT NULL FROM quality_review_items "
                 f"WHERE id={other_warn}") == "WARN\t1\t1"
    action("verify", selection(other_review))
    review = review_doc(1, digest, package_id)
    previewed = preview("reviews", review)
    edited_version, _ = related("edited")
    cert, question_id = query(f"SELECT q.certification_id,q.id FROM questions q JOIN question_versions v "
                              f"ON v.question_id=q.id WHERE v.id={edited_version}").split("\t")

    def edit_draft(body, explanation):
        assert manager.goto(origin + f"/admin/questions?cert={cert}&id={question_id}").ok
        form = manager.locator('form[action$="/actions/edit-draft"]')
        fields = form.evaluate("f => Object.fromEntries(new FormData(f))")
        response = manager.request.post(origin + form.get_attribute("action"), max_redirects=0,
            form=fields | {"body": body, "explanation": explanation, "reason": "correction", "current": password})
        assert response.status == 303, response.text()

    edit_draft(question["body"], question["explanation"])
    commit("reviews", previewed, status=409)
    duplicate = preview("reviews", review)
    assert duplicate["status"] == "INVALID" and "完全重複" in duplicate["issues"][0]["message"]
    edit_draft(question["body"], question["explanation"] + "補足")
    similar = preview("reviews", review)
    assert similar["status"] == "VALIDATED" and similar["issues"][0]["code"] == "SYSTEM_BODY_MATCH"
    edit_draft(edited["body"], edited["explanation"])
    good = ingest(review)
    selected = selection(good)
    action("verify", selected, 409)
    item = query(f"SELECT id FROM quality_review_items WHERE quality_review_id={good} AND result='WARN'")
    action("resolve", selected | {"item": {good: item}})
    action("verify", selected, 409)
    selection(good)
    form = manager.locator('form[action^="/admin/quality/actions/approve"]')
    form.locator(f'input[name="selected[]"][value="{good}"]').check()
    form.get_by_role("button", name="品質を検証").click()
    dialog = manager.get_by_role("dialog")
    dialog.locator('[name="reason"]').fill("警告処理と根拠を確認")
    dialog.get_by_label("現在のパスワード").fill(password)
    with manager.expect_response(lambda response: response.request.method == "POST") as submitted:
        dialog.get_by_role("button", name="品質を検証").click()
    assert submitted.value.status == 303, submitted.value.text()
    assert query(f"SELECT status FROM question_versions WHERE id={version}") == "VERIFIED"
    selected = selection(good)
    parent = manager.locator(f'input[name="parents[{good}]"]')
    check_badge(parent, visible=False)
    manager.locator(f'input[name="selected[]"][value="{good}"]').check()
    check_badge(parent)
    check_badge(manager.locator(f'input[name="change[{good}]"]'))
    action("approve", selected | {"prior": {good: "1"}, "change": {good: "INITIAL"}, "inherit": {good: "0"}}, 409)
    both = selection(other_review)
    both = {"selected": [good, other_review], "revision": both["revision"] | selected["revision"],
            "prior": {good: "0", other_review: "0"}, "change": {good: "INITIAL", other_review: "INITIAL"},
            "inherit": {good: "0", other_review: "0"}}
    rejected_selection = selection(rejected_review)
    action("approve", both | {"selected": [good, rejected_review],
                              "revision": both["revision"] | rejected_selection["revision"]}, 409)
    assert query(f"SELECT status FROM question_versions WHERE id={version}") == "VERIFIED"
    action("approve", both, 409)
    both["parents"] = {good: "1", other_review: "1"}
    cert_id, exam_id = query("SELECT c.id,e.id FROM certifications c JOIN exam_versions e ON e.certification_id=c.id "
                             "WHERE c.code='publication-test' AND e.code='first'").split()
    context = f"cert={cert_id}&exam={exam_id}"
    result = action("approve", both, context="?" + context)
    group = query(f"SELECT approval_group_uuid FROM publication_events WHERE target_id={version} AND action='approve'")
    location = urlsplit(result.headers["location"])
    assert location.path == "/admin/quality" and location.fragment == "approval-sets"
    assert parse_qs(location.query) == {"cert": [cert_id], "exam": [exam_id], "group": [group], "panel": ["history"]}
    assert manager.goto(origin + result.headers["location"]).ok
    assert manager.locator(f'input[name="revision[{good}]"]').count() == 0
    assert manager.locator('#approval-sets ~ ul').first.locator("li").count() == 2
    manager.get_by_role("link", name="レビュー履歴", exact=True).click()
    expect(manager.get_by_role("heading", name="問題版別レビュー履歴")).to_be_visible()
    manager.locator(f'a[href$="#review-{good}"]').click()
    expect(manager.locator(f'input[name="revision[{other_review}]"]')).to_have_count(1)
    other_cert = query("SELECT id FROM certifications WHERE code='sample-ai'")
    assert manager.goto(origin + f"/admin/quality?cert={other_cert}&group={group}").ok
    assert manager.locator(f'input[name="revision[{good}]"]').count() == 0
    assert manager.locator('form[action^="/admin/quality/actions/publish"]').count() == 0
    assert manager.goto(origin + "/admin/quality?group=" + group).ok
    report = manager.locator('form[action^="/admin/quality/actions/publish?"]')
    assert report.locator('input[name="group"]').input_value() == group
    assert manager.get_by_text(f"レビュー #{good} · 初公開", exact=False).count() == 1
    media = directory / "media" / query("SELECT storage_path FROM media_assets WHERE code='import-figure'")
    image = media.read_bytes()
    try:
        media.write_bytes(image + b"modified")
        action("publish", {"group": group}, 409)
    finally:
        media.write_bytes(image)
    query(f"UPDATE question_versions SET explanation=CONCAT(explanation,'!') WHERE id={sibling_version}")
    action("publish", {"group": group}, 409)
    assert query(f"SELECT status FROM question_versions WHERE id={version}") == "APPROVED"
    query(f"UPDATE question_versions SET explanation=LEFT(explanation,CHAR_LENGTH(explanation)-1) WHERE id={sibling_version}")
    if not guest_release:
        query("CREATE TRIGGER dev018_fault BEFORE INSERT ON admin_audit_logs FOR EACH ROW "
              "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='isolated audit failure'")
        try:
            action("publish", {"group": group}, 503)
        finally:
            query("DROP TRIGGER dev018_fault")
    assert query(f"SELECT status FROM question_versions WHERE id={version}") == "APPROVED"
    assert query(f"SELECT COUNT(*) FROM publication_events WHERE target_type='question_versions' AND target_id={version} AND action='publish'") == "0"
    action("publish", {"group": group})
    action("publish", {"group": group}, 409)

    assert query("SELECT COUNT(*) FROM admin_audit_logs a JOIN publication_events e ON e.id=a.target_id "
                 "WHERE a.action='quality-publish' AND a.target_type='publication_event' AND e.action='publish'") == "1"
    assert query(f"SELECT status FROM question_versions WHERE id={rejected_version}") == "REJECTED"
    assert query(f"SELECT status FROM question_versions WHERE id={sibling_version}") == "PUBLISHED"
    revised_initial = verify_revised_first_publication(
        origin, query, preview, commit, action, selection, review_doc, ingest, manager, password,
        manifest, excluded, inclusion,
    )
    assert query("SELECT default_exam_version_id IS NULL FROM certifications WHERE code='publication-test'") == "1"
    public = origin if guest_release else "http://127.0.0.1:" + os.environ.get("DEV008_HTTP_PORT", "8769")
    assert learner.goto(public + "/practice/setup?certification_code=publication-test").ok
    assert learner.get_by_text("演習は準備中です。", exact=False).is_visible()
    assert learner.locator('form[action="/learning"]').count() == 0
    if guest_release:
        first_code, accepted_body = revised_initial
        assert learner.goto(origin + "/questions/" + first_code).ok
        assert learner.get_by_text(accepted_body, exact=True).is_visible()
        learner.get_by_role("button", name="この問題を解く").click()
        assert learner.get_by_text(accepted_body, exact=True).is_visible()
        actor = learner.locator("input[name=actor]").first.input_value()
        public_item = api_request(learner.context, origin,
            "/learning-sessions/" + learner.url.rsplit("/", 1)[-1] + "/items/1", actor=actor)
        assert public_item.ok, public_item.text()
        item = public_item.json()["data"]["item"]
        assert (item["question_code"], item["question_version"]) == (first_code, 2)
        print("PASS REV01-AC08 guest exercise uses only the adopted revision")
        print("GUEST02 PASS: quality review, approval, publication and guest visibility")
        return
    assert query("SELECT COUNT(*) FROM question_version_media r JOIN media_assets m ON m.id=r.media_asset_id "
                 "JOIN question_versions v ON v.id=r.question_version_id "
                 "WHERE m.code='step1-chart' AND v.status='PUBLISHED'") == "2"
    individual = public + "/questions/" + code
    assert learner.goto(individual).ok
    expect(learner.get_by_role("img", name="データ量の棒グラフ")).to_have_count(2)
    individual_image = learner.get_by_role("img", name="データ量の棒グラフ").first.get_attribute("src")
    assert learner.request.get(public + individual_image).body() == chart
    assert learner.request.get(public + individual_image.replace("step1-chart", "step1-flow")).status == 404

    tokens = json.loads((directory / "members.json").read_text())
    sibling_code = "Q-" + hashlib.sha256((package_id + "/sibling").encode()).hexdigest()[:32]
    query("UPDATE exam_versions SET test_enabled=1 WHERE id=(SELECT exam_version_id FROM exam_questions "
          f"WHERE question_version_id={version})")
    for member, width in [(None, 390), ("owner", 1280)]:
        with learner.context.browser.new_context(viewport={"width": width, "height": 844}) as context:
            if member:
                context.add_cookies([{"url": public, "name": "cw_member", "value": tokens[member]}])
            check_figure_modes(context.new_page(), public, code, sibling_code)
    learner.context.add_cookies([{"url": public, "name": "cw_member", "value": tokens["other"]}])
    assert learner.goto(public + "/practice/setup?certification_code=sample-ai").ok
    actor = learner.locator("input[name=actor]").input_value()
    def start():
        response = api_request(learner.context, public, "/learning-sessions", "POST", {
            "certification_code": "publication-test", "exam_version_code": "first", "mode": "SINGLE_QUESTION",
            "question_code": code, "question_count": 1, "operation_id": str(uuid4())}, actor)
        assert response.ok, response.text()
        return "/learning-sessions/" + response.json()["data"]["session_id"] + "/items/1"

    # A separate suitability review may add the published version to a new exam without changing its adoption.
    additional = str(uuid4())
    additional_exam = doc["exam_versions"][0] | {"code": "second"}
    extra = preview("imports", {"manifest": manifest | {"package_id": additional,
        "expected_counts": {"exam_versions": 1, "exam_questions": 1}}, "exam_versions": [additional_exam],
        "exam_questions": [inclusion | {"exam": "second", "question": code}]})
    commit("imports", extra)
    scope_slot = query(f"SELECT i.id FROM exam_questions i JOIN exam_versions e ON e.id=i.exam_version_id "
                       f"WHERE i.question_version_id={version} AND e.code='second'")
    scope = review_doc(1, digest, package_id)
    scope["reviews"][0].update(exam="second", suitability_evidence="追加試験版の範囲を照合")
    scope["reviews"][0]["checks"][1]["result"] = "PASS"
    scope_id = ingest(scope)
    action("verify", selection(scope_id))
    scope_row = selection(scope_id) | {"prior": {scope_id: "0"}, "change": {scope_id: "ADD"},
                                       "inherit": {scope_id: "0"}, "parents": {scope_id: "1"}}
    action("approve", scope_row)
    scope_group = query("SELECT approval_group_uuid FROM publication_events WHERE action='approve-scope'")
    action("publish", {"group": scope_group})
    action("publish", {"group": scope_group}, 409)
    assert query(f"SELECT approved_quality_review_id FROM question_versions WHERE id={version}") == good
    assert query(f"SELECT COUNT(*) FROM exam_questions WHERE question_version_id={version} AND status='ACTIVE'") == "2"
    assert query("SELECT default_exam_version_id IS NULL FROM certifications WHERE code='publication-test'") == "1"

    pinned = start()
    def item(path):
        return api_request(learner.context, public, path, actor=actor).json()["data"]["item"]
    assert item(pinned)["question_version"] == 1
    # Register a real replacement and retain the original inclusion for the pinned exercise.
    new_package = str(uuid4())
    updated = question | {"code": code, "version_no": 2, "update": True, "change_type": "MINOR",
                          "change_reason": "表記修正", "body": "（図の配色を変えた修正版）\n\n" + question["body"]}
    del updated["local_id"]
    new_chart = training_chart(learner, "#7d4685")
    chart_v2 = doc["media_assets"][0] | {"code": "step1-chart-v2"}
    for name in ("body", "explanation"):
        updated[name] = updated[name].replace("media:step1-chart", "media:step1-chart-v2")
    updated["choices"] = [row | {name: row[name].replace("media:step1-chart", "media:step1-chart-v2")
                                  for name in ("body", "explanation")} for row in updated["choices"]]
    updated["media"] = ["step1-chart-v2", "step1-flow", "import-figure"]
    new = preview("imports", {"manifest": manifest | {"package_id": new_package,
        "files": ["content.json", chart_v2["file"]], "expected_counts": {"questions": 1, "exam_questions": 1, "media_assets": 1}},
        "questions": [updated], "media_assets": [chart_v2],
        "exam_questions": [inclusion | {"version_no": 2, "question": code}]}, {chart_v2["file"]: new_chart})
    commit("imports", new)
    version2, digest2 = query(f"SELECT v.id,LOWER(HEX(content_hash)) FROM question_versions v JOIN questions q ON "
                              f"q.id=v.question_id WHERE q.code='{code}' AND version_no=2").split("\t")
    second = review_doc(2, digest2, new_package)
    second["reviews"][0]["checks"][1]["result"] = "PASS"
    rid = ingest(second)
    action("verify", selection(rid))
    action("approve", selection(rid) | {"prior": {rid: version}, "change": {rid: "MINOR"}, "inherit": {rid: "1"}})
    group = query(f"SELECT approval_group_uuid FROM publication_events WHERE action='approve' AND target_id={version2}")
    # A different live slot must not acquire the candidate version as a side effect.
    query(f"UPDATE exam_questions SET question_version_id={version2} WHERE id={scope_slot}")
    action("publish", {"group": group}, 409)
    query(f"UPDATE exam_questions SET question_version_id={version} WHERE id={scope_slot}")
    action("publish", {"group": group})
    current = start()
    assert item(pinned)["question_version"] == 1 and item(current)["question_version"] == 2
    for path, media_code, image_bytes in [(pinned, "step1-chart", chart), (current, "step1-chart-v2", new_chart)]:
        image = learner.request.get(public + f"/practice/{path.split('/')[2]}/media/1/{media_code}")
        assert image.ok and image.body() == image_bytes
    assert query(f"SELECT inherits_history,predecessor_version_id FROM question_versions WHERE id={version2}") == "1\t" + version
    old_item = item(pinned)
    correct = next(c["id"] for c in old_item["choices"] if c["body"] == question["choices"][0]["body"])
    payload = {"answer_id": str(uuid4()), "position": 1, "revision": old_item["revision"],
               "selected_choice_ids": [correct], "confidence": "HIGH"}
    graded = api_request(learner.context, public, pinned.removesuffix("/items/1") + "/answers", "POST", payload, actor)
    answer = payload["answer_id"]  # API21 issued identity, used by both the request and the stored answer.
    assert graded.ok, graded.text()
    explanation = graded.json()["data"]["explanation"]
    assert explanation["is_correct"] and explanation["verified_at"] == review["reviews"][0]["reviewed_at"].replace("+00:00", "Z")

    session_id = pinned.split("/")[2]
    history = public + "/mypage/history?session=" + session_id
    for width in (1280, 390):
        learner.set_viewport_size({"width": width, "height": 844})
        assert learner.goto(history).ok
        expect(learner.get_by_text("第1問（問題版 1）")).to_be_visible()
        expect(learner.locator(".question-markdown table")).to_have_count(2)
        expect(learner.locator(".question-markdown math")).to_have_count(2)
        expect(learner.locator(".question-markdown pre code")).to_have_count(4)
        expect(learner.get_by_role("img", name="データ量の棒グラフ")).to_have_count(2)
        expect(learner.get_by_role("img", name="学習処理の模式図")).to_have_count(0)
        assert learner.evaluate("document.documentElement.scrollWidth === innerWidth")
    history_image = learner.get_by_role("img", name="データ量の棒グラフ").first.get_attribute("src")
    image_response = learner.request.get(public + history_image)
    assert image_response.ok and image_response.body() == chart and "no-store" in image_response.headers["cache-control"]
    assert learner.request.get(public + history_image.replace("step1-chart", "step1-flow")).status == 404
    for member in (None, "owner"):
        context = learner.context.browser.new_context()
        try:
            if member:
                context.add_cookies([{"url": public, "name": "cw_member",
                                      "value": tokens[member]}])
            assert context.request.get(public + history_image).status == (404 if member else 401)
        finally:
            context.close()

    def stop(target, reason, action="stop-version"):
        cert, question_id = query(f"SELECT certification_id,id FROM questions WHERE code='{code}'").split("\t")
        assert manager.goto(origin + f"/admin/questions?cert={cert}&id={question_id}").ok
        form = manager.locator(f'form[action$="/actions/{action}"]').filter(
            has=manager.locator(f'input[name="target"][value="{target}"]'))
        fields = form.evaluate("f => Object.fromEntries(new FormData(f))")
        response = manager.request.post(origin + form.get_attribute("action"), max_redirects=0,
                                        form=fields | {"reason": reason, "current": password})
        assert response.status == 303, response.text()

    inclusion2 = query(f"SELECT id FROM exam_questions WHERE question_version_id={version2}")
    stop(inclusion2, "maintenance", "stop-inclusion")
    action("republish", selection(rid))
    assert query(f"SELECT status FROM exam_questions WHERE id={inclusion2}") == "ACTIVE"
    stop(version2, "maintenance")
    action("republish", selection(rid))
    assert item(start())["question_version"] == 2
    def total():
        assert learner.goto(public + "/mypage/statistics/publication-test/first").ok
        return learner.locator("dt:text-is('累計回答数') + dd").first.inner_text().splitlines()[0]

    assert total() == "1 件"
    third_package = str(uuid4())
    scoring = updated | {"version_no": 3, "change_type": "SCORING", "change_reason": "採点条件の修正",
                         "body": "（採点修正の隔離例）\n\n" + updated["body"]}
    third_content = preview("imports", {"manifest": manifest | {"package_id": third_package},
        "questions": [scoring], "exam_questions": [inclusion | {"version_no": 3, "question": code}]})
    commit("imports", third_content)
    version3, digest3 = query(f"SELECT v.id,LOWER(HEX(content_hash)) FROM question_versions v JOIN questions q ON "
                              f"q.id=v.question_id WHERE q.code='{code}' AND version_no=3").split("\t")
    third = review_doc(3, digest3, third_package)
    third["reviews"][0]["checks"][1]["result"] = "PASS"
    rid3 = ingest(third)
    action("verify", selection(rid3))
    stop(inclusion2, "maintenance", "stop-inclusion")
    action("approve", selection(rid3) | {"prior": {rid3: "0"}, "change": {rid3: "INITIAL"},
                                        "inherit": {rid3: "0"}}, 409)
    action("republish", selection(rid))
    assert query(f"SELECT status FROM exam_questions WHERE id={inclusion2}") == "ACTIVE"
    selected = selection(rid3) | {"prior": {rid3: version2}, "change": {rid3: "SCORING"}}
    action("approve", selected | {"inherit": {rid3: "1"}}, 409)
    action("approve", selected | {"inherit": {rid3: "0"}})
    group3 = query(f"SELECT approval_group_uuid FROM publication_events WHERE target_id={version3} AND action='approve'")
    results = manager.evaluate("""async ([csrf,group,current]) => await Promise.all([0,1].map(async () =>
        (await fetch('/admin/quality/actions/publish', {method:'POST',headers:{'X-CSRF-Token':csrf},
        body:new URLSearchParams({group,current,reason:'隔離並行試験'})})).status))""", [csrf, group3, password])
    assert sorted(results) == [200, 409], results
    assert item(start())["question_version"] == 3 and total() == "0 件"
    historical = query(f"SELECT question_version_id,is_correct FROM answers WHERE id='{answer}'")
    assert historical == version + "\t1", (historical, version, explanation)
    additional_slot = query(f"SELECT i.id FROM exam_questions i JOIN exam_versions e ON e.id=i.exam_version_id "
                            f"WHERE i.question_version_id={version} AND e.code='second'")
    stop(additional_slot, "maintenance", "stop-inclusion")
    action("republish", selection(scope_id))
    assert query(f"SELECT status FROM exam_questions WHERE id={additional_slot}") == "ACTIVE"
    stop(version3, "serious")
    action("republish", selection(rid3), 409)
    assert query(f"SELECT content_hidden,score_invalidated_at IS NOT NULL FROM question_versions WHERE id={version3}") == "1\t1"
    action("archive", selection(rid3))
    assert query(f"SELECT status FROM question_versions WHERE id={version3}") == "ARCHIVED"
    # The old scope review cannot release a related question after a serious error in a shared source.
    stop(additional_slot, "maintenance", "stop-inclusion")
    action("republish", selection(scope_id), 409)
    stop(version, "rights")
    assert not api_request(learner.context, public, pinned, actor=actor).ok
    assert learner.goto(history).ok
    expect(learner.get_by_text("現在、この問題の本文・選択肢・解説は表示できません。")).to_be_visible()
    assert learner.request.get(public + history_image).status == 404
    assert learner.request.get(public + individual_image).status == 404
    shared_image = learner.request.get(public + f"/questions/{sibling_code}/media/step1-chart")
    assert shared_image.ok and shared_image.body() == chart
    print("PASS IMP-QST-001 S050 figure ZIP, shared reference and pinned history at 1280/390px")
    print("PASS REV01-AC07 replacement, MINOR/SCORING history and stopped publication")
    print("PASS DEV-018 isolated review, gate, atomic approval/publication, replay, replacement and pinned exercise")


    verify_question_groups(origin, public, query, preview, commit, action, manager, learner, manifest,
                           sample["questions"][0], inclusion, blank, tokens)


def verify_question_groups(admin_origin, origin, query, preview, commit, action, manager, learner, manifest,
                           question, inclusion, blank, tokens):
    group_names = {"training-group": ("child-a", "child-b"),
                   "practice-group": ("child-c", "child-d", "child-e")}
    locals_ = [child for members in group_names.values() for child in members]
    image_bytes = training_chart(learner, "#56418c")
    image_file = "images/question-group.png"
    image = {"code": "group-chart", "file": image_file, "rights_notes": "架空の自作資料", "alt_text": "大問の棒グラフ"}
    cert_exam = {"certification": "publication-test", "exam": "first"}
    query("INSERT INTO exam_domains (exam_version_id,code,name,status,sort_order,created,modified) "
          "SELECT e.id,d.code,d.name,'PUBLISHED',d.sort_order,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6) "
          "FROM exam_versions e JOIN certifications c ON c.id=e.certification_id CROSS JOIN "
          "(SELECT 'group-domain' code,'大問の対象分野' name,1 sort_order UNION ALL "
          "SELECT 'group-order-domain','小問順の対象分野',2) d "
          "WHERE e.code='first' AND c.code='publication-test'")
    query("UPDATE certifications c JOIN exam_versions e ON e.certification_id=c.id AND e.code='first' "
          "SET c.default_exam_version_id=e.id,e.test_enabled=1 WHERE c.code='publication-test'")

    def package(number, ids):
        shared = (f"演習用の共通資料 第{number}版\n\n| 項目 | 値 |\n|---|---:|\n| A | 10 |"
                  "\n\n数式 `math: 1+2`\n\n```text\n出力 10\n```")
        groups = {name: members for name, members in group_names.items() if all(child in ids for child in members)}
        questions = []
        for child, code in ids.items():
            row = question | {"certification": "publication-test", "version_no": number,
                              "body": f"共通資料を読む設問 {child}、第{number}版。", "media": []}
            if number == 1:
                row["local_id"] = child
            else:
                del row["local_id"]
                row |= {"code": code, "update": True, "change_type": "SCORING", "change_reason": "数値を改訂"}
            questions.append(row)
        return {"manifest": manifest | {"package_id": str(uuid4()), "schema_version": "1.1",
            "files": ["content.json", image_file] if number == 1 else ["content.json"],
            "expected_counts": {"questions": len(ids), "exam_questions": len(ids), "question_groups": len(groups),
                                "group_members": len(ids), "media_assets": int(number == 1)}},
            "questions": questions, "media_assets": [image] if number == 1 else [],
            "exam_questions": [inclusion | {"question": code, "version_no": number,
                "sort_order": 20 + {"child-a": 2, "child-b": 0, "child-c": 1}.get(child, index),
                "domains": (["group-domain"] if child == "child-b" else [])
                           + (["group-order-domain"] if child in {"child-a", "child-b", "child-c"} else [])}
                               for index, (child, code) in enumerate(ids.items())],
            "question_groups": [cert_exam | {"code": name, "version_no": number,
                "body": shared + ("\n\n![棒グラフ](media:group-chart)" if name == "training-group" else ""),
                "media": ["group-chart"] if name == "training-group" else [],
                "members": [{"question": ids[child], "version_no": number, "position": index}
                            for index, child in enumerate(members, 1)]}
                | ({"change_type": "SCORING"} if number > 1 else {}) for name, members in groups.items()]}

    original = package(1, dict(zip(locals_, locals_)))
    images = {image_file: image_bytes}
    for mutation in ("order", "duplicated", "missing", "foreign", "image"):
        bad = copy.deepcopy(original)
        bad["manifest"]["package_id"] = str(uuid4())
        group = bad["question_groups"][0]
        if mutation == "order":
            group["members"][1]["position"] = 1
        elif mutation == "duplicated":
            group["members"][1]["question"] = group["members"][0]["question"]
        elif mutation == "missing":
            group["members"][0]["version_no"] = 42
        elif mutation == "foreign":
            group["certification"] = "sample-ai"
        else:
            group["media"] = []
        assert preview("imports", bad, images)["status"] == "INVALID", mutation

    def register(data, attachments=None):
        batch = preview("imports", data, attachments)
        assert batch["status"] == "VALIDATED", batch
        assert batch["counts"]["group_members"] == len(data["questions"]), batch
        token = str(uuid4())
        commit("imports", batch, token)
        commit("imports", batch, token)
        return data["manifest"]["package_id"]

    registration = register(original, images)
    codes = {child: "Q-" + hashlib.sha256(f"{registration}/{child}".encode()).hexdigest()[:32] for child in locals_}

    def review(number, registration, children, unchecked=None, extra_codes=None):
        at = datetime.now(timezone.utc).isoformat()
        reviews = []
        for child in children:
            code = (codes | (extra_codes or {}))[child]
            digest = query(f"SELECT LOWER(HEX(v.content_hash)) FROM question_versions v JOIN questions q "
                           f"ON q.id=v.question_id WHERE q.code='{code}' AND v.version_no={number}")
            checks = [{"check_code": key, "result": "PASS", "findings": "架空資料で確認", "evidence": ["fixture"]}
                      for key in ("ANSWER", "SCOPE", "SHARED_MATERIAL") if unchecked != child or key != "SHARED_MATERIAL"]
            reviews.append(blank["reviews"][0] | cert_exam | {"question_code": code, "version_no": number,
                "content_hash": digest, "reviewed_at": at, "blind_answered_at": at,
                "registration_package_id": registration, "score": 95, "suitability_evidence": "隔離試験",
                "blind_answer_ids": ["A"], "checks": checks})
        upload = blank | {"package_id": str(uuid4()), "rule_version": "ISOLATED-TEST", "reviews": reviews}
        result = preview("reviews", upload)
        assert result["status"] == "VALIDATED", result
        commit("reviews", result)
        return query(f"SELECT r.id FROM quality_reviews r JOIN import_batches b ON b.id=r.import_batch_id "
                     f"WHERE b.package_uuid='{upload['package_id']}' ORDER BY r.id").split()

    def selected(review_ids):
        assert manager.goto(admin_origin + "/admin/quality?panel=manual").ok
        result = {"selected": review_ids, "revision": {}}
        for rid in review_ids:
            result["revision"][rid] = manager.locator(f'input[name="revision[{rid}]"]').input_value()
        return result

    def approval(review_ids, prior, change, inherit="0"):
        return selected(review_ids) | {"prior": dict(zip(review_ids, prior)),
            "change": dict.fromkeys(review_ids, change), "inherit": dict.fromkeys(review_ids, inherit),
            "parents": dict.fromkeys(review_ids, "1")}

    incomplete = review(1, registration, ["child-a"], unchecked="child-a")
    action("verify", selected(incomplete), 409)
    reviews = review(1, registration, locals_)
    action("verify", selected(reviews))
    action("approve", approval(reviews[:1], ["0"], "INITIAL"), 409)
    approved = action("approve", approval(reviews, ["0"] * len(reviews), "INITIAL"))
    approval_set = parse_qs(urlsplit(approved.headers["location"]).query)["group"][0]
    group_id = query("SELECT id FROM question_group_versions WHERE code='training-group' AND version_no=1")
    # A changed common-material field invalidates the exact approved hashes of every member.
    query(f"UPDATE question_group_versions SET body=CONCAT(body,'変') WHERE id={group_id}")
    action("publish", {"group": approval_set}, 409)
    query(f"UPDATE question_group_versions SET body=LEFT(body,CHAR_LENGTH(body)-1) WHERE id={group_id}")
    action("publish", {"group": approval_set})
    action("publish", {"group": approval_set}, 409)
    assert manager.goto(admin_origin + f"/admin/questions/groups/{group_id}").ok
    expect(manager.get_by_role("heading", name="共通資料")).to_be_visible()
    expect(manager.get_by_role("img", name=image["alt_text"])).to_be_visible()
    assert len(manager.locator("h2").filter(has_text="小問").all()) == 2
    exported = manager.request.get(admin_origin + "/admin/imports/export?format=authoring-2")
    assert exported.ok and exported.json()["format"] == "authoring-2"
    group = next(g for g in exported.json()["question_groups"] if g["code"] == "training-group")
    assert [member["question"] for member in group["members"]] == [codes["child-a"], codes["child-b"]]

    def settings(page):
        assert page.goto(origin + "/practice/setup?certification_code=sample-ai").ok
        return page.locator("input[name=actor]").input_value()

    def start(page, actor, mode, count, **fields):
        payload = {"operation_id": str(uuid4()), "mode": mode, "question_count": count,
                   "certification_code": "publication-test", "exam_version_code": "first"} | fields
        response = api_request(page.context, origin, "/learning-sessions", "POST", payload, actor)
        if response.status == 409:
            available = response.json()["error"]["details"]["available_count"]
            assert 0 < available < count
            response = api_request(page.context, origin, "/learning-sessions", "POST",
                                   payload | {"accept_adjusted_count": True}, actor)
        assert response.ok, response.text()
        session = response.json()["data"]
        return session, "/learning-sessions/" + session["session_id"]

    def item(page, actor, path, position):
        response = api_request(page.context, origin, path + f"/items/{position}", actor=actor)
        assert response.ok, response.text()
        return response.json()["data"]

    def single(page, actor):
        return start(page, actor, "SINGLE_QUESTION", 1, question_code=codes["child-a"])

    def render(page, url):
        assert page.goto(origin + url).ok
        expect(page.locator(".question-group table")).to_be_visible()
        expect(page.locator(".question-group math")).to_be_visible()
        expect(page.locator(".question-group pre")).to_be_visible()
        image_node = page.get_by_role("img", name=image["alt_text"])
        expect(image_node).to_be_visible()
        assert page.evaluate("document.documentElement.scrollWidth === innerWidth")
        return image_node.get_attribute("src")

    for width, member in ((390, None), (1280, "other")):
        with learner.context.browser.new_context(viewport={"width": width, "height": 844}) as context:
            if member:
                context.add_cookies([{"url": origin, "name": "cw_member", "value": tokens[member]}])
            page = context.new_page()
            assert page.goto(origin + "/certifications/publication-test").ok
            page.get_by_role("button", name="クイック演習（全分野から5問）").click()
            assert "/practice/" in page.url, page.url
            actor = settings(page)
            session, path = start(page, actor, "MOCK_TEST", 10)
            visible = [item(page, actor, path, n) for n in range(1, session["question_count"] + 1)]
            assert all(entry["explanation"] is None for entry in visible)
            for members in group_names.values():
                positions = [entry["item"]["position"] for entry in visible
                             if entry["item"]["question_code"] in [codes[child] for child in members]]
                assert positions == list(range(positions[0], positions[0] + len(members))), visible
                assert [visible[pos - 1]["item"]["group"]["position"] for pos in positions] == list(range(1, len(members) + 1))
            mock_url = "/mock-test/" + session["session_id"]
            assert page.goto(origin + mock_url).ok
            training = next(entry["item"] for entry in visible if entry["item"]["question_code"] == codes["child-a"])
            if training["position"] != 1:
                page.get_by_role("button", name=f"{training['position']}問目 未回答", exact=True).click()
            expect(page.locator(".question-group math")).to_be_visible()
            assert page.evaluate("document.documentElement.scrollWidth === innerWidth")
            training = item(page, actor, path, training["position"])["item"]
            drafted = api_request(page.context, origin, path + f"/drafts/{training['position']}", "PUT", {
                "operation_id": str(uuid4()), "revision": training["revision"], "confidence": None,
                "selected_choice_ids": [next(choice["id"] for choice in training["choices"]
                                             if choice["body"] == question["choices"][0]["body"])],
            }, actor)
            assert drafted.ok, drafted.text()
            submitted = api_request(page.context, origin, path + "/submit", "POST", {
                "operation_id": str(uuid4()), "revision": drafted.json()["data"]["revision"],
                "confirmed_unanswered": True,
            }, actor)
            assert submitted.ok and submitted.json()["data"]["answered_count"] == 1, submitted.text()
            assert item(page, actor, path, training["position"])["explanation"]["is_correct"]
            actor = settings(page)
            registered, registered_path = start(page, actor, "PRACTICE", 5, order="REGISTERED", shuffle_choices=False)
            assert registered["question_count"] == 5
            first = item(page, actor, registered_path, 1)["item"]
            assert first["position"] == 1
            domain, domain_path = start(page, actor, "PRACTICE", 5, domain_codes=["group-domain"])
            assert domain["question_count"] == 1
            domain_item = item(page, actor, domain_path, 1)["item"]
            assert domain_item["question_code"] == codes["child-b"] and domain_item["group"]["position"] == 2
            if member:
                for order in ("REGISTERED", "RANDOM"):
                    scoped, scoped_path = start(page, actor, "PRACTICE", 5, order=order, domain_codes=["group-order-domain"])
                    assert scoped["question_count"] == 3
                    chosen = query("SELECT q.code FROM learning_session_items i "
                                   "JOIN question_versions v ON v.id=i.question_version_id "
                                   "JOIN questions q ON q.id=v.question_id "
                                   f"WHERE i.learning_session_id='{scoped['session_id']}' ORDER BY i.position").split()
                    valid = [[codes[child] for child in ("child-a", "child-b", "child-c")]]
                    if order == "RANDOM":
                        valid.append([codes[child] for child in ("child-c", "child-a", "child-b")])
                    assert chosen in valid, (order, chosen, valid)
                    assert item(page, actor, scoped_path, 1)["item"]["question_code"] == chosen[0]
            render(page, "/questions/" + codes["child-a"])
            session, path = single(page, actor)
            first = item(page, actor, path, 1)["item"]
            assert first["group"]["position"] == 1 and first["group"]["total"] == 2
            url = f"/practice/{session['session_id']}"
            image_url = render(page, url)
            assert page.request.get(origin + image_url).body() == image_bytes
            expect(page.locator(".question-group")).to_contain_text("小問 1 / 2")
            if member is None:
                wrong = next(choice["id"] for choice in first["choices"]
                             if choice["body"] != question["choices"][0]["body"])
                response = api_request(page.context, origin, path + "/answers", "POST", {
                    "answer_id": str(uuid4()), "revision": first["revision"], "position": 1,
                    "selected_choice_ids": [wrong], "confidence": None,
                }, actor)
                assert response.ok and response.json()["data"]["explanation"]["is_correct"] is False, response.text()
                incorrect, incorrect_path = start(page, actor, "REVIEW_INCORRECT", 5)
                assert incorrect["question_count"] == 1
                assert item(page, actor, incorrect_path, 1)["item"]["group"]["total"] == 2
                context.add_cookies([{"url": origin, "name": "cw_member", "value": tokens["owner"]}])
                assert page.goto(origin + "/account/history-migration").ok
                page.get_by_role("button", name="学習履歴を引き継ぐ").click()
                assert "/account/history-migration/" in page.url
                render(page, "/mypage/history?session=" + session["session_id"])

    learner.context.add_cookies([{"url": origin, "name": "cw_member", "value": tokens["other"]}])
    actor = settings(learner)
    session, path = single(learner, actor)
    first = item(learner, actor, path, 1)["item"]
    correct = next(choice["id"] for choice in first["choices"] if choice["body"] == question["choices"][0]["body"])
    payload = {"answer_id": str(uuid4()), "revision": first["revision"], "position": 1,
               "selected_choice_ids": [correct], "confidence": None}
    grade = api_request(learner.context, origin, path + "/answers", "POST", payload, actor)
    assert grade.ok and grade.json()["data"]["explanation"]["is_correct"], grade.text()
    replay = api_request(learner.context, origin, path + "/answers", "POST", payload, actor)
    assert replay.ok and replay.json()["data"]["answer_id"] == payload["answer_id"]
    result_url = origin + f"/practice/{session['session_id']}/result"
    assert learner.goto(result_url).ok
    learner.get_by_role("button", name="もう一度演習").click()
    assert learner.url != result_url, learner.url
    expect(learner.locator(".question-group")).to_contain_text("小問 1 / 2")
    assert learner.goto(result_url).ok
    learner.get_by_role("button", name="別問題で演習").click()
    confirm = learner.get_by_role("button", name="問で開始", exact=False)
    if confirm.count():
        confirm.click()
    different_path = "/learning-sessions/" + learner.url.rsplit("/", 1)[-1]
    different = item(learner, actor, different_path, 1)["item"]
    assert different["question_code"] not in [codes[child] for child in group_names["training-group"]]
    bookmark = api_request(learner.context, origin, "/bookmarks/" + codes["child-a"], "PUT", {"operation_id": str(uuid4())}, actor)
    assert bookmark.ok, bookmark.text()
    review_session, review_path = start(learner, actor, "REVIEW_BOOKMARK", 5)
    assert review_session["question_count"] == 1
    assert item(learner, actor, review_path, 1)["item"]["group"]["total"] == 2

    pinned, pinned_path = single(learner, actor)
    paused = api_request(learner.context, origin, pinned_path + "/pause", "POST", {
        "revision": pinned["revision"], "operation_id": str(uuid4()),
    }, actor)
    assert paused.ok and paused.json()["data"]["status"] == "PAUSED", paused.text()
    children = group_names["training-group"]
    newest = package(2, {child: codes[child] for child in children})
    registration2 = register(newest)
    new_reviews = review(2, registration2, children)
    action("verify", selected(new_reviews))
    preceding = [query(f"SELECT v.id FROM question_versions v JOIN questions q ON q.id=v.question_id "
                       f"WHERE v.version_no=1 AND q.code='{codes[child]}'") for child in children]
    action("approve", approval(new_reviews, preceding, "MINOR", "1"), 409)
    approved2 = action("approve", approval(new_reviews, preceding, "SCORING"))
    group2 = parse_qs(urlsplit(approved2.headers["location"]).query)["group"][0]
    action("publish", {"group": group2})
    resumed = api_request(learner.context, origin, pinned_path + "/resume", "POST", {
        "revision": paused.json()["data"]["revision"], "operation_id": str(uuid4()),
    }, actor)
    assert resumed.ok and resumed.json()["data"]["status"] == "IN_PROGRESS", resumed.text()
    assert item(learner, actor, pinned_path, 1)["item"]["group"]["version_no"] == 1
    current, current_path = single(learner, actor)
    assert item(learner, actor, current_path, 1)["item"]["group"]["version_no"] == 2
    history = "/mypage/history?session=" + session["session_id"]
    old_image = render(learner, history)
    assert learner.request.get(origin + old_image).body() == image_bytes
    assert learner.locator(".question-group").inner_text().find("第1版") != -1

    old_modified = query(f"SELECT modified FROM question_group_versions WHERE id={group_id}")
    action("stop-shared-material", {"group_id": group_id, "group_modified": old_modified})
    assert learner.request.get(origin + old_image).status == 404
    assert not api_request(learner.context, origin, pinned_path + "/items/1", actor=actor).ok
    assert query(f"SELECT is_correct FROM answers WHERE id='{payload['answer_id']}'") == "1"
    assert query(f"SELECT COUNT(*) FROM question_versions WHERE id IN ({','.join(preceding)}) "
                 "AND score_invalidated_at IS NOT NULL") == "0"
    current_id, modified = query("SELECT id,modified FROM question_group_versions "
                                 "WHERE code='training-group' AND version_no=2").split("\t")
    current_image = render(learner, "/practice/" + current["session_id"])
    action("stop-shared-image", {"group_id": current_id, "group_modified": modified, "media_code": image["code"]})
    assert not learner.request.get(origin + current_image).ok
    assert learner.request.get(origin + f"/questions/{codes['child-a']}/media/{image['code']}").status == 404
    assert not api_request(learner.context, origin, current_path + "/items/1", actor=actor).ok
    print("PASS IMP-QST-003-A S050, complete approval, grouped practice/test, single review, revision, history and stops")
    verify_group_duplicates(preview, register, commit, review, query, question, inclusion, manifest,
                            learner, cert_exam, image, image_bytes)


def verify_group_duplicates(preview, register, commit, review, query, question, inclusion, manifest,
                            learner, cert_exam, image, image_bytes):
    children = ("duplicate-a", "duplicate-b")
    image_file = image["file"]
    rows = [question | {"certification": cert_exam["certification"], "local_id": child, "version_no": 1,
                        "body": f"共通資料の値を読む完全一致試験 {child}", "media": []} for child in children]
    inclusions = [inclusion | {"question": child, "version_no": 1} for child in children]

    def bundle(group_code, material="入力値 18", image_code=None):
        imported_image = [] if image_code is None else [image | {"code": image_code}]
        used_images = ["duplicate-chart"] if image_code is None else [image_code]
        files = ["content.json"] + ([image_file] if imported_image else [])
        return {"manifest": manifest | {"package_id": str(uuid4()), "schema_version": "1.1", "files": files,
            "expected_counts": {"questions": 2, "exam_questions": 2, "question_groups": 1, "group_members": 2,
                                "media_assets": len(imported_image)}},
            "questions": rows, "exam_questions": inclusions, "media_assets": imported_image,
            "question_groups": [cert_exam | {"code": group_code, "version_no": 1,
                "body": material + f"\n\n![計測結果](media:{used_images[0]})", "media": used_images,
                "members": [{"question": child, "version_no": 1, "position": i}
                            for i, child in enumerate(children, 1)]}]}

    def rejected(data, attachments=None):
        batch = preview("imports", data, attachments)
        assert batch["status"] == "INVALID", batch
        assert any("完全に重複" in issue["message"] for issue in batch["issues"]), batch

    original = bundle("duplicate-original", image_code="duplicate-chart")
    register(original, {image_file: image_bytes})
    rejected(bundle("duplicate-code-only"))
    rejected(bundle("duplicate-media-alias", image_code="duplicate-chart-alias"), {image_file: image_bytes})
    different_image = training_chart(learner, "#20725a")
    assert different_image != image_bytes
    different = bundle("duplicate-different-image", image_code="duplicate-chart-new")
    assert preview("imports", different, {image_file: different_image})["status"] == "VALIDATED"
    different_text = bundle("duplicate-different-text", material="入力値 29")
    package_id = register(different_text)
    child = children[0]
    code = "Q-" + hashlib.sha256(f"{package_id}/{child}".encode()).hexdigest()[:32]
    # S051 accepts the distinct material and keeps the matching question body as a review warning.
    review_id, = review(1, package_id, [child], extra_codes={child: code})
    assert query(f"SELECT result FROM quality_review_items WHERE quality_review_id={review_id} "
                 "AND check_code='SYSTEM_BODY_MATCH'") == "WARN"

    same_package = bundle("duplicate-within-one-package", material="同じパッケージ内の共通資料")
    same_package["manifest"]["expected_counts"].update(questions=4, exam_questions=4, question_groups=2, group_members=4)
    aliases = {child: child + "-alias" for child in children}
    same_package["questions"] = rows + [row | {"local_id": aliases[row["local_id"]]} for row in rows]
    same_package["exam_questions"] = inclusions + [row | {"question": aliases[row["question"]]} for row in inclusions]
    group = same_package["question_groups"][0]
    same_package["question_groups"].append(group | {"code": "duplicate-within-one-package-alias",
        "members": [member | {"question": aliases[member["question"]]} for member in group["members"]]})
    rejected(same_package)

    independent = {"manifest": manifest | {"package_id": str(uuid4()), "schema_version": "1.0",
        "files": ["content.json"], "expected_counts": {"questions": 1, "exam_questions": 1}},
        "questions": [rows[0] | {"body": "独立問題同士の完全一致試験"}], "exam_questions": [inclusions[0]]}
    imported = preview("imports", independent)
    assert imported["status"] == "VALIDATED", imported
    commit("imports", imported)
    independent["manifest"]["package_id"] = str(uuid4())
    rejected(independent)
    print("PASS IMP-QST-003-A-REV01 exact duplicates with shared text and image SHA-256, manual review and legacy 1.0")


def verify_revised_first_publication(origin, query, preview, commit, action, selection, review_doc, ingest,
                                     manager, password, manifest, question, inclusion):
    def register(title, number=1, code=None):
        package = str(uuid4())
        fields = question | {"body": f"{title}・第{number}版"}
        if code is None:
            code = "Q-" + hashlib.sha256((package + "/" + fields["local_id"]).encode()).hexdigest()[:32]
            address = fields["local_id"]
        else:
            address = code
            del fields["local_id"]
            fields.update(code=code, version_no=number, update=True, change_type="MINOR" if number == 2 else "SCORING",
                          change_reason="未公開の独立レビューを受けた修正")
        content = preview("imports", {"manifest": manifest | {"package_id": package}, "questions": [fields],
            "exam_questions": [inclusion | {"question": address, "version_no": number}]})
        assert content["status"] == "VALIDATED", content
        commit("imports", content)
        version, digest, status = query(
            f"SELECT v.id,LOWER(HEX(v.content_hash)),v.status FROM question_versions v JOIN questions q "
            f"ON q.id=v.question_id WHERE q.code='{code}' AND v.version_no={number}").split("\t")
        assert status == "DRAFT", status
        review = review_doc(number, digest, package)
        review["reviews"][0]["question_code"] = code
        review["reviews"][0]["checks"][1]["result"] = "PASS"
        return code, version, fields, review

    def initial(review_id):
        return selection(review_id) | {"prior": {review_id: "0"}, "change": {review_id: "INITIAL"},
                                       "inherit": {review_id: "0"}}

    def approval(version):
        group, metadata = query(
            f"SELECT approval_group_uuid,reason FROM publication_events WHERE action='approve' AND target_id={version}"
        ).split("\t")
        return group, json.loads(metadata)

    code, v1, original, old_review = register("未公開のまま改訂する隔離問題")
    _, v2, edited, new_review = register("未公開のまま改訂する隔離問題", 2, code)
    assert query(f"SELECT status FROM question_versions WHERE id={v1}") == "DRAFT"
    print("PASS REV01-AC01 unpublished DRAFT revision registered as MINOR")
    assert query(f"SELECT body FROM question_versions WHERE id={v1}") == original["body"]

    wrong = copy.deepcopy(old_review)
    wrong["package_id"] = str(uuid4())
    wrong["reviews"][0]["version_no"] = 2
    assert preview("reviews", wrong)["status"] == "INVALID"
    old_id = ingest(old_review)
    action("verify", selection(old_id))
    assert manager.locator(f'input[name="change[{old_id}]"][value="INITIAL"]').count() == 0
    action("approve", initial(old_id), 409)
    preserved_v1 = query(f"SELECT status,body,version_no,LOWER(HEX(content_hash)) FROM question_versions WHERE id={v1}")
    preserved_evidence = query(f"SELECT reviewed_at,result,LOWER(HEX(content_hash)) FROM quality_reviews WHERE id={old_id}")
    package = old_review["reviews"][0]["registration_package_id"]
    receipt = query(f"SELECT validation_result FROM import_batches WHERE package_uuid='{package}' AND status='COMMITTED'")

    review_id = ingest(new_review)
    action("verify", selection(review_id))
    candidate = initial(review_id)
    action("approve", candidate | {"inherit": {review_id: "1"}}, 409)
    action("approve", candidate | {"change": {review_id: "MINOR"}}, 409)
    form = manager.locator('form[action^="/admin/quality/actions/approve"]')
    form.locator(f'input[name="selected[]"][value="{review_id}"]').check()
    choice = form.locator(f'input[name="change[{review_id}]"][value="INITIAL"]')
    assert choice.is_visible()
    assert form.get_by_text(f"制作時の改訂 MINOR · 前版ID {v1}", exact=False).is_visible()
    choice.check()
    form.get_by_role("button", name="選択セットを承認").click()
    dialog = manager.get_by_role("dialog")
    dialog.locator('[name="reason"]').fill("改訂した隔離問題の初公開")
    dialog.get_by_label("現在のパスワード").fill(password)
    with manager.expect_response(lambda response: response.request.method == "POST") as submitted:
        dialog.get_by_role("button", name="選択セットを承認").click()
    assert submitted.value.status == 303, submitted.value.text()
    group, decision = approval(v2)
    assert manager.goto(origin + "/admin/quality?group=" + group).ok
    assert manager.get_by_text(f"レビュー #{review_id} · 初公開 · 履歴継承なし", exact=False).is_visible()
    publish = manager.locator('form[action^="/admin/quality/actions/publish?"]')
    publish.get_by_role("button", name="承認セットを公開").click()
    dialog = manager.get_by_role("dialog")
    dialog.locator('[name="reason"]').fill("隔離問題の公開")
    dialog.get_by_label("現在のパスワード").fill(password)
    with manager.expect_response(lambda response: response.request.method == "POST") as submitted:
        dialog.get_by_role("button", name="承認セットを公開").click()
    assert submitted.value.status == 303, submitted.value.text()
    assert query(f"SELECT status FROM question_versions WHERE id={v2}") == "PUBLISHED"
    print("PASS REV01-AC02 independent S051 review, verification, approval and publication")

    assert query(f"SELECT v.version_no,i.status FROM exam_questions i JOIN question_versions v "
                 f"ON v.id=i.question_version_id JOIN questions q ON q.id=i.question_id "
                 f"WHERE q.code='{code}' ORDER BY v.version_no") == "1\tDRAFT\n2\tACTIVE"
    assert query(f"SELECT COUNT(*) FROM publication_events WHERE target_type='question_versions' "
                 f"AND target_id={v1} AND action IN ('approve','publish','republish')") == "0"
    print("PASS REV01-AC03 only version 2 is active")

    assert query(f"SELECT status,body,version_no,LOWER(HEX(content_hash)) FROM question_versions WHERE id={v1}") == preserved_v1
    assert query(f"SELECT reviewed_at,result,LOWER(HEX(content_hash)) FROM quality_reviews WHERE id={old_id}") == preserved_evidence
    assert query(f"SELECT validation_result FROM import_batches WHERE package_uuid='{package}' AND status='COMMITTED'") == receipt
    assert query(f"SELECT predecessor_version_id,change_type,change_reason FROM question_versions WHERE id={v2}") == (
        f"{v1}\tMINOR\t{edited['change_reason']}")
    assert decision["production_revision"] == {
        "predecessor_version_id": int(v1), "change_type": "MINOR", "change_reason": edited["change_reason"],
    }
    print("PASS REV01-AC04 prior content, registration, review and revision lineage preserved")
    assert decision["change"] == "INITIAL" and decision["inherit"] == "0" and decision["active"] is None
    assert query(f"SELECT approved_quality_review_id,inherits_history FROM question_versions WHERE id={v2}") == f"{review_id}\t0"
    print("PASS REV01-AC05 independent review belongs to the adopted version and no history is inherited")

    stale_code, _, _, _ = register("承認後に改訂する隔離問題")
    _, stale_v2, _, stale_review = register("承認後に改訂する隔離問題", 2, stale_code)
    stale_id = ingest(stale_review)
    action("verify", selection(stale_id))
    action("approve", initial(stale_id))
    stale_group, stale_decision = approval(stale_v2)
    _, v3, latest, latest_review = register("承認後に改訂する隔離問題", 3, stale_code)
    assert manager.goto(origin + "/admin/quality?group=" + stale_group).ok
    assert manager.get_by_text("このセットは公開できません。", exact=False).is_visible()
    assert manager.get_by_role("button", name="承認セットを公開").count() == 0
    action("publish", {"group": stale_group}, 409)
    assert approval(stale_v2) == (stale_group, stale_decision)
    assert query(f"SELECT status FROM question_versions WHERE id={stale_v2}") == "APPROVED"
    assert query(f"SELECT COUNT(*) FROM exam_questions i JOIN questions q ON q.id=i.question_id "
                 f"WHERE q.code='{stale_code}' AND i.status='ACTIVE'") == "0"
    latest_id = ingest(latest_review)
    action("verify", selection(latest_id))
    action("approve", initial(latest_id))
    latest_group, _ = approval(v3)
    action("publish", {"group": latest_group})
    action("publish", {"group": stale_group}, 409)
    assert query(f"SELECT v.version_no,i.status FROM exam_questions i JOIN question_versions v "
                 f"ON v.id=i.question_version_id JOIN questions q ON q.id=i.question_id "
                 f"WHERE q.code='{stale_code}' ORDER BY v.version_no") == "1\tDRAFT\n2\tDRAFT\n3\tACTIVE"
    assert query(f"SELECT change_type,change_reason FROM question_versions WHERE id={v3}") == f"SCORING\t{latest['change_reason']}"
    print("PASS REV01-AC06 old version cannot be approved or published, post-approval revision requires a new group")
    return code, edited["body"]


def add_aut_scope(origin, owner, csrf, post, code, digest, answer):
    """Use the existing manual import and review contracts to add an AUT version to a second exam."""
    exam = "FIXTURE-EXAM-B"
    cert = "FIXTURE-CERT"
    api = "/admin/api/v1/"

    def ingest(kind, document):
        headers = {"X-CSRF-Token": csrf(owner)}
        response = owner.request.post(origin + api + kind + "/validate", headers=headers, multipart={
            "file": {"name": "payload.json", "mimeType": "application/json", "buffer": json.dumps(document).encode()},
        })
        assert response.ok, response.text()
        preview = response.json()["data"]
        assert preview["status"] == "VALIDATED", preview
        response = owner.request.post(origin + api + kind + "/" + preview["batch_id"] + "/commit", headers=headers,
                                      data={"operation_id": str(uuid4()), "package_hash": preview["package_hash"]})
        assert response.ok, response.text()
        result = response.json()["data"]
        assert result["status"] == "COMMITTED", result
        return result

    def action(operation, fields):
        response = post(owner, "/admin/quality/actions/" + operation, {"reason": "追加収録の隔離試験"} | fields)
        assert response.status == 303, (operation, response.status, response.text()[-1200:])

    with ZipFile("tools/content/examples/aut-004/completion.zip") as package:
        example = json.loads(package.read("content.json"))
    question = example["questions"][0] | {"code": code}
    del question["local_id"]
    registration = str(uuid4())
    ingest("imports", {
        "manifest": example["manifest"] | {"package_id": registration, "expected_counts": {
            "exam_versions": 1, "questions": 1, "exam_questions": 1,
        }},
        "exam_versions": [example["exam_versions"][0] | {"code": exam, "name": "架空の試験版B"}],
        "questions": [question],
        "exam_questions": [example["exam_questions"][0] | {"exam": exam, "question": code, "domains": []}],
    })

    template = json.loads(Path("resources/content/review-example.json").read_text())
    at = datetime.now(timezone.utc).isoformat()
    batch = str(uuid4())
    assessment = template["reviews"][0] | {
        "question_code": code, "version_no": 1, "content_hash": digest,
        "certification": cert, "exam": exam, "registration_package_id": registration,
        "reviewed_at": at, "blind_answered_at": at, "blind_answer_ids": [answer], "score": 95,
        "suitability_evidence": "試験版Bへの適合性を独立に確認",
        "checks": [{"check_code": "SCOPE", "result": "PASS", "findings": "収録適合", "evidence": ["架空の出題範囲"]}],
    }
    ingest("reviews", template | {"package_id": batch, "rule_version": "ISOLATED-TEST", "reviews": [assessment]})

    def selection():
        assert owner.goto(origin + "/admin/quality?panel=manual").ok
        form = owner.locator('form[action^="/admin/quality/actions/approve"]')
        revision = form.locator('input[name^="revision["]').first
        review_id = revision.get_attribute("name").removeprefix("revision[").removesuffix("]")
        return review_id, {"selected": [review_id], "revision": {review_id: revision.input_value()}}

    _, selected = selection()
    action("verify", selected)
    review_id, selected = selection()
    action("approve", selected | {
        "prior": {review_id: "0"}, "change": {review_id: "ADD"}, "inherit": {review_id: "0"}, "parents": {review_id: "1"},
    })
    return review_id


def verify_aut(origin, container, executable, directory, pin):
    """S051 with real AUT-005 registration, isolated rule injection and two concurrent owners."""
    from concurrent.futures import ThreadPoolExecutor
    import http.client
    import re
    import ssl
    from threading import Barrier
    from urllib.parse import urlsplit

    from playwright.sync_api import sync_playwright

    shot_dir = Path(os.environ.get("DEV008_SCREENSHOTS", "tmp/aut006-screenshots"))
    shot_dir.mkdir(parents=True, exist_ok=True)
    query = lambda statement: sql(container, statement).strip()
    temporary = subprocess.check_output(["php", "bin/cake.php", "admin_owner", "init", "auto-owner"], text=True).strip()
    password = uuid4().hex + uuid4().hex[:8]
    quality = "/admin/quality"
    endpoint = quality + "/aut/publish"
    fixture_header = {"X-Aut006-Fixture": "1"}
    mobile = {"width": 390, "height": 844}

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=executable,
                                             args=["--no-sandbox", "--ignore-certificate-errors-spki-list=" + pin])

        def page(viewport=None):
            return browser.new_context(viewport=viewport or {"width": 1280, "height": 950},
                                       ignore_https_errors=True, extra_http_headers=fixture_header).new_page()

        tokens = {}

        def csrf(p):
            field = p.locator('input[name="_csrfToken"]').first
            if field.count():
                tokens[p] = field.input_value()
            return tokens[p]

        def post(p, path, data, token=True):
            headers = fixture_header | ({"X-CSRF-Token": csrf(p)} if token else {})
            return p.request.post(origin + path, headers=headers, data=data, max_redirects=0)

        def login(p, name, secret):
            assert p.goto(origin + "/admin/login").ok
            response = post(p, "/admin/login", {"login_id": name, "password": secret})
            assert response.status == 303, (response.status, response.text()[-1200:])

        def activate(p, login_id, initial):
            login(p, login_id, initial)
            assert p.goto(origin + "/admin/login").ok
            p.get_by_label("新しいパスワード", exact=False).fill(password)
            p.get_by_role("button", name="変更して再ログイン").click()
            login(p, login_id, password)

        def add_admin(p, name, role):
            assert p.goto(origin + "/admin/accounts").ok
            response = post(p, "/admin/accounts/actions/add",
                            {"login_id": name, "role": role, "current": password, "reason": "assignment"})
            assert response.ok, response.text()
            return re.search(r"<code[^>]*>([0-9a-f]{48})</code>", response.text())[1]

        def selection(p):
            form = p.locator("#aut-approve-form")
            assert form.count() == 1, p.locator("#aut-publication").inner_text()
            assert form.locator('[name="reason"]').count() == 0
            fields = p.locator('[data-aut-row]').evaluate_all("els => els.map(el => el.value)")
            result = form.locator('input[name="result"]').input_value()
            return form, fields, result

        def stop(p, version, reason, action="stop-version"):
            cert, question = query(f"SELECT certification_id,q.id FROM questions q JOIN question_versions v "
                                   f"ON v.question_id=q.id WHERE v.id={version}").split("\t")
            assert p.goto(origin + f"/admin/questions?cert={cert}&id={question}").ok
            target = version if action == "stop-version" else query(
                f"SELECT exam_question_id FROM aut_preregistration_reviews WHERE question_version_id={version}")
            form = p.locator(f'form[action$="/actions/{action}"]').filter(
                has=p.locator(f'input[name="target"][value="{target}"]'))
            fields = form.evaluate("el => Object.fromEntries(new FormData(el))")
            response = p.request.post(origin + form.get_attribute("action"), max_redirects=0,
                                      form=fields | {"reason": reason, "current": password})
            assert response.status == 303, response.text()

        owner = page()
        activate(owner, "auto-owner", temporary)
        other = page()
        activate(other, "auto-second-owner", add_admin(owner, "auto-second-owner", "OWNER"))
        manager = page(mobile)
        activate(manager, "auto-manager", add_admin(owner, "auto-manager", "ADMIN"))
        assert manager.goto(origin + quality).ok
        expect(manager.get_by_text("承認・公開の操作にはオーナー権限が必要です。")).to_be_visible()
        assert owner.goto(origin + quality).ok
        form, choices, result = selection(owner)
        assert len(choices) == 2
        ids = [item.split(":")[0] for item in choices]
        cert, exam = query(f"SELECT e.certification_id,e.id FROM aut_preregistration_reviews m "
                           f"JOIN exam_questions i ON i.id=m.exam_question_id "
                           f"JOIN exam_versions e ON e.id=i.exam_version_id WHERE m.result_id={result} LIMIT 1").split()
        scope = f"cert={cert}&exam={exam}&aut_result={result}"
        assert owner.goto(origin + quality + "?" + scope + "#aut-publication").ok
        assert selection(owner)[1] == choices
        captures = os.environ.get("IMP_ADM_003_E_SCREENSHOTS")
        if captures:
            Path(captures).mkdir(parents=True, exist_ok=True)
            viewport = owner.viewport_size
            for width in (320, 390, 1280):
                owner.set_viewport_size({"width": width, "height": 800})
                owner.evaluate("window.scrollTo(0, 0)")
                assert owner.evaluate("document.documentElement.scrollWidth <= innerWidth"), ("aut-quality", width)
                owner.screenshot(path=Path(captures) / f"aut-quality-{width}.png", animations="disabled")
            owner.set_viewport_size(viewport)
        wrong_cert, wrong_exam = query(
            f"SELECT certification_id,id FROM exam_versions WHERE certification_id<>{cert} ORDER BY id LIMIT 1"
        ).split()
        assert owner.goto(origin + quality + f"?cert={wrong_cert}&exam={wrong_exam}&aut_result={result}").ok
        assert owner.locator("#aut-approve-form").count() == 0
        assert owner.goto(origin + quality).ok
        form, _, _ = selection(owner)

        single = {"result": result, "selected": [choices[0]], "parents": {ids[0]: "1"}, "current": password}
        assert post(manager, endpoint, single).status == 403
        assert post(owner, endpoint, single, token=False).status == 403
        assert post(owner, endpoint, single | {"current": "incorrect"}).status == 401
        assert post(owner, endpoint, single | {"selected": choices * 51}).status == 422
        assert post(owner, endpoint, single | {"selected": [choices[0]] * 2}).status == 422

        blocked = page(mobile)
        blocked.context.set_extra_http_headers({})
        login(blocked, "auto-owner", password)
        assert blocked.goto(origin + quality).ok
        expect(blocked.locator("#aut-publication").get_by_text("登録時の環境と公開先環境が一致しません。").first).to_be_visible()
        assert blocked.locator("#aut-approve-form").count() == 0
        blocked.locator("#aut-publication").screenshot(path=shot_dir / "candidate-mobile.png")

        candidates = owner.locator('[data-aut-row]')
        open_confirmation = owner.get_by_role("button", name="承認・公開", exact=True)
        dialog = owner.get_by_role("dialog")
        open_confirmation.click()
        expect(owner.get_by_role("alert").filter(has_text="公開対象を1件以上選択してください。")).to_be_visible()
        owner.locator('[data-aut-select-all] input').check()
        expect(owner.locator('[data-aut-count]')).to_have_text("2件選択中")
        candidates.nth(1).uncheck()
        expect(owner.locator('[data-aut-count]')).to_have_text("1件選択中")
        owner.locator("[data-aut-detail]").first.click()
        expect(owner.get_by_text("独立解答", exact=False).first).to_be_visible()
        owner.locator("[data-aut-detail]").first.click()
        open_confirmation.click()
        expect(dialog.get_by_role("checkbox", name="この資格と試験版を初公開する（必須）")).to_have_count(1)
        dialog.get_by_label("現在のパスワード").fill(password)
        dialog.get_by_role("button", name="公開する", exact=True).click()
        expect(dialog).to_be_visible()
        dialog.get_by_role("button", name="キャンセル", exact=True).click()
        expect(owner.locator("#admin-reauth-current")).to_have_value("")

        missing = post(owner, endpoint, single | {"parents": {}})
        assert missing.status == 409 and "下書きの資格・試験版を初公開するか確認してください。" in missing.text()
        assert "管理者認証エラー" not in missing.text() and password not in missing.text()
        assert post(owner, endpoint, single | {"selected": []}).status == 422
        assert post(owner, endpoint, single | {"selected": ["999999:" + "0" * 64]}).status == 409
        assert post(owner, endpoint + f"?cert={wrong_cert}&exam={wrong_exam}", single).status == 409

        # An audit failure occurs after all updates. The business transaction must still roll back.
        query("CREATE TRIGGER aut006_audit_fault BEFORE INSERT ON admin_audit_logs FOR EACH ROW "
              "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='isolated audit failure'")
        try:
            assert post(owner, endpoint, single).status == 503
        finally:
            query("DROP TRIGGER aut006_audit_fault")
        assert query("SELECT COUNT(*) FROM quality_reviews WHERE review_type='AUT_PREREGISTRATION'") == "0"
        assert query("SELECT COUNT(*) FROM publication_events") == "0"

        # Reuse this exact form submission in separate workers with two different owner accounts.
        assert other.goto(origin + quality).ok
        barrier = Barrier(2)
        parsed_origin = urlsplit(origin)
        sessions = []
        for actor in (owner, other):
            cookies = "; ".join(f"{c['name']}={c['value']}" for c in actor.context.cookies())
            sessions.append((cookies, csrf(actor)))

        def submit(session):
            cookie, token = session
            connection = http.client.HTTPSConnection(parsed_origin.hostname, parsed_origin.port,
                                                      context=ssl._create_unverified_context())
            try:
                headers = fixture_header | {"Cookie": cookie, "X-CSRF-Token": token, "Content-Type": "application/json"}
                barrier.wait(timeout=10)
                connection.request("POST", endpoint + "?" + scope + "&aut_page=1", json.dumps(single), headers)
                response = connection.getresponse()
                return response.status, response.getheader("Location")
            finally:
                connection.close()

        with ThreadPoolExecutor(max_workers=2) as pool:
            replies = list(pool.map(submit, sessions))
        assert sorted(status for status, _ in replies) == [303, 409], replies
        location = next(location for status, location in replies if status == 303)
        parsed = urlsplit(location)
        params = parse_qs(parsed.query)
        assert parsed.path == quality and parsed.fragment == "aut-publication"
        assert params["cert"] == [cert] and params["exam"] == [exam]
        assert params["aut_result"] == [result] and params["aut_page"] == ["1"] and params["aut_group"]
        assert owner.goto(origin + location).ok
        expect(owner.locator("#aut-publication").get_by_role("status").filter(has_text="1件を公開しました")).to_be_visible()
        owner.locator("#aut-publication").screenshot(path=shot_dir / "published-desktop.png")

        assert query("SELECT COUNT(*) FROM quality_reviews WHERE review_type='AUT_PREREGISTRATION'") == "1"
        assert query(f"SELECT status FROM question_versions WHERE id={ids[1]}") == "DRAFT"
        assert query(f"SELECT status FROM exam_questions WHERE question_version_id={ids[1]}") == "DRAFT"
        assert query(f"SELECT COUNT(*) FROM exam_questions WHERE question_version_id={ids[0]} AND status='ACTIVE'") == "1"
        assert post(owner, endpoint, single).status == 409

        public = "http://127.0.0.1:" + os.environ.get("DEV008_HTTP_PORT", "8769")
        learner = browser.new_context().new_page()
        code = query(f"SELECT q.code FROM questions q JOIN question_versions v ON v.question_id=q.id WHERE v.id={ids[0]}")
        assert learner.goto(public + "/questions/" + code).ok
        learner.get_by_role("button", name="この問題を解く").click()
        actor = learner.locator("input[name=actor]").first.input_value()
        path = "/learning-sessions/" + learner.url.rsplit("/", 1)[-1]
        saved = api_request(learner.context, public, path + "/items/1", actor=actor).json()["data"]["item"]
        assert (saved["question_code"], saved["question_version"]) == (code, 1)
        correct = query(f"SELECT body FROM question_choices WHERE question_version_id={ids[0]} AND is_correct=1")
        choice = next(c["id"] for c in saved["choices"] if c["body"] == correct)
        graded = api_request(learner.context, public, path + "/answers", "POST", {
            "answer_id": str(uuid4()), "position": 1, "revision": saved["revision"],
            "selected_choice_ids": [choice], "confidence": "HIGH",
        }, actor)
        assert graded.ok, graded.text()
        explanation = graded.json()["data"]["explanation"]
        source = explanation["sources"][0]
        assert explanation["is_correct"] and source["url"] is None and source["reference_location"]
        assert learner.reload().ok
        expect(learner.get_by_text(source["title"], exact=True)).to_be_visible()
        expect(learner.get_by_role("link", name=source["title"], exact=True)).to_have_count(0)

        def start_version(exam="FIXTURE-EXAM"):
            opened = api_request(learner.context, public, "/learning-sessions", "POST", {
                "certification_code": "FIXTURE-CERT", "exam_version_code": exam, "mode": "SINGLE_QUESTION",
                "question_code": code, "question_count": 1, "operation_id": str(uuid4()),
            }, actor)
            assert opened.ok, opened.text()
            return "/learning-sessions/" + opened.json()["data"]["session_id"]

        def read_item(session):
            return api_request(learner.context, public, session + "/items/1", actor=actor).json()["data"]

        pinned = start_version()
        before = read_item(pinned)
        assert before["item"]["question_version"] == 1

        def maintenance_fields(result_id):
            assert owner.goto(origin + quality + "?aut_result=" + result_id).ok
            form = owner.locator('form[action^="/admin/quality/aut/republish?"]')
            fields = form.evaluate("el => Object.fromEntries(new FormData(el))")
            review = fields["selected[]"]
            return {"selected": [review], "current": password, "revision": {review: fields[f"revision[{review}]"]}}

        version_state_sql = ("SELECT approved_quality_review_id,COALESCE(predecessor_version_id,0),inherits_history,"
                             f"HEX(content_hash) FROM question_versions WHERE id={ids[0]}")
        version_before = query(version_state_sql)
        approved_a = version_before.split("\t")[0]
        # Seed an intervening version-wide review to ensure the newest scope review cannot mask it.
        query("INSERT INTO quality_reviews "
              "(question_version_id,review_type,model_name,rule_version,content_hash,reviewed_at,result,created) "
              "SELECT question_version_id,'INDEPENDENT_AI','AUT006-R01 version review','ISOLATED-TEST',"
              f"content_hash,UTC_TIMESTAMP(6),'PASS',UTC_TIMESTAMP(6) FROM quality_reviews WHERE id={approved_a}")
        blocking = query("SELECT id FROM quality_reviews WHERE model_name='AUT006-R01 version review'")
        answer_code = query(f"SELECT code FROM question_choices WHERE question_version_id={ids[0]} AND is_correct=1")
        digest = query(f"SELECT LOWER(HEX(content_hash)) FROM question_versions WHERE id={ids[0]}")
        scope_review = add_aut_scope(
            origin, owner, csrf,
            lambda actor, route, data: post(actor, route, {"current": password} | data), code, digest, answer_code,
        )
        scope_group = query("SELECT approval_group_uuid FROM publication_events WHERE action='approve-scope' "
                            f"AND JSON_EXTRACT(reason,'$.review')={scope_review}")
        response = post(owner, quality + "/actions/publish", {
            "group": scope_group, "current": password, "reason": "架空問題を試験版Bへ追加",
        })
        assert response.status == 303, response.text()
        inclusion_b = query("SELECT i.id FROM exam_questions i JOIN exam_versions e ON e.id=i.exam_version_id "
                            f"WHERE i.question_version_id={ids[0]} AND e.code='FIXTURE-EXAM-B'")
        scope_sql = f"SELECT status,modified,suitability_verified_at FROM exam_questions WHERE id={inclusion_b}"
        scope_before = query(scope_sql)
        assert scope_before.startswith("ACTIVE\t")
        scope_events_sql = ("SELECT action,target_id,reason FROM publication_events "
                            f"WHERE approval_group_uuid='{scope_group}' ORDER BY id")
        scope_events_before = query(scope_events_sql)
        path_b = start_version("FIXTURE-EXAM-B")
        item_b = read_item(path_b)["item"]
        choice_b = next(c["id"] for c in item_b["choices"] if c["body"] == correct)
        graded_b = api_request(learner.context, public, path_b + "/answers", "POST", {
            "answer_id": str(uuid4()), "position": 1, "revision": item_b["revision"],
            "selected_choice_ids": [choice_b], "confidence": "HIGH",
        }, actor)
        assert graded_b.ok, graded_b.text()
        before_b = read_item(path_b)
        assert before_b["explanation"]["is_correct"]

        stop(owner, ids[0], "maintenance", "stop-inclusion")
        restore_a = maintenance_fields(result) | {"reason": "試験版Aの通常停止解除"}

        def expect_republish_denial(message):
            denied = post(owner, quality + "/aut/republish", restore_a)
            assert denied.status in (409, 422) and message in denied.text(), (denied.status, denied.text()[-1200:])

        expect_republish_denial("後続のレビュー")
        query(f"DELETE FROM quality_reviews WHERE id={blocking}")

        # Exercise conservative handling of a same-inclusion pointer and an adverse assessment.
        inclusion_a = query(f"SELECT exam_question_id FROM aut_preregistration_reviews WHERE question_version_id={ids[0]}")
        batch_id = query(f"SELECT import_batch_id FROM quality_reviews WHERE id={scope_review}")
        path_inclusion = f'$.reviews."{scope_review}".inclusion_id'
        set_inclusion = f"UPDATE import_batches SET validation_result=JSON_SET(validation_result,'{path_inclusion}',"
        query(f"{set_inclusion}{inclusion_a}) WHERE id={batch_id}")
        try:
            expect_republish_denial("後続のレビュー")
        finally:
            query(f"{set_inclusion}{inclusion_b}) WHERE id={batch_id}")
        query(f"UPDATE quality_reviews SET result='FAIL' WHERE id={scope_review}")
        try:
            expect_republish_denial("後続のレビュー")
        finally:
            query(f"UPDATE quality_reviews SET result='PASS' WHERE id={scope_review}")

        # Model an unresolved warning about the shared question in the added exam's review.
        query("INSERT INTO quality_review_items (quality_review_id,check_code,result,findings,evidence,created,modified) "
              f"VALUES ({scope_review},'ANSWER_ACCURACY','WARN','共通問題版の正解を再確認',"
              "JSON_ARRAY('隔離試験の未解消警告'),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))")
        query(f"UPDATE quality_reviews SET result='WARN' WHERE id={scope_review}")
        try:
            warned = post(owner, quality + "/aut/republish", restore_a)
            assert warned.status == 409 and "後続のレビュー" in warned.text(), (warned.status, warned.text()[-1200:])
            assert query(f"SELECT status FROM exam_questions WHERE id={inclusion_a}") == "SUSPENDED"
        finally:
            query(f"DELETE FROM quality_review_items WHERE quality_review_id={scope_review} AND check_code='ANSWER_ACCURACY'")
            query(f"UPDATE quality_reviews SET result='PASS' WHERE id={scope_review}")

        query("UPDATE sources SET title=CONCAT(title,'!') WHERE code='FIXTURE-SOURCE'")
        try:
            expect_republish_denial("根拠資料")
        finally:
            query("UPDATE sources SET title=LEFT(title,CHAR_LENGTH(title)-1) WHERE code='FIXTURE-SOURCE'")

        restored = post(owner, quality + "/aut/republish", restore_a)
        assert restored.status == 303, (restored.status, restored.text()[-1200:])
        assert query(f"SELECT status FROM exam_questions WHERE id={inclusion_a}") == "ACTIVE"
        assert query(version_state_sql) == version_before
        assert query(scope_sql) == scope_before
        assert query(scope_events_sql) == scope_events_before
        assert read_item(path_b) == before_b
        assert read_item(pinned) == before
        assert read_item(path)["explanation"] == explanation
        print("AUT006-R01 PASS: S050/S051 additional scope, original review, republish and both learning histories")

        seeded = subprocess.run(
            ["vendor/bin/phpunit", "tests/Support/Dev008/AutRegistrationMysqlTest.php",
             "--filter", "testOwnerPublicationUsesOriginalsAndRollsBackTheWholeSet"],
            env=os.environ | {"AUT006_BROWSER_FIXTURE": "successor"}, text=True, capture_output=True,
        )
        assert seeded.returncode == 0, seeded.stdout + seeded.stderr
        assert owner.goto(origin + quality).ok
        form, choices, successor = selection(owner)
        assert len(choices) == 1 and successor != result
        version = choices[0].split(":")[0]
        owner.locator("[data-aut-detail]").first.click()
        expect(owner.get_by_text("置換前の有効収録 第1版", exact=False)).to_be_visible()
        revised = {"result": successor, "selected": choices, "current": password, "inherit": {version: "0"}}
        assert post(owner, endpoint, revised).status == 409
        revised["replace"] = {version: "1"}
        assert post(owner, endpoint, revised | {"inherit": {version: "1"}}).status == 409
        owner.locator('[data-aut-row]').check()
        open_confirmation.click()
        expect(dialog.get_by_text("資格・試験版の初公開なし")).to_be_visible()
        expect(dialog.get_by_text("採点影響修正", exact=False)).to_be_visible()
        dialog.get_by_role("checkbox", name="表示の有効収録を置換する（必須）").check()
        dialog.screenshot(path=shot_dir / "replacement-desktop.png")
        dialog.get_by_label("現在のパスワード").fill(password)
        dialog.get_by_role("button", name="公開する", exact=True).click()
        expect(owner.locator("#aut-publication").get_by_role("status").filter(has_text="1件を公開しました")).to_be_visible()
        assert read_item(start_version())["item"]["question_version"] == 2
        assert read_item(pinned) == before
        assert read_item(path)["explanation"] == explanation
        assert query(f"SELECT inherits_history,predecessor_version_id FROM question_versions WHERE id={version}") == "0\t" + ids[0]
        assert query(f"SELECT status FROM exam_questions WHERE id={inclusion_a}") == "SUPERSEDED"
        assert query(scope_sql) == scope_before
        assert read_item(path_b) == before_b

        stop(owner, version, "maintenance", "stop-inclusion")
        fields = maintenance_fields(successor)
        assert post(owner, quality + "/aut/republish", fields).status == 422
        assert post(owner, quality + "/aut/republish", fields | {"reason": "確認完了"}).status == 303

        previous_package = origin + quality + "?aut_result=" + result
        assert owner.goto(previous_package).ok
        _, remaining, _ = selection(owner)
        held = single | {"selected": remaining, "parents": {}}
        stop(owner, version, "serious")
        assert post(owner, endpoint, held).status == 409
        assert owner.goto(previous_package).ok
        expect(owner.locator("#aut-publication").get_by_text("重大な公開停止の後は再レビューが必要です。").first).to_be_visible()
        assert query(f"SELECT status FROM question_versions WHERE id={ids[1]}") == "DRAFT"
        assert query(f"SELECT status FROM question_versions WHERE id={version}") == "SUSPENDED"
        serious = post(owner, quality + "/aut/republish", maintenance_fields(successor) | {"reason": "重大停止後の隔離試験"})
        assert serious.status == 409 and "採点無効" in serious.text(), (serious.status, serious.text()[-1200:])

        seeded = subprocess.run(
            ["vendor/bin/phpunit", "tests/Support/Dev008/AutRegistrationMysqlTest.php",
             "--filter", "testPublishingAFullPageLeavesTheNextPageInDraft"],
            env=os.environ | {"AUT006_BROWSER_FIXTURE": "batch47"}, text=True, capture_output=True,
        )
        assert seeded.returncode == 0, seeded.stdout + seeded.stderr
        batch_id = query("SELECT id FROM aut_registration_results WHERE request_id='BATCH-47-REQUEST'")
        batch_url = origin + quality + "?aut_result=" + batch_id
        assert owner.goto(batch_url).ok
        batch = owner.locator("#aut-publication")
        assert post(owner, endpoint, single | {"result": batch_id}).status == 409
        expect(batch.locator(".aut-summary")).to_contain_text("制作50件")
        expect(batch.locator(".aut-summary")).to_contain_text("保留・不合格3件")
        expect(batch.get_by_text("品質検証済み", exact=True)).to_be_visible()
        expect(owner.locator('[data-aut-row]')).to_have_count(20)
        page_toggle = owner.locator('[data-aut-select-all] input')
        all_toggle = owner.locator('[data-aut-all]')
        selected_count = owner.locator('[data-aut-count]')
        page_toggle.check()
        expect(selected_count).to_have_text("20件選択中")
        owner.get_by_role("link", name="次の問題ページ").click()
        expect(selected_count).to_have_text("20件選択中")
        expect(owner.locator('[data-aut-row]:checked')).to_have_count(0)
        all_toggle.check()
        expect(selected_count).to_have_text("47件選択中")
        owner.get_by_role("link", name="次の問題ページ").click()
        expect(owner.locator('[data-aut-row]:checked')).to_have_count(7)
        owner.locator('[data-aut-row]').last.uncheck()
        expect(selected_count).to_have_text("46件選択中")
        all_toggle.check()
        all_toggle.uncheck()
        expect(selected_count).to_have_text("0件選択中")
        all_toggle.check()

        receipt_picker = owner.locator("#aut-receipt-form")
        receipt_picker.get_by_label("制作依頼").select_option(result)
        receipt_picker.get_by_role("button", name="登録結果を表示").click()
        receipt_picker.get_by_label("制作依頼").select_option(batch_id)
        receipt_picker.get_by_role("button", name="登録結果を表示").click()
        expect(selected_count).to_have_text("0件選択中")
        all_toggle.check()
        owner.evaluate("window.scrollTo(0, 0)")
        owner.screenshot(path=shot_dir / "imp-ad-008-pc.png", animations="disabled")
        phone = page(mobile)
        login(phone, "auto-owner", password)
        assert phone.goto(batch_url).ok
        phone.locator('[data-aut-all]').check()
        phone.evaluate("document.getElementById('aut-publication').scrollIntoView()")
        phone.screenshot(path=shot_dir / "imp-ad-008-mobile.png", animations="disabled")
        for width in (390, 320):
            phone.set_viewport_size({"width": width, "height": 844})
            assert phone.evaluate("document.documentElement.scrollWidth <= innerWidth"), phone.evaluate(
                """() => [...document.querySelectorAll('main *')].filter(el => el.getBoundingClientRect().right > innerWidth)
                      .slice(0, 8).map(el => [el.tagName, el.className, el.getBoundingClientRect().right])""")
        phone.set_viewport_size(mobile)
        phone.get_by_role("button", name="承認・公開", exact=True).click()
        expect(phone.get_by_role("dialog").get_by_role("checkbox")).to_have_count(1)
        phone.screenshot(path=shot_dir / "imp-ad-008-mobile-confirm.png", animations="disabled")

        # Registration originals bind one package to one edition. Check the dialog's second-target
        # presentation with a synthetic display-only entry and keep the real POST on the 47 originals.
        def second_target(route):
            response = route.fetch()
            source = response.text()
            marker = '<template data-aut-candidates>'
            prefix, metadata = source.split(marker, 1)
            data, suffix = metadata.split("</template>", 1)
            from html import escape, unescape
            configuration = json.loads(unescape(data))
            target = next(iter(configuration["candidates"].values()))
            target.update(target="second", certification="別の資格", exam="別の試験版")
            route.fulfill(response=response, body=prefix + marker + escape(
                json.dumps(configuration, ensure_ascii=False)) + "</template>" + suffix)

        other.route(batch_url, second_target)
        assert other.goto(batch_url).ok
        other.locator('[data-aut-all]').check()
        other.get_by_role("button", name="承認・公開", exact=True).click()
        expect(other.get_by_role("dialog").get_by_role("checkbox")).to_have_count(2)
        expect(other.get_by_role("dialog").get_by_text("別の資格 / 別の試験版", exact=False)).to_be_visible()
        other.get_by_role("dialog").get_by_role("button", name="キャンセル", exact=True).click()

        open_confirmation.click()
        expect(dialog).to_contain_text("公開対象 47件")
        confirm = dialog.get_by_role("checkbox", name="この資格と試験版を初公開する（必須）")
        expect(confirm).to_have_count(1)
        confirm.check()
        blank = dialog.get_by_label("現在のパスワード")
        blank.fill(password)
        # Send the actual browser form once without a confirmation to exercise SSR error recovery.
        with owner.expect_navigation() as rejected:
            owner.evaluate("""() => {
                const form = document.querySelector('#aut-approve-form');
                const claims = JSON.parse(document.querySelector('[data-aut-candidates]').content.textContent).candidates;
                for (const value of Object.keys(claims)) {
                    const input = document.createElement('input');
                    Object.assign(input, {type: 'hidden', name: 'selected[]', value});
                    form.append(input);
                }
                HTMLFormElement.prototype.submit.call(form);
            }""")
        assert rejected.value.status == 409
        expect(batch.get_by_role("alert").filter(has_text="初公開するか確認")).to_be_visible()
        expect(selected_count).to_have_text("47件選択中")
        open_confirmation.click()
        expect(blank).to_have_value("")
        expect(confirm).not_to_be_checked()
        confirm.check()
        blank.fill(password)
        dialog.get_by_role("button", name="公開する", exact=True).click()
        result_status = batch.get_by_role("status").filter(has_text="47件を公開しました")
        expect(result_status).to_contain_text("47件を公開しました")
        expect(result_status).to_contain_text("資格・試験版を初公開")
        expect(owner.locator('[data-aut-row]')).to_have_count(0)
        expect(result_status.get_by_text("採用レビュー #", exact=False).first).not_to_be_visible()
        result_status.get_by_text("承認セットの詳細", exact=True).click()
        expect(result_status.get_by_text("採用レビュー #", exact=False).first).to_be_visible()
        result_status.get_by_text("承認セットの詳細", exact=True).click()
        owner.evaluate("window.scrollTo(0, 0)")
        owner.screenshot(path=shot_dir / "imp-ad-008-pc-published.png", animations="disabled")
        owner.get_by_role("link", name="履歴・証跡", exact=True).click()
        expect(owner.get_by_role("heading", name="公開操作の監査履歴")).to_be_visible()
        assert query("SELECT COUNT(*) FROM aut_preregistration_reviews a JOIN question_versions v "
                     f"ON v.id=a.question_version_id WHERE a.result_id={batch_id} AND v.status='PUBLISHED'") == "47"
        seeded = subprocess.run(
            ["vendor/bin/phpunit", "tests/Support/Dev008/AutRegistrationMysqlTest.php",
             "--filter", "testPublishingAFullPageLeavesTheNextPageInDraft"],
            env=os.environ | {"AUT006_BROWSER_FIXTURE": "batch-additional"}, text=True, capture_output=True,
        )
        assert seeded.returncode == 0, seeded.stdout + seeded.stderr
        assert owner.goto(origin + quality).ok
        owner.locator('[data-aut-row]').check()
        open_confirmation.click()
        expect(dialog.get_by_text("資格・試験版の初公開なし")).to_be_visible()
        expect(dialog.get_by_role("checkbox")).to_have_count(0)
        dialog.get_by_label("現在のパスワード").fill(password)
        dialog.get_by_role("button", name="公開する", exact=True).click()
        expect(batch.get_by_role("status").filter(has_text="1件を公開しました")).to_contain_text("初公開なし")

        print("IMP-AD-008 PASS: 47 questions, cross-page selection, result switch, grouped confirmation, "
              "input recovery, compact result, audit and mobile")

        browser.close()
        print("AUT-006 PASS: S051, selection, CSRF, OWNER, rollback, concurrent approval, replacement, pinned learning data and stop")
