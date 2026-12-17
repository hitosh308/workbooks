"""Verify the learning dashboard against saved answers and current publication in MySQL."""
from datetime import datetime
import json
from pathlib import Path
import subprocess
import sys
from urllib.parse import urlencode

from playwright.sync_api import expect, sync_playwright

from browser import api_request, check_reflow, fictional_metadata, mysql, sql, uuid4

CODES = {"certification_code": "sample-ai", "exam_version_code": "2026"}
QUERY = "?" + urlencode(CODES)
DASHBOARD = "/mypage/statistics/sample-ai/2026"
CATALOG = "/certifications/sample-ai"
QUESTIONS = [f"practice-example-{n}" for n in range(1, 6)]


def run(origin, container, executable, fixture, screenshots):
    screenshots.mkdir(parents=True, exist_ok=True)
    tokens = json.loads(fixture.read_text())

    def query(statement):
        return sql(container, statement).strip()

    def snapshot_during(statement, read):
        with subprocess.Popen(mysql(container), text=True, stdin=subprocess.PIPE, stdout=subprocess.PIPE) as writer:
            writer.stdin.write(f"START TRANSACTION;\n{statement}\nSELECT 'waiting';\n")
            writer.stdin.flush()
            assert writer.stdout.readline().strip() == "waiting"
            try:
                read()
            finally:
                writer.stdin.write("COMMIT;\n")
                writer.stdin.close()
            assert writer.wait(timeout=15) == 0

    exam, parent, child = map(int, query("""
        SELECT e.id, p.id, x.id FROM exam_versions e JOIN certifications c ON c.id=e.certification_id
        JOIN exam_domains p ON p.exam_version_id=e.id AND p.code='basics'
        JOIN exam_domains x ON x.exam_version_id=e.id AND x.code='intro'
        WHERE c.code='sample-ai' AND e.code='2026'
    """).split())
    owner_id = int(query("SELECT id FROM members WHERE google_sub='rev02-member-owner'"))
    other_id = int(query("SELECT id FROM members WHERE google_sub='rev02-member-other'"))
    long_domain = "分野Y <script>dashboardFixture</script> " + "長い分野名" * 15
    question_codes = ",".join(f"'{code}'" for code in QUESTIONS)
    query(f"""
        UPDATE questions SET status='SUSPENDED' WHERE certification_id=(
            SELECT certification_id FROM exam_versions WHERE id={exam}) AND code NOT IN ({question_codes});
        UPDATE exam_domains SET name='親分野 P' WHERE id={parent};
        UPDATE exam_domains SET name='分野 X' WHERE id={child};
        INSERT INTO exam_domains (exam_version_id, parent_id, code, name, status, sort_order, created, modified)
            VALUES ({exam}, {parent}, 'child-y', '{long_domain}', 'PUBLISHED', 5, UTC_TIMESTAMP(), UTC_TIMESTAMP());
        SET @y=LAST_INSERT_ID();
        DELETE m FROM exam_question_domains m JOIN exam_questions i ON i.id=m.exam_question_id
            WHERE i.exam_version_id={exam};
        INSERT INTO exam_question_domains (exam_question_id, exam_domain_id)
            SELECT i.id, {child} FROM exam_questions i JOIN questions q ON q.id=i.question_id
            WHERE i.exam_version_id={exam} AND q.code IN ('{QUESTIONS[0]}','{QUESTIONS[1]}');
        INSERT INTO exam_question_domains (exam_question_id, exam_domain_id)
            SELECT i.id, @y FROM exam_questions i JOIN questions q ON q.id=i.question_id
            WHERE i.exam_version_id={exam} AND q.code IN ('{QUESTIONS[1]}','{QUESTIONS[2]}');
        INSERT INTO exam_questions
            (exam_version_id,question_id,question_version_id,status,sort_order,created,modified)
            SELECT e.id,i.question_id,i.question_version_id,'ACTIVE',10,UTC_TIMESTAMP(),UTC_TIMESTAMP()
            FROM exam_questions i JOIN questions q ON q.id=i.question_id
            JOIN exam_versions e ON e.certification_id=q.certification_id AND e.code='2025'
            WHERE i.exam_version_id={exam} AND q.code='{QUESTIONS[0]}';
    """)
    assert query("SELECT @@session.time_zone") == "+00:00"
    choices = {}
    for code, choice_id, correct in (row.split() for row in query(f"""
        SELECT q.code, c.id, c.is_correct FROM question_choices c
        JOIN question_versions v ON v.id=c.question_version_id JOIN questions q ON q.id=v.question_id
        WHERE q.code IN ({question_codes}) ORDER BY q.code, c.sort_order
    """).splitlines()):
        choices.setdefault(code, []).append((choice_id, bool(int(correct))))

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=executable, args=["--no-sandbox"])

        def learner(token=None):
            context = browser.new_context(viewport={"width": 390, "height": 844})
            if token:
                context.add_cookies([{"name": "cw_member", "value": token, "url": origin, "httpOnly": True}])
            page = context.new_page()
            response = page.goto(origin + "/practice/setup" + QUERY)
            assert response.ok, (response.status, response.url)
            return page, page.locator('input[name=actor]').input_value()

        def api(who, path, method="GET", payload=None, status=200):
            page, actor = who
            response = api_request(page.context, origin, path, method, payload, actor)
            assert response.status == status, (path, response.status, response.text())
            return response.json().get("data")

        def start(who, mode, code=None, count=5, version="2026"):
            payload = CODES | {"exam_version_code": version, "mode": mode, "question_count": count,
                               "operation_id": uuid4()}
            if code:
                payload["question_code"] = code
            if count != 1 and mode != "PRACTICE":
                api(who, "/learning-sessions", "POST", payload, status=409)
                payload["accept_adjusted_count"] = True
            session = api(who, "/learning-sessions", "POST", payload)
            return f"/learning-sessions/{session['session_id']}", session

        def selection(code, correct):
            correct_ids = [key for key, right in choices[code] if right]
            if correct:
                return correct_ids
            return [key for key, right in choices[code] if not right][:1] + correct_ids[1:]

        def answer(who, code, correct, mode="SINGLE_QUESTION", version="2026"):
            if mode == "SINGLE_QUESTION":
                path, session = start(who, mode, code, 1, version)
            else:
                path, session = start(who, mode)
            item = api(who, path + "/items/1")["item"]
            assert item["question_code"] == code, item
            payload = {"answer_id": uuid4(), "revision": session["revision"], "position": 1,
                       "selected_choice_ids": selection(code, correct), "confidence": "HIGH"}
            response = api(who, path + "/answers", "POST", payload)
            assert response["explanation"]["is_correct"] == correct
            assert api(who, path + "/answers", "POST", payload) == response
            return session["session_id"], payload["answer_id"]

        def draft(who, code):
            path, session = start(who, "MOCK_TEST", count=10)
            position = next(pos for pos in range(1, 6) if
                            api(who, path + f"/items/{pos}")["item"]["question_code"] == code)
            updated = api(who, path + f"/drafts/{position}", "PUT", {
                "operation_id": uuid4(), "revision": session["revision"],
                "selected_choice_ids": selection(code, True), "confidence": "LOW",
            })
            return path, updated

        def stats(who, completed, total, answers, rates=None, path=DASHBOARD):
            page = who[0]
            response = page.goto(origin + path)
            assert response.ok, (response.status, response.text())
            assert response.headers["cache-control"] == "private, no-store"
            assert response.headers["x-robots-tag"] == "noindex"
            expect(page.get_by_role("heading", name="詳細学習状況")).to_be_visible()
            if path == DASHBOARD:
                expect(page.get_by_text("2026年度版", exact=False).first).to_be_visible()
            section = page.get_by_role("heading", name="学習指標").locator("..")
            expect(section.locator("dt:text-is('演習可能問題数') + dd")).to_have_text(f"{total} 問")
            expect(section.locator("dt:text-is('回答済み問題数') + dd")).to_have_text(f"{completed} 問")
            assert section.locator("dt:text-is('累計回答数') + dd").inner_text().splitlines()[0] == f"{answers} 件"
            if total:
                expect(section.get_by_role("progressbar", name="学習進捗率")).to_have_attribute(
                    "value", str(int(100 * completed / total + 0.5)))
            else:
                expect(section.get_by_role("progressbar")).to_have_count(0)
                expect(section.get_by_text("演習可能な問題がありません", exact=False)).to_be_visible()
            if rates:
                for label, expected in zip(("累計正答率", "初回正答率", "再回答正答率", "最新正答率"), rates):
                    expect(section.locator(f"dt:text-is('{label}') + dd")).to_have_text(expected)
            return page

        def review(who, incorrect, unanswered, bookmarked):
            page = who[0]
            for label, count in (("不正解復習", incorrect), ("未回答復習", unanswered), ("ブックマーク復習", bookmarked)):
                expect(page.get_by_text(f"{label} {count} 問", exact=True)).to_be_visible()
            assert api(who, "/review/summary" + QUERY) == {
                "incorrect": incorrect, "unanswered": unanswered, "bookmarked": bookmarked,
            }
            page.get_by_role("link", name="復習メニュー", exact=True).click()
            for label, count in (("不正解問題の復習", incorrect), ("未回答問題の演習", unanswered),
                                 ("ブックマーク復習", bookmarked)):
                count_line = page.get_by_role("heading", name=label).locator("xpath=following-sibling::p[2]")
                expect(count_line).to_have_text(f"出題可能 {count}問")

        def saved():
            return query("""
                SELECT id, status, revision, completed_at, modified FROM learning_sessions ORDER BY id;
                SELECT id, accepted_sequence, invalidated_at, selected_choices FROM answers ORDER BY id;
                SELECT * FROM learning_preferences ORDER BY member_id, exam_version_id;
                SELECT * FROM bookmarks ORDER BY member_id, question_id;
                SELECT * FROM test_results ORDER BY id;
                SELECT * FROM test_domain_results ORDER BY test_result_id, exam_domain_id;
                SELECT * FROM history_migrations ORDER BY id;
            """)

        storage = Path("tmp/sessions/guest-practice")
        guest, owner, other = [learner(token) for token in (None, tokens["owner"], tokens["other"])]
        check_reflow(guest[0])  # The setup form includes the long domain label from this fixture.
        [a, b, c, d, e] = QUESTIONS
        initial = set(storage.glob("sess_*"))
        assert guest[0].request.get(origin + DASHBOARD).status == 401
        for path in (CATALOG, CATALOG + "/2026"):
            assert guest[0].goto(origin + path).ok
            expect(guest[0].get_by_role("progressbar", name="学習進捗率")).to_have_attribute("value", "0")
            expect(guest[0].get_by_text("収録問題 5問", exact=True)).to_be_visible()
        assert guest[0].goto(origin + "/mypage").ok
        assert set(storage.glob("sess_*")) == initial
        stats(owner, 0, 5, 0, ["未測定"] * 4)
        stats(owner, 0, 0, 0, ["未測定"] * 4, "/mypage/statistics/sample-empty/2026")
        for path in ("/mypage/statistics/sample-draft/2026", "/mypage/statistics/sample-ai/stopped",
                     "/mypage/statistics/sample-empty/2025", "/mypage/statistics/sample-ai/not-found"):
            assert owner[0].request.get(origin + path).status == 404

        first_session, first_answer = answer(owner, a, False)
        stats(owner, 1, 5, 1, ["0% （0 / 1）", "0% （0 / 1）", "未測定", "0% （0 / 1）"])
        corrected_session, _ = answer(owner, a, True, "REVIEW_INCORRECT")
        api(owner, "/bookmarks/" + a, "PUT", {"operation_id": uuid4()})
        answer(owner, a, True, "REVIEW_BOOKMARK")
        answer(owner, b, True)
        _, latest_b = answer(owner, b, False)
        answer(owner, c, False)
        test_path, pending = draft(owner, e)

        fixed_rates = ["50% （3 / 6）", "33.3% （1 / 3）", "66.7% （2 / 3）", "33.3% （1 / 3）"]
        device = learner(tokens["device"])
        device_page = stats(device, 3, 5, 6, fixed_rates)
        review(device, 2, 2, 1)
        assert device_page.goto(origin + "/mypage/history?session=" + first_session).ok
        assert device_page.goto(origin + "/").ok
        recent = device_page.get_by_role("heading", name="最近利用した資格").locator("..")
        expect(recent.get_by_role("link")).to_have_attribute("href", CATALOG)
        device_page.get_by_role("link", name="続きから", exact=True).click()
        expect(device_page.locator("#mock-draft")).to_be_visible()
        assert pending["session_id"] in device_page.url
        assert device_page.goto(origin + "/").ok
        device_page.get_by_role("button", name="ログアウト").click()
        assert device_page.goto(origin + "/").ok
        expect(device_page.get_by_role("heading", name="最近利用した資格")).to_have_count(0)
        assert device_page.request.get(origin + DASHBOARD).status == 401
        page = stats(owner, 3, 5, 6, fixed_rates)
        assert query(f"SELECT COUNT(*), COUNT(DISTINCT question_id), SUM(is_correct) FROM answers "
                     f"WHERE member_id={owner_id} AND exam_version_id={exam}") == "6\t3\t3"
        assert query(f"SELECT COUNT(*) FROM test_results WHERE learning_session_id='{pending['session_id']}'") == "0"
        review(owner, 2, 2, 1)
        stats(other, 0, 5, 0, ["未測定"] * 4)
        old_dashboard = "/mypage/statistics/sample-ai/2025"
        stats(owner, 0, 1, 0, ["未測定"] * 4, old_dashboard)
        answer(owner, a, True, version="2025")
        stats(owner, 1, 1, 1, ["100% （1 / 1）", "100% （1 / 1）", "未測定", "100% （1 / 1）"], old_dashboard)
        snapshot = saved()
        stats(owner, 3, 5, 6, fixed_rates)
        for path in (CATALOG, CATALOG + "/2026", "/mypage", "/mypage/history", "/mypage/history?session=" + first_session):
            assert page.goto(origin + path).ok
            if path.startswith(CATALOG):
                expect(page.get_by_role("progressbar", name="学習進捗率")).to_have_attribute("value", "60")
            if path == "/mypage":
                card = page.locator(".my-learning-card")
                expect(card).to_have_count(1)
                expect(card.get_by_role("progressbar", name="学習進捗率")).to_have_attribute("value", "60")
                expect(page.locator("dt:text-is('回答済み問題') + dd")).to_have_text("4 問")
                expect(page.locator("dt:text-is('ブックマーク') + dd")).to_have_text("1 件")
                card.locator("summary").filter(has_text="ほかの学習済み試験版").click()
                expect(card.locator(f'a[href="{old_dashboard}"]')).to_be_visible()
                expect(card.locator('a[href*="mode=REVIEW_UNANSWERED"]')).to_have_count(0)
                for mode in ("REVIEW_INCORRECT", "REVIEW_BOOKMARK"):
                    link = card.locator(f'a[href*="mode={mode}"]')
                    target = link.get_attribute("href")
                    assert "exam_version_code=2026&standard_review=1" in target
                    assert page.request.get(origin + target).ok
                older_review = card.get_by_role("link", name="復習メニュー", exact=True)
                expect(older_review).to_have_attribute(
                    "href", "/review?certification_code=sample-ai&exam_version_code=2025")
                expect(card.get_by_role("link", name="試験版詳細")).to_have_attribute("href", CATALOG + "/2025")
        assert saved() == snapshot
        assert other[0].request.get(origin + "/mypage/history?session=" + first_session).status == 404

        query("UPDATE certifications c JOIN exam_versions e ON e.certification_id=c.id AND e.code='2025' "
              "SET c.default_exam_version_id=e.id WHERE c.code='sample-ai'")
        try:
            assert page.goto(origin + "/mypage").ok
            card = page.locator(".my-learning-card")
            expect(card).to_have_count(1)
            expect(card.get_by_role("progressbar", name="学習進捗率")).to_have_attribute("value", "100")
            expect(card.locator(f'a[href="{old_dashboard}"]')).to_be_visible()
            expect(page.locator("dt:text-is('回答済み問題') + dd")).to_have_text("4 問")
            expect(page.locator("dt:text-is('ブックマーク') + dd")).to_have_text("1 件")
            expect(card.get_by_text("出題対象なし", exact=True)).to_have_count(2)
            expect(card.get_by_role("button", name="実力テスト")).to_be_disabled()
            card.get_by_role("link", name="この資格の復習メニュー").click()
            expect(page.get_by_text("対象資格・試験版", exact=False)).to_contain_text("2025年度版")
            expect(page.get_by_role("link", name="ブックマーク復習の設定へ")).to_have_attribute(
                "href", "/practice/setup?certification_code=sample-ai&exam_version_code=2025"
                        "&standard_review=1&mode=REVIEW_BOOKMARK")
            assert page.goto(origin + "/mypage").ok
            card.get_by_role("link", name="問題演習を始める").click()
            expect(page.locator('input[name="exam_version_code"]')).to_have_value("2025")
            assert page.goto(origin + "/mypage").ok
            page.get_by_role("link", name="続きから解く").click()
            expect(page).to_have_url(origin + f"/mock-test/{pending['session_id']}")
            expect(page.locator("#mock-draft")).to_be_visible()
        finally:
            query(f"UPDATE certifications SET default_exam_version_id={exam} WHERE code='sample-ai'")
        assert saved() == snapshot, "Changing the designated version or opening the pinned exercise did not resave history"

        query("UPDATE certifications SET default_exam_version_id=NULL WHERE code='sample-ai'")
        try:
            assert page.goto(origin + "/mypage").ok
            card = page.locator(".my-learning-card")
            card.get_by_role("link", name="この資格の復習メニュー").click()
            expect(page.get_by_text("演習は準備中です。", exact=True)).to_be_visible()
            assert page.goto(origin + "/mypage").ok
            card.locator("summary").filter(has_text="学習済み試験版").click()
            expect(card.locator('a[href="/review?certification_code=sample-ai&exam_version_code=2025"]')).to_be_visible()
            expect(card.locator(f'a[href="{CATALOG}/2025"]')).to_be_visible()
        finally:
            query(f"UPDATE certifications SET default_exam_version_id={exam} WHERE code='sample-ai'")
        assert saved() == snapshot

        stats(owner, 3, 5, 6, fixed_rates)

        for width in (320, 390, 1280):
            page.set_viewport_size({"width": width, "height": 900})
            stats(owner, 3, 5, 6, fixed_rates)
            expect(page.get_by_role("heading", name=long_domain)).to_be_visible()
            assert page.locator("html").evaluate("(node) => node.scrollWidth <= window.innerWidth"), width
            page.locator("html").evaluate("node => node.style.fontSize = '200%'")
            assert page.locator("html").evaluate("node => node.scrollWidth <= window.innerWidth"), (width, "200% text")
        page.get_by_role("link", name="復習メニュー", exact=True).focus()
        page.keyboard.press("Tab")
        expect(page.get_by_role("link", name="試験版詳細")).to_be_focused()
        page.keyboard.press("Enter")
        expect(page).to_have_url(origin + CATALOG + "/2026")
        query(f"UPDATE exam_domains SET name='分野 Y' WHERE exam_version_id={exam} AND code='child-y'")
        try:
            for width in (390, 1280):
                page.set_viewport_size({"width": width, "height": 900})
                stats(owner, 3, 5, 6, fixed_rates)
                page.screenshot(path=screenshots / f"s022-{width}.png", full_page=True)
        finally:
            query(f"UPDATE exam_domains SET name='{long_domain}' WHERE exam_version_id={exam} AND code='child-y'")
        print("GAP-004 fixed metrics, ownership, guest limits, read-only and viewport checks passed")

        query(f"UPDATE questions SET status='SUSPENDED' WHERE code='{e}'")
        stats(owner, 3, 4, 6, fixed_rates)
        for name, eligible, answered, rate in (("分野 X", 2, 2, "50%"), (long_domain, 2, 2, "0%"),
                                                ("親分野 P", 3, 3, "33.3%")):
            domain = page.get_by_role("heading", name=name).locator("..")
            expect(domain.locator("dt:text-is('演習可能問題数') + dd")).to_have_text(f"{eligible} 問")
            expect(domain.locator("dt:text-is('回答済み問題数') + dd")).to_have_text(f"{answered} 問")
            expect(domain.locator(".my-learning-domain-rate strong")).to_have_text(rate)
            expect(domain.get_by_role("progressbar", name=f"{name}の最新正答率")).to_have_attribute(
                "value", rate.removesuffix("%"))
        # Answer the previously unassigned D to prove that the overall tally does not sum domains.
        _, answered_d = answer(owner, d, True)
        stats(owner, 4, 4, 7, ["57.1% （4 / 7）", "50% （2 / 4）", "66.7% （2 / 3）", "50% （2 / 4）"])
        domain = page.get_by_role("heading", name="親分野 P").locator("..")
        expect(domain.locator("dt:text-is('回答済み問題数') + dd")).to_have_text("3 問")
        query(f"UPDATE questions SET status='PUBLISHED' WHERE code='{e}'")
        score = api(owner, test_path + "/submit", "POST", {
            "operation_id": uuid4(), "revision": pending["revision"], "confirmed_unanswered": True,
        })
        assert (score["answered_count"], score["unanswered_count"], score["accuracy"]) == (1, 4, 20)
        stats(owner, 5, 5, 8, ["62.5% （5 / 8）", "60% （3 / 5）", "66.7% （2 / 3）", "60% （3 / 5）"])

        # These writes would temporarily invalidate the display if the reader saw uncommitted state.
        snapshot_during(f"""
            UPDATE answers SET invalidated_at=UTC_TIMESTAMP(6) WHERE id='{first_answer}';
            UPDATE questions SET status='SUSPENDED' WHERE code='{e}';
        """, lambda: stats(owner, 5, 5, 8))
        stats(owner, 4, 4, 6, ["66.7% （4 / 6）", "75% （3 / 4）", "50% （1 / 2）", "50% （2 / 4）"])
        assert api(owner, test_path + "/result") == score
        assert page.goto(origin + "/mypage/history?session=" + first_session).ok
        expect(page.get_by_text("無効", exact=True)).to_be_visible()
        query(f"UPDATE answers SET invalidated_at=UTC_TIMESTAMP(6) WHERE id='{latest_b}'")
        stats(owner, 4, 4, 5, ["80% （4 / 5）", "75% （3 / 4）", "100% （1 / 1）", "75% （3 / 4）"])

        q_id, version, inclusion = map(int, query(f"""
            SELECT i.question_id, i.question_version_id, i.id FROM exam_questions i
            JOIN questions q ON q.id=i.question_id WHERE i.exam_version_id={exam} AND q.code='{a}'
        """).split())
        snapshot_during(f"""
            UPDATE exam_questions SET status='SUPERSEDED' WHERE id={inclusion};
            INSERT INTO question_versions
                (question_id,version_no,knowledge_item_id,question_type,body,explanation,difficulty,content_hash,
                 status,required_selection_count,shuffle_enabled,change_type,predecessor_version_id,
                 inherits_history,created,modified)
            SELECT question_id,2,knowledge_item_id,question_type,body,explanation,difficulty,
                UNHEX(SHA2('gap004-minor-fixture',256)),status,required_selection_count,shuffle_enabled,
                'MINOR',id,1,UTC_TIMESTAMP(),UTC_TIMESTAMP() FROM question_versions WHERE id={version};
            SET @minor=LAST_INSERT_ID();
            INSERT INTO question_choices
                (question_version_id,code,body,is_correct,explanation,sort_order,created,modified)
            SELECT @minor,code,body,is_correct,explanation,sort_order,UTC_TIMESTAMP(),UTC_TIMESTAMP()
                FROM question_choices WHERE question_version_id={version};
            INSERT INTO exam_questions
                (exam_version_id,question_id,question_version_id,status,sort_order,created,modified)
            VALUES ({exam},{q_id},@minor,'ACTIVE',10,UTC_TIMESTAMP(),UTC_TIMESTAMP());
        """ + fictional_metadata(f"v.question_id={q_id} AND v.version_no=2"), lambda: stats(owner, 4, 4, 5))
        stats(owner, 4, 4, 5)
        query(f"UPDATE question_versions SET change_type='SCORING' WHERE question_id={q_id} AND version_no=2")
        stats(owner, 3, 4, 3)
        query(f"""
            UPDATE question_versions SET change_type='MINOR' WHERE question_id={q_id} AND version_no=2;
            UPDATE question_versions SET score_invalidated_at=UTC_TIMESTAMP(6), content_hidden=1 WHERE id={version};
        """)
        stats(owner, 3, 4, 3)
        assert page.goto(origin + "/mypage/history?session=" + first_session).ok
        expect(page.get_by_text("本文・選択肢・解説は表示できません", exact=False)).to_be_visible()
        expect(page.get_by_text("表示制限中", exact=True)).to_be_visible()
        assert "検証用の架空問題 1" not in page.content()
        assert page.goto(origin + "/mypage/history?session=" + corrected_session).ok
        expect(page.get_by_text("無効（問題版の採点無効化）", exact=True)).to_be_visible()
        query(f"UPDATE exam_questions SET status='SUPERSEDED' WHERE exam_version_id={exam} AND question_id={q_id}")
        stats(owner, 3, 3, 3)
        query(f"UPDATE exam_questions SET status='ACTIVE' WHERE exam_version_id={exam} AND question_id={q_id} "
              "AND question_version_id<>%d" % version)
        stats(owner, 3, 4, 3)

        # Add newer sessions with no answers. The visible recent results cannot account for the cumulative history.
        query(f"""
            INSERT INTO learning_sessions
                (id,member_id,exam_version_id,mode,settings,status,current_position,revision,
                 started_at,completed_at,created,modified)
            WITH RECURSIVE numbers AS (SELECT 1 AS n UNION ALL SELECT n+1 FROM numbers WHERE n<22)
            SELECT UUID(),{owner_id},{exam},'PRACTICE',settings,'IN_PROGRESS',1,0,
                UTC_TIMESTAMP(6) + INTERVAL n SECOND,NULL,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)
            FROM learning_sessions JOIN numbers WHERE id='{first_session}';
        """)
        assert page.goto(origin + "/mypage").ok
        expect(page.locator("dt:text-is('回答済み問題') + dd")).to_have_text("3 問")
        expect(page.locator(f'a[href="{DASHBOARD}"]')).to_have_text("詳細学習状況")
        assert page.goto(origin + "/mypage/history?page=2").ok
        expect(page.get_by_role("heading", name="学習履歴", exact=True)).to_be_visible()

        # Guest history remains separate from the member until explicit transfer.
        guest_page = guest[0]
        before_guest = set(storage.glob("sess_*"))
        answer(guest, d, False)
        answer(guest, d, True)
        [guest_file] = set(storage.glob("sess_*")) - before_guest
        guest_bytes = guest_file.read_bytes()
        for path in (CATALOG, CATALOG + "/2026", "/mypage"):
            assert guest_page.goto(origin + path).ok
            expect(guest_page.get_by_role("progressbar", name="学習進捗率")).to_have_attribute("value", "25")
            assert ("最新正答率" in guest_page.content()) == (path == "/mypage")
            expect(guest_page.get_by_role("link", name="詳細学習状況")).to_have_count(0)
        assert guest_file.read_bytes() == guest_bytes
        guest_page.context.add_cookies([{"name": "cw_member", "value": tokens["other"], "url": origin}])
        stats(guest, 0, 4, 0, ["未測定"] * 4)
        assert guest_page.goto(origin + "/account/history-migration").ok
        guest_page.get_by_role("button", name="学習履歴を引き継ぐ").click()
        assert "/account/history-migration/" in guest_page.url
        stats(other, 1, 4, 2, ["50% （1 / 2）", "0% （0 / 1）", "100% （1 / 1）", "100% （1 / 1）"])
        assert query(f"SELECT COUNT(*),COUNT(DISTINCT id) FROM answers WHERE member_id={other_id}") == "2\t2"

        # Merge a guest response tied with an existing member response at the same timestamp.
        # The member's original acceptance precedes the transferred answer.
        merging = learner()
        previous_files = set(storage.glob("sess_*"))
        session, new_answer = answer(merging, d, False)
        [merge_file] = set(storage.glob("sess_*")) - previous_files
        stored_guest = json.loads(subprocess.check_output(
            ["php", str(Path(__file__).with_name("guest-state.php")), str(merge_file)], text=True))
        guest_time = datetime.fromisoformat(stored_guest["sessions"][session]["answers"]["1"]["answered_at"])
        query(f"UPDATE answers SET answered_at='{guest_time:%Y-%m-%d %H:%M:%S.%f}' WHERE id='{answered_d}'")
        merging_page = merging[0]
        merging_page.context.add_cookies([{"name": "cw_member", "value": tokens["owner"], "url": origin}])
        stats(merging, 3, 4, 3)
        assert merging_page.goto(origin + "/account/history-migration").ok
        merging_page.get_by_role("button", name="学習履歴を引き継ぐ").click()
        assert "/account/history-migration/" in merging_page.url
        stats(owner, 3, 4, 4, ["50% （2 / 4）", "66.7% （2 / 3）", "0% （0 / 1）", "33.3% （1 / 3）"])
        assert query(f"SELECT id FROM answers WHERE id IN ('{answered_d}', '{new_answer}') "
                     "ORDER BY answered_at, accepted_sequence").splitlines() == [answered_d, new_answer]

        query(f"UPDATE exam_domains SET parent_id={child} WHERE id={parent}")
        stats(owner, 3, 4, 4)
        query(f"UPDATE exam_domains SET status='SUSPENDED' WHERE id={child}")
        stats(owner, 3, 4, 4)
        expect(page.get_by_role("heading", name="分野 X")).to_have_count(0)

        print(query(f"""
            EXPLAIN SELECT id,question_id,question_version_id,is_correct,answered_at,accepted_sequence
              FROM answers WHERE member_id={owner_id} AND exam_version_id={exam} AND question_id IN ({q_id});
            EXPLAIN SELECT id,exam_version_id,question_id FROM answers WHERE member_id={owner_id}
              AND (exam_version_id,question_id) IN (({exam},{q_id}),({exam},{q_id + 1}));
            EXPLAIN SELECT m.exam_question_id,m.exam_domain_id FROM exam_questions eq
              JOIN exam_question_domains m ON m.exam_question_id=eq.id
              WHERE eq.exam_version_id={exam} AND eq.status='ACTIVE';
        """))
        query(f"UPDATE questions SET status='SUSPENDED' WHERE code IN ({question_codes})")
        stats(owner, 0, 0, 0, ["未測定"] * 4)
        assert api(owner, test_path + "/result") == score
        query(f"UPDATE member_sessions SET revoked_at=UTC_TIMESTAMP(6) WHERE member_id={owner_id}")
        assert page.request.get(origin + DASHBOARD).status == 401
        query(f"UPDATE members SET incarnation_uuid=UUID() WHERE id={other_id}")
        assert other[0].request.get(origin + DASHBOARD).status == 401
        browser.close()
    print("GAP-004 database and Chromium PASS: domains, updates, draft/submit, migration, history and EXPLAIN")


if __name__ == "__main__":
    run(sys.argv[1], sys.argv[2], sys.argv[3], Path(sys.argv[4]), Path(sys.argv[5]))
