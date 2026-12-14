"""IMP-AD-004 public detail acceptance using the isolated Dev008 MySQL and Chromium."""
from datetime import datetime, time, timedelta, timezone
import json
from math import ceil
import os
from pathlib import Path
import subprocess
import sys
from zoneinfo import ZoneInfo

from playwright.sync_api import expect, sync_playwright

from browser import sql


JST = ZoneInfo("Asia/Tokyo")
BOOKS = (
    ("book-1", "REFERENCE", "情報活用の基礎テキスト", "情報の整理から安全な活用まで、図と例で基礎を学ぶ一冊。"),
    ("book-2", "WORKBOOK", "情報活用の分野別問題集", "出題分野ごとの例題と解説で、苦手な分野を確認できます。"),
    ("book-3", "WORKBOOK", "模擬問題で総仕上げ", "時間を計って解く仕上げ用の演習問題集。"),
)
COURSES = (
    ("course-1", "UDEMY", "はじめての情報活用", "データの扱い方を演習で学べる入門講座。"),
    ("course-2", "UDEMY", "情報セキュリティ演習", "実践例を使って安全な情報管理を学びます。"),
    ("course-3", "UDEMY", "試験対策の総復習", "出題分野を横断して理解を確認します。"),
)
VIDEOS = (
    ("video-1", "YOUTUBE", "図解で学ぶ情報の整理", "情報を分類し、根拠を整理する手順を解説します。"),
    ("video-2", "YOUTUBE", "間違いやすい用語の復習", "似た用語の違いを図解で確認します。"),
    ("video-3", "YOUTUBE", "本番前に見直す重要ポイント", "確認テストに向けて要点をおさらいします。"),
)
GROUPS = dict(zip(("books", "udemy", "youtube"), (BOOKS, COURSES, VIDEOS)))
BASE = "/certifications/sample-ai"


def campaigns():
    return {
        "fixture-books": {"hosts": ["books.example.invalid"], "placements": [{
            "url": f"https://books.example.invalid/{code}", "material_code": f"detail-{code}", "screens": ["S005", "S006"],
        } for code, *_ in BOOKS]},
        "fixture-seller": {"hosts": ["seller.example.invalid"], "placements": [{
            "url": "https://seller.example.invalid/book-1", "material_code": "detail-book-1", "screens": ["S005"],
        }]},
        "fixture-courses": {"hosts": ["courses.example.invalid"], "placements": [{
            "url": f"https://courses.example.invalid/{code}", "material_code": f"detail-{code}", "screens": ["S005", "S006"],
        } for code, *_ in COURSES]},
    }


def literal(value):
    return "NULL" if value is None else "CONVERT(UNHEX('" + value.encode().hex() + "') USING utf8mb4)"


def material_image(browser, code, kind, title, palette):
    """Draw an original, fictional cover locally and register its bytes using MaterialImages."""
    page = browser.new_page(viewport={"width": 360, "height": 240})
    page.set_content(f"""<!doctype html><html lang="ja"><meta charset="UTF-8"><style>
        body {{ margin: 0; height: 100vh; display: grid; place-content: center; background: {palette};
            color: #fff; font: 700 30px system-ui; overflow: hidden }}
        body::before {{ content: ""; position: absolute; width: 180px; height: 180px; border: 18px solid #ffffff2a;
            border-radius: 50%; right: -65px; top: -50px; box-shadow: 0 0 0 25px #ffffff12 }}
        div {{ width: 290px; text-align: left }}
        small {{ display: block; font-size: 15px; letter-spacing: .14em; margin-bottom: 18px; opacity: .85 }}
        </style><div><small>{kind}</small>{title}</div>""")
    data = page.screenshot()
    page.close()
    output = subprocess.check_output(["php", "-r", r"""
        require 'vendor/autoload.php';
        require 'config/bootstrap.php';
        $db = Cake\Datasource\ConnectionManager::get('default');
        if ($db->config()['unix_socket'] !== getenv('DEV004_MYSQL_SOCKET')) { exit(1); }
        echo (new App\Service\MaterialImages($db))->store($argv[1], stream_get_contents(STDIN), $argv[2], '隔離試験用の架空表紙', true);
    """, "--", code, title + "の画像"], input=data)
    return int(output)


def seed(container, browser):
    today = datetime.now(JST).date()

    def utc(day):
        return datetime.combine(today + timedelta(days=day), time.min, JST).astimezone(timezone.utc).strftime("%F %T")

    cert, standard, old = map(int, sql(container, """
        SELECT c.id,c.default_exam_version_id,e.id FROM certifications c JOIN exam_versions e ON e.certification_id=c.id
        WHERE c.code='sample-ai' AND e.code='2025'
    """).split())
    cert_title = literal("架空 情報活用検定")
    summary = literal("情報の読み解き方と、データを安全に扱うための基礎知識を確認する架空の資格です。")
    sql(container, f"""
        UPDATE certifications SET name={cert_title}, description={summary} WHERE id={cert};
        INSERT IGNORE INTO certification_categories (certification_id,category_id)
        SELECT empty_cert.id,map.category_id FROM certification_categories map
        CROSS JOIN certifications empty_cert WHERE map.certification_id={cert} AND empty_cert.code='sample-empty';
        INSERT INTO certification_profiles
            (certification_id,status,category,category_source_url,category_checked_on,created,modified)
        VALUES ({cert},'PUBLISHED','PRIVATE','https://exam.example.invalid/about','{today}',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6));
        INSERT INTO exam_version_profiles
            (exam_version_id,status,difficulty_level,difficulty_basis,difficulty_checked_on,difficulty_conditions,
             study_hours_min,study_hours_max,study_basis,study_checked_on,study_conditions,
             pass_rate_pct,pass_exam_year,pass_exam_session,pass_source_url,pass_checked_on,
             fee_jpy,fee_source_url,fee_checked_on,fee_conditions,created,modified)
        VALUES
            ({standard},'PUBLISHED',3,'ESTIMATE','{today}','基礎知識と実践問題から推定',
             35,60,'ESTIMATE','{today}','初学者の学習時間の目安',
             64.5,{today.year},'春期','https://exam.example.invalid/statistics','{today}',
             6800,'https://exam.example.invalid/fees','{today}','一般受験・税込',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)),
            ({old},'PUBLISHED',5,'ESTIMATE','{today}','旧版の出題範囲で推定',
             70,70,'ESTIMATE','{today}','旧版の範囲を学ぶ場合',
             0,{today.year - 1},'秋期','https://exam.example.invalid/statistics','{today}',
             0,'https://exam.example.invalid/fees','{today}','体験受験枠',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6));
        INSERT INTO exam_occurrences
            (exam_version_id,code,title,kind,status,rolling,exam_starts_at,exam_ends_exclusive_at,
             exam_starts_precision,exam_ends_precision,apply_starts_at,apply_deadline_exclusive_at,
             apply_starts_precision,apply_deadline_precision,official_url,checked_on,created,modified)
        VALUES
            ({standard},'near','第1回 情報活用検定','FIXED','PUBLISHED',0,'{utc(15)}','{utc(17)}','DATE','DATE',
             '{utc(-2)}','{utc(7)}','DATE','DATE','https://exam.example.invalid/first','{today}',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)),
            ({standard},'later','第2回 情報活用検定','FIXED','PUBLISHED',0,'{utc(32)}',NULL,'DATE',NULL,
             '{utc(14)}','{utc(25)}','DATE','DATE','https://exam.example.invalid/second','{today}',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)),
            ({standard},'past','終了済み 隔離開催回','FIXED','PUBLISHED',0,'{utc(-5)}',NULL,'DATE',NULL,
             NULL,NULL,NULL,NULL,'https://exam.example.invalid/past','{today}',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)),
            ({standard},'stopped','停止済み 隔離開催回','FIXED','SUSPENDED',0,'{utc(1)}',NULL,'DATE',NULL,
             NULL,NULL,NULL,NULL,'https://exam.example.invalid/stopped','{today}',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)),
            ({old},'rolling','旧版のCBT試験','CBT','PUBLISHED',1,NULL,NULL,NULL,NULL,
             NULL,NULL,NULL,NULL,'https://exam.example.invalid/cbt','{today}',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6));
        """)
    covers = {
        "book-1": ("基礎テキスト", "#234e70"),
        "book-2": ("分野別問題集", "#176a60"),
        "course-1": ("オンライン講座", "#684083"),
        "video-1": ("動画で学ぶ", "#185a66"),
    }
    entries = (("unapproved", "REFERENCE", "不適格な先頭候補", ""), *BOOKS, *COURSES, *VIDEOS,
               ("draft", "REFERENCE", "未承認の教材", ""), ("stopped", "UDEMY", "停止した講座", ""))
    for order, (code, kind, title, description) in enumerate(entries):
        key = None
        canonical = None
        if kind == "YOUTUBE":
            key = f"FixtureAd0{code[-1]}"
            canonical = f"https://www.youtube.com/watch?v={key}"
        if kind == "UDEMY":
            key = code
            canonical = f"https://www.udemy.com/course/{code}/"
        if code in covers:
            cover_label, palette = covers[code]
            image_id = material_image(browser, "detail-cover-" + code, cover_label, title, palette)
            sql(container, f"UPDATE material_images SET status='PUBLISHED' WHERE id={image_id}")
        else:
            image_id = "NULL"
        status = {"draft": "DRAFT", "stopped": "SUSPENDED"}.get(code, "PUBLISHED")
        publisher = "架空出版" if kind in ("REFERENCE", "WORKBOOK") and code == "book-1" else ""
        presenter = {"course-1": "講師 山辺みのり", "video-1": "情報活用ラボ"}.get(code)
        length = {"course-1": 7500, "video-1": 548}.get(code, "NULL")
        material = int(sql(container, f"""
            INSERT INTO materials
                (code,material_type,title,description,publisher,presenter_name,duration_seconds,status,checked_on,
                 provider_item_key,canonical_url,source_url,material_image_id,created,modified)
            VALUES ('detail-{code}','{kind}',{literal(title)},{literal(description)},{literal(publisher)},
                {literal(presenter)},{length},'{status}','{today}',{literal(key)},{literal(canonical)},
                'https://exam.example.invalid/materials',{image_id},UTC_TIMESTAMP(6),UTC_TIMESTAMP(6));
            SELECT LAST_INSERT_ID();
            """).strip())
        sql(container, f"INSERT INTO material_exam_versions (material_id,exam_version_id,sort_order) VALUES ({material},{standard},{order})")
        if kind != "YOUTUBE":
            provider, host = ("fixture-courses", "courses") if kind == "UDEMY" else ("fixture-books", "books")
            sql(container, f"""INSERT INTO material_links
                (material_id,provider,affiliate_url,sort_order,status,checked_at,created,modified)
                VALUES ({material},'{provider}','https://{host}.example.invalid/{code}',1,'PUBLISHED',
                UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))""")
        if code == "book-1":
            sql(container, f"""INSERT INTO material_links
                (material_id,provider,affiliate_url,sort_order,status,checked_at,created,modified)
                VALUES ({material},'fixture-seller','https://seller.example.invalid/book-1',0,'PUBLISHED',
                UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))""")
    return cert, standard, old, today


def group(page, name):
    return page.locator(f'section[aria-labelledby="catalog-materials-{name}"]')


def open_groups(page):
    for summary in page.locator(".catalog-material-more summary").all():
        summary.click()


def verify_layout(page, width):
    assert page.evaluate("document.documentElement.scrollWidth === innerWidth")
    for selector, columns in ((".catalog-metrics", 4 if width >= 768 else 2),
                              (".catalog-overview", 2 if width >= 768 else 1),
                              (".catalog-material-books", 2),
                              (".catalog-material-udemy", 2 if width >= 768 else 1),
                              (".catalog-material-youtube", 2 if width >= 768 else 1)):
        actual = page.locator(selector).first.evaluate("node => getComputedStyle(node).gridTemplateColumns.split(' ').length")
        assert actual == columns, (selector, actual, columns)
    card = page.locator(".catalog-material").first
    image, text = (card.locator(f".catalog-material-{part}").bounding_box() for part in ("image", "body"))
    assert (image["x"] < text["x"] if width >= 768 else image["y"] < text["y"])
    bottom = expect(page.locator(".ui-bottom-nav"))
    if width < 768:
        bottom.to_be_visible()
    else:
        bottom.to_be_hidden()


def advance_schedule_to(page, target):
    """Advance the monotonic clock from this response's server timestamp."""
    server_time = float(page.locator("[data-exam-schedule]").get_attribute("data-schedule-as-of"))
    elapsed = page.evaluate("performance.now() - (performance.getEntriesByType('navigation')[0]?.responseStart ?? 0)")
    delay = ceil(target.timestamp() * 1000 - server_time - elapsed)
    assert delay > 0, (target, server_time, elapsed)
    page.clock.fast_forward(delay)


def verify(origin, container, executable, output):
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=executable, args=["--no-sandbox"])
        cert, standard, old, today = seed(container, browser)
        requests = []

        def retire_external(route):
            if route.request.url.startswith(origin + "/"):
                route.continue_()
            else:
                requests.append(route.request.url)
                route.fulfill(content_type="text/plain", body="isolated destination")

        def capture(page, name):
            if output:
                destination = Path(output)
                destination.mkdir(parents=True, exist_ok=True)
                page.evaluate("Promise.all([...document.images].map(i => { i.loading = 'eager'; return i.decode().catch(() => {}); }))")
                viewport = page.viewport_size
                if viewport["width"] < 768:
                    # Place the fixed mobile navigation at the bottom of the full-page capture.
                    page.set_viewport_size({"width": viewport["width"], "height": page.evaluate("document.documentElement.scrollHeight")})
                page.screenshot(path=destination / f"{name}.png", full_page=True, animations="disabled")
                page.set_viewport_size(viewport)

        for width, device in ((1440, "pc"), (390, "mobile")):
            context = browser.new_context(viewport={"width": width, "height": 900 if width == 1440 else 844})
            context.route("**/*", retire_external)
            page = context.new_page()
            response = page.goto(origin + BASE)
            assert response.ok and response.headers.get("cache-control") == "private, no-store", response.status
            expect(page.get_by_role("heading", name="架空 情報活用検定")).to_be_visible()
            for content in ("民間資格", "★★★☆☆", "64.5%", "35〜60時間", "6,800円", "受付中", "あと6日", "一般受験・税込"):
                expect(page.get_by_text(content, exact=True).first).to_be_visible()
            expect(page.locator("#catalog-coverage")).to_contain_text("収録問題 7問")
            for name in ("学習状況", "出題分野", "関連資格", "情報更新日・出典"):
                expect(page.get_by_role("heading", name=name, exact=True)).to_be_visible()
            expect(page.get_by_role("heading", name="対応試験版", exact=True)).to_have_count(0)
            expect(page.get_by_text("試験版を選ぶ", exact=True)).to_have_count(0)
            expect(page.locator(".catalog-detail > :last-child").get_by_role("heading", name="情報更新日・出典")).to_be_visible()
            assert page.locator("html").evaluate("(node) => node.scrollWidth <= window.innerWidth"), width
            assert page.locator('link[rel="canonical"]').get_attribute("href").endswith(BASE)
            for label in ("終了済み 隔離開催回", "停止済み 隔離開催回", "不適格な先頭候補", "未承認の教材", "停止した講座"):
                expect(page.get_by_text(label, exact=True)).to_have_count(0)
            for key, entries in GROUPS.items():
                section = group(page, key)
                expect(section.locator("article:visible")).to_have_count(2)
                for _, _, title, _ in entries[:2]:
                    expect(section.get_by_role("heading", name=title, exact=True)).to_be_visible()
                expect(section.locator("summary")).to_have_text("さらに表示（1件）")
            expect(group(page, "books").locator("article").first.locator("a[rel~=sponsored]")).to_have_count(2)
            assert group(page, "books").locator("article").first.locator("li").first.get_attribute("data-provider") == "fixture-seller"
            expect(group(page, "youtube").locator("a[rel~=sponsored], [data-material], iframe")).to_have_count(0)
            expect(group(page, "youtube").get_by_text("広告・アフィリエイトリンク")).to_have_count(0)
            expect(group(page, "udemy").get_by_text("学習時間 2時間5分")).to_be_visible()
            expect(group(page, "youtube").get_by_text("再生時間 9分8秒")).to_be_visible()
            expect(group(page, "youtube").get_by_role("link", name="YouTubeで視聴（無料）").first).to_have_attribute(
                "href", "https://www.youtube.com/watch?v=FixtureAd01")
            verify_layout(page, width)
            capture(page, f"s005-populated-{device}")
            open_groups(page)
            for key in GROUPS:
                expect(group(page, key).locator("article:visible")).to_have_count(3)
            capture(page, f"s005-expanded-{device}")
            assert page.goto(origin + BASE + "/2025").ok
            for text in ("旧公開版", "随時CBT", "随時受付"):
                expect(page.get_by_text(text, exact=True)).to_be_visible()
            expect(page.locator(".catalog-metric-value")).to_have_text(["★★★★★ 5 / 5", "0%", "70時間", "0円"])
            expect(page.locator("#catalog-coverage")).to_contain_text("収録問題 1問")
            expect(page.locator("meta[name=robots]")).to_have_attribute("content", "noindex,follow")
            expect(page.get_by_role("button", name="クイック演習（全分野から5問）")).to_have_count(0)
            expect(page.get_by_role("link", name="資格詳細へ", exact=True)).to_have_attribute("href", BASE)
            expect(page.get_by_text("64.5%")).to_have_count(0)
            expect(group(page, "books")).to_have_count(0)
            capture(page, f"s006-old-{device}")
            assert page.goto(origin + "/certifications/sample-empty").ok
            expect(page.locator(".catalog-metric-value")).to_have_text(["未確認"] * 4)
            expect(page.get_by_text("日程未確認", exact=True)).to_be_visible()
            expect(page.locator("#catalog-coverage")).to_contain_text("収録問題 0問")
            expect(page.locator(".catalog-material")).to_have_count(0)
            expect(page.get_by_role("button", name="クイック演習（全分野から5問）")).to_have_count(0)
            expect(page.get_by_text("この試験版では実力テストを提供していません。")).to_be_visible()
            capture(page, f"s005-unregistered-{device}")
            context.close()
        assert not requests, requests
        active = browser.new_page()
        assert active.goto(origin + BASE).ok
        active.get_by_role("button", name="クイック演習（全分野から5問）").click()
        assert active.url.startswith(origin + "/practice/"), active.url
        personal = active.goto(origin + BASE)
        assert personal.ok and personal.headers.get("x-robots-tag") == "noindex"
        assert personal.headers.get("cache-control") == "private, no-store"
        expect(active.get_by_role("link", name="この試験版の演習の続きへ")).to_be_visible()
        active.close()
        print("IMP-AD-004 D01/D02/D04/D06: target editions, empty states, metrics, grouped cards and responsive screenshots PASS")

        context = browser.new_context(java_script_enabled=False)
        no_script = context.new_page()
        assert no_script.goto(origin + BASE + "/2026").ok
        expect(no_script.get_by_text("受付中", exact=True)).to_be_visible()
        no_script.locator("[data-schedule-more] summary").click()
        expect(no_script.get_by_role("heading", name="第2回 情報活用検定")).to_be_visible()
        open_groups(no_script)
        expect(group(no_script, "youtube").get_by_role("heading", name=VIDEOS[2][2])).to_be_visible()
        context.close()

        device_time = datetime.now(JST)
        for offset in (30, -30):
            skewed = browser.new_page()
            device_timestamp = int((device_time + timedelta(days=offset)).timestamp() * 1000)
            skewed.add_init_script(f"Date.now = () => {device_timestamp}")
            assert skewed.goto(origin + BASE).ok
            assert skewed.evaluate("performance.getEntriesByType('navigation')[0].responseStart") > 0
            skewed_lead = skewed.locator("[data-schedule-lead]")
            expect(skewed_lead.get_by_role("heading", name="第1回 情報活用検定")).to_be_visible()
            expect(skewed_lead.get_by_text("受付中")).to_be_visible()
            expect(skewed_lead.get_by_text("あと6日")).to_be_visible()
            skewed.close()

        page = browser.new_page()
        deadline = datetime.combine(today + timedelta(days=7), time.min, JST)
        page.clock.install(time=device_time - timedelta(days=30))
        assert page.goto(origin + BASE).ok
        lead = page.locator("[data-schedule-lead]")
        expect(lead.get_by_text("受付中")).to_be_visible()
        expect(lead.get_by_text("あと6日")).to_be_visible()
        page.clock.set_system_time(device_time + timedelta(days=30))
        page.evaluate("document.dispatchEvent(new Event('visibilitychange'))")
        expect(lead.get_by_role("heading", name="第1回 情報活用検定")).to_be_visible()
        expect(lead.get_by_text("受付中")).to_be_visible()
        expect(lead.get_by_text("あと6日")).to_be_visible()

        advance_schedule_to(page, deadline - timedelta(seconds=3))
        expect(lead.get_by_text("締切当日")).to_be_visible()
        page.clock.run_for(4000)
        expect(lead.get_by_text("受付終了")).to_be_visible()
        expect(lead.locator("[data-countdown]")).to_be_hidden()
        page.clock.set_system_time(device_time - timedelta(days=30))
        page.evaluate("document.dispatchEvent(new Event('visibilitychange'))")
        expect(lead.get_by_text("受付終了")).to_be_visible()
        expect(lead.locator("[data-countdown]")).to_be_hidden()
        advance_schedule_to(page, datetime.combine(today + timedelta(days=17), time.min, JST))
        page.evaluate("document.dispatchEvent(new Event('visibilitychange'))")
        expect(lead.get_by_role("heading", name="第2回 情報活用検定")).to_be_visible()
        expect(page.get_by_role("heading", name="第1回 情報活用検定")).to_have_count(0)
        sql(container, f"UPDATE exam_occurrences SET kind='UNANNOUNCED', rolling=0 WHERE exam_version_id={old}")
        assert page.goto(origin + BASE + "/2025").ok
        expect(page.get_by_text("日程未発表", exact=True)).to_be_visible()
        timed_deadline = datetime.now(JST).replace(microsecond=0) + timedelta(hours=2)
        utc_deadline = timed_deadline.astimezone(timezone.utc).strftime("%F %T")
        sql(container, f"""UPDATE exam_occurrences
            SET apply_deadline_exclusive_at='{utc_deadline}', apply_deadline_precision='TIME'
            WHERE exam_version_id={standard} AND code='near'""")
        timed_page = browser.new_page()
        timed_page.clock.install(time=device_time + timedelta(days=30))
        assert timed_page.goto(origin + BASE).ok
        timed_lead = timed_page.locator("[data-schedule-lead]")
        advance_schedule_to(timed_page, timed_deadline - timedelta(seconds=3))
        expect(timed_lead.get_by_text("あと0日0時間1分")).to_be_visible()
        timed_page.clock.run_for(4000)
        expect(timed_lead.get_by_text("受付終了")).to_be_visible()
        expect(timed_lead.locator("[data-countdown]")).to_be_hidden()
        timed_page.close()
        print("IMP-AD-004-REV01 R01: fast, slow and changed device clocks; date-only and timed deadlines PASS")
        print("IMP-AD-004 D03: SSR, no-JS, date countdown, automatic midnight and visibility boundary, multiple rounds, CBT, unannounced PASS")

        assert page.goto(origin + BASE).ok
        material_image_url = page.get_by_alt_text(BOOKS[0][2] + "の画像").get_attribute("src")
        assert page.request.get(origin + material_image_url).ok
        assert page.request.get(origin + material_image_url.replace("S005", "S011")).status == 404
        assert page.request.get(origin + material_image_url.replace("S005", "S006")).ok
        image_path = sql(container, "SELECT storage_path FROM material_images WHERE code='detail-cover-book-1'").strip()
        target = Path(os.environ["QUESTION_MEDIA_ROOT"]) / image_path
        data = target.read_bytes()
        target.unlink()
        assert page.request.get(origin + material_image_url).status == 404
        page.reload()
        expect(group(page, "books").locator("article").first.locator("img")).to_have_attribute("src", "/img/material-placeholder.png")
        target.write_bytes(data)
        for state in ("DRAFT", "SUSPENDED"):
            sql(container, f"UPDATE material_images SET status='{state}' WHERE code='detail-cover-book-1'")
            assert page.request.get(origin + material_image_url).status == 404
        sql(container, "UPDATE material_images SET status='PUBLISHED' WHERE code='detail-cover-book-1'")
        sql(container, "UPDATE material_images SET rights_notes='' WHERE code='detail-cover-book-1'")
        assert page.request.get(origin + material_image_url).status == 404
        sql(container, "UPDATE material_images SET rights_notes='fixture' WHERE code='detail-cover-book-1'")
        sql(container, f"""
            UPDATE exam_versions SET valid_from='2099-01-01' WHERE id={old};
            UPDATE certifications SET default_exam_version_id={old} WHERE id={cert};
        """)
        assert page.request.get(origin + material_image_url).status == 404
        assert page.request.get(origin + material_image_url.replace("S005", "S006")).ok
        page.reload()
        expect(page.locator("#catalog-coverage")).to_contain_text("2025年度版")
        expect(page.locator(".catalog-metric-value").nth(1)).to_have_text("0%")
        expect(group(page, "books")).to_have_count(0)
        for route in ("/", "/certifications", "/certifications/search?q=情報活用", "/categories/sample-it"):
            assert page.goto(origin + route).ok
            card = page.locator("article.catalog-cert").filter(has_text="架空 情報活用検定")
            expect(card).to_contain_text("2025年度版")
            expect(card).to_contain_text("収録 1問")
            expect(card).not_to_contain_text("2026年度版")

        sql(container, f"UPDATE exam_versions SET status='DRAFT',name='非公開の識別用版名' WHERE id={old}")
        assert page.goto(origin + BASE).ok
        expect(page.get_by_text("演習は準備中です。", exact=True)).to_be_visible()
        expect(page.get_by_text("非公開の識別用版名")).to_have_count(0)
        expect(page.locator("#catalog-coverage")).to_have_count(0)
        assert page.request.get(origin + BASE + "/2025").status == 404
        assert page.goto(origin + "/certifications").ok
        expect(page.get_by_text("非公開の識別用版名")).to_have_count(0)
        sql(container, f"""
            UPDATE exam_versions SET status='PUBLISHED',name='2025年度版',valid_from='2025-01-01' WHERE id={old};
            UPDATE certifications SET default_exam_version_id=NULL WHERE id={cert};
        """)
        assert page.goto(origin + BASE).ok
        expect(page.get_by_text("演習は準備中です。", exact=True)).to_be_visible()
        expect(page.locator(".catalog-metric-value")).to_have_text(["未確認"] * 4)
        expect(page.get_by_role("button", name="クイック演習（全分野から5問）")).to_have_count(0)
        sql(container, f"UPDATE certifications SET default_exam_version_id={standard} WHERE id={cert}")
        print("IMP-VER-001 PASS: designated future edition, entry card parity, hidden nonpublic edition and no fallback")
        sql(container, f"UPDATE exam_versions SET status='SUSPENDED' WHERE id={standard}")
        assert page.request.get(origin + material_image_url).status == 404
        assert page.goto(origin + BASE + "/2026").ok
        expect(page.get_by_text("利用停止中です。演習は開始できません。")).to_be_visible()
        expect(page.locator(".catalog-material,.catalog-metrics,[data-exam-schedule]")).to_have_count(0)
        sql(container, f"UPDATE exam_versions SET status='PUBLISHED' WHERE id={standard}")
        sql(container, f"UPDATE certifications SET status='SUSPENDED' WHERE id={cert}")
        assert page.request.get(origin + material_image_url).status == 404
        sql(container, f"UPDATE certifications SET status='PUBLISHED' WHERE id={cert}")
        sql(container, f"UPDATE certification_profiles SET status='SUSPENDED' WHERE certification_id={cert}")
        sql(container, f"UPDATE exam_version_profiles SET status='SUSPENDED' WHERE exam_version_id={standard}")
        assert page.goto(origin + BASE).ok
        expect(page.get_by_text("資格区分 未確認")).to_be_visible()
        expect(page.locator(".catalog-metric-value")).to_have_text(["未確認"] * 4)
        assert page.request.get(origin + "/certifications/sample-draft").status == 404
        for remaining in (2, 1, 0):
            if remaining == 2:
                for provider in ("fixture-books", "fixture-seller"):
                    sql(container, f"""UPDATE material_links SET status='SUSPENDED'
                        WHERE provider='{provider}' AND affiliate_url LIKE '%/book-1'""")
                assert page.request.get(origin + material_image_url).status == 404
                sql(container, "UPDATE materials SET canonical_url='https://example.invalid/video' WHERE code='detail-video-1'")
                sql(container, "UPDATE materials SET checked_on=NULL WHERE code='detail-course-1'")
            else:
                for entries in GROUPS.values():
                    code = entries[3 - remaining - 1][0]
                    sql(container, f"UPDATE materials SET status='SUSPENDED' WHERE code='detail-{code}'")
            page.reload()
            for key in GROUPS:
                if remaining:
                    expect(group(page, key).locator("article:visible")).to_have_count(remaining)
                    expect(group(page, key).locator("details")).to_have_count(0)
                else:
                    expect(group(page, key)).to_have_count(0)
        browser.close()
        print("IMP-AD-004 D04/D05: 0–3 cards by type, listing and link exclusions, image bytes and rights, direct route and scope PASS")


if __name__ == "__main__":
    if sys.argv[1:] == ["--campaigns"]:
        print(json.dumps(campaigns()))
    else:
        verify(*sys.argv[1:])
