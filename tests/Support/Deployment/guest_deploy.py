"""Exercise the real guest CLI and Web paths on a private synthetic deployment.

The candidate and live checkout below never contact the production hostname or database.
Only the GitHub Actions API responses are synthesized.
"""

import base64
import datetime as dt
import fcntl
import hashlib as h
import json
import os
import pty
import secrets
import select
import shutil
import subprocess as sp
import time
from pathlib import Path
from guest_apache import serve

base = Path(os.environ["GUEST03_DEPLOY_SANDBOX"]).resolve()
assert base.parent == Path("/tmp") and base.name.startswith("guest03-live.")
source = Path.cwd()
live = base / "workbooks"
private = base / ".workbooks-private"
public = base / "www/workbooks"
candidate = private / "guest-candidate"
release = private / "guest-release"
old = "d19d51229f3008a365a6ee0d8c61c6749484521a"
main = "c5fb7a4f3b26d721ec3318dacb198aa2693b087f"
php = shutil.which("php")
host = "127.0.0.1"
origin = "https://guest03.test"
port = os.environ["GUEST03_DB_PORT"]
key = base / "owner.pem"
tools = base / "tools"
env = os.environ.copy()
env["PATH"] = str(tools) + ":" + env["PATH"]


def run(*args, cwd=None, code=0, input=None):
    p = sp.run(args, cwd=cwd, env=env, capture_output=True, input=input)
    if p.returncode != code:
        if Path(args[0]).name not in {"git", "php", "composer"}:
            raise RuntimeError(f"{Path(args[0]).name}: code {p.returncode} wanted {code}")
        raise RuntimeError(
            f"{Path(args[0]).name} {str(args[1])[:150]}: code {p.returncode} wanted {code}\n"
            f"{p.stdout.decode(errors='replace')[-2000:]}\n{p.stderr.decode(errors='replace')[-1200:]}"
        )
    return p.stdout


def git(cwd, *args):
    return run("git", "-c", "core.hooksPath=/dev/null", "-C", str(cwd), *args).decode().strip()


def flat(path, data):
    path.write_text(json.dumps(data, ensure_ascii=True, separators=(",", ":")))
    path.chmod(0o600)
    return sha(path.read_bytes())


def sha(data):
    return h.sha256(data).hexdigest()


def sign(op, data):
    fields = data | {"operation": op, "environment": "production"}
    if op != "witness":
        fields["expires"] = str(int(time.time()) + 1200)
    payload = json.dumps(fields, sort_keys=True, separators=(",", ":")).encode()
    sig = run("openssl", "dgst", "-sha256", "-sign", str(key), input=payload)
    flat(release / (op + ".json"), fields | {"signature": base64.b64encode(sig).decode()})


def guest(action, *args, active=candidate, code=0):
    return run(php, str(active / "bin/guest-release"), action, *args, cwd=live, code=code)


def deploy(action, *args, active=candidate, code=0):
    pos = () if action == "status" else (new,)
    return run(php, str(active / "bin/deploy"), action, *pos, *args, cwd=live, code=code)


def binding():
    return json.loads(guest("binding"))


private.mkdir(mode=0o700)
public.mkdir(parents=True, mode=0o700)
tools.mkdir()
for folder in (
    private / "media",
    private / "policies",
    private / "backups",
    private / "restic-repository",
    base / ".shikakumo-tools/bin",
):
    folder.mkdir(parents=True, mode=0o700)
shutil.copy(os.environ["GUEST03_RESTIC"], base / ".shikakumo-tools/bin/restic")
git(source, "clone", "--shared", "--no-checkout", str(source), str(live))
git(live, "switch", "-C", "main", old)
git(source, "clone", "--shared", "--no-checkout", str(source), str(candidate))
candidate.chmod(0o700)
git(candidate, "switch", "-C", "main", main)
changed = set(git(source, "diff", "--name-only", main, "HEAD").splitlines()) | set(
    git(source, "ls-files", "-m", "-o", "--exclude-standard").splitlines()
)
for name in changed:
    if not name.startswith(("bin/", "config/", "deployment/", "src/", "templates/")):
        continue
    source_file = source / name
    dest = candidate / name
    if not source_file.exists():
        dest.unlink(missing_ok=True)
        continue
    dest.parent.mkdir(parents=True, exist_ok=True)
    shutil.copy2(source_file, dest)
for name in [
    "bin/backup",
    "bin/deploy",
    "bin/guest-release",
    "config/environment.php",
    "src/Service/Release/GuestDatabase.php",
    "src/Service/Release/ProductionGuest.php",
    "src/Service/Release/GuestBackupRecord.php",
    "src/Service/Release/GuestRestore.php",
    "deployment/production-guest.php",
]:
    dest = candidate / name
    text = dest.read_text()
    for before, after in {
        "/home/heibon-salaryman": str(base),
        "mysql3120.db.sakura.ne.jp": host,
        "https://shikakumo.heibon-salaryman.com": origin,
        "heibon-salaryman_workbooks_rst": "guest03_restore",
        "heibon-salaryman_workbooks": "guest03_live",
    }.items():
        text = text.replace(before, after)
    dest.write_text(text)
git(candidate, "add", "--all")
git(
    candidate,
    "-c",
    "user.name=Fixture",
    "-c",
    "user.email=fixture@example.invalid",
    "commit",
    "-qm",
    "Guest production-equivalent fixture",
)
new = git(candidate, "rev-parse", "HEAD")
for checkout in [live, candidate]:
    for name in ["tmp/sessions", "tmp/cache/models", "tmp/cache/persistent", "logs"]:
        (checkout / name).mkdir(parents=True, exist_ok=True, mode=0o700)
    shutil.copytree(source / "vendor", checkout / "vendor", symlinks=True, dirs_exist_ok=True)
    (checkout / "config/app_local.php").write_text("<?php return [];\n")
    (checkout / "config/app_local.php").chmod(0o600)
git(live, "fetch", str(candidate), "main:refs/remotes/origin/main")
git(candidate, "update-ref", "refs/remotes/origin/main", new)
run("openssl", "genpkey", "-algorithm", "RSA", "-pkeyopt", "rsa_keygen_bits:2048", "-out", str(key))
pubkey = run("openssl", "pkey", "-in", str(key), "-pubout")
settings = {
    "APP_ENV": "production",
    "APP_RELEASE_MODE": "guest",
    "DEBUG": "false",
    "APP_FULL_BASE_URL": origin,
    "APP_WWW_ROOT": str(public),
    "QUESTION_MEDIA_ROOT": str(private / "media"),
    "MEMBER_POLICY_ROOT": str(private / "policies"),
    "APP_GUEST_OWNER_KEY_SHA256": sha(pubkey),
    "SECURITY_SALT": secrets.token_hex(32),
    "LEARNING_SESSION_EPOCH": secrets.token_hex(16),
    "OPERATION_CONTEXT_EPOCH": secrets.token_hex(16),
    "OPERATION_CONTEXT_ACTIVE_KEY": "test",
    "OPERATION_CONTEXT_KEYS": json.dumps({"test": secrets.token_hex(32)}),
    "DATABASE_URL": f"mysql://guest03_live:{os.environ['DEV004_MYSQL_PASSWORD']}@{host}:{port}/guest03_live?timezone=UTC",
}
flat(private / "environment.json", settings)
stamp = dt.datetime.now(dt.timezone.utc).isoformat(timespec="seconds")
flat(private / "success.json", {"mode": "bootstrap", "commit": old, "at": stamp})
flat(private / "bootstrap-started.json", {"target": old, "at": stamp})
flat(private / "bootstrap-approval.json", {"target": old, "probe_address": host})
(private / "deploy.lock").touch()
(public / ".htaccess").write_bytes((source / "deployment/bootstrap-fence.template").read_bytes())
# Prepare the same initial public image content and a pristine 16-migration DB.
shutil.copytree(live / "webroot/img", public / "img")
run(
    php,
    "-r",
    'require "config/environment.php"; require "vendor/autoload.php"; require "config/bootstrap.php"; exit((new Migrations\\Migrations())->migrate(["target"=>20261206000006])?0:1);',
    cwd=live,
)
guest("prepare")
(release / "owner-public.pem").write_bytes(pubkey)
flat(
    release / "lineage.json",
    {
        field: sha(field.encode())
        for field in ["continuous_closure", "drained", "legacy_media", "member_history", "owner_acceptance"]
    },
)
for db, user, pw, file in [
    ("guest03_live", "guest03_live", os.environ["DEV004_MYSQL_PASSWORD"], "live-db"),
    ("guest03_restore", "guest03_restore", os.environ["GUEST03_RESTORE_PASSWORD"], "restore-db"),
]:
    client = base / (file + ".cnf")
    client.write_text(f"[client]\nuser={user}\npassword={pw}\nprotocol=TCP\nhost={host}\nport={port}\n")
    cli = (
        os.environ["WORKBOOKS_MYSQL_ROOT"] + "/usr/bin/mysql",
        f"--defaults-file={client}",
        "-N",
        "-B",
        "--raw",
        db,
    )
    uuid, hostname, account = (
        run(*cli, "-e", "SELECT @@server_uuid,@@hostname,CURRENT_USER()").decode().strip().split("\t")
    )
    grants = run(*cli, "-e", "SHOW GRANTS").decode().splitlines()
    profile = {
        "database": db,
        "host": host,
        "port": port,
        "uuid": uuid,
        "server_hostname": hostname,
        "user": user,
        "account": account,
        "allow_unescaped_grant": "no",
        "grants": sha(("\n".join(sorted(grants)) + "\n").encode()),
    }
    flat(release / (file + ".json"), profile)
    if file == "restore-db":
        restore = sha(json.dumps(profile, sort_keys=True, separators=(",", ":")).encode())
        flat(release / "restore-credentials.json", {"profile": restore, "password": pw})
initial = json.loads(guest("initial-binding"))
generation = secrets.token_hex(32)
life = {
    "environment": "production",
    "state": "guest-only",
    "generation": generation,
    "first_sha": initial["sha"],
    "bootstrap": initial["bootstrap"],
    "lineage": initial["lineage"],
    "database": initial["database"],
}
sign("initialize", initial | {"generation": generation})
sign(
    "witness", {"generation": generation, "lifecycle": sha(json.dumps(life, separators=(",", ":")).encode())}
)
guest("initialize")
guest("initialize", code=1)
flat(release / "backup-key.json", {"generation": secrets.token_hex(32)})
(private / "restic-password").write_text(secrets.token_hex(32))
run(
    str(base / ".shikakumo-tools/bin/restic"),
    "--no-cache",
    "-r",
    str(private / "restic-repository"),
    "--password-file",
    str(private / "restic-password"),
    "init",
)
for tool in ["mysql", "mysqldump"]:
    native = Path(os.environ["WORKBOOKS_MYSQL_ROOT"]) / "usr"
    runner = tools / tool
    runner.write_text(
        f'#!/bin/sh\nexport LD_LIBRARY_PATH="{native}/lib64"\nexec "{native}/bin/{tool}" "$@"\n'
    )
    runner.chmod(0o700)
(base / "closed").touch()
with serve(base, public) as (req, real_curl, cert, tls):
    curl = tools / "curl"
    curl.write_text(
        f"""#!/bin/sh
case "$*" in
    *"/attempts/"*) cat "{base}/jobs.json" ;;
    *"api.github.com"*) cat "{base}/ci.json" ;;
    *) exec "{real_curl}" -q --cacert "{cert}" --connect-to "guest03.test:443:127.0.0.1:{tls}" "$@" ;;
esac
"""
    )
    curl.chmod(0o700)
    flat(
        base / "jobs.json",
        {
            "jobs": [
                {"name": name, "status": "completed", "conclusion": "success"}
                for name in ["checks", "Full regression"]
            ]
        },
    )

    def ci(conclusion):
        flat(
            base / "ci.json",
            {
                "workflow_runs": [
                    {
                        "id": 12,
                        "run_attempt": 1,
                        "status": "completed",
                        "conclusion": conclusion,
                        "event": "push",
                        "head_branch": "main",
                        "head_sha": new,
                        "path": ".github/workflows/ci.yml",
                        "head_repository": {"full_name": "hitosh308/workbooks"},
                    }
                ]
            },
        )

    ci("failure")
    deploy("check", code=1)
    ci("success")
    print(deploy("check").decode().strip(), flush=True)
    deploy("dry-run")
    deploy("review")
    b = binding()
    sign("predeploy", b | {"candidate": new})
    dump = run(php, str(candidate / "bin/backup"), "production", "predeploy", cwd=live)
    snapshot = json.loads(dump)["snapshot_id"]
    catalogue = json.loads(guest("snapshot", snapshot))["catalogue"]
    restore_binding = b | {"snapshot": snapshot, "catalogue": catalogue, "destination": restore}
    sign("restore", restore_binding)
    approval_path = release / "restore.json"
    altered = json.loads(approval_path.read_bytes())
    altered["signature"] = base64.b64encode(b"not the owner signature").decode()
    flat(approval_path, altered)
    guest("restore", snapshot, code=1)
    assert not (release / "restore.used").exists()
    sign("restore", restore_binding)
    guest("restore", snapshot)
    guest("restore", snapshot, code=1)
    public_digest = sha((private / "review/manifest.json").read_bytes())
    sign(
        "deploy",
        b | {"candidate": new, "snapshot": snapshot, "catalogue": catalogue, "public": public_digest},
    )
    deploy("apply", "--backup", snapshot, "--approve-public", "index.php", "extra.php", code=1)
    print(
        deploy("apply", "--backup", snapshot, "--approve-public", "index.php", ".htaccess").decode().strip(),
        flush=True,
    )
    print(deploy("status", active=live).decode().strip(), flush=True)
    assert req("/css/ui.css")[1] == 503
    (base / "closed").unlink()
    for path in ["/", "/css/ui.css", "/admin/login", "/api/v1/question-reports"]:
        assert req(path)[1] == 503, (path, req(path)[1])
    assert req("/css/ui.css", wrong_host=True)[1] == 403
    assert req("/css/ui.css", use_tls=False)[1] == 403
    (base / "smoke-active").touch()
    assert req("/css/ui.css")[1] == 401
    assert req("/css/ui.css", owner=True)[1] == 503
    sign("smoke", json.loads(guest("binding", active=live)) | {"owner": "fixture-owner"})
    assert req("/css/ui.css", owner=True) == ((live / "webroot/css/ui.css").read_bytes(), 200), req(
        "/css/ui.css", owner=True
    )[1]
    assert req("/admin/login", owner=True)[1] == 200, req("/admin/login", owner=True)[1]
    assert req("/account/login", owner=True)[1] == 404
    (base / "smoke-active").unlink()
    guest("open", active=live, code=1)
    b = json.loads(guest("binding", active=live))
    inspection = flat(release / "inspection.json", b | {"result": "passed", "snapshot": snapshot})
    sign("open", b | {"snapshot": snapshot, "catalogue": catalogue, "inspection": inspection})
    guest("open", active=live)
    assert req("/css/ui.css")[1] == 200
    assert req("/")[1] == 200
    assert req("/account/login")[1] == 404
    run(php, "bin/cake.php", "purge_guest_sessions", cwd=live)
    run(php, "bin/cake.php", "report_notifications", cwd=live, code=1)
    run(php, "bin/backup", "production", "daily", cwd=live)
    guest("close", active=live)
    assert req("/css/ui.css")[1] == 503
    run(php, "bin/cake.php", "purge_guest_sessions", cwd=live, code=1)
    print(
        "Production-equivalent fixture: init, signed predeploy, restic restore, normal deploy, open, daily and close PASS"
    )
    with open(release / "gate", "rb") as held:
        fcntl.flock(held, fcntl.LOCK_SH)
        before = (release / "fence.json").read_bytes()
        guest("open", active=live, code=1)
        assert (release / "fence.json").read_bytes() == before
    b = json.loads(guest("binding", active=live))
    sign("owner-init", b | {"login": "fixture_owner"})
    run(php, "bin/cake.php", "admin_owner", "init", "fixture_owner", cwd=live, code=1)
    parent, terminal = pty.openpty()
    proc = sp.Popen(
        [php, "bin/cake.php", "admin_owner", "init", "fixture_owner"],
        cwd=live,
        env=env,
        stdin=terminal,
        stdout=terminal,
        stderr=sp.DEVNULL,
    )
    os.close(terminal)
    assert select.select([parent], [], [], 8)[0] and len(os.read(parent, 1024).strip()) >= 15
    assert proc.wait(timeout=8) == 0
    os.close(parent)
    sign("manual", b)
    manual = json.loads(run(php, "bin/backup", "production", "manual", cwd=live))
    assert manual["result"] == "success" and manual["snapshot_id"] != snapshot

    def cleanup_database():
        run(
            os.environ["WORKBOOKS_MYSQL_ROOT"] + "/usr/bin/mysql",
            "--defaults-file=" + str(base / "admin.cnf"),
            "-e",
            "DROP DATABASE guest03_restore; CREATE DATABASE guest03_restore;",
        )

    cleanup_database()
    with (candidate / "templates/Information/show.php").open("a") as file:
        file.write("\n")
    git(candidate, "add", "templates/Information/show.php")
    git(
        candidate,
        "-c",
        "user.name=Fixture",
        "-c",
        "user.email=fixture@example.invalid",
        "commit",
        "-qm",
        "Subsequent guest deployment fixture",
    )
    new = git(candidate, "rev-parse", "HEAD")
    git(live, "fetch", str(candidate), "main:refs/remotes/origin/main")
    git(candidate, "update-ref", "refs/remotes/origin/main", new)
    ci("success")
    (base / "closed").touch()
    deploy("check")
    deploy("dry-run")
    deploy("review")
    sign("predeploy", b | {"candidate": new})
    second = json.loads(run(php, str(candidate / "bin/backup"), "production", "predeploy", cwd=live))
    snapshot = second["snapshot_id"]
    catalogue = json.loads(guest("snapshot", snapshot))["catalogue"]
    sign("restore", b | {"snapshot": snapshot, "catalogue": catalogue, "destination": restore})
    guest("restore", snapshot)
    sign(
        "deploy",
        b
        | {
            "candidate": new,
            "snapshot": snapshot,
            "catalogue": catalogue,
            "public": sha((private / "review/manifest.json").read_bytes()),
        },
    )
    deploy("apply", "--backup", snapshot)
    deploy("status", active=live)
    (base / "closed").unlink()
    assert req("/css/ui.css")[1] == 503
    print(
        "Follow-up fixture: held gate refused maintenance, TTY owner init, manual backup, second differential deploy PASS"
    )
