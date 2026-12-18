"""Exercise the administrator boundary over loopback TLS against the runner-owned MySQL."""
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime, timezone
import importlib.util
import io
import json
import os
from pathlib import Path
import re
from secrets import token_hex
import ssl
import subprocess
import sys
import threading
import urllib.error
import urllib.parse
import urllib.request
import zipfile

from playwright.sync_api import expect, sync_playwright
from browser import sql, uuid4
from materials import RAKUTEN_HTML, verify as verify_materials
from catalog_presentation import edit as edit_catalog, verify as verify_catalog, verify_bulk, verify_guest_bulk
from catalog_integrated import verify as verify_integrated
from categories import verify as verify_categories
from certifications import verify as verify_certifications, verify_guest as verify_guest_certifications, verify_workspace
from content import verify as verify_content
from content_import import verify as verify_import
from publication import verify as verify_publication, verify_aut
from operations import verify as verify_operations
from required_badges import verify as verify_required_badges

proxy_spec = importlib.util.spec_from_file_location("poc02", Path(__file__).parents[1] / "Poc02/browser.py")
proxy = importlib.util.module_from_spec(proxy_spec)
proxy_spec.loader.exec_module(proxy)


def verify(origin, container, executable, directory, pin):
    def cli(mode, login, success=True):
        result = subprocess.run(["php", "bin/cake.php", "admin_owner", mode, login], capture_output=True, text=True)
        assert (result.returncode == 0) == success
        if success:
            secret = result.stdout.strip()
            assert re.fullmatch(r"[0-9a-f]{48}", secret)
            return secret

    bcrypt_only = subprocess.check_output(
        ["php", "-r", "echo in_array('argon2id', password_algos(), true) ? 'argon2id' : 'bcrypt';"], text=True
    ) == "bcrypt"
    hash_prefix = "$2y$12$" if bcrypt_only else "$argon2id$"
    boundary = "春夏秋冬" * 2 + token_hex(24)
    root_pw = boundary if bcrypt_only else boundary + "雪"
    root_temp = cli("init", "root")
    assert sql(container, f"SELECT password_hash LIKE '{hash_prefix}%' FROM admins WHERE login_id='root'").strip() == "1"
    cli("init", "second", False)
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=executable,
                                             args=["--no-sandbox", "--ignore-certificate-errors-spki-list=" + pin])

        def page():
            return browser.new_context(viewport={"width": 320, "height": 740}, ignore_https_errors=True).new_page()

        def show(p, path):
            response = p.goto(origin + path)
            assert "no-store" in response.headers["cache-control"]
            return response.status

        def csrf(p):
            return p.locator('[name="_csrfToken"]').first.input_value()

        def post(p, path, token, **data):
            return p.request.post(origin + path, form={**data, "_csrfToken": token}, max_redirects=0)

        def login(p, name, secret):
            assert show(p, "/admin/login") == 200
            return post(p, "/admin/login", csrf(p), login_id=name, password=secret).status

        def action(p, name, current, target, role="ADMIN"):
            return post(p, "/admin/accounts/actions/" + name, csrf(p), current=current, login_id=target, role=role, reason="assignment")

        def issued(response):
            assert response.status == 200
            match = re.search(r'<code[^>]*>([0-9a-f]{48})</code>', response.text())
            assert match and "no-store" in response.headers["cache-control"]
            return match[1]

        def dashboard_brand(p):
            return p.locator(".ui-admin-header").get_by_role("link", name="シカクモ 管理コンソール")

        def check_dashboard_link(p, width, height, keyboard=False):
            p.set_viewport_size({"width": width, "height": height})
            assert show(p, "/admin/accounts") == 200
            brand = dashboard_brand(p)
            expect(brand).to_have_attribute("href", "/admin")
            expect(brand.get_by_role("img", name="シカクモ")).to_be_visible()
            assert p.locator("html").evaluate("el => el.scrollWidth <= innerWidth")
            if keyboard:
                p.keyboard.press("Tab")
                expect(p.get_by_role("link", name="本文へ移動")).to_be_focused()
                p.keyboard.press("Tab")
                expect(brand).to_be_focused()
                assert brand.evaluate("el => getComputedStyle(el).outlineStyle") == "solid"
            if screenshots := os.environ.get("DEV008_SCREENSHOTS"):
                p.screenshot(path=Path(screenshots) / f"admin-brand-{width}.png")
            if keyboard:
                p.keyboard.press("Enter")
            else:
                brand.get_by_role("img", name="シカクモ").click()
            expect(p).to_have_url(origin + "/admin")
            expect(p.get_by_role("heading", name="管理者ダッシュボード")).to_be_visible()
            p.set_viewport_size({"width": 320, "height": 740})

        def check_menu(p):
            paths = ["/admin" + suffix for suffix in ("", "/certifications", "/exam-versions", "/questions",
                     "/aut-production", "/categories", "/question-reports", "/members", "/accounts")]
            catalog = ["/admin/catalog/" + suffix for suffix in ("integrated-imports", "imports", "drafts")]
            questions = ["/admin/imports", "/admin/quality"]
            for path in paths + catalog + questions:
                assert show(p, path) == 200
                menus = p.locator('aside nav[aria-label="管理メニュー"]')
                assert menus.count() == 2
                for menu in menus.all():
                    assert menu.locator("a").evaluate_all("links => links.map(a => a.pathname)") == paths
                    expected = path
                    if path in catalog:
                        expected = "/admin/certifications"
                    elif path in questions:
                        expected = "/admin/questions"
                    assert menu.locator('[aria-current="page"]').get_attribute("href") == expected

        def activate(p, name, temporary, new):
            assert login(p, name, temporary) == 303
            assert show(p, "/admin/login") == 200
            expect(p.get_by_role("heading", name="初回パスワード変更")).to_be_visible()
            assert p.locator("aside").count() == 0
            expect(dashboard_brand(p)).to_have_count(0)
            assert p.request.get(origin + "/admin").status == 403
            assert p.request.get(origin + "/admin/accounts").status == 403
            assert login(page(), name, temporary) == 401
            assert post(p, "/admin/password/change", csrf(p), password=new).status == 303
            assert p.request.get(origin + "/admin/accounts").status == 401
            assert login(p, name, new) == 303
            assert show(p, "/admin/accounts") == 200

        owner = page()
        assert show(owner, "/admin/accounts") == 401
        assert owner.locator("aside").count() == 0
        assert show(owner, "/admin/login") == 200
        assert owner.locator("aside").count() == 0
        expect(dashboard_brand(owner)).to_have_count(0)
        assert owner.request.get(origin + "/admin").status == 401
        assert owner.request.post(origin + "/admin/login", form={"login_id": "root"}).status == 403
        owner.keyboard.press("Tab")
        expect(owner.get_by_role("link", name="本文へ移動")).to_be_focused()
        owner.keyboard.press("Enter")
        owner.keyboard.press("Tab")
        expect(owner.get_by_label("管理者ID")).to_be_focused()
        owner.keyboard.type("root")
        owner.keyboard.press("Tab")
        owner.keyboard.type(root_temp)
        owner.keyboard.press("Enter")
        expect(owner.get_by_role("heading", name="初回パスワード変更")).to_be_visible()
        expect(dashboard_brand(owner)).to_have_count(0)
        assert owner.request.get(origin + "/admin").status == 403
        owner.get_by_label("新しいパスワード", exact=False).fill("short")
        owner.get_by_role("button", name="変更して再ログイン").click()
        expect(owner.get_by_role("alert")).to_be_focused()
        assert show(owner, "/admin/login") == 200
        if bcrypt_only:
            expect(owner.get_by_label("新しいパスワード", exact=False)).to_have_accessible_name(re.compile("72バイト以内"))
            rejected = post(owner, "/admin/password/change", csrf(owner), password=boundary + "x")
            assert rejected.status == 422 and "72バイト以内" in rejected.text()
        owner.get_by_label("新しいパスワード", exact=False).fill(root_pw)
        owner.get_by_role("button", name="変更して再ログイン").click()
        assert login(owner, "root", root_pw) == 303
        assert show(owner, "/admin") == 200
        assert owner.url.endswith("/admin")
        owner.get_by_role("link", name="管理者アカウント管理").click()
        assert owner.locator("html").evaluate("el => el.scrollWidth <= innerWidth")
        cookies = owner.context.cookies()
        assert {c["name"] for c in cookies} == {"__Host-workbooks-admin", "__Host-workbooks-admin-csrf"}
        assert all(c["secure"] and c["httpOnly"] and c["sameSite"] == "Strict" and c["expires"] == -1 for c in cookies)
        assert owner.request.get(origin + "/admin/register").status == 404
        member = page()
        member.context.add_cookies([{"url": origin, "name": "cw_member",
                                     "value": json.loads((directory / "members.json").read_text())["owner"]}])
        assert show(member, "/account/settings") == 200
        member_csrf = csrf(member)
        assert post(owner, "/admin/logout", member_csrf).status == 403
        assert show(member, "/admin/accounts") == 401
        assert login(member, "root", root_pw) == 303
        assert show(member, "/admin/accounts") == 200
        assert post(member, "/admin/logout", csrf(member)).status == 303
        assert show(member, "/account/settings") == 200
        assert sql(container, "SELECT COUNT(*) FROM admin_sessions WHERE revoked_at IS NULL "
                   "AND expires_at=authenticated_at+INTERVAL 8 HOUR").strip() == "1"
        assert owner.request.get(origin + "/account/settings").status == 401
        assert owner.request.post(origin + "/admin/logout", form={"_csrfToken": "invalid"}).status == 403
        assert action(owner, "disable", root_pw, "root").status == 409
        assert action(owner, "add", "incorrect", "worker").status == 401
        sql(container, "CREATE TRIGGER dev015_audit_fault BEFORE INSERT ON admin_audit_logs FOR EACH ROW "
            "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='isolated audit fault'")
        try:
            assert action(owner, "add", root_pw, "rollback").status == 503
        finally:
            sql(container, "DROP TRIGGER dev015_audit_fault")
        assert sql(container, "SELECT COUNT(*) FROM admins WHERE login_id='rollback'").strip() == "0"
        form = owner.locator('form[action="/admin/accounts/actions/add"]')
        form.get_by_label("対象の管理者ID").fill("worker")
        trigger = form.get_by_role("button", name="管理者追加")
        expect(owner.locator('main input[type="password"]:visible')).to_have_count(2)  # Password change only.
        expect(owner.locator('#admin-reauth')).to_have_count(1)
        trigger.focus()
        owner.keyboard.press("Enter")
        dialog = owner.get_by_role("dialog", name="操作の再認証")
        expect(dialog).to_contain_text("worker")
        dialog.get_by_label("操作理由").select_option("assignment")
        dialog.get_by_label("現在のパスワード").fill(root_pw)
        owner.keyboard.press("Escape")
        expect(dialog).not_to_be_visible()
        expect(trigger).to_be_focused()
        expect(form.get_by_label("対象の管理者ID")).to_have_value("worker")
        assert sql(container, "SELECT COUNT(*) FROM admins WHERE login_id='worker'").strip() == "0"
        reset = owner.get_by_role("button", name="仮パスワード再発行")
        owner.locator("#reset-login").fill("root")
        reset.click()
        expect(dialog).to_contain_text("root")
        expect(dialog.get_by_label("現在のパスワード")).to_have_value("")
        expect(dialog.get_by_label("操作理由")).to_have_value("")
        dialog.get_by_role("button", name="キャンセル").click()
        trigger.click()
        dialog.get_by_label("操作理由").select_option("assignment")
        dialog.get_by_label("現在のパスワード").fill(root_pw)
        dialog.get_by_role("button", name="管理者追加").click()
        assert owner.locator("aside").count() == 0
        temp = owner.locator("code").inner_text()
        assert re.fullmatch(r"[0-9a-f]{48}", temp)
        owner.get_by_role("link", name="管理者アカウント管理へ").click()
        assert temp not in owner.locator("main").inner_text()
        assert sql(container, "SELECT temporary_password_expires_at=created+INTERVAL 24 HOUR FROM admins "
                   "WHERE login_id='worker'").strip() == "1"
        worker, worker_pw = page(), token_hex(24)
        activate(worker, "worker", temp, worker_pw)
        expect(worker.locator('[data-admin-reauth]')).to_have_count(0)
        failed_script = owner.context.new_page()
        failed_script.route("**/js/admin-reauth.js*", lambda route: route.abort())
        assert show(failed_script, "/admin/accounts") == 200
        expect(failed_script.get_by_role("button", name="管理者追加")).to_be_disabled()
        failed_script.close()
        check_dashboard_link(owner, 1280, 800, keyboard=True)
        check_dashboard_link(worker, 390, 844)
        check_menu(owner)
        check_menu(worker)
        verify_required_badges(origin, container, owner, root_pw, page())
        verify_categories(origin, container, owner, root_pw, worker, page())
        assert show(owner, "/admin/accounts") == 200
        catalog_manager, catalog_pw = page(), token_hex(24)
        activate(catalog_manager, "catalog-manager", issued(action(owner, "add", root_pw, "catalog-manager")), catalog_pw)
        verify_catalog(origin, container, catalog_manager, catalog_pw, page())
        verify_materials(origin, container, worker, worker_pw, page())
        verify_operations(origin, container, member, worker, page(), worker_pw)
        verify_certifications(origin, container, owner, root_pw, worker, page(), member)
        verify_import(origin, container, directory, worker, owner)
        verify_publication(origin, container, worker, worker_pw, page(), directory)
        verify_content(origin, container, directory, worker, worker_pw, page(), owner, root_pw)
        expect(worker.get_by_role("heading", name="管理者一覧")).to_have_count(0)
        for operation in ["add", "disable", "reset"]:
            assert action(worker, operation, worker_pw, "root").status == 403
        other = page()
        assert login(other, "worker", worker_pw) == 303
        replay = page()
        replay.context.add_cookies(worker.context.cookies())
        assert post(worker, "/admin/logout", csrf(worker)).status == 303
        assert show(replay, "/admin/accounts") == 401
        assert show(worker, "/admin/accounts") == 401 and show(other, "/admin/accounts") == 200
        device = page()
        assert login(device, "worker", worker_pw) == 303
        new_pw = token_hex(24)
        assert post(other, "/admin/password/change", csrf(other), current=worker_pw, password=new_pw).status == 303
        assert show(other, "/admin/accounts") == 401 and show(device, "/admin/accounts") == 401
        assert login(worker, "worker", worker_pw) == 401 and login(worker, "worker", new_pw) == 303
        temp = issued(action(owner, "reset", root_pw, "worker"))
        assert show(worker, "/admin/accounts") == 401
        sql(container, "UPDATE admins SET temporary_password_expires_at=UTC_TIMESTAMP(6) WHERE login_id='worker'")
        assert login(worker, "worker", temp) == 401
        superseded = issued(action(owner, "reset", root_pw, "worker"))
        reset = issued(action(owner, "reset", root_pw, "worker"))
        assert login(worker, "worker", superseded) == 401
        activate(worker, "worker", reset, new_pw)
        # Exact expiry is denied. Just inside the idle window a successful read renews it.
        def adjust(set_clause):
            sql(container, "UPDATE admin_sessions s JOIN admins a ON a.id=s.admin_id SET " + set_clause
                + " WHERE a.login_id='worker' AND s.revoked_at IS NULL")

        adjust("last_accessed_at=UTC_TIMESTAMP(6)-INTERVAL 29 MINUTE")
        assert show(worker, "/admin/accounts") == 200
        adjust("last_accessed_at=UTC_TIMESTAMP(6)-INTERVAL 30 MINUTE")
        assert show(worker, "/admin/accounts") == 401
        assert login(worker, "worker", new_pw) == 303
        adjust("expires_at=UTC_TIMESTAMP(6)")
        assert show(worker, "/admin/accounts") == 401
        sql(container, "UPDATE admin_audit_logs SET created=created-INTERVAL 16 MINUTE WHERE action='password_failure'")
        for _ in range(5):
            assert login(worker, "worker", "incorrect") == 401
        assert login(worker, "worker", new_pw) == 401
        assert sql(container, "SELECT locked_until=modified+INTERVAL 15 MINUTE FROM admins "
                   "WHERE login_id='worker'").strip() == "1"
        assert sql(container, "SELECT status FROM admins WHERE login_id='worker'").strip() == "LOCKED"
        sql(container, "UPDATE admins SET locked_until=UTC_TIMESTAMP(6) WHERE login_id='worker'")
        assert login(worker, "worker", new_pw) == 303
        assert action(owner, "disable", root_pw, "worker").status == 303
        assert show(worker, "/admin/accounts") == 401 and login(worker, "worker", new_pw) == 401
        second, second_pw = page(), token_hex(24)
        activate(second, "second", issued(action(owner, "add", root_pw, "second", "OWNER")), second_pw)
        # Submit both self-disables concurrently on separate connections. Exactly one OWNER survives.
        barrier = threading.Barrier(2)
        def race(args):
            cookie, data = args
            request = urllib.request.Request(origin + "/admin/accounts/actions/disable", data=data,
                                             headers={"Cookie": cookie})
            barrier.wait(timeout=10)
            try:
                with urllib.request.urlopen(request, context=ssl.create_default_context(cafile=directory / "cert.pem")) as r:
                    return r.status
            except urllib.error.HTTPError as e:
                return e.code

        requests = []
        for p, name, secret in [(owner, "root", root_pw), (second, "second", second_pw)]:
            header = "; ".join(c["name"] + "=" + c["value"] for c in p.context.cookies())
            requests.append((header, urllib.parse.urlencode({"current": secret, "login_id": name,
                                                              "_csrfToken": csrf(p), "reason": "assignment"}).encode()))
        with ThreadPoolExecutor(2) as pool:
            statuses = sorted(pool.map(race, requests))
        assert statuses == [200, 409], statuses  # successful self-disable ends on the login screen
        active = sql(container, "SELECT login_id FROM admins WHERE role='OWNER' AND status='ACTIVE'").strip()
        assert active in ("root", "second")
        old = owner if active == "root" else second
        recovery = cli("recover", active)
        assert show(old, "/admin/accounts") == 401
        recovered_pw = "花鳥風月" * 2 + token_hex(24)
        activate(old, active, recovery, recovered_pw)
        assert login(page(), active, recovered_pw + "x") == 401
        assert action(old, "add", recovered_pw + "x", "overlong").status == 401
        assert sql(container, "SELECT COUNT(*) FROM admin_sessions WHERE expires_at>authenticated_at+INTERVAL 8 HOUR").strip() == "0"
        audit = sql(container, "SELECT action,result,admin_id,target_id,details FROM admin_audit_logs")
        for operation in ("init", "login", "logout", "add", "disable", "reset", "change", "recover"):
            assert operation + "\tOK" in audit
        assert sql(container, "SELECT COUNT(*) FROM admin_audit_logs l JOIN admins a ON l.target_id=a.id "
                   "WHERE l.action='init' AND l.result='OK' AND a.login_id='root'").strip() == "1"
        assert "assignment" in audit
        assert "DENIED" in audit and all(value not in audit for value in (recovery, root_pw, root_temp, reset, new_pw))
        assert show(old, "/admin/accounts") == 200
        scheduler, scheduler_pw = page(), token_hex(24)
        scheduler_temp = issued(action(old, "add", recovered_pw, "scheduler", "OWNER"))
        activate(scheduler, "scheduler", scheduler_temp, scheduler_pw)
        assert show(scheduler, "/admin/accounts") == 200
        bulk_owner, bulk_pw = page(), token_hex(24)
        bulk_temp = issued(action(scheduler, "add", scheduler_pw, "bulk-approval-owner", "OWNER"))
        activate(bulk_owner, "bulk-approval-owner", bulk_temp, bulk_pw)
        verify_bulk(origin, container, catalog_manager, catalog_pw, old, recovered_pw, page())
        verify_integrated(origin, container, scheduler, scheduler_pw, catalog_manager, page(),
                          directory / "cert.pem", bulk_owner, bulk_pw)
        verify_workspace(origin, container, old, catalog_manager, page())
        secrets = [recovery, root_pw, root_temp, reset, new_pw, temp, superseded, scheduler_temp, scheduler_pw,
                   bulk_temp, bulk_pw, next(c["value"] for c in cookies if c["name"] == "__Host-workbooks-admin")]
        for log in [directory / "server.log", *Path("logs").glob("*.log")]:
            contents = log.read_bytes()
            assert all(secret.encode() not in contents for secret in secrets), "Credential found in application log"
        browser.close()
        print("PASS DEV-015 TLS/Chromium, CLI, role isolation, deadlines, concurrent OWNER protection and audit")


def verify_guest(origin, container, executable, directory, pin):
    temporary = (directory / "release-admin").read_text().strip()
    password = token_hex(24)
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=executable,
            args=["--no-sandbox", "--ignore-certificate-errors-spki-list=" + pin])
        owner = browser.new_context(ignore_https_errors=True).new_page()

        def submit(path, expected_status, **fields):
            csrf = owner.locator("input[name=_csrfToken]").first.input_value()
            response = owner.request.post(origin + path, form=fields | {"_csrfToken": csrf}, max_redirects=0)
            assert response.status == expected_status, (path, response.status, response.text()[:300])

        response = owner.goto(origin + "/admin/login")
        assert response.ok, (response.status, response.text()[:400])
        submit("/admin/login", 303, login_id="release-owner", password=temporary)
        assert owner.goto(origin + "/admin/login").ok
        submit("/admin/password/change", 303, password=password)
        assert owner.goto(origin + "/admin/login").ok
        submit("/admin/login", 303, login_id="release-owner", password=password)
        for path in ("/admin", "/admin/accounts", "/admin/certifications", "/admin/exam-versions",
                     "/admin/questions", "/admin/imports", "/admin/quality"):
            response = owner.goto(origin + path)
            assert response.ok, (path, response.status, response.text()[:250])
            assert owner.locator('aside a[href="/admin/members"], aside a[href="/admin/question-reports"]').count() == 0
        assert owner.goto(origin + "/admin/aut-production?tab=settings").ok
        submit("/admin/aut-production/resume", 303, expected="0", current=password)
        assert owner.goto(origin + "/admin/aut-production?tab=settings").ok
        submit("/admin/aut-production/stop", 303, expected="1")
        assert owner.goto(origin + "/admin/aut-production").ok
        assert sql(container, "SELECT COUNT(*) FROM admin_audit_logs "
                   "WHERE target_type='aut_system_settings' AND result='OK'").strip() == "2"
        for path in ("/admin/members", "/admin/question-reports", "/admin/members/1"):
            assert owner.request.get(origin + path).status == 404
            assert owner.request.post(origin + path, form={"current": password}).status == 404
        assert owner.goto(origin + "/admin/accounts").ok
        submit("/admin/accounts/actions/add", 401, current="wrong", login_id="guest-release-admin", role="ADMIN",
               reason="assignment")
        submit("/admin/accounts/actions/add", 200, current=password, login_id="guest-release-admin", role="ADMIN",
               reason="assignment")
        assert owner.goto(origin + "/admin").ok
        assert "未対応報告" not in owner.locator("main").inner_text()
        assert sql(container, "SELECT COUNT(*) FROM admin_audit_logs WHERE action='add' AND result='OK'").strip() == "1"
        base = origin + "/admin/api/v1/imports"
        assert owner.goto(origin + "/admin/categories/create").ok
        submit("/admin/categories/create", 422, code="ai-example", name="AI（例）", status="DRAFT",
               sort_order="0", icon_key="unknown", reason="correction", current=password)
        assert owner.goto(origin + "/admin/categories/create").ok
        submit("/admin/categories/create", 303, code="ai-example", name="AI（例）", status="DRAFT",
               sort_order="0", icon_key="ai", reason="correction", current=password)
        verify_guest_certifications(origin, container, owner, password)
        assert owner.goto(origin + "/admin/imports").ok
        csrf = owner.locator("input[name=_csrfToken]").first.input_value()
        headers = {"X-CSRF-Token": csrf}
        sample = json.loads(Path("resources/content/genai-example.json").read_text())
        image = "images/fixture.png"
        sample["manifest"]["files"].append(image)
        sample["manifest"]["expected_counts"]["media_assets"] = 1
        sample["media_assets"] = [{"code": "import-figure", "file": image, "rights_notes": "隔離試験用",
                                   "alt_text": "隔離試験用の図"}]
        archive = io.BytesIO()
        with zipfile.ZipFile(archive, "w") as package:
            package.writestr("content.json", json.dumps(sample).encode())
            package.writestr(image, Path("webroot/img/questions/dev007-diagram.png").read_bytes())
        response = owner.request.post(base + "/validate", headers=headers,
            multipart={"file": {"name": "content.zip", "mimeType": "application/zip", "buffer": archive.getvalue()}})
        assert response.ok, response.text()
        batch = response.json()["data"]
        assert batch["status"] == "VALIDATED"
        commit = owner.request.post(base + "/" + batch["batch_id"] + "/commit", headers=headers,
            data={"operation_id": uuid4(), "package_hash": batch["package_hash"]})
        assert commit.ok and commit.json()["data"]["status"] == "COMMITTED", commit.text()
        exam, cert = sql(container, "SELECT e.id,c.id FROM exam_versions e JOIN certifications c ON c.id=e.certification_id "
                         "WHERE c.code='sample-ai' AND e.code='2026'").split()
        assert owner.goto(origin + f"/admin/exam-versions?cert={cert}&id={exam}").ok
        basic_form = owner.locator('form[action$="/actions/edit-exam"]')
        basic_fields = basic_form.evaluate("f => Object.fromEntries(new FormData(f))")
        assert owner.request.post(origin + basic_form.get_attribute("action"), form=basic_fields | {
            "reason": "correction", "current": password,
        }, max_redirects=0).status == 303
        assert sql(container, f"SELECT COUNT(*) FROM admin_audit_logs WHERE action='edit-exam' AND result='OK' "
                              f"AND target_type='exam_versions' AND target_id={exam}").strip() == "1"
        path = f"/admin/catalog/{cert}/{exam}/materials"
        saved = edit_catalog(owner, origin, path, {
            "code": "guest-release-book", "fields[title]": "ゲスト公開の隔離教材", "fields[material_type]": "REFERENCE",
            "offer_enabled": "1", "offer[provider]": "rakuten", "offer[affiliate_html]": RAKUTEN_HTML,
            "offer[checked_at]": datetime.now(timezone.utc).date().isoformat(),
        }, password)
        assert saved.status == 303, saved.text()
        assert owner.goto(origin + "/admin").ok
        assert sql(container, "SELECT COUNT(*) FROM materials WHERE code='guest-release-book'").strip() == "0"
        assert sql(container, "SELECT COUNT(*) FROM catalog_import_items WHERE item_key LIKE '%:guest-release-book' "
                              "AND status='DRAFT'").strip() == "1"

        image_path = f"/admin/catalog/{cert}/{exam}/images"
        assert owner.goto(origin + image_path).ok
        image_form = owner.locator('form[enctype="multipart/form-data"]')
        image_token = image_form.locator('input[name="_csrfToken"]').input_value()
        picture = Path("webroot/img/questions/dev007-diagram.png").read_bytes()
        uploaded = owner.request.post(origin + image_path, max_redirects=0, multipart={
            "_csrfToken": image_token, "operation": "upload", "code": "guest-catalog-cover",
            "alt_text": "隔離の教材画像", "rights_notes": "隔離試験の許諾", "rights_confirmed": "1",
            "reason": "rights", "current": password,
            "image": {"name": "fixture.png", "mimeType": "image/png", "buffer": picture},
        })
        assert uploaded.status == 303, uploaded.text()
        assert owner.request.get(origin + "/admin/catalog/images/guest-catalog-cover").body() == picture
        assert owner.goto(origin + "/admin").ok

        learner = browser.new_context(ignore_https_errors=True).new_page()
        verify_publication(origin, container, owner, password, learner, directory, guest_release=True)
        verify_guest_bulk(origin, container, owner, password)
        learner.context.add_cookies([{"name": "cw_member", "value": "f" * 64, "url": origin}])
        assert learner.goto(origin + "/privacy").ok
        for choice in ("同意しない", "同意する", "同意しない"):
            learner.get_by_role("radio", name=choice, exact=True).check()
            learner.get_by_role("button", name="設定を保存").click()
            expect(learner.locator("#analytics-current")).to_have_text(choice)
        assert learner.request.get(origin + "/analytics/frame").status == 404
        browser.close()
        print("GUEST02 PASS: administrator login, password change, reauthentication, audit and closed member routes")


if __name__ == "__main__":
    backend, container, executable, root = sys.argv[1:]
    directory = Path(root)
    fixture_headers = ("x-aut006-fixture",) if os.environ.get("AUT006_PUBLICATION") == "1" else (
        "x-catalog-fixture-revoked",
    )
    web, pin = proxy.tls_proxy(directory, int(backend), fixture_headers)
    threading.Thread(target=web.serve_forever, daemon=True).start()
    try:
        if os.environ.get("AUT006_PUBLICATION") == "1":
            run = verify_aut
        else:
            run = verify_guest if os.environ.get("DEV021_GUEST_RELEASE") == "1" else verify
        run(f"https://127.0.0.1:{web.server_port}", container, executable, directory, pin)
    finally:
        web.shutdown()
        web.server_close()
