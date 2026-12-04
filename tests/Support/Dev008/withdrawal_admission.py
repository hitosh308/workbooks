"""Exercise the real account, learning and replay admission paths with an isolated ledger."""
from base64 import b64encode
from hashlib import sha256
from hmac import new as hmac_new
from urllib.error import HTTPError
from urllib.parse import parse_qs, urlencode, urlparse
from urllib.request import Request, urlopen
from concurrent.futures import ThreadPoolExecutor
import fcntl
import json
import os
from pathlib import Path
import subprocess
import sys
from time import monotonic, sleep
from uuid import uuid4

from playwright.sync_api import sync_playwright

from browser import api_request, mysql, signed_update, sql


def complete_fixture(env, authorized, incarnation):
    """Construct a test-only signed COMPLETED witness without invoking a production transition."""
    def signed_object(kind, data):
        body = json.dumps([1, "fixture", "withdrawals", kind, 1, data], separators=(",", ":"))
        mac = hmac_new(bytes.fromhex(env["WITHDRAWAL_ADMISSION_KEY"]), body.encode(), sha256).hexdigest()
        envelope = json.dumps([body, mac], separators=(",", ":")).encode()
        digest = sha256(envelope).hexdigest()
        Path(env["WITHDRAWAL_ADMISSION_OBJECTS"], digest).write_bytes(envelope)
        return digest

    completed_record = authorized["record"][:]
    completed_record[2] = "COMPLETED"
    parent = authorized["root"]
    next_version = parent[2] + 1
    digest = signed_object("record", completed_record)
    completed_root = signed_object("root", [next_version, parent, {incarnation: digest}, []])
    Path(env["WITHDRAWAL_ADMISSION_WITNESS"], "latest").write_text(
        json.dumps(["fixture", "withdrawals", next_version, completed_root, 1])
    )
    return completed_root


def run(origin, container, executable, fixtures):
    tokens = json.loads(Path(fixtures).read_text())
    incarnation = sql(container, "SELECT incarnation_uuid FROM members WHERE email='changed@example.invalid'").strip()
    subject = sql(container, "SELECT google_sub FROM members WHERE email='changed@example.invalid'").strip()
    checksum = ("CHECKSUM TABLE members, member_sessions, member_consents, learning_sessions, "
                "answers, operation_receipts, history_migrations EXTENDED")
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

        def start_google(signin, google_subject, email):
            signin.goto(origin + "/account/login")
            login_fields = signin.locator('form[action="/account/login/start"]').evaluate(
                "form => Object.fromEntries(new FormData(form))"
            )
            start = signin.request.post(origin + "/account/login/start", form=login_fields, max_redirects=0)
            assert start.status == 303
            query = {key: values[0] for key, values in parse_qs(urlparse(start.headers["location"]).query).items()}
            code = b64encode(json.dumps({
                "mode": "success", "sub": google_subject, "email": email,
                "nonce": query["nonce"], "challenge": query["code_challenge"],
            }).encode()).decode()
            return query["redirect_uri"] + "?" + urlencode({"code": code, "state": query["state"]})

        def google_callback(signin, google_subject, email):
            return signin.request.get(start_google(signin, google_subject, email), max_redirects=0)

        fresh = page()
        assert google_callback(fresh, "admission-new-fixture", "new@example.invalid").status == 303
        assert not any(cookie["name"] == "cw_member" for cookie in fresh.context.cookies())
        assert fresh.goto(origin + "/account/login").status == 200
        fresh.get_by_role("button", name="同意して続ける").click()
        assert fresh.goto(origin + "/account/settings").status == 200

        pending_signup = page()
        assert google_callback(pending_signup, "admission-pending-fixture", "pending@example.invalid").status == 303
        assert pending_signup.goto(origin + "/account/login").ok
        stale_form = pending_signup.locator('form[action="/account/login/consent"]')
        assert stale_form.count() == 1

        # Each mutation is accepted first with a real target, CSRF and signed operation context.
        def allowed_cases():
            setup = "/practice/setup?certification_code=sample-ai&exam_version_code=2026"
            assert owner.goto(origin + setup).ok
            actor = owner.locator("input[name=actor]").input_value()
            intent = {"certification_code": "sample-ai", "exam_version_code": "2026", "mode": "SINGLE_QUESTION",
                      "question_code": "practice-example-1", "question_count": 1, "operation_id": str(uuid4())}
            cases = []

            def accept(method, path, payload=None):
                headers, failure = signed_update(owner.context, origin, path, method, payload, actor)
                assert failure is None, path
                response = owner.request.fetch(origin + "/api/v1" + path, method=method,
                                               headers=headers, data=payload, max_redirects=0)
                assert response.ok, (path, response.status)
                cases.append((method, "/api/v1" + path, payload, headers))
                return response.json()["data"]

            started = accept("POST", "/learning-sessions", intent)
            sid = started["session_id"]
            path = f"/learning-sessions/{sid}"
            item = accept("GET", path + "/items/1")["item"]
            accept("GET", path)
            accept("POST", path + "/answers", {
                "position": 1, "revision": started["revision"], "answer_id": str(uuid4()),
                "confidence": "HIGH", "selected_choice_ids": [item["choices"][0]["id"]],
            })
            for method in ("PUT", "DELETE"):
                accept(method, "/bookmarks/practice-example-1", {"operation_id": str(uuid4())})
            for route in ("/account/settings", "/mypage", "/mypage/history", "/questions/practice-example-1", setup):
                response = owner.request.get(origin + route, max_redirects=0)
                assert response.status == 200, (route, response.status)
                cases.append(("GET", route, None, {}))

            return actor, intent, sid, cases

        snapshot = ledger("inspect")
        assert snapshot["access"] == "absent"
        _, _, _, absent_cases = allowed_cases()
        assert ledger("prepare", root=snapshot["root"]) is True
        prepared = ledger("inspect")
        assert prepared["access"] == "prepared"
        actor, intent, sid, prepared_cases = allowed_cases()
        headers, failure = signed_update(owner.context, origin, "/learning-sessions", "POST", intent, actor)
        assert failure is None

        fresh_intent = intent | {"operation_id": str(uuid4())}
        fresh_session = api_request(owner.context, origin, "/learning-sessions", "POST", fresh_intent, actor)
        assert fresh_session.ok
        fresh_data = fresh_session.json()["data"]
        fresh_sid = fresh_data["session_id"]
        item = api_request(owner.context, origin, f"/learning-sessions/{fresh_sid}/items/1", actor=actor)
        assert item.ok
        fresh_answer = {"position": 1, "revision": fresh_data["revision"], "answer_id": str(uuid4()),
                        "confidence": "HIGH", "selected_choice_ids": [item.json()["data"]["item"]["choices"][0]["id"]]}
        fresh_writes = []
        for path, method, payload in (
            (f"/learning-sessions/{fresh_sid}/answers", "POST", fresh_answer),
            ("/bookmarks/practice-example-1", "PUT", {"operation_id": str(uuid4())}),
        ):
            signed, error = signed_update(owner.context, origin, path, method, payload, actor)
            assert error is None
            fresh_writes.append((method, "/api/v1" + path, payload, signed))

        # Hold the real member row so a request takes the generation lock and then waits on MySQL.
        browser_cookies = "; ".join(f"{item['name']}={item['value']}" for item in owner.context.cookies())
        mysql_lock = subprocess.Popen(mysql(container), stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True)
        try:
            mysql_lock.stdin.write(
                f"START TRANSACTION; SELECT id FROM members WHERE incarnation_uuid='{incarnation}' FOR UPDATE;\n"
            )
            mysql_lock.stdin.flush()
            assert mysql_lock.stdout.readline().strip().isdigit()

            def replay_intent():
                replay_headers = headers | {"Cookie": browser_cookies,
                                             "Content-Type": "application/json"}
                request = Request(origin + "/api/v1/learning-sessions", json.dumps(intent).encode(), replay_headers)
                with urlopen(request, timeout=10) as response:
                    return response.status

            def queue_pending():
                with generation_lock.open("rb") as locked:
                    fcntl.flock(locked, fcntl.LOCK_EX)
                    return ledger("pending", root=prepared["root"])

            with ThreadPoolExecutor(max_workers=2) as pool:
                replay = pool.submit(replay_intent)
                limit = monotonic() + 4
                with generation_lock.open("rb") as probe:
                    while True:
                        try:
                            fcntl.flock(probe, fcntl.LOCK_EX | fcntl.LOCK_NB)
                        except BlockingIOError:
                            break
                        fcntl.flock(probe, fcntl.LOCK_UN)
                        if replay.done():
                            raise AssertionError(("request failed before taking generation lock", replay.result()))
                        assert monotonic() < limit
                        sleep(0.01)
                writer = pool.submit(queue_pending)
                assert not writer.done() and not replay.done()
                mysql_lock.stdin.write("COMMIT;\n")
                mysql_lock.stdin.flush()
                assert replay.result(timeout=10) == 200
                assert writer.result(timeout=10) is True
        finally:
            mysql_lock.stdin.close()
            mysql_lock.wait(timeout=10)
            mysql_lock.stdout.close()
        pending = ledger("inspect")
        assert pending["access"] == "pending"
        assert pending_signup.reload().ok and stale_form.count() == 1
        stale_consent = stale_form.evaluate("form => new URLSearchParams(new FormData(form)).toString()") + "&consent=1"

        registrar = page()
        assert google_callback(registrar, "admission-race-fixture", "race@example.invalid").status == 303
        assert registrar.goto(origin + "/account/login").ok
        registration = registrar.locator('form[action="/account/login/consent"]').evaluate(
            "form => new URLSearchParams(new FormData(form)).toString()"
        ) + "&consent=1"
        registration_cookies = "; ".join(f"{cookie['name']}={cookie['value']}" for cookie in registrar.context.cookies())

        signin = page()
        assert google_callback(signin, subject, "changed@example.invalid").status == 403
        assert not any(cookie["name"] == "cw_member" for cookie in signin.context.cookies())
        assert pending["access"] == "pending"
        reads = [
            "/account/settings", "/account/withdrawal", "/mypage", "/mypage/history", "/review",
            "/review/bookmarks", "/mock-test/setup", "/practice/setup", "/questions/practice-example-1",
            f"/practice/{sid}", f"/practice/{sid}/explanation/1", f"/practice/{sid}/media/1/test",
            f"/mock-test/{sid}/result", f"/mock-test/{sid}", f"/mock-test/{sid}/explanation/1",
            f"/practice/{sid}/result", "/api/v1/review/summary", f"/api/v1/learning-sessions/{sid}",
            f"/api/v1/history-migrations/{sid}", "/api/v1/history-migrations/preview",
            "/account/history-migration", f"/account/history-migration/{sid}",
            f"/api/v1/learning-sessions/{sid}/items/1", f"/api/v1/learning-sessions/{sid}/result",
            "/mypage/statistics/sample-ai/2026",
        ]
        writes = [
            ("POST", "/account/logout"), ("POST", "/account/withdrawal/reauth"),
            ("POST", "/account/withdrawal/confirm"), ("POST", "/api/v1/operation-contexts"),
            ("POST", f"/api/v1/learning-sessions/{sid}/answers"), ("PUT", f"/api/v1/learning-sessions/{sid}/drafts/1"),
            ("POST", f"/api/v1/learning-sessions/{sid}/submit"), ("PUT", "/api/v1/bookmarks/practice-example-1"),
            ("PUT", "/api/v1/learning-preferences/practice"), ("PUT", "/api/v1/analytics-consent"),
            ("POST", "/learning"), ("POST", f"/learning/{sid}/answer"), ("POST", f"/learning/{sid}/pause"),
            ("POST", f"/learning/{sid}/resume"), ("POST", f"/learning/{sid}/terminate"),
            ("POST", f"/learning/{sid}/navigate"), ("POST", f"/learning/{sid}/draft"),
            ("POST", f"/learning/{sid}/submit"), ("DELETE", "/api/v1/bookmarks/practice-example-1"),
        ]
        migration = {"consent": True, "operation_id": str(uuid4()), "snapshot_id": str(uuid4())}

        def verify_valid_denial(status):
            for method, path, payload, request_headers in absent_cases + prepared_cases + fresh_writes:
                response = owner.request.fetch(origin + path, method=method, data=payload,
                                               headers=request_headers, max_redirects=0)
                assert response.status == status, (method, path, response.status, status)
                if path.startswith("/api/"):
                    assert response.json()["error"]["code"] == (
                        "ACCESS_DENIED" if status == 403 else "SERVICE_UNAVAILABLE"
                    )

        def verify_blocked(status):
            verify_valid_denial(status)
            for path in reads:
                response = owner.request.get(origin + path, headers={"X-Actor-Context": actor}, max_redirects=0)
                assert response.status == status, (path, response.status, status)
            for verb, path in writes:
                response = device.request.fetch(origin + path, method=verb, data={}, max_redirects=0)
                assert response.status == status, (path, response.status, status)

            for path, payload in (("/api/v1/learning-sessions", intent), ("/api/v1/history-migrations", migration)):
                response = owner.request.post(origin + path, data=payload, headers=headers, max_redirects=0)
                assert response.status == status, (path, response.status, status)

        verify_blocked(403)
        assert control.request.get(origin + "/account/settings").status == 200
        assert guest.request.get(origin + "/questions/practice-example-1").status == 200
        # Use a distinct network connection while the isolated writer owns the same generation lock.
        def request_settings():
            request = Request(origin + "/account/settings", headers={"Cookie": f"cw_member={tokens['device']}"})
            try:
                with urlopen(request, timeout=8) as response:
                    return response.status
            except HTTPError as error:
                return error.code

        def register():
            request = Request(origin + "/account/login/consent", data=registration.encode(), headers={
                "Cookie": registration_cookies, "Content-Type": "application/x-www-form-urlencoded",
            })
            with urlopen(request, timeout=8) as response:
                return response.status

        policy_lock = subprocess.Popen(mysql(container), stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True)
        try:
            policy_lock.stdin.write("START TRANSACTION; SELECT MIN(id) FROM policy_versions FOR UPDATE;\n")
            policy_lock.stdin.flush()
            assert policy_lock.stdout.readline().strip().isdigit()
            # Wait for the live HTTP registration to hold the witness while its DB transaction waits on the policy row.
            with ThreadPoolExecutor(max_workers=3) as pool, generation_lock.open("rb") as locked:
                fcntl.flock(locked, fcntl.LOCK_EX)
                registering = pool.submit(register)
                try:
                    with witness.with_name("lock").open("rb") as witness_lock:
                        limit = monotonic() + 1.5
                        while True:
                            try:
                                fcntl.flock(witness_lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
                            except BlockingIOError:
                                break
                            fcntl.flock(witness_lock, fcntl.LOCK_UN)
                            assert not registering.done() and monotonic() < limit
                            sleep(0.01)
                    waiting = pool.submit(request_settings)
                    authorizing = pool.submit(ledger, "authorize", root=pending["root"], version=pending["pending"])
                    sleep(0.15)
                    assert not registering.done() and not authorizing.done() and not waiting.done()
                finally:
                    policy_lock.stdin.write("COMMIT;\n")
                    policy_lock.stdin.flush()
                assert registering.result(timeout=8) == 200
                assert authorizing.result(timeout=8) is True
                fcntl.flock(locked, fcntl.LOCK_UN)
                assert waiting.result(timeout=8) == 403
        finally:
            policy_lock.stdin.close()
            policy_lock.wait(timeout=10)
            policy_lock.stdout.close()

        assert ledger("inspect")["access"] == "authorized"
        verify_blocked(403)
        assert sql(container, "SELECT COUNT(*) FROM members WHERE google_sub='admission-race-fixture'").strip() == "1"
        before = sql(container, checksum)
        response = pending_signup.request.post(
            origin + "/account/login/consent", data=stale_consent,
            headers={"Content-Type": "application/x-www-form-urlencoded"}, max_redirects=0,
        )
        assert response.status == 409
        assert pending_signup.reload().ok and stale_form.count() == 0
        assert not any(cookie["name"] == "cw_member" for cookie in pending_signup.context.cookies())
        assert sql(container, checksum) == before

        completed_root = complete_fixture(env, ledger("inspect"), incarnation)
        assert ledger("inspect")["access"] == "completed"
        verify_blocked(403)
        assert control.request.get(origin + "/account/settings").status == 200

        # The old anonymous signup needed a restart. Fresh registration is allowed after completion.
        assert google_callback(pending_signup, "admission-pending-fixture", "pending@example.invalid").status == 303
        assert pending_signup.goto(origin + "/account/login").ok
        pending_signup.get_by_role("button", name="同意して続ける").click()
        assert pending_signup.goto(origin + "/account/settings").status == 200

        fresh_during_fault = page()
        fault_callback = start_google(fresh_during_fault, "admission-unavailable-fixture", "unavailable@example.invalid")
        saved = witness.read_bytes()
        try:
            witness.unlink()
            assert control.request.get(origin + "/account/settings").status == 503
            verify_blocked(503)
            response = fresh_during_fault.request.get(fault_callback, max_redirects=0)
            assert response.status == 503
            assert not any(cookie["name"] == "cw_member" for cookie in fresh_during_fault.context.cookies())
            assert sql(container, "SELECT COUNT(*) FROM members WHERE google_sub='admission-unavailable-fixture'").strip() == "0"
            assert guest.request.get(origin + "/questions/practice-example-1").status == 200
        finally:
            witness.write_bytes(saved)
        root_object = Path(env["WITHDRAWAL_ADMISSION_OBJECTS"], completed_root)
        root_bytes = root_object.read_bytes()
        parked_object = root_object.with_name("parked-root")
        checksum_before_faults = sql(container, checksum)
        envelope = json.loads(root_bytes)
        invalid_signature = json.dumps([envelope[0], "0" * 64], separators=(",", ":")).encode()
        invalid_digest = sha256(invalid_signature).hexdigest()
        invalid_object = root_object.with_name(invalid_digest)
        invalid_object.write_bytes(invalid_signature)
        try:
            root_object.rename(parked_object)
            verify_valid_denial(503)
            parked_object.rename(root_object)

            root_object.write_bytes(b"invalid")
            verify_valid_denial(503)
            root_object.write_bytes(root_bytes)

            # The original signed root is authentic but cannot prove the current witness.
            latest = json.loads(saved)
            witness.write_text(json.dumps(latest[:3] + [snapshot["root"][3], latest[4]]))
            verify_valid_denial(503)

            witness.write_text(json.dumps(latest[:4] + [latest[4] + 1]))
            verify_valid_denial(503)

            witness.write_text(json.dumps(latest[:3] + [invalid_digest, latest[4]]))
            verify_valid_denial(503)
        finally:
            if parked_object.exists():
                parked_object.rename(root_object)
            root_object.write_bytes(root_bytes)
            witness.write_bytes(saved)
            invalid_object.unlink()
        original_mode = root.stat().st_mode & 0o777
        try:
            root.chmod(0o755)
            verify_valid_denial(503)
        finally:
            root.chmod(original_mode)
        assert sql(container, checksum) == checksum_before_faults
        assert sql(container, f"SELECT COUNT(*) FROM answers WHERE learning_session_id='{fresh_sid}'").strip() == "0"
        (root / "publication").write_text("closed")
        assert control.request.get(origin + "/account/settings").status == 503
        assert guest.request.get(origin + "/questions/practice-example-1").status == 503
        browser.close()
    print("STEP3-C PASS: admission, maintenance gate, pending/authorized, two devices and control actors")


if __name__ == "__main__":
    run(*sys.argv[1:])
