"""Verify REV-02 against the original OpenAPI, with MySQL 8.4 and CakePHP guest Session."""
import copy
from hashlib import sha256
import json
from pathlib import Path
import sys
from urllib.parse import unquote

from jsonschema import Draft202012Validator, FormatChecker
from playwright.sync_api import expect, sync_playwright
import yaml

from browser import api_request, capture_external_links, check_external_popup, fictional_metadata, signed_update, sql, uuid4


ROOT = Path(__file__).resolve().parents[3]
API03 = "/api/v1/learning-sessions/{id}/items/{position}"
API04 = "/api/v1/learning-sessions/{id}/answers"
EXAMPLE = "(SELECT id FROM questions WHERE code='practice-example-1')"
V1 = f"(SELECT id FROM question_versions WHERE question_id={EXAMPLE} AND version_no=1)"
REVIEW = f"(SELECT approved_quality_review_id FROM question_versions WHERE id={V1})"
VERIFIED = "2026-11-30T15:00:00.123456Z"
SETUP = "/practice/setup?certification_code=sample-ai&exam_version_code=2026"
FORMATS = FormatChecker()


def validator(spec, endpoint, method, status):
    schema = spec["paths"][endpoint][method]["responses"][str(status)]["content"]["application/json"]["schema"]
    return Draft202012Validator(schema | {"components": spec["components"]}, format_checker=FORMATS)


def setup_media(container):
    prompt = sha256((ROOT / "webroot/img/questions/dev007-diagram.png").read_bytes()).hexdigest()
    explanation = sha256((ROOT / "webroot/img/questions/dev007-pair.png").read_bytes()).hexdigest()
    sql(container, f"""
        SET @v1={V1};
        UPDATE question_versions SET
            body=CONCAT(body, '\\n\\n![問題図](media:problem-diagram) [問題文の資料](https://example.invalid/prompt)'),
            explanation=CONCAT(explanation, '\\n\\nREV02_EXPLANATION_V1\\n\\n',
                '[解説本文の資料](https://example.invalid/explanation) ',
                '![解説図](media:explanation-diagram) ![動画](media:explanation-video) ',
                '![権利停止](media:stopped-diagram) ![別版](media:foreign-diagram) ',
                '![無許可](media:unapproved-video) ![不正](javascript:alert(1)) <iframe src="https://example.invalid">')
            WHERE id=@v1;
        UPDATE question_choices SET body=CONCAT(body, '\\n\\n![選択肢図](media:choice-diagram) ',
            '[選択肢の資料](https://example.invalid/choice)')
            WHERE question_version_id=@v1 AND code='c1';
        INSERT INTO media_assets (code, media_type, storage_path, content_hash, alt_text,
            mime_type, external_provider, external_media_id, rights_notes, status, created, modified)
        VALUES
            ('problem-diagram','IMAGE','images/prompt.png',UNHEX('{prompt}'),'問題図',
                'image/png',NULL,NULL,'架空テスト','PUBLISHED',UTC_TIMESTAMP(),UTC_TIMESTAMP()),
            ('choice-diagram','IMAGE','images/prompt.png',UNHEX('{prompt}'),'選択肢図',
                'image/png',NULL,NULL,'架空テスト','PUBLISHED',UTC_TIMESTAMP(),UTC_TIMESTAMP()),
            ('explanation-diagram','IMAGE','images/explanation.png',UNHEX('{explanation}'),'解説図',
                'image/png',NULL,NULL,'架空テスト','PUBLISHED',UTC_TIMESTAMP(),UTC_TIMESTAMP()),
            ('explanation-video','VIDEO',NULL,NULL,NULL,NULL,
                'YOUTUBE','aqz-KE-bpKQ','架空テスト','PUBLISHED',UTC_TIMESTAMP(),UTC_TIMESTAMP()),
            ('stopped-diagram','IMAGE','images/explanation.png',UNHEX('{explanation}'),'権利停止',
                'image/png',NULL,NULL,'架空テスト','SUSPENDED',UTC_TIMESTAMP(),UTC_TIMESTAMP()),
            ('unapproved-video','VIDEO',NULL,NULL,NULL,NULL,
                'OTHER','aqz-KE-bpKQ','架空テスト','PUBLISHED',UTC_TIMESTAMP(),UTC_TIMESTAMP()),
            ('foreign-diagram','IMAGE','images/explanation.png',UNHEX('{explanation}'),'新版の解説図',
                'image/png',NULL,NULL,'架空テスト','PUBLISHED',UTC_TIMESTAMP(),UTC_TIMESTAMP());
        INSERT INTO question_version_media
            SELECT @v1, id FROM media_assets WHERE code <> 'foreign-diagram';
        UPDATE question_versions SET content_hash=UNHEX(SHA2('REV02_V1_MEDIA_FIXTURE',256)) WHERE id=@v1;
        UPDATE quality_reviews r JOIN question_versions v ON v.id=r.question_version_id
            SET r.content_hash=v.content_hash WHERE v.id=@v1;
    """)


def publish_new_fixture(container):
    sql(container, f"""
        START TRANSACTION;
        SET @old={V1};
        SET @question={EXAMPLE};
        SET @exam=(SELECT exam_version_id FROM exam_questions WHERE question_version_id=@old);
        UPDATE exam_questions SET status='SUPERSEDED' WHERE question_version_id=@old;
        INSERT INTO question_versions
          (question_id, version_no, knowledge_item_id, question_type, body, explanation, difficulty,
           required_selection_count, shuffle_enabled, status, content_hash, created, modified)
        SELECT @question, 2, knowledge_item_id, question_type, 'REV02_BODY_V2',
           'REV02_EXPLANATION_V2 ![新版の解説図](media:foreign-diagram)', difficulty, required_selection_count,
           shuffle_enabled, 'PUBLISHED', UNHEX(SHA2('REV02_V2_FIXTURE',256)), UTC_TIMESTAMP(), UTC_TIMESTAMP()
        FROM question_versions WHERE id=@old;
        SET @new=LAST_INSERT_ID();
        INSERT INTO question_choices
            (question_version_id, code, body, is_correct, explanation, sort_order, created, modified)
        SELECT @new, code, CONCAT('新版 ',code), NOT is_correct, '新版選択肢解説', sort_order,
            UTC_TIMESTAMP(), UTC_TIMESTAMP() FROM question_choices WHERE question_version_id=@old;
        INSERT INTO exam_questions (exam_version_id, question_id, question_version_id, status, sort_order, created, modified)
        VALUES (@exam,@question,@new,'ACTIVE',11,UTC_TIMESTAMP(),UTC_TIMESTAMP());
        INSERT INTO question_version_media SELECT @new, id FROM media_assets WHERE code='foreign-diagram';
        {fictional_metadata('v.id = @new')}
        INSERT INTO sources (code,title,source_type,publisher,url,status,created,modified)
        VALUES ('rev02-fixture-source-v2','新版の架空根拠','DOCUMENT','検証用','https://example.invalid/version2',
            'ACTIVE',UTC_TIMESTAMP(),UTC_TIMESTAMP());
        UPDATE question_version_sources SET source_id=LAST_INSERT_ID() WHERE question_version_id=@new;
        COMMIT;
    """)


def run(origin, spec_path, container, executable, screenshots):
    spec = yaml.safe_load(Path(spec_path).read_text())
    assert spec["info"]["version"].startswith("0.4")
    assert {"date-time", "uri", "uuid"} <= FORMATS.checkers.keys(), "Install jsonschema[format]."
    assert not FORMATS.conforms("2026-02-30T12:00:00Z", "date-time")
    screenshots = Path(screenshots)
    screenshots.mkdir(parents=True, exist_ok=True)
    setup_media(container)

    def checked(response, is_post, status=200):
        assert response.status == status, (response.status, response.text())
        payload = response.json()
        validator(spec, API04 if is_post else API03, "post" if is_post else "get", status).validate(payload)
        return payload["data"] if status == 200 else payload["error"]

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=executable, args=["--no-sandbox"])
        ctx = browser.new_context(viewport={"width": 900, "height": 900})
        page = ctx.new_page()

        def begin(code="practice-example-1", owner=ctx, ui=page):
            ui.goto(origin + "/questions/" + code)
            ui.get_by_role("button", name="この問題を解く").click()
            practice = ui.url
            actor = ui.locator('#question-answer input[name="actor"]').input_value()
            return practice, "/learning-sessions/" + practice.rsplit("/", 1)[-1], actor

        def get(path, actor, status=200, owner=ctx):
            return checked(api_request(owner, origin, path + "/items/1", actor=actor), False, status)

        def answer(path, actor, payload, status=200):
            return checked(api_request(ctx, origin, path + "/answers", "POST", payload, actor), True, status)

        def request_data(data, index=0):
            item = data["item"]
            return {"answer_id": uuid4(), "position": 1, "revision": item["revision"], "confidence": "HIGH",
                    "selected_choice_ids": [item["choices"][index]["id"]]}

        practice, path, actor = begin()
        before = get(path, actor)
        assert before["explanation"] is None
        assert answer(path, actor, request_data(before) | {"selected_choice_ids": ["999999"]}, 400)["code"] \
            == "INVALID_REQUEST"
        for phrase in ("REV02_EXPLANATION_V1", "is_correct", "explanation-diagram", "explanation-video"):
            assert phrase not in page.content() and phrase not in json.dumps(before)
        assert page.request.get(practice + "/explanation/1").status == 404
        for code in ("stopped-diagram", "explanation-diagram", "explanation-video", "foreign-diagram"):
            assert page.request.get(practice + "/media/1/" + code).status == 404
        expect(page.get_by_role("img", name="問題図")).to_be_visible()
        expect(page.get_by_role("img", name="選択肢図")).to_be_visible()
        choice = page.locator("#question-answer .ui-choices input").last
        confidence = page.locator('input[name=confidence][value=HIGH]')
        choice.check()
        confidence.check()
        for label, path_suffix in (("問題文の資料", "prompt"), ("選択肢の資料", "choice")):
            check_external_popup(page, page.get_by_role("link", name=label, exact=True),
                                 f"https://example.invalid/{path_suffix}")
            expect(choice).to_be_checked()
            expect(confidence).to_be_checked()
            assert get(path, actor) == before
        capture_external_links(page, screenshots, "question")
        print("CNT-112-ISSUE-011 PASS: Markdown prompt and choice links retain unsaved inputs and the saved session")

        other = browser.new_context()
        other_page = other.new_page()
        other_page.goto(origin + SETUP)
        other_actor = other_page.locator('input[name="actor"]').input_value()
        assert get(path, other_actor, 404, owner=other)["code"] == "NOT_FOUND"
        assert get(path, actor, 403, owner=other)["code"] == "ACCESS_DENIED"
        other_post = api_request(other, origin, path + "/answers", "POST", request_data(before), other_actor)
        assert checked(other_post, True, 404)["code"] == "NOT_FOUND"
        assert other_page.request.get(practice + "/media/1/problem-diagram").status == 404

        # Each corruption starts from a saved, otherwise valid unanswered slot.
        for invalidate, repair in (
            (f"UPDATE question_version_sources SET purpose='SCOPE' WHERE question_version_id={V1}",
             f"UPDATE question_version_sources SET purpose='ANSWER' WHERE question_version_id={V1}"),
            (f"UPDATE quality_reviews SET review_type='HUMAN' WHERE id={REVIEW}",
             f"UPDATE quality_reviews SET review_type='INDEPENDENT_AI' WHERE id={REVIEW}"),
            ("UPDATE question_versions SET approved_quality_review_id=NULL WHERE id=@v",
             f"UPDATE question_versions v JOIN quality_reviews r ON r.question_version_id=v.id "
             "SET v.approved_quality_review_id=r.id WHERE v.id=@v"),
            (f"UPDATE quality_reviews SET content_hash=UNHEX(SHA2('WRONG',256)) WHERE id={REVIEW}",
             f"UPDATE quality_reviews r JOIN question_versions v ON v.id=r.question_version_id "
             "SET r.content_hash=v.content_hash WHERE v.id=@v"),
        ):
            pending_url, pending_path, pending_actor = begin()
            saved_url, saved_path, saved_actor = begin()
            saved_data = request_data(get(saved_path, saved_actor))
            original = answer(saved_path, saved_actor, saved_data)
            pending = get(pending_path, pending_actor)
            sql(container, f"SET @v={V1}; {invalidate};")
            try:
                assert answer(pending_path, pending_actor, request_data(pending), 503)["code"] == "SERVICE_UNAVAILABLE"
                assert get(pending_path, pending_actor) == pending
                assert get(saved_path, saved_actor, 503)["code"] == "SERVICE_UNAVAILABLE"
                assert answer(saved_path, saved_actor, saved_data, 503)["code"] == "SERVICE_UNAVAILABLE"
                s010 = page.request.get(saved_url + "/explanation/1")
                assert s010.status == 503 and "現在、解説を表示できません" in s010.text()
                assert page.request.get(origin + "/questions/practice-example-1").status == 404
                page.goto(origin + "/certifications/sample-ai/2026")
                expect(page.get_by_text("収録問題 6問", exact=False).first).to_be_visible()
                # SSR preserves the failed selection and response ID for retry.
                page.goto(pending_url)
                page.locator("#question-answer .ui-choices input").first.check()
                with page.expect_response(lambda r: r.request.method == "POST") as rejected:
                    page.get_by_role("button", name="回答する").click()
                assert rejected.value.status == 503
                expect(page.locator("#question-answer .ui-choices input").first).to_be_checked()
                expect(page.get_by_text("問題の品質情報を確認できません。時間をおいて再試行してください。")).to_be_visible()
            finally:
                sql(container, f"SET @v={V1}; {repair};")
            assert get(saved_path, saved_actor)["explanation"] == original["explanation"]
            assert answer(saved_path, saved_actor, saved_data) == original
            assert answer(pending_path, pending_actor, request_data(pending))["session"]["answered_count"] == 1
        print("AC09 guest PASS: scope-only, missing independent review, no adopted ID, hash mismatch, 503 and repair")

        # Make the suitability date on the original deliberately different, then change the active inclusion.
        sql(container, f"UPDATE exam_questions SET suitability_verified_at='2025-06-01 00:00:00' WHERE question_version_id={V1}")
        publish_new_fixture(container)
        current = get(path, actor)
        assert current == before and current["item"]["question_version"] == 1
        payload = request_data(current)
        result = answer(path, actor, payload)
        explanation = result["explanation"]
        assert explanation["is_correct"] and explanation["verified_at"] == VERIFIED
        assert explanation["sources"][0]["reference_location"] == "検証フィクスチャ 第1節"
        assert explanation["sources"][0]["purpose"] == "ANSWER"
        assert explanation["sources"][0]["url"] is None
        assert len(explanation["choice_explanations"]) == 2
        confirmed = get(path, actor)
        assert confirmed["explanation"] == explanation
        assert confirmed["item"]["selected_choice_ids"] == payload["selected_choice_ids"]
        assert answer(path, actor, payload) == result
        assert answer(path, actor, request_data(current, 1) | {"answer_id": payload["answer_id"]}, 409)["code"]
        json_response = {"data": result}
        for endpoint, method, document in [(API03, "get", {"data": confirmed}), (API04, "post", json_response)]:
            contract = validator(spec, endpoint, method, 200)
            for value in (None, "2026-12-01", "2026-02-30T00:00:00Z"):
                broken = copy.deepcopy(document)
                broken["data"]["explanation"]["verified_at"] = value
                assert not contract.is_valid(broken)
            broken = copy.deepcopy(document)
            del broken["data"]["explanation"]["verified_at"]
            assert not contract.is_valid(broken)
            broken = copy.deepcopy(document)
            broken["data"]["explanation"]["media"] = []
            assert not contract.is_valid(broken)

        # Intercept the click-triggered external request to avoid a network dependency.
        external = []
        page.on("request", lambda request: external.append(request.url)
                if request.url.startswith("https://www.youtube-nocookie.com/") else None)
        ctx.route("https://www.youtube-nocookie.com/**", lambda route: route.abort())
        page.goto(practice + "/explanation/1")
        expect(page.get_by_text("問題検証日 2026年12月1日", exact=False)).to_be_visible()
        expect(page.get_by_text("2026年度版 / 問題版 1", exact=False)).to_be_visible()
        expect(page.get_by_text("検証フィクスチャ 第1節", exact=False)).to_be_visible()
        expect(page.get_by_text("正解の根拠", exact=False)).to_be_visible()
        expect(page.get_by_text("選択済み", exact=False).first).to_be_visible()
        expect(page.get_by_role("img", name="解説図", exact=True)).to_be_visible()
        assert not external and page.locator("iframe").count() == 0
        assert not page.locator('img[src^="javascript:"]').count()
        source = page.get_by_role("link", name="検証専用の架空根拠資料", exact=True)
        expect(source).to_have_count(0)
        expect(page.get_by_text("検証専用の架空根拠資料", exact=True)).to_be_visible()
        for public_url in ("https://example.invalid/dev004", "https://example.invalid/public-reference"):
            sql(container, f"""UPDATE sources SET public_url='{public_url}',link_conditions='架空の掲載条件',
                link_basis='試験用の確認根拠' WHERE id IN
                (SELECT source_id FROM question_version_sources WHERE question_version_id={V1})""")
            assert get(path, actor)["explanation"]["sources"][0]["url"] == public_url
            page.reload()
            check_external_popup(page, source, public_url, "noopener noreferrer")
        sql(container, f"""UPDATE sources SET public_url=NULL,link_conditions=NULL,link_basis=NULL WHERE id IN
            (SELECT source_id FROM question_version_sources WHERE question_version_id={V1})""")
        page.reload()
        assert get(path, actor)["explanation"] == explanation
        expect(source).to_have_count(0)
        check_external_popup(page, page.get_by_role("link", name="解説本文の資料", exact=True),
                             "https://example.invalid/explanation")
        capture_external_links(page, screenshots, "explanation")
        assert "REV02_EXPLANATION_V2" not in page.content() and "新版の架空根拠" not in page.content()
        for code in ("foreign-diagram", "stopped-diagram", "unapproved-video"):
            assert page.request.get(practice + "/media/1/" + code).status == 404
        with page.expect_request("https://www.youtube-nocookie.com/**") as external_request:
            page.get_by_role("button", name="解説動画を読み込む").click()
        assert external == [external_request.value.url] == ["https://www.youtube-nocookie.com/embed/aqz-KE-bpKQ"]
        page.reload()
        expect(page.get_by_role("img", name="解説図", exact=True)).to_be_visible()
        assert len(external) == 1 and not page.locator("iframe").count()
        page.evaluate("() => { document.activeElement.blur(); window.scrollTo(0, 0); }")
        page.screenshot(path=screenshots / "s010-verified.png", full_page=True)

        for name, example in [("API03", {"data": confirmed}), ("API04", json_response)]:
            print(name, "example", json.dumps(example, ensure_ascii=False))
            (screenshots / (name.lower() + ".json")).write_text(
                json.dumps(example, indent=2, ensure_ascii=False) + "\n",
            )

        # A later PASS review on V1 must not replace its adopted review.
        adopted = sql(container, f"SELECT {REVIEW}").strip()
        sql(container, f"""
            INSERT INTO quality_reviews
                (question_version_id,review_type,rule_version,content_hash,reviewed_at,result,created)
            SELECT id, 'INDEPENDENT_AI','REV02-LATER',content_hash,'2026-12-02 05:00:00', 'PASS', UTC_TIMESTAMP()
            FROM question_versions WHERE id={V1};
            INSERT INTO quality_review_items (quality_review_id,check_code,result,created,modified)
            VALUES (LAST_INSERT_ID(),'ANSWER','PASS',UTC_TIMESTAMP(),UTC_TIMESTAMP());
        """)
        assert sql(container, f"SELECT {REVIEW}").strip() == adopted
        assert get(path, actor)["explanation"] == explanation

        new_url, new_path, new_actor = begin()
        new = get(new_path, new_actor)
        assert new["item"]["question_version"] == 2
        incorrect = next(i for i, choice in enumerate(new["item"]["choices"]) if choice["body"] == "新版 c1")
        new_result = answer(new_path, new_actor, request_data(new, incorrect))["explanation"]
        assert not new_result["is_correct"] and new_result["question_version"] == 2
        assert new_result["verified_at"] != VERIFIED and new_result["sources"][0]["title"] == "新版の架空根拠"
        page.goto(new_url + "/explanation/1")
        expect(page.get_by_role("img", name="新版の解説図", exact=True)).to_be_visible()
        assert page.request.get(new_url + "/media/1/explanation-diagram").status == 404
        page.evaluate("() => { document.activeElement.blur(); window.scrollTo(0, 0); }")
        page.screenshot(path=screenshots / "s010-incorrect.png", full_page=True)

        # The same fixed problem version in a different exam keeps its verification date.
        sql(container, f"""
            INSERT INTO exam_questions
                (exam_version_id, question_id, question_version_id, status, sort_order, suitability_verified_at,
                 created, modified)
            SELECT exam.id, {EXAMPLE}, {V1}, 'ACTIVE', 99, '2024-01-01 00:00:00', UTC_TIMESTAMP(), UTC_TIMESTAMP()
            FROM exam_versions exam JOIN certifications c ON c.id=exam.certification_id
            WHERE c.code='sample-ai' AND exam.code='2025';
        """)
        started = api_request(ctx, origin, "/learning-sessions", "POST", {
            "operation_id": uuid4(), "certification_code": "sample-ai", "exam_version_code": "2025",
            "mode": "SINGLE_QUESTION", "question_count": 1, "question_code": "practice-example-1",
        }, actor)
        assert started.ok, started.text()
        other_exam_id = started.json()["data"]["session_id"]
        other_exam_path = "/learning-sessions/" + other_exam_id
        confirmed_other = answer(other_exam_path, actor, request_data(get(other_exam_path, actor)))
        assert confirmed_other["explanation"] == explanation
        page.goto(origin + "/practice/" + other_exam_id + "/explanation/1")
        expect(page.get_by_text("2025年度版 / 問題版 1 / 問題検証日 2026年12月1日")).to_be_visible()

        # Fail the response after saving by injecting a fault at Controller.shutdown.
        _, fault_path, fault_actor = begin("practice-example-3")
        fault_payload = request_data(get(fault_path, fault_actor))
        headers, failure = signed_update(ctx, origin, fault_path + "/answers", "POST", fault_payload, fault_actor)
        assert failure is None, failure.text()
        fault = ctx.request.post(origin + "/api/v1" + fault_path + "/answers", data=fault_payload,
                                 headers=headers | {"X-REV02-TEST-FAULT": "after-answer"})
        assert checked(fault, True, 500)["code"] == "INTERNAL_ERROR"
        recovered = get(fault_path, fault_actor)
        assert recovered["item"]["item_status"] == "ANSWERED"
        retry = answer(fault_path, fault_actor, fault_payload)
        assert retry["explanation"] == recovered["explanation"] and retry["session"]["answered_count"] == 1
        print("AC13 guest PASS: actual Session save and recovery after injected response failure")

        # Public stop takes precedence, including when API03 and the media route are called directly.
        sql(container, f"SET @v={V1}; UPDATE question_versions SET content_hidden=1, "
            "approved_quality_review_id=NULL WHERE id=@v;")
        storage = ROOT / "tmp/sessions/guest-practice"
        session_id = practice.rsplit("/", 1)[-1].encode()
        saved_file = next(file for file in storage.glob("sess_*") if session_id in file.read_bytes())
        original_bytes = saved_file.read_bytes()
        assert get(path, actor, 410)["code"] == "CONTENT_SUSPENDED"
        assert page.request.get(practice + "/media/1/explanation-diagram").status == 410
        assert saved_file.read_bytes() == original_bytes
        replay = answer(path, actor, payload)
        assert replay["excluded"] and replay["explanation"] is None
        assert sql(container, """SELECT (SELECT COUNT(*) FROM learning_sessions) +
            (SELECT COUNT(*) FROM learning_session_items) + (SELECT COUNT(*) FROM answers)
        """).strip() == "0"
        print("AC01–05, AC08, AC10–12, AC14 guest: saved grade, pinned revisions, contract, ownership,"
              " verification, disclosure, media and read-only API03")
        browser.close()


if __name__ == "__main__":
    run(*sys.argv[1:])
