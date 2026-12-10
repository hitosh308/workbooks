"""Black-box checks on the disposable checkout, HTTPS vhost and MySQL created by run.sh."""
import base64
from concurrent.futures import ThreadPoolExecutor
import fcntl
from datetime import datetime, timedelta, timezone
import hashlib
import io
import json
import os
from pathlib import Path
import secrets
import shutil
import subprocess
from tempfile import NamedTemporaryFile
from threading import Barrier
import time
from urllib.parse import urlsplit
from uuid import uuid4
import zipfile

from playwright.sync_api import expect, sync_playwright

root = Path.cwd()
sandbox = root.parent
public = sandbox / "www" / root.name
private = sandbox / f".{root.name}-private"
file = private / "environment.json"
origin = os.environ["DEPLOY_TEST_ORIGIN"]
staging = os.environ.get("DEPLOY_TEST_MODE") == "staging"
shared_mysql = os.environ.get("DEPLOY_TEST_DB_SCOPE") == "shared"
database = "heibon-salaryman_workbooks_stg" if staging else "dev004_sandbox"
target = subprocess.check_output(["git", "rev-parse", "HEAD"], text=True).strip()
tools = sandbox / "tools"
real_curl = shutil.which("curl")
real_rsync = shutil.which("rsync")
probe_user = "stage-probe"
probe_password = secrets.token_hex(24) if staging else None
window = private / "write-window" if staging else sandbox / "window"
google_flag = "MEMBER_GOOGLE_STAGING_ENABLED"
google_callback = "/account/login/callback"
google_settings = {
    "MEMBER_GOOGLE_CLIENT_ID": "1234567890-staging-fixture.apps.googleusercontent.com",
    "MEMBER_GOOGLE_CLIENT_SECRET": "GOCSPX-staging-fixture-only",
    "MEMBER_GOOGLE_CALLBACK_URL": origin + google_callback,
}
os.environ["PATH"] = str(tools) + os.pathsep + os.environ["PATH"]


def run(*cmd, ok=True):
    p = subprocess.run(cmd, capture_output=True, text=True)
    if staging:
        assert probe_password not in p.stdout and probe_password not in p.stderr
    launcher = Path(cmd[0]).name in ("deploy", "approved-deploy")
    if (p.returncode == 0) != ok:
        # bin/deploy outputs only item names. Suppress all other programs' diagnostics.
        raise AssertionError((cmd[0], p.returncode, p.stdout + p.stderr if launcher else "failed"))
    return p.stdout + p.stderr if not ok and launcher else p.stdout


def deploy(action, *extra, ok=True):
    return run("bin/deploy", action, target, *extra, ok=ok)


def stage_request(path, *options, authenticated=False, port=None, credential=None):
    url = urlsplit(origin)
    address = origin if port is None else f"http://{url.hostname}:{port}"
    args = [real_curl, "-q", "--noproxy", "*", "--silent", "--include", "--write-out", "\n%{http_code}",
            "--resolve", f"{url.hostname}:{port or url.port}:127.0.0.1"]
    config = None
    if authenticated or credential:
        args += ["--basic", "--config", "-"]
        user, password = credential or (probe_user, probe_password)
        config = f'user = "{user}:{password}"\n'
    return subprocess.run([*args, *options, address + path], input=config, capture_output=True, text=True,
                          check=True).stdout


def make_zip(entries, compression=zipfile.ZIP_DEFLATED):
    body = io.BytesIO()
    with zipfile.ZipFile(body, "w", compression=compression) as archive:
        for name, content in entries:
            archive.writestr(name, content)
    return body.getvalue()


def verify_poc():
    endpoint = "/aut-001-c01.php"
    directory = private / "aut-001-c01"
    marker = directory / "enabled.json"
    credential = ("aut-001-c01", secrets.token_hex(24))
    wrong_credential = (credential[0], secrets.token_hex(24))
    request_id, same_id, mixed_id = (str(uuid4()) for _ in range(3))
    entry = "guide/sample.txt"
    content = secrets.token_hex(24)
    package = make_zip([("guide/", ""), (entry, content)])
    alternate_entry, alternate_content = "alternate.txt", "fictional alternative"
    alternate = make_zip([(alternate_entry, alternate_content)])
    sensitive = [entry, content, alternate_entry, alternate_content, request_id, same_id, mixed_id]
    for user, password in (credential, wrong_credential, (probe_user, probe_password)):
        sensitive.extend((password, base64.b64encode(f"{user}:{password}".encode()).decode()))

    def check_redaction(data):
        assert all(value.encode() not in data for value in sensitive), "PoC response, receipt or log leaked data"

    def request(expected, *, path=endpoint, auth=credential, body=None, idempotency_key=request_id, digest=None,
                error=None):
        if body is None:
            raw = stage_request(path, "--max-time", "15", credential=auth)
        else:
            with NamedTemporaryFile(dir=sandbox) as upload:
                upload.write(body)
                upload.flush()
                raw = stage_request(
                    path, "--max-time", "15", "--header", "Expect:", "--header", "Content-Type: application/zip",
                    "--header", f"X-Request-Id: {idempotency_key}",
                    "--header", f"X-Package-SHA256: {digest or hashlib.sha256(body).hexdigest()}",
                    "--data-binary", "@" + upload.name, credential=auth,
                )
        check_redaction(raw.encode())
        response, status = raw.rsplit("\n", 1)
        if expected is not None:
            assert status == str(expected), ("PoC HTTP status", path, error, expected, status)
        headers, _, text = response.partition("\n\n")
        if error is not None or (path == endpoint and status in ("200", "201")):
            assert "cache-control: private, no-store" in headers.lower()
            assert "content-type: application/json" in headers.lower()
            payload = json.loads(text)
            if error is not None:
                assert payload == {"error": error}, ("PoC error code", error)
            return int(status), payload
        return int(status), None

    def parallel(key, bodies):
        start = Barrier(len(bodies), timeout=10)

        def send(body):
            start.wait()
            return request(None, body=body, idempotency_key=key)

        with ThreadPoolExecutor(max_workers=len(bodies)) as pool:
            return list(pool.map(send, bodies))

    def enable(seconds_from_now):
        marker.write_text(json.dumps({"expires_at": str(int(time.time()) + seconds_from_now)}))

    assert (public / endpoint[1:]).read_bytes() == (root / "deployment/staging-aut-001-c01.php").read_bytes()
    directory.mkdir(mode=0o700)
    try:
        password_hash = subprocess.run(
            ["php", "-r", "echo password_hash(stream_get_contents(STDIN), PASSWORD_BCRYPT);"],
            input=credential[1], capture_output=True, text=True, check=True,
        ).stdout
        (directory / "basic.htpasswd").write_text(f"{credential[0]}:{password_hash}\n")
        (directory / "receipts.lock").touch()
        enable(3600)
        request(503)
        request(503, body=package)
        assert not list(directory.glob("receipt-*.json"))
        window.unlink()
        marker.unlink()
        request(403, auth=None)
        request(403, body=package)
        enable(-2)
        request(404, error="disabled")
        request(404, body=package, error="disabled")
        enable(3600)

        for rejected in (None, wrong_credential, (probe_user, probe_password)):
            request(401, auth=rejected)
            request(401, auth=rejected, body=package)
        for protected in ("/", "/index.php", "/css/ui.css"):
            request(401, path=protected)
        request(200, path="/css/ui.css", auth=(probe_user, probe_password))
        assert request(200)[1] == {
            "poc": "AUT-001-C01", "sample": {"id": "fictional-001", "title": "架空の検証データ"},
        }

        request(422, body=package, digest="0" * 64, error="sha256_mismatch")
        request(422, body=b"invalid ZIP", error="invalid_zip")
        request(422, body=package[:-10], error="invalid_zip")
        corrupted = make_zip([(entry, content)], zipfile.ZIP_STORED)
        corrupted = corrupted.replace(content.encode(), b"X" * len(content))
        request(422, body=corrupted, error="invalid_zip_data")
        request(413, body=make_zip([(entry, b"A" * 1024**2)], zipfile.ZIP_STORED))
        request(413, body=make_zip([(entry, b"A" * (4 * 1024**2 + 1))]), error="zip_limits")
        request(413, body=make_zip([(f"{i}.txt", content) for i in range(33)]), error="zip_limits")
        for name in ("../sample.txt", "/sample.txt", r"guide\sample.txt", "C:/sample.txt"):
            request(422, body=make_zip([(name, content)]), error="invalid_zip_path")
        fixtures = set(directory.iterdir())
        assert {path.name for path in fixtures} == {"basic.htpasswd", "enabled.json", "receipts.lock"}

        accepted = request(201, body=package)[1]
        assert accepted["outcome"] == "accepted"
        assert accepted["sha256"] == hashlib.sha256(package).hexdigest() and accepted["bytes"] == len(package)
        datetime.strptime(accepted["accepted_at"], "%Y-%m-%dT%H:%M:%SZ")
        initial = snapshot(directory)
        assert request(200, body=package)[1] == accepted | {"outcome": "replayed"}
        request(409, body=alternate, error="request_id_conflict")
        assert snapshot(directory) == initial

        same = parallel(same_id, [package] * 12)
        assert sorted(status for status, _ in same) == [200] * 11 + [201]
        mixed_bodies = [package, alternate] * 4
        mixed = parallel(mixed_id, mixed_bodies)
        assert sorted(status for status, _ in mixed) == [200] * 3 + [201] + [409] * 4
        mixed_winner = next(payload for status, payload in mixed if status == 201)
        for body, (status, _) in zip(mixed_bodies, mixed):
            assert (status in (200, 201)) == (hashlib.sha256(body).hexdigest() == mixed_winner["sha256"])
        receipts = set()
        for key, responses in ((request_id, [(201, accepted)]), (same_id, same), (mixed_id, mixed)):
            winner = next(payload for status, payload in responses if status == 201)
            assert all(payload == winner | {"outcome": "replayed"} for status, payload in responses if status == 200)
            receipt = directory / ("receipt-" + hashlib.sha256(key.encode()).hexdigest() + ".json")
            receipts.add(receipt)
            assert not receipt.is_symlink() and receipt.stat().st_mode & 0o777 == 0o600
            receipt_data = receipt.read_bytes()
            assert json.loads(receipt_data) == {
                "outcome": "accepted", "sha256": winner["sha256"], "bytes": str(winner["bytes"]),
                "accepted_at": winner["accepted_at"],
            }
            check_redaction(receipt_data)
        assert set(directory.iterdir()) == fixtures | receipts
        request(403, path="/.staging.workbooks-private/aut-001-c01/enabled.json",
                auth=(probe_user, probe_password))

        marker.unlink()
        request(403)
        for name in ("apache-access.log", "nginx-access.log"):
            log = (sandbox / name).read_bytes()
            assert f"POST {endpoint} 201".encode() in log and f"POST {endpoint} 401".encode() in log
            check_redaction(log)
        for log in (sandbox / "apache.log", sandbox / "nginx.log", *(root / "logs").glob("*.log")):
            check_redaction(log.read_bytes())
    finally:
        window.touch()
        shutil.rmtree(directory)

    print("PASS AUT-001-C01 HTTPS, Basic, ZIP validation, replay, concurrency, fences, private receipts and logs")


def fake(name, body):
    dest = tools / name
    dest.write_text("#!/bin/sh\n" + body)
    dest.chmod(0o700)


def snapshot(folder):
    return {p.relative_to(folder): (hashlib.sha256(p.read_bytes()).digest(), p.stat().st_mtime_ns)
            for p in folder.rglob("*") if p.is_file()}


def ci_response(conclusion="success", sha=None):
    result = {"status": "completed", "conclusion": conclusion, "event": "push", "head_branch": "main",
              "head_sha": sha or target, "path": ".github/workflows/ci.yml",
              "head_repository": {"full_name": "hitosh308/workbooks"}, "id": 123, "run_attempt": 1}
    (tools / "ci.json").write_text(json.dumps({"workflow_runs": [result]}))


def commit(message):
    global target
    run("git", "add", "-u")
    run("git", "-c", "user.name=Fixture", "-c", "user.email=fixture@example.invalid", "commit", "-qm", message)
    target = run("git", "rev-parse", "HEAD").strip()
    run("git", "update-ref", "refs/remotes/origin/main", target)
    ci_response()


def bootstrap_fixture():
    # Compile the production path into a throwaway Git revision with local-only identities.
    replacements = {
        "/home/heibon-salaryman/workbooks": str(root),
        "https://shikakumo.heibon-salaryman.com": origin,
        "mysql3120.db.sakura.ne.jp": "127.0.0.1",
        "heibon-salaryman_workbooks": "dev004_sandbox",
    }
    paths = ["bin/deploy", "deployment/inspect.php", "config/environment.php"]
    sources = {}
    for name in paths:
        content = (root / name).read_text()
        for old, new in replacements.items():
            content = content.replace(old, new)
        sources[name] = content
    # Reproduce the original approved migration tree in this disposable bootstrap fixture.
    later_migrations = sorted(str(path.relative_to(root)) for path in (root / "config/Migrations").glob("*.php")
                              if path.name[:14] > "20261206000006")
    run("git", "rm", "deployment/inspect.php", "config/environment.php", *later_migrations)
    commit("Legacy production checkout")
    previous = target
    for name, content in sources.items():
        (root / name).write_text(content)
    run("git", "add", *paths)
    commit("Local production bootstrap fixture")
    approved = private / "approved-deploy"
    shutil.copy2(root / "bin/deploy", approved)
    launcher = str(approved)

    def bootstrap(action, *args, ok=True):
        return run(launcher, action, "--bootstrap", target, *args, ok=ok)

    def sql(query):
        mysql = Path(os.environ["WORKBOOKS_MYSQL_ROOT"]) / "usr/bin/mysql"
        return run(str(mysql), "--defaults-file=" + os.environ["DEPLOY_TEST_CLIENT"],
                   "-NBe", query, "dev004_sandbox")

    def database_dump():
        mysql_dump = Path(os.environ["WORKBOOKS_MYSQL_ROOT"]) / "usr/bin/mysqldump"
        return subprocess.check_output([str(mysql_dump), "--defaults-file=" + os.environ["DEPLOY_TEST_CLIENT"],
                                        "--no-tablespaces", "--set-gtid-purged=OFF", "--skip-dump-date",
                                        "dev004_sandbox"], stderr=subprocess.DEVNULL)

    proxy_header = "X-Deployment-Test-Client: 192.0.2.10"
    probe = [real_curl, "-q", "--noproxy", "*", "--resolve", "deploy.test:" + origin.rsplit(":", 1)[1] + ":127.0.0.2",
             "--header", proxy_header, "--silent", "--include", "--write-out", "\n%{http_code}"]
    paths = {
        "GET": ["/", "/index.php", "/css/ui.css", "/js/ui.js", "/img/brand/shikakumo.webp", "/certifications",
                "/admin/login", "/account/login/callback", "/api/v1/history-migrations/preview", "/config/app.php"],
        "POST": ["/learning", "/admin/login", "/account/withdrawal/confirm", "/api/v1/question-reports"],
    }

    def expect_closed():
        requests = [(method, path, []) for method, entries in paths.items() for path in entries]
        requests += [("GET", "/legacy-probe.php", []), ("HEAD", "/css/ui.css", []),
                     ("GET", "/legacy-probe.php", ["--header", "Host: initial.test"]),
                     ("GET", "/css/ui.css", ["--header", "Host: 127.0.0.2"])]
        for method, path, options in requests:
            response = run(*probe, "--request", method, *options, origin + path)
            headers, _, body = response.partition("\n\n")
            assert response.endswith("\n503"), (method, path, response.rsplit("\n", 1)[-1])
            assert "cache-control: no-store" in headers.lower().splitlines(), (method, path)
            assert "legacy fixture" not in body, (method, path)

    fake("curl", f'''case "$*" in
  *"api.github.com/repos/hitosh308/workbooks/actions/workflows/ci.yml/runs?"*) cat "{tools}/ci.json" ;;
  *"api.github.com/repos/hitosh308/workbooks/actions/runs/123/attempts/1/jobs?"*) cat "{tools}/jobs.json" ;;
  *) exec {real_curl} -q --header "{proxy_header}" "$@" ;;
esac
''')
    jobs = tools / "jobs.json"

    def job_results(full):
        jobs.write_text(json.dumps({"jobs": [
            {"name": "checks", "status": "completed", "conclusion": "success"},
            {"name": "Full regression", "status": "completed", "conclusion": full},
        ]}))

    job_results("success")
    local = root / "config/app_local.php"
    local.write_text("<?php return ['Datasources' => ['default' => ['url' => getenv('DEPLOY_FIXTURE_DSN')]]];")
    run(launcher, "init")
    original = file.read_bytes()
    run(launcher, "init", "--prepare")
    run(launcher, "init", "--prepare", ok=False)
    draft = private / "environment.next.json"
    env = json.loads(draft.read_bytes())
    assert all(env[key] == value for key, value in json.loads(original).items())
    assert original == file.read_bytes()
    env.update(APP_RELEASE_MODE="member", APP_FULL_BASE_URL=origin, DEPLOY_DB_HOST="127.0.0.1", DEPLOY_DB_NAME="dev004_sandbox",
               DEPLOY_DB_PORT=os.environ["DEPLOY_TEST_DB_PORT"], DEPLOY_DB_USER="dev004_sandbox",
               DEPLOY_DB_UUID=os.environ.pop("DEPLOY_TEST_UUID"), DEPLOY_FIXTURE_DSN=os.environ.pop("DEPLOY_TEST_DSN"))
    draft.write_text(json.dumps(env))
    draft.replace(file)
    file.write_text(json.dumps(env | {google_flag: "1"}))
    run("php", "bin/cake.php", "--help", ok=False)
    file.write_text(json.dumps(env))
    run("env", f"{google_flag}=1", "php", "bin/cake.php", "--help", ok=False)
    # The ordinary production CLI stays closed even when the fixture supplies a mode.
    run("php", "bin/cake.php", "migrations", "migrate", ok=False)
    cache = subprocess.run(
        ["php", "bin/cake.php", "cache", "clear", "_cake_model_"], capture_output=True, text=True,
    )
    assert cache.returncode != 0 and "Restore admission unavailable." in cache.stdout + cache.stderr
    # Stage the already-provisioned production shape in the runner-owned MySQL before bootstrap.
    run("php", "-r", r'''
        require "vendor/autoload.php";
        require "config/bootstrap.php";
        $db = Cake\Datasource\ConnectionManager::get("default");
        $cfg = $db->getWriteDriver()->config();
        if (getenv("APP_ENV") !== "production" || $cfg["host"] !== "127.0.0.1"
            || ($cfg["database"] ?? "") !== "dev004_sandbox" || $cfg["username"] !== "dev004_sandbox"
            || !preg_match("~\\A/tmp/deploy-test\\.[A-Za-z0-9]+/workbooks\\z~", getcwd())
            || $db->execute("SELECT @@server_uuid")->fetchColumn(0) !== getenv("DEPLOY_DB_UUID")
            || (string)$db->execute("SELECT @@port")->fetchColumn(0) !== getenv("DEPLOY_DB_PORT")
        ) {
            exit(2);
        }
        exit((new Migrations\Migrations())->migrate(["target" => 20261206000006]) ? 0 : 1);
    ''')
    # Command-driven migrations may leave a schema-dump lock in older installations.
    schema_lock = root / "config/Migrations/schema-dump-default.lock"
    if schema_lock.exists():
        schema_lock.rename(private / "fixture-schema.lock")
    assert sql("SELECT COUNT(*) FROM information_schema.tables WHERE TABLE_SCHEMA=DATABASE()") == "48\n"
    assert sql("SELECT COUNT(*) FROM cake_migrations") == "16\n"
    run("git", "switch", "-q", "-C", "main", previous)
    assert not (root / "deployment/inspect.php").exists()
    dirty = run("git", "status", "--porcelain", "--untracked-files=all")
    assert not dirty, dirty
    (public / "index.php").write_text("<?php echo 'legacy fixture';")
    (public / "legacy-probe.php").write_text("<?php echo 'legacy fixture';")
    controls = public / ".htaccess"
    original_controls = "# Existing fixture controls\n"
    controls.write_text(original_controls)
    backup = private / "backups/fixture.sql"
    backup.write_bytes(database_dump())
    proof = private / "bootstrap-evidence.txt"
    proof.write_text("Isolated fixture only. Outer access and all writers stopped. Restore rehearsal attested.\n")
    approval = private / "bootstrap-approval.json"
    record = dict(purpose="pre-service-production-bootstrap", target=target, origin=origin, checkout=str(root),
                  document_root=str(public), db_host=env["DEPLOY_DB_HOST"], db_port=env["DEPLOY_DB_PORT"],
                  db_name=env["DEPLOY_DB_NAME"], db_user=env["DEPLOY_DB_USER"], db_uuid=env["DEPLOY_DB_UUID"],
                  site_state="never-public-no-real-users", writers="blocked-and-drained", backup_restore="verified-in-isolation",
                  expires_at=(datetime.now(timezone.utc) + timedelta(hours=1)).strftime("%Y-%m-%dT%H:%M:%SZ"),
                  backup=str(backup), backup_sha256=hashlib.sha256(backup.read_bytes()).hexdigest(),
                  evidence_sha256=hashlib.sha256(proof.read_bytes()).hexdigest(), probe_address="127.0.0.2")
    closed = sandbox / "closed"
    closed.touch()
    run(launcher, "check", target, ok=False)
    run(launcher, "apply", target, ok=False)
    bootstrap("check", ok=False)
    approval.write_text(json.dumps(record | {"backup_sha256": "0" * 64}))
    bootstrap("check", ok=False)
    approval.write_text(json.dumps(record | {"target": previous}))
    assert "FAIL production bootstrap approval" in bootstrap("check", ok=False)
    approval.write_text(json.dumps(record))
    closed.unlink()
    failure = bootstrap("check", ok=False)
    assert "FAIL all-entry bootstrap HTTPS fence" in failure, failure
    closed.touch()
    controls.write_text("Require local\n")
    assert run(*probe, origin + "/index.php").endswith("\n403")
    assert "FAIL all-entry bootstrap HTTPS fence" in bootstrap("check", ok=False)
    controls.write_text(original_controls)
    expect_closed()
    public_before = snapshot(public)
    run("env", "CURL_CA_BUNDLE=/dev/null", launcher, "check", "--bootstrap", target, ok=False)
    job_results("failure")
    failure = bootstrap("check", ok=False)
    assert "FAIL target main full regression" in failure, failure
    job_results("success")
    file.write_text(json.dumps(env | {"DEPLOY_DB_UUID": "01234567-89ab-0123-4567-89abcdef0123"}))
    bootstrap("check", ok=False)
    file.write_text(json.dumps(env | {"DEPLOY_FIXTURE_DSN": env["DEPLOY_FIXTURE_DSN"].replace("127.0.0.1", "localhost")}))
    assert "FAIL database" in bootstrap("check", ok=False)
    file.write_text(json.dumps(env))
    sql("INSERT INTO categories (code,name,status,created,modified) VALUES ('fixture','fixture','fixture',NOW(),NOW())")
    assert "FAIL bootstrap-empty" in bootstrap("check", ok=False)
    sql("DELETE FROM categories WHERE code='fixture'")
    sql("UPDATE cake_migrations SET version=20261231000001 WHERE version=20261206000006")
    assert "FAIL unknown applied migration" in bootstrap("check", ok=False)
    sql("UPDATE cake_migrations SET version=20261206000006 WHERE version=20261231000001")
    service_in = private / "service-in.json"
    service_in.write_text("{}")
    assert "FAIL production bootstrap already started or site in use" in bootstrap("check", ok=False)
    service_in.unlink()
    marker = private / "bootstrap-preview"
    marker.touch()
    assert "FAIL production bootstrap already started or site in use" in bootstrap("check", ok=False)
    marker.unlink()
    settings_before = file.read_bytes(), local.read_bytes()
    # Capture the database after the fixture's own nonempty-table and history mutations.
    database_before = database_dump()
    ledger = sql("SELECT * FROM cake_migrations ORDER BY version")
    auto_increment = sql("SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() "
                         "AND TABLE_NAME='categories'")
    assert "OK bootstrap-empty" in bootstrap("check")
    assert "Migrations: current" in bootstrap("dry-run")
    bootstrap("review")
    assert snapshot(public) == public_before and run("git", "rev-parse", "HEAD").strip() == previous
    assert sql("SELECT * FROM cake_migrations ORDER BY version") == ledger
    apply_args = ["--window-confirmed", "--backup", str(backup), "--approve-public", "index.php", ".htaccess"]
    bootstrap("apply", *apply_args[:3], ok=False)
    review = private / "review-bootstrap/.htaccess.after"
    candidate = review.read_bytes()
    assert candidate == (root / "deployment/bootstrap-fence.template").read_bytes()
    review.write_bytes(candidate + b"# drift")
    bootstrap("apply", *apply_args, ok=False)
    review.write_bytes(candidate)
    assert not (private / "bootstrap-started.json").exists()
    if os.environ.get("DEPLOY_TEST_BOOTSTRAP_ABORT") == "1":
        real_rsync = shutil.which("rsync")
        fake("rsync", f'''case "$*" in
  *--files-from=-*) touch "{sandbox}/bootstrap-entered"; sleep 2; exit 23 ;;
  *) exec {real_rsync} "$@" ;;
esac
''')
        process = subprocess.Popen([launcher, "apply", "--bootstrap", target, *apply_args],
                                   stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        for _ in range(400):
            if (sandbox / "bootstrap-entered").exists():
                break
            assert process.poll() is None
            time.sleep(.05)
        assert (sandbox / "bootstrap-entered").exists()
        expect_closed()
        process.kill()
        process.wait()
        expect_closed()
        state = private / "deployment.json"
        assert json.loads(state.read_bytes())["step"] == "assets"
        run("bin/deploy", "status", ok=False)
        bootstrap("apply", *apply_args, ok=False)
        state.rename(private / "fixture-state.json")
        bootstrap("apply", *apply_args, ok=False)
        assert (private / "bootstrap-started.json").exists() and not (private / "success.json").exists()
        print("PASS production bootstrap interrupted state and replay refusal")
        return
    with (private / "deploy.lock").open("a") as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        bootstrap("apply", *apply_args, ok=False)
    # The post-GUEST02 production CLI also rejects the legacy bootstrap cache child.
    failure = bootstrap("apply", *apply_args, ok=False)
    assert "Apply cache\nFAIL " in failure, failure
    state = private / "deployment.json"
    assert json.loads(state.read_bytes())["step"] == "cache"
    started = private / "bootstrap-started.json"
    started_record = started.read_bytes()
    assert json.loads(started_record)["target"] == target
    assert not (private / "success.json").exists()
    run("bin/deploy", "status", ok=False)
    assert "FAIL unfinished deployment" in bootstrap("apply", *apply_args, ok=False)
    state.rename(private / "fixture-state.json")
    assert "FAIL production bootstrap already started or site in use" in bootstrap("apply", *apply_args, ok=False)
    assert started.read_bytes() == started_record
    # Model the separately recorded historical success only in this disposable fixture.
    (private / "success.json").write_text(json.dumps({
        "commit": target, "mode": "bootstrap", "at": datetime.now(timezone.utc).isoformat(timespec="seconds"),
    }))
    assert "mode production-bootstrap" in run("bin/deploy", "status")
    assert "FAIL production bootstrap already started or site in use" in bootstrap("apply", *apply_args, ok=False)
    assert (file.read_bytes(), local.read_bytes()) == settings_before
    assert database_dump() == database_before
    assert sql("SELECT * FROM cake_migrations ORDER BY version") == ledger
    assert sql("SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() "
               "AND TABLE_NAME='categories'") == auto_increment
    expect_closed()
    # Only the isolated fixture lifts its parent fence to prove the installed rules work on their own.
    closed.unlink()
    expect_closed()
    marker.touch()
    expect_closed()
    print("PASS bootstrap preflight, closed cache failure and replay refusal for started and completed records")


# The fixture itself is Python, but the deployed command and its children must work without it.
fake("python3", "exit 127\n")
if os.environ.get("DEPLOY_TEST_MODE") == "bootstrap":
    bootstrap_fixture()
    raise SystemExit(0)

if staging:
    # Point the fixed staging identity at the disposable checkout and local TLS port.
    for name in ("bin/deploy", "config/environment.php", "deployment/inspect.php"):
        path = root / name
        path.write_text(path.read_text().replace("/home/heibon-salaryman/staging.workbooks", str(root))
                        .replace("https://staging-shikakumo.heibon-salaryman.com", origin))
    entry = root / "deployment/staging-aut-001-c01.php"
    entry.write_text(entry.read_text().replace("/home/heibon-salaryman", str(sandbox))
                     .replace("staging-shikakumo.heibon-salaryman.com", urlsplit(origin).netloc))
    if shared_mysql:
        path = root / "config/staging.php"
        path.write_text(path.read_text().replace("mysql3120.db.sakura.ne.jp", "127.0.0.1")
                        .replace("a8cb78c3-e172-11f1-a547-5254008f6afc", os.environ["DEPLOY_TEST_UUID"]))
    commit("Local staging deployment fixture")
    legacy_public = sandbox / "www/workbooks"
    legacy_private = sandbox / ".workbooks-private"
    legacy_public.mkdir()
    legacy_private.mkdir(mode=0o700)
    (legacy_public / "index.php").write_text("legacy public fixture")
    (legacy_private / "environment.json").write_text("{}")
    legacy_before = snapshot(legacy_public), snapshot(legacy_private)
    run("php", "-r", 'require "config/environment.php";', ok=False)

run("bin/deploy", "init")
initial = file.read_bytes()
run("bin/deploy", "init", ok=False)
assert initial == file.read_bytes()
env = json.loads(initial)
assert private.stat().st_mode & 0o777 == 0o700 and file.stat().st_mode & 0o777 == 0o600
assert all(isinstance(value, str) for value in env.values())
key = json.loads(env["OPERATION_CONTEXT_KEYS"])[env["OPERATION_CONTEXT_ACTIVE_KEY"]]
assert len(bytes.fromhex(env["SECURITY_SALT"])) == len(bytes.fromhex(key)) == 32
assert len(bytes.fromhex(env["OPERATION_CONTEXT_EPOCH"])) == len(bytes.fromhex(env["LEARNING_SESSION_EPOCH"])) == 16
assert env["OPERATION_CONTEXT_EPOCH"] != env["LEARNING_SESSION_EPOCH"]
socket = os.environ.pop("DEV004_MYSQL_SOCKET")
uuid = os.environ.pop("DEPLOY_TEST_UUID")
assert env["DEBUG"] == "false" and env["APP_WWW_ROOT"] == str(public)
if staging:
    assert env["APP_ENV"] == "staging" and env["APP_FULL_BASE_URL"] == origin
    env.update(DATABASE_URL=os.environ.pop("DEPLOY_TEST_DSN"))
else:
    env.update(APP_ENV="dev004-isolated", APP_FULL_BASE_URL=origin, DATABASE_URL=os.environ.pop("DEPLOY_TEST_DSN"),
               DEV004_MYSQL_SOCKET=socket, DEPLOY_DB_UUID=uuid)
file.write_text(json.dumps(env))
deploy("check", "--bootstrap", ok=False)
if staging:
    deploy("check", ok=False)
    profile = {"checkout": str(root), "origin": origin, "database": database, "user": "workbooks_stage_fixture",
               "host": "localhost", "port": "3306", "socket": socket, "uuid": uuid}
    if shared_mysql:
        profile.update(user=database, host="127.0.0.1", port=os.environ["DEPLOY_TEST_DB_PORT"])
        del profile["socket"]
        mysql = Path(os.environ["WORKBOOKS_MYSQL_ROOT"]) / "usr/bin/mysql"
        server_hostname = run(str(mysql), f"--defaults-file={sandbox / 'client.cnf'}", "-NBe",
                              "SELECT @@hostname").strip()
        approval_path = private / "sakura-shared-mysql.json"
        approval = {key: profile[key] for key in ("host", "port", "uuid", "database")}
        approval.update(account=database + "@%", server_hostname=server_hostname, allow_unescaped_grant=True)
    profile_path = private / "verification.json"
    profile_path.write_text(json.dumps(profile))
    if shared_mysql:
        approval_path.write_text(json.dumps(approval))
    deploy("review", ok=False)
    htpasswd = private / "basic.htpasswd"
    login = private / "deploy-basic.json"
    digest = subprocess.check_output(["php", "-r", 'echo password_hash(stream_get_contents(STDIN), PASSWORD_BCRYPT);'],
                                     input=probe_password, text=True)
    htpasswd.write_text(f"{probe_user}:{digest}\n")
    login.write_text(json.dumps({"user": probe_user, "password": probe_password}))
    htpasswd.chmod(0o644)
    deploy("review", ok=False)
    htpasswd.chmod(0o600)
    # A forwarded nonlocal request reaches Apache's old local-only policy and gets 403.
    active = public / ".htaccess"
    active.write_text("Require local\n")
    assert stage_request("/__deployment_access_probe__").endswith("\n403")
    active.write_text("RewriteEngine On\nRewriteCond %{HTTPS} !=on\nRewriteRule ^ - [F,END]\n")
    assert stage_request("/__deployment_access_probe__").endswith("\n403")
    deploy("review")
    active.write_bytes((private / "review/.htaccess.after").read_bytes() + b"\n# existing site comment\n")
    assert stage_request("/__deployment_access_probe__", authenticated=True).endswith("\n204")
    for key, bad in [("checkout", str(sandbox / "workbooks")), ("origin", "https://shikakumo.heibon-salaryman.com"),
                     ("database", "heibon-salaryman_workbooks"), ("database", "heibon-salaryman_workbooks_rst"),
                     ("uuid", "00000000-0000-0000-0000-000000000000"),
                     ("user", "heibon-salaryman_workbooks"), ("user", "root"), ("host", "mysql3120.db.sakura.ne.jp"),
                     ("port", "3307"),
                     ("probe_address", "https://deploy.test"), ("probe_address", "127.0.0.3")]:
        profile_path.write_text(json.dumps(profile | {key: bad}))
        deploy("check", ok=False)
    profile_path.write_text(json.dumps(profile | {"probe_address": "127.0.0.2"}))
    deploy("check")
    run("env", "CURL_CA_BUNDLE=/dev/null", "bin/deploy", "check", target, ok=False)
    profile_path.write_text(json.dumps(profile))
    login.write_text(json.dumps({"user": probe_user, "password": "invalid".ljust(24, "-")}))
    deploy("check", ok=False)
    login.write_text(json.dumps({"user": probe_user, "password": probe_password}))
    window.unlink()
    deploy("check", ok=False)
    run("bin/deploy", "data-load", "--window-confirmed", "--backup", str(private / "backups/fixture.sql"), ok=False)
    window.touch()
# Preserve the existing app_local.php DB route when the private file has no DATABASE_URL.
local = root / "config/app_local.php"
local.write_text("<?php return ['Datasources' => ['default' => ['url' => getenv('DEV004_TEST_DSN')]]];")
file.write_text(json.dumps({k: v for k, v in env.items() if k != "DATABASE_URL"} | {"DEV004_TEST_DSN": env["DATABASE_URL"]}))
deploy("check")
local.unlink()
if not staging:
    # The legacy layout can still run the isolated fixture, with staging reserved for its own checkout.
    file.write_text(json.dumps(env | {"APP_ENV": "staging"}))
    deploy("check", ok=False)
    run("php", "-r", 'require "config/environment.php";', ok=False)
file.write_text(json.dumps(env))
# Only CI metadata is synthetic. HTTPS smoke requests still go to the local Apache server.
fake("curl", f'''case "$*" in
  *"api.github.com/repos/hitosh308/workbooks/actions/workflows/ci.yml/runs?"*) cat "{tools}/ci.json" ;;
  *) exec {real_curl} "$@" ;;
esac
''')
ci_response()
if shared_mysql:
    def admin_sql(sql):
        return run(str(mysql), f"--defaults-file={sandbox / 'admin.cnf'}", "-NBe", sql)

    def denied():
        assert "FAIL application preflight" in deploy("check", ok=False)
        run("php", "bin/cake.php", "--help", ok=False)

    approval_path.unlink()
    denied()
    for key, value in [("allow_unescaped_grant", False), ("allow_unescaped_grant", "true"),
                       ("server_hostname", "another-server"), ("account", database + "@localhost")]:
        approval_path.write_text(json.dumps(approval | {key: value}))
        denied()
    approval_path.write_text(json.dumps(approval))
    approval_path.chmod(0o644)
    denied()
    approval_path.chmod(0o600)
    deploy("check")

    # These account and schema changes occur only through the disposable server's private socket.
    recipient = f"`{database}`@`%`"
    local_account = f"`{database}`@`localhost`"
    admin_sql(f"RENAME USER {recipient} TO {local_account}")
    assert run(str(mysql), f"--defaults-file={sandbox / 'client.cnf'}", "--protocol=TCP", "--host=127.0.0.1",
               f"--port={profile['port']}", "-NBe", "SELECT CURRENT_USER()").strip() == database + "@localhost"
    denied()
    admin_sql(f"RENAME USER {local_account} TO {recipient}")

    escaped = database.replace("_", r"\_")
    admin_sql(f"REVOKE ALL ON `{database}`.* FROM {recipient}; GRANT ALL ON `{escaped}`.* TO {recipient}")
    approval_path.write_text(json.dumps(approval | {"allow_unescaped_grant": False}))
    deploy("check")
    admin_sql(f"REVOKE ALL ON `{escaped}`.* FROM {recipient}; GRANT ALL ON `{database}`.* TO {recipient}")
    approval_path.write_text(json.dumps(approval))

    admin_sql("CREATE ROLE 'stage_extra'")
    for grant, revoke in [
        (f"GRANT SELECT ON *.* TO {recipient}", f"REVOKE SELECT ON *.* FROM {recipient}"),
        (f"GRANT SELECT ON `heibon-salaryman_workbooks_rst`.* TO {recipient}",
         f"REVOKE SELECT ON `heibon-salaryman_workbooks_rst`.* FROM {recipient}"),
        (f"GRANT ALL ON `{database}`.* TO {recipient} WITH GRANT OPTION",
         f"REVOKE GRANT OPTION ON `{database}`.* FROM {recipient}"),
        (f"GRANT 'stage_extra' TO {recipient}", f"REVOKE 'stage_extra' FROM {recipient}"),
        ("SET GLOBAL mandatory_roles = 'stage_extra'", "SET GLOBAL mandatory_roles = ''"),
    ]:
        admin_sql(grant)
        denied()
        admin_sql(revoke)

    collision = "heibon-salarymanXworkbooksYstg"
    admin_sql(f"CREATE DATABASE `{collision}`")
    assert collision in run(str(mysql), f"--defaults-file={sandbox / 'client.cnf'}", "-NBe", "SHOW DATABASES")
    denied()
    assert "FAIL application preflight" in deploy(
        "apply", "--window-confirmed", "--backup", str(private / "backups/fixture.sql"),
        "--approve-public", "index.php", ".htaccess", ok=False)
    assert not (private / "deployment.json").exists()
    admin_sql(f"DROP DATABASE `{collision}`")
    deploy("check")
    print("PASS shared MySQL approval, effective grants, roles, schema collision and apply refusal")

invalid_settings = [("APP_ENV", "production"), ("APP_WWW_ROOT", str(root)), ("OPERATION_CONTEXT_KEYS", "{{"),
                    ("DATABASE_URL", env["DATABASE_URL"].replace(f"/{database}?", "/heibon-salaryman_workbooks?")),
                    ("DATABASE_URL", env["DATABASE_URL"].replace("timezone=UTC", "timezone=%2B09%3A00")),
                    ("SECURITY_SALT", None), ("WITHDRAWAL_ADMISSION", "isolated")]
if staging:
    invalid_settings += [("APP_ENV", "dev004-isolated"), ("DEBUG", "true"),
                         ("APP_FULL_BASE_URL", "https://shikakumo.heibon-salaryman.com"),
                         ("APP_WWW_ROOT", str(legacy_public)), ("MEMBER_LOGIN_SESSION_BASE", str(legacy_private)),
                         ("QUESTION_MEDIA_ROOT", str(public)), ("MEMBER_POLICY_ROOT", str(legacy_private)),
                         (google_flag, "true"), (google_flag, 1),
                         ("MEMBER_GOOGLE_CLIENT_ID", "fixture"), ("POC_GOOGLE_OIDC_ENABLED", "1"),
                         ("OPERATIONS_NOTIFICATION_TO", "fixture@example.invalid"),
                         ("EMAIL_TRANSPORT_DEFAULT_URL", "smtp://invalid.example"),
                         ("GA4_MEASUREMENT_ID", "G-FIXTURE"), ("MATERIAL_CAMPAIGNS", '{"test":{}}'),
                         ("LOG_ERROR_URL", "file:///invalid")]
else:
    invalid_settings.extend([("DEPLOY_DB_UUID", "other"), (google_flag, "1")])
for key, bad in invalid_settings:
    changed = env.copy()
    if bad is None:
        changed.pop(key)
    else:
        changed[key] = bad
    file.write_text(json.dumps(changed))
    deploy("check", ok=False)
file.write_text(json.dumps(env))
run("env", f"{google_flag}=1", "php", "bin/cake.php", "--help", ok=False)
if staging:
    disabled_google = env | {google_flag: "0"}
    file.write_text(json.dumps(disabled_google))
    deploy("check")
    file.write_text(json.dumps(disabled_google | google_settings))
    deploy("check", ok=False)
    enabled_google = env | google_settings | {google_flag: "1"}
    invalid_google = [(key, "") for key in google_settings] + [
        ("MEMBER_GOOGLE_CLIENT_ID", "wrong-id.apps.googleusercontent.com"),
        ("MEMBER_GOOGLE_CLIENT_SECRET", " with whitespace\n"),
        ("MEMBER_GOOGLE_CALLBACK_URL", "https://shikakumo.heibon-salaryman.com" + google_callback),
        ("MEMBER_GOOGLE_CALLBACK_URL", enabled_google["MEMBER_GOOGLE_CALLBACK_URL"] + "?extra=1"),
        ("MEMBER_GOOGLE_CALLBACK_URL", origin.replace("https://", "http://") + google_callback),
    ]
    for key, bad in invalid_google:
        file.write_text(json.dumps(enabled_google | {key: bad}))
        assert "FAIL application preflight" in deploy("check", ok=False)
        run("php", "bin/cake.php", "--help", ok=False)
    for key in google_settings:
        file.write_text(json.dumps({k: v for k, v in enabled_google.items() if k != key}))
        deploy("check", ok=False)
    file.write_text(json.dumps(enabled_google))
    deploy("check")
    run("php", "bin/cake.php", "--help")
    run("env", "MEMBER_GOOGLE_CLIENT_SECRET=stale-override", "php", "bin/cake.php", "--help", ok=False)
    file.write_text(json.dumps(env))
    assert run("env", "-i", "PATH=" + os.environ["PATH"], "php", "-r",
               'require "config/paths.php"; echo WWW_ROOT;') == str(public) + "/"
    run("env", "DEBUG=true", "php", "bin/cake.php", "--help", ok=False)
    local.write_text("<?php return ['Datasources' => ['default' => ['read' => [], 'write' => []]]];")
    assert run("php", "-r", 'require "vendor/autoload.php"; require "config/bootstrap.php"; '
               '$db = Cake\\Datasource\\ConnectionManager::get("default"); '
               'echo $db->getReadDriver() !== $db->getWriteDriver() ? "separate" : "shared";') == "separate"
    for role in ("read", "write"):
        for field, bad in [("database", "heibon-salaryman_workbooks"), ("database", "heibon-salaryman_workbooks_rst"),
                           ("username", "root"), ("host", "127.0.0.2")]:
            local.write_text(f"<?php return ['Datasources' => ['default' => ['{role}' => "
                             f"['{field}' => '{bad}']]]];")
            run("php", "bin/cake.php", "--help", ok=False)
    local.unlink()
(root / "untracked").touch()
deploy("check", ok=False)
(root / "untracked").unlink()
(public / "img").symlink_to(private)
deploy("check", ok=False)
(public / "img").unlink()
(public / "css").touch()
deploy("check", ok=False)
(public / "css").unlink()
(public / "old.txt").write_text("preserve")
(root / "webroot/css/.env").write_text("private fixture")
# Ignored files never enter a release, and untracked work rejects deployment.
deploy("dry-run", ok=False)
with (root / ".git/info/exclude").open("a") as excluded:
    excluded.write("\n/webroot/css/.env\n")

def table_count():
    return run("php", "-r", 'require "vendor/autoload.php"; require "config/bootstrap.php"; '
               '$db = Cake\\Datasource\\ConnectionManager::get("default"); '
               'echo $db->execute("SELECT COUNT(*) FROM information_schema.tables '
               'WHERE table_schema=DATABASE()")->fetchColumn(0);')


public_before, settings_before = snapshot(public), snapshot(private)
runtime_before = snapshot(root / "tmp"), snapshot(root / "logs")
assert table_count() == "0"
preview = deploy("dry-run")
assert "20261130000001" in preview and "Asset add css/ui.css" in preview
assert snapshot(public) == public_before and snapshot(private) == settings_before
assert run("git", "rev-parse", "HEAD").strip() == target
assert deploy("dry-run") == preview and table_count() == "0"
assert (snapshot(root / "tmp"), snapshot(root / "logs")) == runtime_before
for key in ("SECURITY_SALT", "OPERATION_CONTEXT_EPOCH", "LEARNING_SESSION_EPOCH"):
    assert env[key] not in preview
deploy("review")
args = ["--backup", str(private / "backups/fixture.sql"), "--window-confirmed",
        "--approve-public", "index.php", ".htaccess"]
if staging:
    args.append("aut-001-c01.php")
file.write_text(json.dumps(env | {"APP_ENV": "production"}))
deploy("apply", *args, ok=False)
assert not (private / "deployment.json").exists()
file.write_text(json.dumps(env))
with (private / "deploy.lock").open("a") as lock:
    fcntl.flock(lock, fcntl.LOCK_EX)
    deploy("apply", *args, ok=False)
assert not (private / "deployment.json").exists()
state = private / "deployment.json"
state.write_text(json.dumps({"target": target, "step": "migrations", "at": "2026-12-01T00:00:00+00:00"}))
run("sh", "-c", 'php deployment/inspect.php migrate 3 3<"$1"', "sh", str(private / "deploy.lock"), ok=False)
assert table_count() == "0"
state.unlink()
(public / "index.php").write_text("changed after review")
deploy("apply", *args, ok=False)
assert not (private / "deployment.json").exists()
(public / "index.php").unlink()
review_copy = private / "review/index.php.after"
candidate = review_copy.read_bytes()
review_copy.write_text("manually edited")
deploy("apply", *args, ok=False)
assert not (private / "deployment.json").exists()
review_copy.write_bytes(candidate)

for conclusion, sha in [("failure", target), ("success", "a" * 40)]:
    ci_response(conclusion, sha)
    deploy("apply", *args, ok=False)
    assert not (private / "deployment.json").exists()
ci_response()
fake("rsync", f'''case "$*" in
  *--files-from=-*) exit 23 ;;
  *) exec {real_rsync} "$@" ;;
esac
''')
deploy("apply", *args, ok=False)
assert json.loads((private / "deployment.json").read_bytes())["step"] == "assets"
assert not (public / "index.php").exists()
run("bin/deploy", "status", ok=False)
deploy("apply", *args, ok=False)
(private / "deployment.json").rename(private / "reconciled-assets.json")
(tools / "rsync").unlink()
deploy("apply", *args)
run("bin/deploy", "status")
if staging:
    assert (public / "index.php").read_bytes() == (root / "deployment/staging-index.php").read_bytes()
    verify_poc()
    tls = urlsplit(origin)
    file.rename(private / "environment.saved")
    assert stage_request("/", authenticated=True).endswith("\n503")
    (private / "environment.saved").rename(file)
    for path in ("/", "/index.php", "/css/ui.css"):
        assert stage_request(path).endswith("\n401")
        response = stage_request(path, authenticated=True)
        status = response.rsplit("\n", 1)[-1]
        # Direct dispatch can reach Cake's normal missing-route response.
        assert status == "200" or (path == "/index.php" and status == "404"), (path, status)
        assert "x-robots-tag: noindex, nofollow, noarchive" in response.lower()
        assert "private, no-store" in response.lower()
        assert stage_request(path, "--header", "Host: shikakumo.heibon-salaryman.com",
                             authenticated=True).endswith("\n403")
        assert stage_request(path, "--header", f"Host: {tls.netloc}", "--header", "X-Forwarded-Proto: https",
                             "--header", "HTTPS: on", port=os.environ["DEPLOY_TEST_HTTP_PORT"]).endswith("\n403")
        assert stage_request(path, "--request", "POST", authenticated=True).endswith("\n503")
    assert stage_request("/config/app.php", authenticated=True).endswith("\n403")
    (public / "legacy-probe.php").write_text('<?php echo "legacy probe";')
    assert stage_request("/legacy-probe.php").rsplit("\n", 1)[-1] in ("401", "503")
    assert stage_request("/legacy-probe.php", authenticated=True).endswith("\n503")
    assert stage_request("/", "--header", "Cookie: cw_guest=fake", authenticated=True).endswith("\n503")
    window.unlink()
    assert stage_request("/legacy-probe.php", authenticated=True).endswith("\n403")
    (public / "legacy-probe.php").unlink()
    assert stage_request("/").endswith("\n401")
    assert "Disallow: /" in stage_request("/robots.txt", authenticated=True)
    assert stage_request("/sitemap.xml", authenticated=True).endswith("\n404")
    assert not stage_request("/index.php", "--request", "POST", authenticated=True).endswith("\n503")
    assert stage_request("/account/login").endswith("\n401")
    assert "現在、Google ログインを利用できません。" in stage_request("/account/login", authenticated=True)
    file.write_text(json.dumps(enabled_google | {"MEMBER_GOOGLE_CALLBACK_URL": origin}))
    assert stage_request("/account/login", authenticated=True).endswith("\n503")
    file.write_text(json.dumps(env))
    window.touch()
assert (public / "old.txt").read_text() == "preserve" and not (public / "css/.env").exists()
assert "OK signature" in run("env", "-i", "PATH=" + os.environ["PATH"], "php", "deployment/inspect.php")
published = public / "css/ui.css"
original = published.read_bytes()
mtime = published.stat().st_mtime_ns
published.write_bytes(original + b"/* drift */")
run("bin/deploy", "status", ok=False)
published.write_bytes(original)
os.utime(published, ns=(mtime, mtime))
assert not (public / "config").exists() and not (public / "vendor/autoload.php").exists()

# Populate the disposable DB through the same staging command documented for an operator.
if staging:
    fixture_flags = args[:3]
    run("sh", "-c", 'php deployment/inspect.php data-load 3 3<"$1"', "sh", str(private / "deploy.lock"), ok=False)
    run("bin/deploy", "data-load", *fixture_flags)
    run("bin/deploy", "data-load", *fixture_flags, ok=False)
    assert (private / "fictional-data.sha256").is_file()
    query = ('require "vendor/autoload.php"; require "config/bootstrap.php"; '
             'Cake\\Datasource\\ConnectionManager::get("default")->execute($argv[1]);')
    run("php", "-r", query, "UPDATE categories SET name='edited' WHERE code='sample-it'")
    run("bin/deploy", "data-remove", *fixture_flags, ok=False)
    run("php", "-r", query, "UPDATE categories SET name='検証IT' WHERE code='sample-it'")
    run("bin/deploy", "data-remove", *fixture_flags)
    assert not (private / "fictional-data.sha256").exists()
    run("bin/deploy", "data-load", *fixture_flags)
    file.write_text(json.dumps(enabled_google))
    window.unlink()
    assert stage_request("/account/login", authenticated=True).endswith("\n503")
    window.touch()
    for kind in ("TERMS", "PRIVACY"):
        body = f"Staging-only fixture ({kind})\n".encode()
        digest = hashlib.sha256(body).hexdigest()
        (private / "policies" / f"{digest}.txt").write_bytes(body)
        run("php", "-r", query,
            "INSERT INTO policy_versions (policy_type,version_no,effective_from,requires_reconsent,content_hash,created,modified) "
            f"VALUES ('{kind}','staging-fixture',UTC_TIMESTAMP(6),1,UNHEX('{digest}'),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))")
    local.write_text("<?php return ['Analytics' => ['measurementId' => 'FAIL'], 'Materials' => ['campaigns' => ['bad']],"
                     " 'EmailTransport' => ['default' => ['className' => 'Smtp']]];")
    assert run("php", "-r", 'require "vendor/autoload.php"; require "config/bootstrap.php"; '
               'echo Cake\\Core\\Configure::read("Analytics.measurementId"); '
               'echo json_encode(Cake\\Core\\Configure::read("Materials.campaigns")); '
               'echo get_class(Cake\\Mailer\\TransportFactory::get("default"));') == "[]Cake\\Mailer\\Transport\\DebugTransport"
    local.unlink()
else:
    run("bin/deploy", "data-load", *args[:3], ok=False)
    for seed in ["DevelopmentMastersSeed", "DevelopmentCatalogSeed", "DevelopmentPracticeSeed",
                 "DevelopmentQuestionMetadataSeed"]:
        run("php", "-r", 'require "vendor/autoload.php"; require "config/bootstrap.php"; '
            'exit((new Migrations\\Migrations())->seed(["seed" => $argv[1]]) ? 0 : 1);', seed)
window.unlink()
if staging:
    login_response = stage_request("/account/login", authenticated=True)
    assert login_response.endswith("\n200") and "Google でログイン" in login_response
    callback_response = stage_request(google_callback + "?code=stage-code-marker&state=stage-state-marker",
                                      "--header", "Cookie: diagnostic=stage-cookie-marker", authenticated=True)
    assert callback_response.endswith("\n303") and "referrer-policy: no-referrer" in callback_response.lower()
    markers = (b"stage-code-marker", b"stage-state-marker", b"stage-cookie-marker")
    assert all(marker not in callback_response.encode() for marker in markers)
    for log in (root / "logs").glob("*.log"):
        contents = log.read_bytes()
        assert all(marker not in contents for marker in markers)
    file.write_text(json.dumps(env))
with sync_playwright() as playwright:
    browser = playwright.chromium.launch(executable_path=os.environ["DEV008_CHROMIUM"], args=[
        "--no-sandbox", "--no-proxy-server", f"--host-resolver-rules=MAP {urlsplit(origin).hostname} 127.0.0.1"])
    http_credentials = {"username": probe_user, "password": probe_password} if staging else None
    page = browser.new_page(ignore_https_errors=True, http_credentials=http_credentials)
    page.goto(origin + "/certifications/sample-ai")
    def versions():
        return [page.locator(selector).first.get_attribute(attr) for selector, attr in [
            ('link[href*="/css/ui.css"]', "href"), ('script[src*="/js/ui.js"]', "src"),
            ('img[src*="/brand/shikakumo.webp"]', "src")]]

    urls = versions()
    assert all("?" in url for url in urls)
    page.get_by_role("link", name="演習設定").click()
    page.locator('select[name="question_count"]').select_option("5")
    assert page.locator('input[name="operation_id"]').first.input_value()
    assert page.locator('input[name="operation_context"]').first.input_value()
    page.get_by_role("button", name="演習を開始").click()
    expect(page.get_by_role("heading", name="問題演習")).to_be_visible()
    if staging:
        cookie = next(cookie for cookie in page.context.cookies() if cookie["name"] == "cw_guest")
        assert cookie["domain"] == urlsplit(origin).hostname and cookie["secure"] and cookie["httpOnly"]
    assert page.goto(origin + "/config/app.php").status == 403
    page.goto(origin)
    assert versions() == urls
    window.touch()
    previous = target
    css = root / "webroot/css/ui.css"
    css.write_text(css.read_text() + "\n/* fixture revision */\n")
    js = root / "webroot/js/ui.js"
    js.write_text(js.read_text() + "\n/* fixture revision */\n")
    shutil.copyfile(root / "webroot/img/brand/shikakumo-character.webp", root / "webroot/img/brand/shikakumo.webp")
    launcher = root / "bin/deploy"
    launcher.write_text(launcher.read_text() + "\n# changed launcher fixture\n")
    approved_launcher = private / "approved-deploy"
    shutil.copy2(launcher, approved_launcher)
    commit("Change one stylesheet")
    run("git", "switch", "-q", "-C", "main", previous)
    no_controls = args[:3]
    deploy("apply", *no_controls, ok=False)
    if staging:
        profile_path.write_text(json.dumps(profile | {"probe_address": "127.0.0.2"}))
    run("php", str(approved_launcher), "apply", target, *no_controls)
    if staging:
        assert stage_request("/", "--request", "POST", authenticated=True).endswith("\n503")
        window.unlink()
    page.reload()
    assert all(before != after for before, after in zip(urls, versions()))
    assert "fixture revision" in page.evaluate("(url) => fetch(url).then(r => r.text())", versions()[0])

    rings = run("php", "-r", 'require "vendor/autoload.php"; require "config/bootstrap.php"; '
                '$v = new App\\View\\AppView(); foreach ([null,0,37.5,100] as $n) '
                'echo $v->element("practice/result_summary", ["result"=>["accuracy"=>$n],"labels"=>[]]);')
    versions_css = versions()[0]
    page.route(origin + "/__score", lambda route: route.fulfill(headers={
        "Content-Type": "text/html; charset=utf-8", "Content-Security-Policy": "default-src 'self'; style-src 'self'"
    }, body=f'<link rel="stylesheet" href="{versions_css}"><main class="learning-dashboard">{rings}</main>'))
    page.goto(origin + "/__score")
    values = page.locator(".dashboard-score-value")
    assert values.count() == 4 and values.nth(0).inner_text().endswith("未測定")
    assert not values.nth(0).locator("svg").count()
    for i, amount in enumerate(["0", "37.5", "100"], start=1):
        ring = values.nth(i).locator("circle").last
        assert ring.evaluate("el => getComputedStyle(el).strokeDasharray").startswith(amount + "px")
        assert ring.evaluate("el => getComputedStyle(el).stroke") != "none"
    # Apache closes every public response at the outer restore fence, including direct static files.
    if not staging:
        (sandbox / "closed").touch()
        for path in ["/", "/css/ui.css", "/admin"]:
            assert page.goto(origin + path).status == 503
        (sandbox / "closed").unlink()
    file.write_text(json.dumps(env | {"WITHDRAWAL_ADMISSION": "isolated"}))
    if staging:
        assert stage_request("/", authenticated=True).endswith("\n503")
    else:
        assert page.goto(origin + "/").status == 503
    run("php", "bin/cake.php", "cache", "clear", "_cake_model_", ok=False)
    file.write_text(json.dumps(env))
    browser.close()
if staging:
    assert (snapshot(legacy_public), snapshot(legacy_private)) == legacy_before
    for log in (sandbox / "nginx.log", sandbox / "apache.log"):
        contents = log.read_text()
        assert probe_password not in contents and probe_user not in contents
    window.touch()
run("bin/deploy", "status")
# Simulate termination while a child is in progress. Reconcile only in this disposable fixture.
fake("rsync", f'''case "$*" in
  *--files-from=-*) touch "{sandbox}/entered"; sleep 1; touch "{sandbox}/child-finished"; exit 23 ;;
  *) exec {real_rsync} "$@" ;;
esac
''')
process = subprocess.Popen(["bin/deploy", "apply", target, *no_controls],
                           stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
for _ in range(400):
    if (sandbox / "entered").exists():
        break
    assert process.poll() is None
    time.sleep(.05)
assert (sandbox / "entered").exists()
process.kill()
process.wait()
deploy("apply", *no_controls, ok=False)
run("bin/deploy", "status", ok=False)
assert json.loads((private / "deployment.json").read_bytes())["step"] == "assets"
for _ in range(100):
    if (sandbox / "child-finished").exists():
        break
    time.sleep(.05)
assert (sandbox / "child-finished").exists()
(private / "deployment.json").rename(private / "reconciled-interruption.json")
(tools / "rsync").unlink()
migration = root / "config/Migrations/20261231000001_FailingFixture.php"
migration.write_text("<?php throw new RuntimeException('fixture');")
run("git", "add", str(migration))
commit("Fail a synthetic migration")
deploy("apply", *no_controls, ok=False)
assert json.loads((private / "deployment.json").read_bytes())["step"] == "migrations"
assert json.loads((private / "success.json").read_bytes())["commit"] != target
if staging:
    print("PASS staging nginx/Apache TLS, Basic auth, write fence, DB separation, fictional data and guest exercise")
print("PASS split deployment, fenced fast-forward, signing, dry-run, drift and fail-stop recovery")
