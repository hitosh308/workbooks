"""Black-box checks on the disposable checkout, HTTPS vhost and MySQL created by run.sh."""
import fcntl
from datetime import datetime, timedelta, timezone
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
import time
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright

root = Path.cwd()
sandbox = root.parent
public = sandbox / "www" / root.name
private = sandbox / f".{root.name}-private"
file = private / "environment.json"
origin = os.environ["DEPLOY_TEST_ORIGIN"]
staging = os.environ.get("DEPLOY_TEST_MODE") == "staging"
database = "heibon-salaryman_workbooks_stg" if staging else "dev004_sandbox"
target = subprocess.check_output(["git", "rev-parse", "HEAD"], text=True).strip()
tools = sandbox / "tools"
real_curl = shutil.which("curl")
os.environ["PATH"] = str(tools) + os.pathsep + os.environ["PATH"]


def run(*cmd, ok=True):
    p = subprocess.run(cmd, capture_output=True, text=True)
    launcher = Path(cmd[0]).name in ("deploy", "approved-deploy")
    if (p.returncode == 0) != ok:
        # bin/deploy outputs only item names. Suppress all other programs' diagnostics.
        raise AssertionError((cmd[0], p.returncode, p.stdout + p.stderr if launcher else "failed"))
    return p.stdout + p.stderr if not ok and launcher else p.stdout


def deploy(action, *extra, ok=True):
    return run("bin/deploy", action, target, *extra, ok=ok)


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
    run("git", "rm", "deployment/inspect.php", "config/environment.php")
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
    env.update(APP_FULL_BASE_URL=origin, DEPLOY_DB_HOST="127.0.0.1", DEPLOY_DB_NAME="dev004_sandbox",
               DEPLOY_DB_PORT=os.environ["DEPLOY_TEST_DB_PORT"], DEPLOY_DB_USER="dev004_sandbox",
               DEPLOY_DB_UUID=os.environ.pop("DEPLOY_TEST_UUID"), DEPLOY_FIXTURE_DSN=os.environ.pop("DEPLOY_TEST_DSN"))
    draft.write_text(json.dumps(env))
    draft.replace(file)
    # Provision the disposable schema only. The deployment under test may never do this.
    run("php", "bin/cake.php", "migrations", "migrate")
    # The one-off fixture provision stops before retiring its generated Cake schema lock.
    (root / "config/Migrations/schema-dump-default.lock").rename(private / "fixture-schema.lock")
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
    bootstrap("apply", *apply_args)
    assert "mode production-bootstrap" in run("bin/deploy", "status")
    bootstrap("apply", *apply_args, ok=False)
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
    print("PASS production bootstrap, legacy preflight, empty MySQL, closure, rollback evidence and replay refusal")


# The fixture itself is Python, but the deployed command and its children must work without it.
fake("python3", "exit 127\n")
if os.environ.get("DEPLOY_TEST_MODE") == "bootstrap":
    bootstrap_fixture()
    raise SystemExit(0)

if staging:
    # Point the fixed staging identity at the disposable checkout and local TLS port.
    for name in ("bin/deploy", "config/environment.php"):
        path = root / name
        path.write_text(path.read_text().replace("/home/heibon-salaryman/staging.workbooks", str(root))
                        .replace("https://staging-shikakumo.heibon-salaryman.com", origin))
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
    profile = {"checkout": str(root), "origin": origin, "database": database, "user": "dev004_sandbox",
               "host": "localhost", "port": "3306", "socket": socket, "uuid": uuid}
    profile_path = private / "verification.json"
    for key, bad in [("checkout", str(sandbox / "workbooks")), ("origin", "https://shikakumo.heibon-salaryman.com"),
                     ("database", "heibon-salaryman_workbooks"), ("uuid", "other"),
                     ("probe_address", "https://deploy.test"), ("probe_address", "127.0.0.3")]:
        profile_path.write_text(json.dumps(profile | {key: bad}))
        deploy("check", ok=False)
    profile_path.write_text(json.dumps(profile | {"probe_address": "127.0.0.2"}))
    deploy("check")
    run("env", "CURL_CA_BUNDLE=/dev/null", "bin/deploy", "check", target, ok=False)
    profile_path.write_text(json.dumps(profile))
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
invalid_settings = [("APP_ENV", "production"), ("APP_WWW_ROOT", str(root)), ("OPERATION_CONTEXT_KEYS", "{{"),
                    ("DATABASE_URL", env["DATABASE_URL"].replace(f"/{database}?", "/heibon-salaryman_workbooks?")),
                    ("DATABASE_URL", env["DATABASE_URL"].replace("timezone=UTC", "timezone=%2B09%3A00")),
                    ("SECURITY_SALT", None), ("WITHDRAWAL_ADMISSION", "isolated")]
if staging:
    invalid_settings += [("APP_ENV", "dev004-isolated"), ("DEBUG", "true"),
                         ("APP_FULL_BASE_URL", "https://shikakumo.heibon-salaryman.com"),
                         ("APP_WWW_ROOT", str(legacy_public))]
else:
    invalid_settings.append(("DEPLOY_DB_UUID", "other"))
for key, bad in invalid_settings:
    changed = env.copy()
    if bad is None:
        changed.pop(key)
    else:
        changed[key] = bad
    file.write_text(json.dumps(changed))
    deploy("check", ok=False)
file.write_text(json.dumps(env))
if staging:
    assert run("env", "-i", "PATH=" + os.environ["PATH"], "php", "-r",
               'require "config/paths.php"; echo WWW_ROOT;') == str(public) + "/"
    run("env", "DEBUG=true", "php", "bin/cake.php", "--help", ok=False)
    for role in ("read", "write"):
        local.write_text("<?php return ['Datasources' => ['default' => ['" + role + "' => "
                         "['database' => 'heibon-salaryman_workbooks']]]];")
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
fake("rsync", "exit 23\n")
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
    tls = urlsplit(origin)
    request = [real_curl, "-q", "--noproxy", "*", "--silent", "--output", "/dev/null",
               "--write-out", "%{http_code}", "--resolve", f"{tls.hostname}:{tls.port}:127.0.0.1"]
    file.rename(private / "environment.saved")
    assert run(*request, origin + "/") == "503"
    (private / "environment.saved").rename(file)
    assert run(*request, origin + "/") == "200"
    assert run(*request, "--header", "Host: shikakumo.heibon-salaryman.com", origin + "/css/ui.css") == "403"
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

# Web workers bootstrap exclusively from the private file. Close the synthetic write window
# only after deployment, then seed the disposable DB for a real guest form submission.
(sandbox / "window").unlink()
seeds = ["DevelopmentMastersSeed", "DevelopmentCatalogSeed", "DevelopmentPracticeSeed", "DevelopmentQuestionMetadataSeed"]
seed_source = "Seeds"
if staging:
    # Adapt private copies of the fictional seeds to the disposable staging database.
    seed_source = "../tmp/staging-seeds"
    seed_dir = root / "config" / seed_source
    seed_dir.mkdir()
    for seed in seeds:
        fixture = (root / "config/Seeds" / f"{seed}.php").read_text()
        (seed_dir / f"{seed}.php").write_text(fixture.replace("'dev004-isolated'", "'staging'")
                                             .replace("'dev004_sandbox'", f"'{database}'"))
for seed in seeds:
    run("php", "-r", 'require "vendor/autoload.php"; require "config/bootstrap.php"; '
        'exit((new Migrations\\Migrations())->seed(["seed" => $argv[1], "source" => $argv[2]]) ? 0 : 1);',
        seed, seed_source)
with sync_playwright() as playwright:
    browser = playwright.chromium.launch(executable_path=os.environ["DEV008_CHROMIUM"], args=[
        "--no-sandbox", "--no-proxy-server", f"--host-resolver-rules=MAP {urlsplit(origin).hostname} 127.0.0.1"])
    page = browser.new_page(ignore_https_errors=True)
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
    assert page.goto(origin + "/config/app.php").status == 403
    page.goto(origin)
    assert versions() == urls
    (sandbox / "window").touch()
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
    (sandbox / "closed").touch()
    for path in ["/", "/css/ui.css", "/admin"]:
        assert page.goto(origin + path).status == 503
    (sandbox / "closed").unlink()
    file.write_text(json.dumps(env | {"WITHDRAWAL_ADMISSION": "isolated"}))
    assert page.goto(origin + "/").status == 503
    run("php", "bin/cake.php", "cache", "clear", "_cake_model_", ok=False)
    file.write_text(json.dumps(env))
    browser.close()
if staging:
    assert (snapshot(legacy_public), snapshot(legacy_private)) == legacy_before
run("bin/deploy", "status")
# Simulate termination while a child is in progress. Reconcile only in this disposable fixture.
fake("rsync", f'touch "{sandbox}/entered"; sleep 1; touch "{sandbox}/child-finished"; exit 23\n')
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
print("PASS split deployment, fenced fast-forward, signing, dry-run, drift and fail-stop recovery")
