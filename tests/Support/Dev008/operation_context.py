"""Exercise signed operation expiry, purge and restore through the official application and MySQL."""
from base64 import urlsafe_b64decode, urlsafe_b64encode
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime
import hmac
import json
import os
from pathlib import Path
import subprocess
import sys
from threading import Barrier
from urllib.error import HTTPError
from urllib.parse import unquote
from urllib.request import Request, urlopen

from jsonschema import Draft202012Validator
from playwright.sync_api import expect, sync_playwright
import yaml

from browser import bookmark_button, mysql, mysqldump, sql, uuid4


SETUP = "/practice/setup?certification_code=sample-ai&exam_version_code=2026"
ISSUE = "/api/v1/operation-contexts"
BOOKMARK = "/api/v1/bookmarks/practice-example-1"
SETTINGS = "/api/v1/learning-preferences/2026"
LIFETIME = 30 * 86400
HERE = Path(__file__).resolve().parent


def run(origin, container, executable, fixture):
    tokens = json.loads(Path(fixture).read_text())
    spec = yaml.safe_load((HERE.parents[2] / "docs/openapi.yaml").read_text())
    api = spec["paths"][ISSUE]["post"]
    assert api["operationId"] == "API21"
    assert api["responses"]["201"]["description"]
    request_schema = api["requestBody"]["content"]["application/json"]["schema"]
    issue_schema = api["responses"]["201"]["content"]["application/json"]["schema"]

    now = int(sql(container, "SELECT UNIX_TIMESTAMP()")) + 2
    deadline = now + LIFETIME

    def query(statement):
        return sql(container, statement).strip()

    def count(statement):
        return int(query(statement))

    def purge(at, apply=False, enabled=True, success=True):
        env = os.environ | {"OPERATION_RECEIPT_PURGE": "1" if enabled else "0"}
        args = ["php", str(HERE / "operation-clock.php"), str(at)] + (["--apply"] if apply else [])
        result = subprocess.run(args, env=env, capture_output=True, text=True)
        assert (result.returncode == 0) == success, (result.stdout, result.stderr)
        return result.stdout.strip()

    def dump():
        return subprocess.run(mysqldump(container), text=True, capture_output=True, check=True).stdout

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=executable, args=["--no-sandbox"])

        def learner(token=None):
            context = browser.new_context(viewport={"width": 390, "height": 844})
            if token:
                context.add_cookies([{"name": "cw_member", "value": token, "url": origin}])
            page = context.new_page()
            assert page.goto(origin + SETUP).ok
            return context, page, page.locator('input[name=actor]').input_value()

        owner = learner(tokens["owner"])
        device = learner(tokens["device"])
        stranger = learner(tokens["other"])
        guest = learner()
        owner_id = count("SELECT id FROM members WHERE google_sub='rev02-member-owner'")
        other_id = count("SELECT id FROM members WHERE google_sub='rev02-member-other'")
        baseline = dump()

        def headers(learner, at, **extra):
            csrf = next(c["value"] for c in learner[0].cookies() if c["name"] == "csrfToken")
            return {"X-CSRF-Token": unquote(csrf), "X-Actor-Context": learner[2],
                    "X-Gap007-Test-Time": str(at)} | extra

        def issue(learner, action, target, at=now, status=201, extra=None):
            data = {"operation": action, "target": target}
            Draft202012Validator(request_schema).validate(data)
            response = learner[0].request.post(origin + ISSUE, data=data, headers=headers(learner, at, **(extra or {})))
            assert response.status == status, (response.status, response.text())
            if status != 201:
                return
            assert "no-store" in response.headers["cache-control"]
            data = response.json()
            Draft202012Validator(issue_schema).validate(data)
            assert datetime.fromisoformat(data["data"]["expires_at"]).timestamp() == at + (
                LIFETIME if learner is not guest else 86400
            )
            return data["data"]

        def send(learner, path, operation, at=now, status=200, method="PUT", payload=None, extra=None):
            proof = {} if operation is None else {"X-Operation-Context": operation["operation_context"]}
            if operation is not None:
                payload = (payload or {}) | {"operation_id": operation["operation_id"]}
            response = learner[0].request.fetch(origin + path, method=method, data=payload,
                                                headers=headers(learner, at, **(proof | (extra or {}))))
            assert response.status == status, (response.status, response.text())
            return response.json()

        def concurrent(requests):
            gate = Barrier(len(requests))

            def fetch(args):
                path, ctx, data, at, method = args
                payload = {"operation_id": data["operation_id"]}
                request_headers = headers_by_request[id(ctx)] | {"Content-Type": "application/json",
                    "X-Gap007-Test-Time": str(at), "X-Operation-Context": data["operation_context"]}
                gate.wait(timeout=5)
                try:
                    with urlopen(Request(origin + path, json.dumps(payload).encode(), request_headers,
                                         method=method), timeout=10) as result:
                        return result.status, json.load(result)
                except HTTPError as error:
                    return error.code, json.load(error)

            headers_by_request = {}
            for _, ctx, _, at, _ in requests:
                jar = "; ".join(f'{c["name"]}={c["value"]}' for c in ctx[0].cookies())
                headers_by_request[id(ctx)] = headers(ctx, at, Cookie=jar)
            with ThreadPoolExecutor(max_workers=len(requests)) as pool:
                return list(pool.map(fetch, requests))

        def check_rejected_replay(learner, expired, member_id=None):
            context, page, _ = learner
            assert page.goto(origin + "/questions/practice-example-1").ok
            page.get_by_role("button", name="この問題を解く").click()
            exercise_url = page.url
            form = page.locator("[data-practice-bookmark]")
            item_url = origin + form.get_attribute("data-item-url")
            bookmark_url = origin + BOOKMARK
            issue_url = origin + ISSUE
            initial = form.locator("button").get_attribute("aria-pressed") == "true"
            error = page.locator("#practice-bookmark-error")
            writes = []
            issued = []
            temporary_message = "一時的に操作できません。"
            if expired:
                temporary_status, temporary_code = 503, "SERVICE_UNAVAILABLE"
            elif member_id is not None:
                temporary_status, temporary_code = 429, "RATE_LIMIT_EXCEEDED"
            else:
                temporary_status, temporary_code = 409, "REVISION_CONFLICT"
                temporary_message = "ブックマークは100件までです。登録済みの問題を解除してください。"

            def record_issuance(request):
                if request.url == issue_url and request.method == "POST":
                    issued.append(request)

            def intercept(route):
                request = route.request
                writes.append((request.method, request.post_data_json["operation_id"],
                               request.headers["x-operation-context"]))
                if len(writes) == 1:
                    route.abort("timedout")
                elif len(writes) == 2:
                    route.fulfill(status=temporary_status, json={"error": {
                        "code": temporary_code, "message": temporary_message, "request_id": uuid4(),
                    }})
                else:
                    route.continue_()

            page.on("request", record_issuance)
            page.route(bookmark_url, intercept)
            with page.expect_response(issue_url) as first_proof:
                bookmark_button(page, initial).click()
            expect(error).to_contain_text(temporary_message)
            bookmark_button(page, initial)
            assert len(writes) == 2 and writes[0] == writes[1] and len(issued) == 1

            confirmed = initial
            if expired:
                deadline = int(datetime.fromisoformat(first_proof.value.json()["data"]["expires_at"]).timestamp())
                if member_id is not None:
                    query(f"""UPDATE member_sessions SET authenticated_at=FROM_UNIXTIME({deadline}-120),
                        last_accessed_at=FROM_UNIXTIME({deadline}-120),
                        expires_at=FROM_UNIXTIME({deadline}-120)+INTERVAL 30 DAY WHERE member_id={member_id}""")
                page.set_extra_http_headers({"X-Gap007-Test-Time": str(deadline)})
                message = "操作文脈の有効期限が切れました"
            else:
                second = context.new_page()
                assert second.goto(exercise_url).ok
                bookmark_button(second, initial).click()
                confirmed = not initial
                if member_id is None:
                    bookmark_button(second, confirmed).click()
                    confirmed = initial
                bookmark_button(second, confirmed)
                second.close()
                message = "別の操作でブックマークが更新されました"

            def block_read(route):
                route.abort("connectionreset")

            def reject_replay():
                with page.expect_response(bookmark_url) as denied:
                    bookmark_button(page, initial).click()
                assert denied.value.status == 409 and message in denied.value.json()["error"]["message"]

            if expired:
                page.route(item_url, block_read)
                reject_replay()
                expect(error).to_contain_text("ブックマークの状態を確認できませんでした")
                page.unroute(item_url, block_read)
                with page.expect_response(item_url) as current:
                    bookmark_button(page, initial).click()
            else:
                with page.expect_response(item_url) as current:
                    reject_replay()
            assert current.value.ok and current.value.json()["data"]["item"]["bookmarked"] is confirmed
            bookmark_button(page, confirmed)
            if confirmed == initial:
                expect(error).to_contain_text(message)
            else:
                expect(error).to_be_empty()
            assert len(issued) == 1 and len(writes) == 3 and all(write == writes[0] for write in writes)

            bookmark_button(page, confirmed).click()
            bookmark_button(page, not confirmed)
            expect(error).to_be_empty()
            assert len(issued) == 2 and len(writes) == 4 and writes[-1][1] != writes[0][1]
            page.unroute(bookmark_url, intercept)
            page.remove_listener("request", record_issuance)
            print(f"CNT-112-I03-REV02 F03 PASS {'member' if member_id else 'guest'}: {message}")

        for learner_data, member_id in ((learner(), None), (learner(tokens["owner"]), owner_id)):
            try:
                check_rejected_replay(learner_data, expired=False, member_id=member_id)
                check_rejected_replay(learner_data, expired=True, member_id=member_id)
            finally:
                learner_data[0].close()
        query(baseline)

        target = {"question_code": "practice-example-1"}
        before = query("SELECT COUNT(*) FROM bookmarks")
        guest_files = HERE.parents[2] / "tmp/sessions/guest-practice"
        before_files = set(guest_files.glob("sess_*"))
        guest_session = issue(guest, "start", {
            "certification_code": "sample-ai", "exam_version_code": "2026", "mode": "PRACTICE",
        })
        assert set(guest_files.glob("sess_*")) == before_files
        registration = issue(owner, "register", target)
        assert registration["operation_id"] != issue(owner, "register", target)["operation_id"]
        independent_path = BOOKMARK.replace("-1", "-2")
        independent = issue(owner, "register", {"question_code": "practice-example-2"})
        assert before == query("SELECT COUNT(*) FROM bookmarks")

        # Neither an old format nor a caller-supplied UUID may be admitted or signed.
        send(owner, BOOKMARK, None, status=400, payload={"operation_id": uuid4()})
        old_form = owner[0].request.post(origin + "/learning", form={
            "actor": owner[2], "operation_id": uuid4(), "certification_code": "sample-ai",
            "exam_version_code": "2026", "mode": "PRACTICE", "question_count": 5,
        }, headers=headers(owner, now))
        assert old_form.status == 400
        invalid = owner[0].request.post(origin + ISSUE, headers=headers(owner, now), data={
            "operation": "register", "target": target, "operation_id": registration["operation_id"],
        })
        assert invalid.status == 400
        no_csrf = owner[0].request.post(origin + ISSUE, headers={"X-Actor-Context": owner[2]}, data={
            "operation": "register", "target": target,
        })
        assert no_csrf.status == 403
        issue(owner, "register", {"question_code": "unpublished-missing"}, status=404)
        issue(stranger, "pause", {"session_id": uuid4()}, status=404)

        for broken in ("not-signed", registration["operation_context"][:-1],
                       registration["operation_context"].rsplit(".", 1)[0] + "." + "0" * 64):
            send(owner, BOOKMARK, registration | {"operation_context": broken}, status=403)
        encoded = registration["operation_context"].split(".")[0]
        claims = json.loads(urlsafe_b64decode(encoded + "=" * (-len(encoded) % 4)))
        test_key = bytes.fromhex(json.loads(os.environ["OPERATION_CONTEXT_KEYS"])["browser"])

        def signed_claims(data):
            body = urlsafe_b64encode(json.dumps(data).encode()).rstrip(b"=")
            signature = hmac.digest(test_key, b"operation:" + body, "sha256").hex()
            return registration | {"operation_context": body.decode() + "." + signature}

        for malformed in ([2] + claims[1:], [claims[0], "missing"] + claims[2:], claims[:-1]):
            send(owner, BOOKMARK, signed_claims(malformed), status=403)
        legacy = signed_claims([*claims[:7], claims[7][:1], *claims[8:]])
        send(owner, BOOKMARK, legacy, status=409)
        send(stranger, BOOKMARK, registration, status=403)
        send(owner, BOOKMARK, registration, status=403, method="DELETE")
        send(owner, BOOKMARK.replace("-1", "-2"), registration, status=403)
        send(owner, BOOKMARK, registration | {"operation_id": uuid4()}, status=403)
        assert count("SELECT COUNT(*) FROM operation_receipts") == 0

        # Two real workers receive the same UUID before either commits; the second replays.
        outcomes = concurrent([(BOOKMARK, owner, registration, now, "PUT"), (BOOKMARK, device, registration, now, "PUT")])
        assert [r[0] for r in outcomes] == [200, 200], outcomes
        assert outcomes[0][1] == outcomes[1][1]
        assert count(f"SELECT COUNT(*) FROM bookmarks WHERE member_id={owner_id}") == 1
        assert count(f"SELECT COUNT(*) FROM operation_receipts WHERE member_id={owner_id}") == 1
        def receipt(op):
            return f"member_id={owner_id} AND operation_uuid='{op['operation_id']}'"

        target_exam = {"certification_code": "sample-ai", "exam_version_code": "2026"}
        settings = {"certification_code": "sample-ai", "domain_codes": [], "question_count": 5,
                    "order": "REGISTERED", "shuffle_choices": True}
        old_settings = issue(owner, "preferences", target_exam)
        send(owner, SETTINGS, old_settings, payload=settings)
        send(owner, SETTINGS, old_settings, status=409, payload=settings | {"question_count": 10})

        expiry = query("SELECT expires_at FROM operation_receipts WHERE " + receipt(registration))
        assert count("SELECT TIMESTAMPDIFF(MICROSECOND,created,expires_at) FROM operation_receipts WHERE "
                     + receipt(registration)) == LIFETIME * 1_000_000
        send(device, BOOKMARK, registration, at=now + 1)
        assert query("SELECT expires_at FROM operation_receipts WHERE " + receipt(registration)) == expiry
        assert send(owner, BOOKMARK, registration, at=now + 1,
                    extra={"X-Gap007-Test-Policy": "rotate"})["data"]["saved"]
        rotated = issue(owner, "register", target, at=now + 1, extra={"X-Gap007-Test-Policy": "rotate"})
        send(owner, BOOKMARK, registration, at=now + 1, status=403, extra={"X-Gap007-Test-Policy": "retire"})
        send(owner, BOOKMARK, rotated, at=now + 1, extra={"X-Gap007-Test-Policy": "retire"})
        send(owner, BOOKMARK, registration, at=now + 1, status=403, extra={"X-Gap007-Test-Policy": "epoch"})
        issue(owner, "register", target, at=now + 1, status=503, extra={"X-Gap007-Test-Policy": "missing"})
        send(owner, BOOKMARK, registration, at=now + 1, status=503, extra={"X-Gap007-Test-Policy": "missing"})

        new_settings = issue(owner, "preferences", target_exam, at=now + 1)
        send(owner, SETTINGS, new_settings, at=now + 1, payload=settings | {"question_count": 10})
        remove = issue(owner, "remove", target, at=now + 1)
        send(owner, BOOKMARK, remove, at=now + 1, method="DELETE")
        send(owner, BOOKMARK, registration, at=now + 1)
        send(owner, BOOKMARK, legacy, at=now + 1)
        assert count(f"SELECT COUNT(*) FROM bookmarks WHERE member_id={owner_id}") == 0
        saved_settings = query(f"SELECT settings,revision,modified FROM learning_preferences WHERE member_id={owner_id}")
        print("AC18-01/02/03/04/05/15/21: signed UUID, request bindings, device replay, key rotation and unchanged expiry")

        # Keep authentication independently live while crossing the operation’s absolute deadline.
        query(f"""UPDATE member_sessions SET authenticated_at=FROM_UNIXTIME({deadline}-120),
            last_accessed_at=FROM_UNIXTIME({deadline}-120), expires_at=FROM_UNIXTIME({deadline}-120)+INTERVAL 30 DAY
            WHERE member_id IN ({owner_id},{other_id})""")
        send(owner, BOOKMARK, registration, at=deadline - 1)
        at_commit = send(owner, independent_path, independent, at=deadline - 1, status=409,
                         extra={"X-Gap007-Test-End": str(deadline)})
        assert "有効期限" in at_commit["error"]["message"]
        assert count("SELECT COUNT(*) FROM operation_receipts WHERE " + receipt(independent)) == 0
        assert count(f"SELECT COUNT(*) FROM bookmarks WHERE member_id={owner_id}") == 0
        send(owner, independent_path, independent, at=deadline, status=409)
        send(owner, BOOKMARK, registration, at=deadline, status=409)
        send(owner, SETTINGS, old_settings, at=deadline + 1, status=409, payload=settings)
        assert purge(deadline + 299) == "Eligible operation receipts: 0"
        assert count("SELECT COUNT(*) FROM operation_receipts WHERE " + receipt(registration)) == 1
        assert purge(deadline + 300) == "Eligible operation receipts: 2"
        purge(deadline + 300, apply=True, enabled=False, success=False)
        plan = query("""EXPLAIN SELECT id FROM operation_receipts WHERE expires_at <= UTC_TIMESTAMP(6)-INTERVAL 5 MINUTE
            ORDER BY expires_at,id LIMIT 250""")
        assert "expires_at" in plan, plan

        # A competing connection holds one eligible row; cleanup skips it and can resume.
        with subprocess.Popen(mysql(container), stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True) as lock:
            lock.stdin.write("START TRANSACTION; SELECT 'locked' FROM operation_receipts WHERE "
                             + receipt(registration) + " FOR UPDATE;\n")
            lock.stdin.flush()
            assert lock.stdout.readline().strip() == "locked"
            assert purge(deadline + 300, apply=True) == "Removed operation receipts: 1"
            assert count("SELECT COUNT(*) FROM operation_receipts WHERE " + receipt(registration)) == 1
            lock.stdin.write("COMMIT;\n")
            lock.stdin.close()
            assert lock.wait(timeout=5) == 0
        assert purge(deadline + 300, apply=True) == "Removed operation receipts: 1"
        assert purge(deadline + 300, apply=True) == "Removed operation receipts: 0"
        assert count("SELECT COUNT(*) FROM operation_receipts WHERE " + receipt(registration)) == 0
        assert count("SELECT COUNT(*) FROM operation_receipts WHERE " + receipt(old_settings)) == 0
        # The acceptance and delete windows cannot overlap; cover both windows with concurrent HTTP.
        fresh = issue(owner, "remove", target, at=deadline + 301)
        with ThreadPoolExecutor(max_workers=1) as pool:
            deleting = pool.submit(purge, deadline + 301, True)
            attempts = concurrent([(BOOKMARK, owner, registration, deadline + 301, "PUT"),
                                   (BOOKMARK, device, fresh, deadline + 301, "DELETE")])
            assert deleting.result() == "Removed operation receipts: 3"
        assert [r[0] for r in attempts] == [409, 200], attempts
        send(owner, SETTINGS, old_settings, at=deadline + 301, status=409, payload=settings)
        assert count(f"SELECT COUNT(*) FROM bookmarks WHERE member_id={owner_id}") == 0
        assert query(f"SELECT settings,revision,modified FROM learning_preferences WHERE member_id={owner_id}") == saved_settings
        assert count("SELECT COUNT(*) FROM operation_receipts WHERE " + receipt(fresh)) == 1
        print("AC18-06/07/08/09/10/11/12/16/22: MySQL expiry, rollback at commit gate, actual purge, replay and lock competition")

        # Restore the earlier full sandbox dump. Reject both stale context and restored authentication.
        send(guest, "/api/v1/learning-sessions", guest_session, method="POST",
             payload=target_exam | {"mode": "PRACTICE", "question_count": 5})
        query(baseline)
        assert count("SELECT COUNT(*) FROM operation_receipts") == 0
        send(owner, BOOKMARK, registration, status=401, extra={"X-Gap007-Test-Policy": "restore"})
        restored_env = os.environ | {"LEARNING_SESSION_EPOCH": os.environ["OPERATION_TEST_RESTORE_EPOCH"]}
        renewed = json.loads(subprocess.check_output(["php", str(HERE / "member-fixtures.php"), "operation-owner"],
                                                   env=restored_env, text=True))["token"]
        restored_ctx = browser.new_context()
        restored_ctx.add_cookies([{"name": "cw_member", "value": renewed, "url": origin}])
        restored_page = restored_ctx.new_page()
        # Read the current actor from a real page rendered with the restored epoch.
        restored_ctx.set_extra_http_headers({"X-Gap007-Test-Policy": "restore"})
        restored_page.goto(origin + SETUP)
        restored = (restored_ctx, restored_page, restored_page.locator('input[name=actor]').input_value())
        restored_time = count("SELECT UNIX_TIMESTAMP()") + 2
        send(restored, BOOKMARK, registration, at=restored_time, status=403,
             extra={"X-Gap007-Test-Policy": "restore"})
        current = issue(restored, "register", target, at=restored_time, extra={"X-Gap007-Test-Policy": "restore"})
        send(restored, BOOKMARK, current, at=restored_time, extra={"X-Gap007-Test-Policy": "restore"})
        revoke = issue(restored, "remove", target, at=restored_time, extra={"X-Gap007-Test-Policy": "restore"})
        send(restored, BOOKMARK, revoke, at=restored_time, method="DELETE", extra={"X-Gap007-Test-Policy": "restore"})
        response = guest[0].request.post(origin + "/api/v1/learning-sessions", headers=headers(
            guest, now, **{"X-Gap007-Test-Policy": "restore", "X-Operation-Context": guest_session["operation_context"]},
        ), data=target_exam | {"operation_id": guest_session["operation_id"], "mode": "PRACTICE", "question_count": 5})
        assert response.status == 403
        print("AC18-14: restored full MySQL dump, rejected old member authentication/context and pre-restore guest session")

        old_generation = query(f"SELECT incarnation_uuid FROM members WHERE id={other_id}")
        foreign = issue(stranger, "register", target, at=now + 5)
        query(f"""UPDATE member_sessions SET revoked_at=last_accessed_at WHERE member_id={other_id}""")
        send(stranger, BOOKMARK, foreign, at=now + 5, status=401)
        query(f"""START TRANSACTION;
            DELETE FROM member_sessions WHERE member_id={other_id};
            DELETE FROM member_consents WHERE member_id={other_id};
            DELETE FROM members WHERE id={other_id};
            COMMIT;""")
        stranger[0].add_cookies([{"name": "cw_member", "value": tokens["other"], "url": origin}])
        send(stranger, BOOKMARK, foreign, at=now + 5, status=401)
        registered = json.loads(subprocess.check_output(
            ["php", str(HERE / "member-fixtures.php"), "operation-other"], text=True,
        ))["token"]
        replacement = learner(registered)
        incarnation = query("SELECT incarnation_uuid FROM members WHERE google_sub='rev02-member-other'")
        assert incarnation and incarnation != old_generation
        send(replacement, BOOKMARK, foreign, at=count("SELECT UNIX_TIMESTAMP()") + 2, status=403)
        assert count("SELECT COUNT(*) FROM bookmarks") == 0
        print("AC18-13: revoked and withdrawn session refused; same Google subject received a new incarnation")
        server_log = Path(fixture).with_name("server.log").read_text()
        for private in (test_key.hex(), registration["operation_context"], guest_session["operation_context"],
                        tokens["owner"], renewed):
            assert private not in server_log
        print("AC18-24: PHP server log contains no tested signing keys, operation contexts or authentication cookies")
        browser.close()


if __name__ == "__main__":
    run(*sys.argv[1:])
