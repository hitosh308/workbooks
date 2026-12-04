"""Exercise the real account, learning and replay admission paths with an isolated ledger."""
from base64 import b64encode
from hashlib import sha256
from hmac import new as hmac_new
from urllib.parse import parse_qs, urlencode, urlparse
from concurrent.futures import ThreadPoolExecutor
import fcntl
import json
import os
from pathlib import Path
import subprocess
import sys
from time import sleep
from uuid import uuid4

from playwright.sync_api import sync_playwright

from browser import sql


def run(origin, container, executable, fixtures):
    tokens = json.loads(Path(fixtures).read_text())
    incarnation = sql(container, "SELECT incarnation_uuid FROM members WHERE email='changed@example.invalid'").strip()
    subject = sql(container, "SELECT google_sub FROM members WHERE email='changed@example.invalid'").strip()
    checksum = "CHECKSUM TABLE members, member_sessions, member_consents, learning_sessions, answers EXTENDED"
    operation = str(uuid4())
    now = int(sql(container, "SELECT UNIX_TIMESTAMP()").strip())
    env = os.environ
    worker = Path(__file__).resolve().parents[1] / "Deletion" / "transition.php"
    command = ["php", str(worker), env["WITHDRAWAL_ADMISSION_OBJECTS"], env["WITHDRAWAL_ADMISSION_WITNESS"]]
    root = Path(env["WITHDRAWAL_ADMISSION_ROOT"])
    witness = Path(env["WITHDRAWAL_ADMISSION_WITNESS"], "latest")
    generation_lock = root / f"generation-{incarnation}.lock"

    def ledger(action, **fields):
        data = {"action": action, "generation": incarnation, "operation": operation,
                "authenticated": now - 1, "expires": now + 298, "now": now} | fields
        result = subprocess.run(command, input=json.dumps(data) + "\n", text=True,
                                capture_output=True, timeout=10, check=True)
        return json.loads(result.stdout)

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=executable, args=["--no-sandbox"])

        def page(token=None):
            context = browser.new_context()
            if token is not None:
                context.add_cookies([{"name": "cw_member", "value": token, "url": origin}])
            return context.new_page()

        owner, device, control, guest = (page(tokens[key]) for key in ("owner", "device", "other", "owner"))
        guest.context.clear_cookies()
        assert owner.goto(origin + "/account/settings").status == 200
        assert device.goto(origin + "/mypage").status == 200
        assert control.goto(origin + "/account/settings").status == 200
        assert guest.goto(origin + "/questions/practice-example-1").status == 200

        snapshot = ledger("inspect")
        assert snapshot["access"] == "absent"
        assert ledger("prepare", root=snapshot["root"]) is True
        prepared = ledger("inspect")
        assert prepared["access"] == "prepared"
        assert owner.request.get(origin + "/account/settings").status == 200

        # Use a distinct network connection while the isolated writer owns the same generation lock.
        from urllib.error import HTTPError
        from urllib.request import Request, urlopen

        def request_settings():
            request = Request(origin + "/account/settings", headers={"Cookie": f"cw_member={tokens['device']}"})
            try:
                with urlopen(request, timeout=8) as response:
                    return response.status
            except HTTPError as error:
                return error.code

        with ThreadPoolExecutor(max_workers=1) as pool:
            with generation_lock.open("rb") as locked:
                fcntl.flock(locked, fcntl.LOCK_EX)
                waiting = pool.submit(request_settings)
                sleep(0.2)
                assert not waiting.done()
                assert ledger("pending", root=prepared["root"]) is True
            assert waiting.result(timeout=8) == 403

        pending = ledger("inspect")
        before = sql(container, checksum)
        signin = page()
        signin.goto(origin + "/account/login")
        login_fields = signin.locator('form[action="/account/login/start"]').evaluate(
            "form => Object.fromEntries(new FormData(form))"
        )
        start = signin.request.post(origin + "/account/login/start", form=login_fields, max_redirects=0)
        assert start.status == 303
        query = {key: values[0] for key, values in parse_qs(urlparse(start.headers["location"]).query).items()}
        code = b64encode(json.dumps({
            "mode": "success", "sub": subject, "email": "changed@example.invalid",
            "nonce": query["nonce"], "challenge": query["code_challenge"],
        }).encode()).decode()
        callback = query["redirect_uri"] + "?" + urlencode({"code": code, "state": query["state"]})
        assert signin.request.get(callback, max_redirects=0).status == 403
        assert not any(cookie["name"] == "cw_member" for cookie in signin.context.cookies())
        assert pending["access"] == "pending"
        sid = "a0000000-0000-4000-8000-000000000011"
        reads = [
            "/account/settings", "/account/withdrawal", "/mypage", "/mypage/history", "/review",
            "/review/bookmarks", "/mock-test/setup", "/practice/setup", "/questions/practice-example-1",
            f"/practice/{sid}", f"/practice/{sid}/explanation/1", f"/practice/{sid}/media/1/test",
            f"/mock-test/{sid}/result", "/api/v1/review/summary", f"/api/v1/learning-sessions/{sid}",
            f"/api/v1/history-migrations/{sid}", "/api/v1/history-migrations/preview",
        ]
        for path in reads:
            response = owner.request.get(origin + path, max_redirects=0)
            assert response.status == 403, (path, response.status)
        for verb, path in [
            ("POST", "/account/logout"), ("POST", "/account/withdrawal/reauth"),
            ("POST", "/account/withdrawal/confirm"), ("POST", "/api/v1/operation-contexts"),
            ("POST", f"/api/v1/learning-sessions/{sid}/answers"), ("PUT", f"/api/v1/learning-sessions/{sid}/drafts/1"),
            ("POST", f"/api/v1/learning-sessions/{sid}/submit"), ("PUT", "/api/v1/bookmarks/practice-example-1"),
            ("PUT", "/api/v1/learning-preferences/practice"), ("PUT", "/api/v1/analytics-consent"),
        ]:
            response = device.request.fetch(origin + path, method=verb, data={}, max_redirects=0)
            assert response.status == 403, (path, response.status)
        assert control.request.get(origin + "/account/settings").status == 200
        assert guest.request.get(origin + "/questions/practice-example-1").status == 200
        assert ledger("authorize", root=pending["root"], version=pending["pending"]) is True
        assert owner.request.get(origin + "/account/settings").status == 403
        assert sql(container, checksum) == before

        # Construct a signed COMPLETED fixture explicitly without invoking the production transition service.
        def signed_object(kind, data):
            body = json.dumps([1, "fixture", "withdrawals", kind, 1, data], separators=(",", ":"))
            mac = hmac_new(bytes.fromhex(env["WITHDRAWAL_ADMISSION_KEY"]), body.encode(), sha256).hexdigest()
            envelope = json.dumps([body, mac], separators=(",", ":")).encode()
            digest = sha256(envelope).hexdigest()
            Path(env["WITHDRAWAL_ADMISSION_OBJECTS"], digest).write_bytes(envelope)
            return digest

        authorized = ledger("inspect")
        completed_record = authorized["record"][:]
        completed_record[2] = "COMPLETED"
        parent = authorized["root"]
        next_version = parent[2] + 1
        digest = signed_object("record", completed_record)
        completed_root = signed_object("root", [next_version, parent, {incarnation: digest}, []])
        witness.write_text(json.dumps(["fixture", "withdrawals", next_version, completed_root, 1]))
        assert ledger("inspect")["access"] == "completed"
        assert owner.request.get(origin + "/account/settings").status == 403
        assert control.request.get(origin + "/account/settings").status == 200

        saved = witness.read_bytes()
        try:
            witness.unlink()
            assert control.request.get(origin + "/account/settings").status == 503
            assert owner.request.get(origin + "/account/settings").status == 503
            assert guest.request.get(origin + "/questions/practice-example-1").status == 200
        finally:
            witness.write_bytes(saved)
        root_object = Path(env["WITHDRAWAL_ADMISSION_OBJECTS"], completed_root)
        root_bytes = root_object.read_bytes()
        root_object.write_bytes(b"invalid")
        assert control.request.get(origin + "/account/settings").status == 503
        root_object.write_bytes(root_bytes)
        (root / "publication").write_text("closed")
        assert control.request.get(origin + "/account/settings").status == 503
        assert guest.request.get(origin + "/questions/practice-example-1").status == 503
        browser.close()
    print("STEP3-C PASS: admission, maintenance gate, pending/authorized, two devices and control actors")


if __name__ == "__main__":
    run(*sys.argv[1:])
