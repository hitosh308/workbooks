"""Exercise both staging backup entry points with a disposable MySQL and checkout."""
from datetime import datetime, timedelta, timezone
import fcntl
import hashlib
from io import BytesIO
import json
import os
from pathlib import Path
import re
import secrets
import shutil
import struct
import subprocess
import tarfile
import time
import sys
from zipfile import ZipFile
from urllib.parse import urlsplit
from zoneinfo import ZoneInfo

if not __debug__:
    raise SystemExit("The staging archive regression requires Python assertions.")

source, sandbox = map(Path, sys.argv[1:])
root = sandbox / "staging.workbooks"
private = sandbox / ".staging.workbooks-private"
public = sandbox / "www/staging.workbooks"
tools = sandbox / "tools"
mysql_bin = Path(os.environ["WORKBOOKS_MYSQL_ROOT"]) / "usr/bin"
ds = os.environ.pop("DEPLOY_TEST_DSN")
password = urlsplit(ds).password
database = "heibon-salaryman_workbooks_stg"
restore_db = "heibon-salaryman_workbooks_rst"
origin = "https://staging-shikakumo.heibon-salaryman.com"
deployed_sha = "d78de6a6e2685dd93ebc381cb9c4f698ce1edf24"
os.environ["PATH"] = str(tools) + os.pathsep + os.environ["PATH"]


def run(*args, payload=None):
    process = subprocess.run(args, input=payload, capture_output=True, cwd=root if root.exists() else sandbox)
    assert process.returncode == 0, (args[0], process.returncode)
    return process.stdout


def git(*args):
    return run("git", *args).decode().strip()


def write_json(path, value):
    path.write_text(json.dumps(value))


def sql(statement, name=database, client="client"):
    return run(mysql_bin / "mysql", f"--defaults-file={sandbox / (client + '.cnf')}", "-NB", name, payload=statement)


def backup(mode, identifier=None, *, method=True, environment="staging", script=None, expected="complete"):
    args = [environment, mode] + (["--method=archive"] if method else []) + ([identifier] if identifier else [])
    process = subprocess.run(
        ["php", "-d", "memory_limit=24M", script or cli, *args], cwd=root, capture_output=True,
    )
    if expected == "usage":
        assert process.returncode == 2 and b"Usage:" in process.stderr
        return None
    assert not process.stderr and all(value not in process.stdout for value in (key, password.encode()))
    record = json.loads(process.stdout)
    assert record["phase"] == expected and process.returncode == int(expected != "complete"), record
    if method:
        assert "snapshot_id" not in record and record["method"] == "tar-gzip-openssl-v1"
    assert not (private / "backup-archive-work").exists() or expected == "deploy-lock"
    return record


def fixture_commit():
    git("add", "-u")
    git("-c", "user.name=Fixture", "-c", "user.email=fixture@example.invalid", "commit", "-qm", "Fixture settings")
    sha = git("rev-parse", "HEAD")
    write_json(private / "success.json", {"commit": sha})
    return sha


# Fetch only the deployed commit into the fixture, including from a depth-one CI checkout.
git("init", "-q", root)
local_commit = subprocess.run(
    ["git", "-C", source, "cat-file", "-e", f"{deployed_sha}^{{commit}}"], capture_output=True,
)
fixture_source = source if local_commit.returncode == 0 else git("-C", source, "remote", "get-url", "origin")
git("fetch", "-q", "--no-tags", "--depth=1", fixture_source, deployed_sha)
assert git("rev-parse", "FETCH_HEAD") == deployed_sha
git("switch", "-q", "--detach", deployed_sha)
shutil.copytree(source / "vendor", root / "vendor", symlinks=True)
for path in (private, private / "media", private / "media/images", private / "policies", private / "sessions",
             private / "backups", private / "archive-backups", private / "archive-restores",
             private / "restic-repository", public / "img", public / "img/category"):
    path.mkdir(mode=0o700)
(private / "backup-status.json").write_text('{"environment":"staging","last_success_at":null}')
(private / "restic-repository/fixture").write_text("existing restic bytes")
(private / "restic-password").write_text("fixture restic password")
checks = {name: (private / name).read_bytes() for name in
          ("backup-status.json", "restic-repository/fixture", "restic-password")}
key_path = private / "backup-archive.key"
key = secrets.token_hex(32).encode()
key_path.write_bytes(key + b"\n")
write_json(private / "environment.json", {
    "APP_ENV": "staging", "DEBUG": "false", "APP_WWW_ROOT": str(public), "APP_FULL_BASE_URL": origin,
    "DATABASE_URL": ds, "SECURITY_SALT": secrets.token_hex(32),
})
env_config = root / "config/environment.php"
env_config.write_text(env_config.read_text().replace("/home/heibon-salaryman", str(sandbox)))
staging_config = root / "config/staging.php"
uuid = os.environ["DEPLOY_TEST_UUID"]
staging_config.write_text(staging_config.read_text().replace("mysql3120.db.sakura.ne.jp", "127.0.0.1")
                          .replace("a8cb78c3-e172-11f1-a547-5254008f6afc", uuid))
identity = {"host": "127.0.0.1", "port": os.environ["DEPLOY_TEST_DB_PORT"], "uuid": uuid, "database": database}
profile = identity | {"checkout": str(root), "origin": origin, "user": database}
write_json(private / "verification.json", profile)
write_json(private / "sakura-shared-mysql.json", identity | {
    "account": f"{database}@%", "server_hostname": sql(b"SELECT @@hostname;").decode().strip(),
    "allow_unescaped_grant": True,
})
old_sha = fixture_commit()

bundle = private / ("backup-cli-" + "f" * 40)
bundle.mkdir(mode=0o700)
cli = bundle / "backup"
cli.write_text((source / "bin/backup").read_text().replace("/home/heibon-salaryman", str(sandbox)))
shutil.copyfile(source / "bin/backup-archive.php", bundle / "backup-archive.php")
dump = tools / "mysqldump"
dump.write_text(f'''#!/bin/sh
set -eu
secret=$(cat "{sandbox}/fixture-secret")
for arg in "$@"; do
case "$arg" in *"$secret"*) exit 42 ;; esac
done
if env | grep -Fq -- "$secret"; then exit 42; fi
[ "$(stat -c %a "${{1#--defaults-file=}}")" = 600 ]
exec "{mysql_bin}/mysqldump" "$@"
''')
dump.chmod(0o700)
(sandbox / "fixture-secret").write_text(password)
sql(b"CREATE TABLE admin_sessions (id INT PRIMARY KEY, token VARCHAR(32)) ENGINE=InnoDB;"
    b"CREATE TABLE member_sessions LIKE admin_sessions;"
    b"CREATE TABLE content LIKE admin_sessions;"
    b"INSERT INTO admin_sessions VALUES (1, 'admin-secret-fixture');"
    b"INSERT INTO member_sessions VALUES (1, 'member-secret-fixture');"
    b"INSERT INTO content VALUES (42, 'kept-fixture');")

large_file = public / "img/category/cover.jpg"
with large_file.open("wb") as media:
    for _ in range(32):
        media.write(os.urandom(1024 * 1024))
(public / "img/excluded.svg").write_text("excluded format")
long_path = public / "img" / ("nested" * 11) / ("category" * 6) / "cover.png"
long_path.parent.mkdir(parents=True)
long_path.write_bytes(b"long ustar path")
(private / "media/images/kept.png").write_bytes(b"private media")
(private / "policies" / ("a" * 64 + ".txt")).write_text("policy fixture")
(private / "sessions/excluded").write_text("file session fixture")

backup("manual", environment="production", expected="usage")
backup("predeploy", method=False, expected="usage")
backup("predeploy", expected="write-window")
(private / "write-window").touch()
with (private / "deploy.lock").open("r+b") as lock:
    fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
    backup("predeploy", expected="deploy-lock")
key_path.chmod(0o644)
backup("predeploy", expected="archive-configuration")
key_path.chmod(0o600)
write_json(private / "verification.json", profile | {"uuid": "00000000-0000-0000-0000-000000000000"})
backup("predeploy", expected="database-identity")
write_json(private / "verification.json", profile)

# Change a file after computing the inventory but before tar reads it.
tar = shutil.which("tar")
wrapper = tools / "tar"
marker = private / "media/images/kept.png"
wrapper.write_text(f'#!/bin/sh\nprintf mutated > "{marker}"\nexec "{tar}" "$@"\n')
wrapper.chmod(0o700)
backup("predeploy", expected="archive-verify")
wrapper.unlink()
marker.write_bytes(b"private media")
assert not list((private / "archive-backups").iterdir())

record = backup("predeploy")
bid = record["backup_id"]
assert re.fullmatch(r"wba1-\d{8}T\d{6}Z-[a-f0-9]{32}", bid)
assert record["deployed_sha"] == old_sha and record["last_success_at"] is None
assert git("rev-parse", "HEAD") == old_sha and not git("status", "--porcelain")
assert all((private / name).read_bytes() == content for name, content in checks.items())
archive = private / "archive-backups" / (bid + ".wba")
assert archive.stat().st_mode & 0o777 == 0o600
sealed = archive.read_bytes()
assert hashlib.sha256(sealed).hexdigest() == record["archive_sha256"]
assert all(value not in sealed for value in (b"kept-fixture", old_sha.encode(), record["sql_sha256"].encode()))
status = (private / "backup-archive-status.json").read_bytes()
assert json.loads(status) == record
def rejected(data):
    archive.write_bytes(data)
    backup("prepare-deploy", bid, expected="archive-verify")
    assert not list((private / "backups").iterdir())

magic = len(b"WORKBOOKS-ARCHIVE-1\n")
size = struct.unpack_from(">I", sealed, magic + 32)[0]
frame = magic + 32 + 4 + size + 16
frame_bytes = 4 + 1024 * 1024 + 16
for offset in (magic + 1, frame - 10, frame + 8, frame + frame_bytes - 1, len(sealed) - 1):
    rejected(sealed[:offset] + bytes([sealed[offset] ^ 1]) + sealed[offset + 1:])
rejected(sealed[:frame] + sealed[frame + frame_bytes:frame + 2 * frame_bytes]
         + sealed[frame:frame + frame_bytes] + sealed[frame + 2 * frame_bytes:])
rejected(sealed[:frame] + sealed[frame + frame_bytes:])
rejected(sealed[:-20])
rejected(sealed + b"extra")
archive.write_bytes(sealed)
key_path.write_bytes(secrets.token_hex(32).encode() + b"\n")
backup("verify", bid, expected="archive-verify")
key_path.write_bytes(key + b"\n")
backup("verify", "../outside", expected="archive-read")
assert backup("verify", bid)["archive_sha256"] == record["archive_sha256"]
backup("restore", bid)
restored = private / "archive-restores" / bid
assert (restored / large_file.relative_to(sandbox)).read_bytes() == large_file.read_bytes()
assert (restored / long_path.relative_to(sandbox)).read_bytes() == b"long ustar path"
assert (restored / marker.relative_to(sandbox)).read_bytes() == b"private media"
assert (restored / private.name / "policies" / ("a" * 64 + ".txt")).read_text() == "policy fixture"
assert not {p.name for p in restored.rglob("*")} & {
    "excluded.svg", "excluded", "environment.json", "client.cnf", "restic-password",
}
backup("restore", bid, expected="archive-restore")
backup("prepare-deploy", bid)
deploy_sql = private / "backups" / (bid + ".sql")
dump_bytes = deploy_sql.read_bytes()
assert deploy_sql.stat().st_mode & 0o777 == 0o600
assert dump_bytes == (restored / private.name / "backup-archive-work/database.sql").read_bytes()
assert hashlib.sha256(dump_bytes).hexdigest() == record["sql_sha256"]
assert "admin-secret-fixture" not in dump_bytes.decode() and "member-secret-fixture" not in dump_bytes.decode()
assert deploy_sql.stat().st_mtime == datetime.fromisoformat(record["created_at"]).timestamp()
assert (private / "backup-archive-status.json").read_bytes() == status
backup("prepare-deploy", bid, expected="deploy-sql-conditions")
assert deploy_sql.read_bytes() == dump_bytes

# Import through a separate account restricted to the disposable restore schema.
restore_pass = secrets.token_hex(24)
sql((f"CREATE USER 'archive_restore'@'localhost' IDENTIFIED BY '{restore_pass}';"
     f"GRANT ALL ON `heibon-salaryman\\_workbooks\\_rst`.* TO 'archive_restore'@'localhost';").encode(),
    name=restore_db, client="admin")
(sandbox / "restore.cnf").write_text(
    f"[client]\nuser=archive_restore\npassword={restore_pass}\nsocket={os.environ['DEV004_MYSQL_SOCKET']}\n",
)
sql(dump_bytes, name=restore_db, client="restore")
assert sql(b"SELECT COUNT(*) FROM admin_sessions; SELECT COUNT(*) FROM member_sessions; SELECT * FROM content;",
           name=restore_db, client="restore") == b"0\n0\n42\tkept-fixture\n"

shutil.copyfile(cli, root / "bin/backup")
shutil.copyfile(bundle / "backup-archive.php", root / "bin/backup-archive.php")
git("add", "bin/backup-archive.php")
new_sha = fixture_commit()
backup("prepare-deploy", bid, expected="deploy-sql-conditions")
large_file.unlink()
expired_cli = private / ("backup-cli-" + "e" * 40)
expired_cli.mkdir(mode=0o700)
(expired_cli / "backup").write_text(cli.read_text().replace("new DateTimeImmutable('now'", "new DateTimeImmutable('2 days ago'"))
shutil.copyfile(bundle / "backup-archive.php", expired_cli / "backup-archive.php")
expired = backup("predeploy", script=expired_cli / "backup")
backup("prepare-deploy", expired["backup_id"], expected="deploy-sql-conditions")
assert not (private / "backups" / (expired["backup_id"] + ".sql")).exists()
daily = backup("daily", script=root / "bin/backup")
manual = backup("manual", script=root / "bin/backup")
assert daily["last_success_at"] == daily["finished_at"] == manual["last_success_at"]
assert new_sha == daily["deployed_sha"] == manual["deployed_sha"]
backup("prepare-deploy", manual["backup_id"], expected="deploy-sql-conditions")
assert all((private / name).read_bytes() == content for name, content in checks.items())
assert archive.read_bytes() == sealed
assert len(list((private / "archive-backups").glob("*.wba"))) == 4

# The three-argument compatibility entry point still dispatches to restic.
restic = sandbox / ".shikakumo-tools/bin/restic"
restic.parent.mkdir(parents=True)
restic.write_text('#!/bin/sh\nprintf \'{"message_type":"summary","snapshot_id":"'
                 + 'a' * 64 + '"}\\n\'\n')
restic.chmod(0o700)
legacy = backup("manual", method=False, script=root / "bin/backup")
assert legacy["snapshot_id"] == "a" * 64 and "backup_id" not in legacy
print("PASS staging archive: detached CLI, locking, MySQL readback, GCM, inventory, memory and restic dispatch")

# Coordinator acceptance uses the same isolated MySQL and real archive CLI. Only the
# deploy engine/CI/HTTPS and site-specific external job controller are fixtures;
# the engine's real HTTPS and migration coverage remains in verify.py.
import time
started_auto = time.monotonic()
remote = sandbox / 'auto-origin.git'
runner = private / 'bootstrap-staging.php'
for name in ('deploy-staging', 'deploy-staging-aut.php', 'deploy-staging-settings.php', 'deploy-lock.php'):
    content = (source / 'bin' / name).read_text().replace('/home/heibon-salaryman/staging.workbooks', str(root))
    content = content.replace('https://github.com/hitosh308/workbooks.git', str(remote))
    content = content.replace('CI_TIMEOUT_SECONDS = 900', 'CI_TIMEOUT_SECONDS = 4')
    content = content.replace('CI_POLL_SECONDS = 20', 'CI_POLL_SECONDS = 1')
    (root / 'bin' / name).write_text(content)
(root / 'src/Service/Drive').mkdir(parents=True, exist_ok=True)
for name in ('DriveSettings.php', 'DriveHttp.php', 'Aut017Preservation.php'):
    shutil.copyfile(source / 'src/Service/Drive' / name, root / 'src/Service/Drive' / name)
shutil.copyfile(source / 'bin/backup', root / 'bin/backup')
# The private archive CLI uses the fixture's fixed HOME and staging paths.
(root / 'bin/backup').write_text((root / 'bin/backup').read_text().replace('/home/heibon-salaryman', str(sandbox)))
(root / 'logs').mkdir(exist_ok=True, mode=0o700)
(root / 'logs').chmod(0o700)
(root / 'bin/deploy').write_text(r'''<?php
require __DIR__ . '/deploy-lock.php';
$action = $argv[1]; $target = $argv[2] ?? '';
$private = dirname(getcwd()) . '/.staging.workbooks-private';
$case = getenv('AUTO_FIXTURE_CASE');
if (getenv('SHIKAKUMO_OWNER_STOP_CONFIRMED') !== false) { exit(2); }
if (in_array($action, ['ci', 'ci-probe']) && $case === 'ci') { exit(1); }
if ($action === 'ci-probe' && $case === 'timeout') { exit(75); }
if ($action === 'ci-probe' && $case === 'wait' && !file_exists("$private/fixture-ci-waited")) {
    touch("$private/fixture-ci-waited"); exit(75);
}
if ($action === 'ci-probe' && $case === 'main-moved' && !file_exists("$private/fixture-main-moved")) {
    touch("$private/fixture-ci-pending"); exit(75);
}
if ($action === 'dry-run' && $case === 'controls') { echo "Control .htaccess: +1 -1 lines\n"; }
if ($action === 'apply') {
    $lock = workbooksDeployLock($private . '/deploy.lock');
    if (!is_file($argv[6] ?? '') || !is_file($private . '/write-window')) { exit(2); }
    file_put_contents($private . '/deployment.json', '{"step":"git"}');
    if ($case === 'apply') { exit(1); }
    if ($case === 'interrupt') {
        touch("$private/fixture-in-apply");
        for ($i = 0; $i < 100 && !file_exists("$private/fixture-end-apply"); $i++) { usleep(50000); }
        if (!file_exists("$private/fixture-end-apply")) { exit(1); }
    }
    if (in_array($case, ['migrations', 'smoke'])) {
        file_put_contents("$private/deployment.json", json_encode(['step' => $case]));
        exit(1);
    }
    passthru('git -c core.hooksPath=/dev/null merge --ff-only ' . escapeshellarg($target), $status);
    if ($status !== 0) { exit(1); }
    file_put_contents($private . '/success.json', json_encode(['commit' => $target]));
    unlink($private . '/deployment.json');
    if ($case === 'settings') {
        // Simulate a candidate missing a required production skill artifact.
        unlink('tools/content/skills/shikakumo-preregistration/references/aut017.md');
    }
}
echo "OK fixture engine\n";
'''.replace("$argv[6]", "$argv[5]"))
controller = private / 'deploy-staging-jobs.php'
controller.write_text(r'''<?php
$input = json_decode(stream_get_contents(STDIN), true);
$action = $argv[1];
$confirmed = getenv('SHIKAKUMO_OWNER_STOP_CONFIRMED');
if (($input['approval'] ?? null) === 'deploy-stg') {
    if ($action === 'preflight' ? $confirmed !== false : $confirmed !== '1') { exit(2); }
} elseif (array_key_exists('approval', $input) || $confirmed !== $input['target']) {
    exit(2);
}
if ($action === 'preflight' && getenv('AUTO_FIXTURE_CASE') === 'night') {
    fwrite(STDERR, 'SECRET_DO_NOT_PRINT'); echo '{"ok":false}'; exit;
}
if ($action === 'drained' && getenv('AUTO_FIXTURE_CASE') === 'drain') {
    echo '{"ok":false}'; exit;
}
if ($action === 'stop' && file_exists(__DIR__ . '/fixture-restored') && getenv('AUTO_FIXTURE_CASE') === 'restop') { echo '{"ok":false}'; exit; }
if ($action === 'stop') { @unlink(__DIR__ . '/fixture-restored'); }
if ($action === 'restore') {
    file_put_contents(__DIR__ . '/fixture-restored', json_encode($input['snapshot']));
    if (in_array(getenv('AUTO_FIXTURE_CASE'), ['restore', 'restop'])) { echo '{"ok":false}'; exit; }
}
echo json_encode(['ok' => true, 'snapshot' => ['aut_running' => false, 'cron_running' => true]]);
''')
(private / 'deploy-staging-jobs.sha256').write_text(hashlib.sha256(controller.read_bytes()).hexdigest())
(root / 'bin/deploy-staging').chmod(0o700)
git('add', 'bin', 'src/Service/Drive')
git('-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid', 'commit', '-qm', 'Coordinator fixture')
git('switch', '-q', '-C', 'main')
previous = git('rev-parse', 'HEAD')
write_json(private / 'success.json', {'commit': previous})
git('clone', '-q', '--bare', root, remote)
git('remote', 'add', 'origin', str(remote))
shutil.copyfile(root / 'bin/deploy-staging', runner)
assert run('php', runner, '--help').startswith(b'Usage: deploy-shikakumo-stg | ')


def next_target():
    old = git('rev-parse', 'HEAD')
    git('-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid',
        'commit', '--allow-empty', '-qm', 'Next deployment')
    new = git('rev-parse', 'HEAD')
    git('push', '-q', 'origin', 'main')
    git('reset', '-q', '--hard', old)
    return new


def automatic(target, case='', resume=True, ok=False):
    env = os.environ | {'AUTO_FIXTURE_CASE': case, 'SHIKAKUMO_OWNER_STOP_CONFIRMED': target}
    p = subprocess.run(['php', runner, 'run', target] + (['--resume-previous'] if resume else []),
                       cwd=root, env=env, capture_output=True)
    assert (p.returncode == 0) == ok, (case, p.returncode)
    assert password.encode() not in p.stdout + p.stderr and key not in p.stdout + p.stderr
    logs = sorted(private.glob('deploy-run-*.json'), key=lambda p: p.stat().st_mtime_ns)
    result = json.loads(logs[-1].read_bytes())
    assert result['result'] == ('success' if ok else 'failure'), result
    assert all(step['duration_ms'] >= 0 for step in result['steps'])
    return result


def clear_test_stops():
    for name in ('write-window', 'aut-queue.stop', 'deployment.json', 'fixture-restored'):
        (private / name).unlink(missing_ok=True)


cron_probe = tools / 'crontab'
cron_probe.write_text("#!/bin/sh\nprintf '%s\\n' '* * * * * SECRET_DO_NOT_PRINT arbitrary-job'\n")
cron_probe.chmod(0o700)
inspected_before = {p: p.read_bytes() for p in private.iterdir() if p.is_file()}
probe = run('php', runner, 'inspect')
assert b'SECRET_DO_NOT_PRINT' not in probe
assert json.loads(probe)['cron'][0]['classification'] == 'requires_local_review'
stdin_probe = run('php', '/dev/stdin', 'inspect', payload=runner.read_bytes())
assert json.loads(stdin_probe) == json.loads(probe)
assert all(p.read_bytes() == content for p, content in inspected_before.items())
target = next_target()
clear_test_stops()
for approval in (None, previous, '1', target.upper()):
    env = os.environ.copy()
    env.pop('SHIKAKUMO_OWNER_STOP_CONFIRMED', None)
    if approval is not None:
        env['SHIKAKUMO_OWNER_STOP_CONFIRMED'] = approval
    denied = subprocess.run(['php', runner, 'run', target], cwd=root, env=env, capture_output=True)
    assert denied.returncode != 0 and b'manual_stop_approval_mismatch' in denied.stderr
    assert not (private / 'write-window').exists() and not (private / 'aut-queue.stop').exists()
assert automatic(target, 'ci')['failed_step'] == 'target-main-ci'
assert not (private / 'write-window').exists()
clear_test_stops()
# An unknown external controller cannot be treated as an empty job list.
controller.rename(private / 'fixture-controller')
assert automatic(target)['reason'] == 'job_stop_adapter_not_installed'
assert (private / 'write-window').exists()
(private / 'fixture-controller').rename(controller)
clear_test_stops()
write_json(private / 'aut-queue-state.json', {
    'format': 'aut-production-queue-1', 'environment': 'staging', 'generation': 'fixture-generation',
    'active': 'unfinished', 'entries': {'unfinished': {'state': 'READY'}},
})
assert automatic(target)['reason'] == 'aut_active_request_requires_drain'
(private / 'aut-queue-state.json').unlink()
clear_test_stops()
(private / 'drive-work').mkdir(mode=0o700)
(private / 'drive-work/pending-support.zip').write_bytes(b'uncertain support publication')
assert automatic(target)['reason'] == 'aut_support_unconfirmed'
(private / 'drive-work/pending-support.zip').unlink()
(private / 'drive-work/queue-publication.json').write_text('{"pending":{}}')
assert automatic(target)['reason'] == 'aut_publication_unconfirmed'
(private / 'drive-work/queue-publication.json').unlink()
(private / 'drive-work').rmdir()
clear_test_stops()
# Retain older issued support even after the fixed support.zip advances. The old
# queue's read-back and the snapshot archive may share bytes, but retain both paths.
support_work = private / 'drive-work'
support_work.mkdir(mode=0o700)
support_snapshot = 'a' * 32
issued_support = b'previous issued support original'
current_support = b'new current support original'
support_hash = hashlib.sha256(issued_support).hexdigest()
(support_work / 'support.zip').write_bytes(current_support)
(support_work / ('support-' + support_snapshot + '.zip')).write_bytes(issued_support)
(support_work / 'in-queue-plan-support.zip').write_bytes(issued_support)
(support_work / 'support-backup.zip').write_bytes(b'excluded arbitrary archive')
write_json(support_work / ('support-receipt-' + support_snapshot + '.json'), {'snapshot_id': support_snapshot})
write_json(support_work / ('support-issuance-' + support_snapshot + '.json'), {
    'manifest': {'snapshot_id': support_snapshot}, 'zip_sha256': support_hash,
})
for bad_target, extra_env in ((target[:12], {}), ('a' * 40, {}), (target, {'APP_ENV': 'production'})):
    rejected_runner = subprocess.run(['php', runner, 'run', bad_target], cwd=root,
                                    env=os.environ | extra_env, capture_output=True)
    assert rejected_runner.returncode != 0 and git('rev-parse', 'HEAD') == previous
    assert not (private / 'write-window').exists()
assert automatic(target, 'drain')['failed_step'] == 'drain'
assert git('rev-parse', 'HEAD') == previous
assert (private / 'write-window').exists() and (private / 'aut-queue.stop').exists()
clear_test_stops()
# Backup failure must never reach apply; preserve the captured originals for investigation.
key_path.rename(private / 'fixture-key')
result = automatic(target)
assert result['failed_step'] == 'backup-readback', result
assert not (private / 'deployment.json').exists()
assert (private / 'deploy-aut/inventory.json').exists()
shutil.rmtree(private / 'deploy-aut')  # disposable fixture, never a production recovery shortcut
(private / 'fixture-key').rename(key_path)
clear_test_stops()
result = automatic(target, 'controls')
assert result['reason'] == 'public_controls_require_individual_review', result
assert not (private / 'deploy-aut').exists()
assert (private / 'write-window').exists()
clear_test_stops()
result = automatic(target, 'apply')
assert result['failed_step'] == 'apply-smoke'
assert (private / 'deployment.json').exists() and not (private / 'fixture-restored').exists()
assert not (private / 'deploy-aut').exists()
assert not (private / 'backups' / (result['backup']['backup_id'] + '.sql')).exists()
assert git('rev-parse', 'HEAD') == previous
clear_test_stops()
# A previously stopped AUT remains stopped, including with explicit resume approval.
(private / 'aut-queue.stop').write_text('owner existing stop')
result = automatic(target, ok=True)
assert git('rev-parse', 'HEAD') == target
assert (private / 'aut-queue.stop').read_text() == 'owner existing stop'
assert not (private / 'write-window').exists()
assert not (private / 'deploy-aut').exists()
assert result['operation_state'] == 'previous'
assert automatic(target)['reason'] == 'already_deployed'
# A partial restore must be stopped again; inability to confirm is an explicit abnormal state.
for case, expected in [('restore', 'confirmed'), ('restop', 'unconfirmed')]:
    clear_test_stops()
    result = automatic(next_target(), case)
    assert result['failed_step'] == 'resume' and result['external_stop'] == expected, result
    assert (private / 'write-window').exists() and (private / 'aut-queue.stop').exists()
    if expected == 'confirmed':
        assert not (private / 'fixture-restored').exists()
    else:
        assert result['operation_state'] == 'external_stop_unconfirmed'
# With no resume approval both markers stay closed and jobs are never restored.
clear_test_stops()
result = automatic(next_target(), resume=False, ok=True)
assert (private / 'write-window').exists() and (private / 'aut-queue.stop').exists()
assert not (private / 'fixture-restored').exists()
assert result['operation_state'] == 'stopped'
# The preserved supplement is in the same authenticated archive as the real SQL.
supplement_id = result['backup']['backup_id']
supplement_cli = private / ('deploy-tools-' + result['target']) / 'backup'
backup('restore', supplement_id, script=supplement_cli)
preserved = private / 'archive-restores' / supplement_id / private.name / 'deploy-aut'
assert (preserved / 'inventory.json').is_file()
assert any(p.name.startswith('blob-') for p in preserved.iterdir())
inventory = json.loads((preserved / 'inventory.json').read_bytes())
for name in ('support-' + support_snapshot + '.zip', 'in-queue-plan-support.zip'):
    assert inventory['sources'][str(support_work / name)] == support_hash
assert inventory['sources'][str(support_work / 'support.zip')] == hashlib.sha256(current_support).hexdigest()
assert str(support_work / 'support-backup.zip') not in inventory['sources']
assert (preserved / ('blob-' + support_hash)).read_bytes() == issued_support
assert len([p for p in preserved.iterdir() if p.name == 'blob-' + support_hash]) == 1
issuance_path = support_work / ('support-issuance-' + support_snapshot + '.json')
issuance_hash = inventory['sources'][str(issuance_path)]
assert json.loads((preserved / ('blob-' + issuance_hash)).read_bytes())['zip_sha256'] == support_hash
assert (support_work / 'in-queue-plan-support.zip').read_bytes() == issued_support

# Inherited-lock spoofing fails; a genuine descriptor remains held across children.
lock_test = r'''
require $argv[1];
$path = $argv[2];
putenv('WORKBOOKS_DEPLOY_LOCK_FD');
$held = workbooksDeployLock($path);
$p = proc_open([PHP_BINARY, '-r', 'require $argv[1]; $l=workbooksDeployLock($argv[2]); echo "held";',
    $argv[1], $path], [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['file','/dev/null','w'],3=>$held],
    $pipes, null, array_replace(getenv(), ['WORKBOOKS_DEPLOY_LOCK_FD'=>'3']));
if (stream_get_contents($pipes[1]) !== 'held' || proc_close($p) !== 0) { exit(1); }
$probe = fopen($path, 'r+b'); if (flock($probe, LOCK_EX|LOCK_NB)) { exit(2); }
'''
run('php', '-r', lock_test, root / 'bin/deploy-lock.php', private / 'deploy.lock')
spoof = subprocess.run(['php', '-r', 'require $argv[1]; workbooksDeployLock($argv[2]);',
                        root / 'bin/deploy-lock.php', private / 'deploy.lock'], cwd=root,
                       env=os.environ | {'WORKBOOKS_DEPLOY_LOCK_FD': '3'}, capture_output=True)
assert spoof.returncode != 0
print(f'PASS staging coordinator: one command, same SHA, CI, backup, drain, apply failure, '
      f'previous stop, resume approval, encrypted supplement and inherited lock ({time.monotonic()-started_auto:.3f}s)')

# Upgrade the disposable staging identity and verify the private image and AUT settings readback.
sql(b"DROP TABLE content, admin_sessions, member_sessions;")
sql(b"DROP TABLE content, admin_sessions, member_sessions;", name=restore_db, client="restore")
shutil.copytree(source / "src", root / "src", dirs_exist_ok=True)
shutil.copytree(source / "config/Migrations", root / "config/Migrations", dirs_exist_ok=True,
                ignore=shutil.ignore_patterns("*.lock"))
for folder in ("logs", "tmp/sessions", "tmp/cache/models", "tmp/cache/persistent"):
    (root / folder).mkdir(mode=0o700, parents=True, exist_ok=True)
    (root / folder).chmod(0o700)
environment_path = private / "environment.json"
environment = json.loads(environment_path.read_text())
environment["QUESTION_MEDIA_ROOT"] = str(private / "media")
write_json(environment_path, environment)
git("add", "src", "config/Migrations")
fixture_commit()
catalog_setup = subprocess.run(["php", "-d", "display_errors=stderr", "-r", r"""
try {
    require 'config/environment.php';
    require 'vendor/autoload.php';
    require 'config/bootstrap.php';
    if (!(new Migrations\Migrations())->migrate()) {
        throw new RuntimeException('Catalog fixture migration failed');
    }
    $db = Cake\Datasource\ConnectionManager::get('default');
    $image = imagecreatetruecolor(1, 1);
    ob_start();
    imagepng($image);
    $id = (new App\Service\MaterialImages($db))->store('archive-cover', ob_get_clean(), 'Cover', 'Fixture', true);
    $db->execute("INSERT INTO materials (code,material_type,title,material_image_id,status,created,modified)
        VALUES ('archive-book','WORKBOOK','Fixture',?,'DRAFT',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))", [$id]);
} catch (Throwable $failure) {
    fwrite(STDERR, $failure::class . ': ' . $failure->getMessage());
    exit(1);
}
"""], cwd=root, capture_output=True)
diagnostic = catalog_setup.stdout + catalog_setup.stderr
assert catalog_setup.returncode == 0, diagnostic.replace(password.encode(), b"[redacted]")[-1200:]
image_name = sql(b"SELECT storage_path FROM material_images;").decode().strip()
image = private / "media" / image_name
image_bytes = image.read_bytes()
image.write_bytes(b"bad")
backup("manual", expected="media-inventory")
image.unlink()
backup("manual", expected="media-inventory")
image.write_bytes(image_bytes)
# Keep the media_assets PNG and the PNG in a retained evidence ZIP in the same restore set.
data = {"kind": "bar", "title": "Fixture totals", "x_label": "Month", "y_label": "Items",
        "points": [["Apr", 4], ["May", 8]]}
figure = run("php", source / "tools/content/skills/shikakumo-preregistration/aut017_s050.php",
             "figure", payload=json.dumps(data).encode())
figure_hash = hashlib.sha256(figure).hexdigest()
figure_code = "m-" + "a" * 32
figure_storage = f"images/import-{figure_hash}.png"
figure_path = private / "media" / figure_storage
figure_path.write_bytes(figure)
sql(f"""
    INSERT INTO media_assets(code,media_type,storage_path,content_hash,mime_type,file_size,alt_text,rights_notes,
        status,created,modified)
    VALUES ('{figure_code}','IMAGE','{figure_storage}',UNHEX('{figure_hash}'),'image/png',{len(figure)},
        'Fixture bar chart','Original fixture','DRAFT',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))
""".encode())
figure_member = f"images/{figure_code}.png"
shared_review = json.dumps({"revision": 1, "shared_material": {"image_sha256": figure_hash},
                            "checks": [{"check_code": "SHARED_MATERIAL", "result": "PASS"}]}).encode()
review_member = "slots/1/1.json"
with BytesIO() as buffer:
    with ZipFile(buffer, "w") as archive:
        archive.writestr("manifest.json", json.dumps({"format": "aut017-evidence-3", "files": {
            figure_member: {"size": len(figure), "sha256": figure_hash},
            review_member: {"size": len(shared_review), "sha256": hashlib.sha256(shared_review).hexdigest()},
        }}))
        archive.writestr(figure_member, figure)
        archive.writestr(review_member, shared_review)
    figure_evidence = buffer.getvalue()
figure_evidence_hash = hashlib.sha256(figure_evidence).hexdigest()
drive_work = private / "drive-work"
drive_work.mkdir(mode=0o700, exist_ok=True)
figure_evidence_path = drive_work / f"in-aut017-{figure_evidence_hash}.zip"
figure_evidence_path.write_bytes(figure_evidence)
figure_evidence_path.chmod(0o600)
issue_bytes = b"retained AUT-017 day original"
issue_digest = hashlib.sha256(issue_bytes).hexdigest()
issue_path = drive_work / f"aut017-{issue_digest}.zip"
issue_path.write_bytes(issue_bytes)
issue_path.chmod(0o600)
temporary = drive_work / ".aut017-build-fixture"
temporary.mkdir(mode=0o700)
(temporary / "evidence.json").write_text("unfinished private worksheet")
job_id = "5a6a5cf8-6930-49d3-90d9-dfc957f28e23"
sql(f"""
    INSERT INTO certifications(code,name,status,created,modified)
        VALUES ('backup-aut017','AUT-017 fixture','DRAFT',UTC_TIMESTAMP(),UTC_TIMESTAMP());
    INSERT INTO exam_versions(certification_id,code,name,status,created,modified)
        VALUES (LAST_INSERT_ID(),'fixture','fixture','DRAFT',UTC_TIMESTAMP(),UTC_TIMESTAMP());
    INSERT INTO aut_profiles(exam_version_id) VALUES (LAST_INSERT_ID());
    SET @profile=LAST_INSERT_ID();
    INSERT INTO admins(login_id,password_hash,role,status,password_changed_at,created,modified)
        VALUES ('backup-fixture',REPEAT('a',60),'OWNER','ACTIVE',UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP());
    INSERT INTO aut_profile_revisions(profile_id,revision_no,settings,settings_hash,approval_status,approved_by,
        approved_at,created) VALUES (@profile,1,JSON_OBJECT(),UNHEX(SHA2('{{}}',256)),
        'APPROVED',LAST_INSERT_ID(),UTC_TIMESTAMP(),UTC_TIMESTAMP());
    INSERT INTO aut_jobs(request_uuid,reservation_group_uuid,profile_id,scheduled_on,question_count,
        issued_revision_id,issued_conditions,status)
    VALUES ('{job_id}','{job_id}',@profile,'2025-10-01',1,LAST_INSERT_ID(),
        JSON_OBJECT('environment','staging','production_date','2025-10-01','day_sha256','{issue_digest}',
            'receipt_waiting', JSON_OBJECT('evidence', JSON_OBJECT('size',{len(figure_evidence)},
                'sha256Checksum','{figure_evidence_hash}')),
            'publication',JSON_OBJECT('zip_original',JSON_OBJECT('size',{len(issue_bytes)},'sha256Checksum','{issue_digest}'))),
        'ISSUING');
""".encode())
sql(b"""INSERT INTO announcements(category,title,body,starts_at,status,modified)
    VALUES ('maintenance','Backup announcement','Fixture','2030-12-17 00:00:00','PUBLISHED',UTC_TIMESTAMP(6));""")
sql(f"""
    SET @cert=(SELECT id FROM certifications WHERE code='backup-aut017');
    SET @exam=(SELECT id FROM exam_versions WHERE certification_id=@cert AND code='fixture');
    INSERT INTO knowledge_items(code,name,status,created,modified)
        VALUES ('backup-group-knowledge','Fixture group knowledge','DRAFT',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6));
    SET @knowledge=LAST_INSERT_ID();
    INSERT INTO questions (certification_id,code,status,created,modified)
        VALUES (@cert,'group-archive-a','DRAFT',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)),
               (@cert,'group-archive-b','DRAFT',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6));
    INSERT INTO question_versions (question_id,version_no,knowledge_item_id,question_type,body,explanation,
        difficulty,shuffle_enabled,status,content_hash,created,modified)
        SELECT id,1,@knowledge,'SINGLE',code,'Fixture','BASIC',1,'DRAFT',UNHEX(REPEAT('01',32)),
            UTC_TIMESTAMP(6),UTC_TIMESTAMP(6) FROM questions WHERE certification_id=@cert;
    INSERT INTO exam_questions (exam_version_id,question_id,question_version_id,status,sort_order,created,modified)
        SELECT @exam,v.question_id,v.id,'DRAFT',0,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6) FROM question_versions v
        JOIN questions q ON q.id=v.question_id WHERE q.certification_id=@cert;
    INSERT INTO question_group_versions (exam_version_id,code,version_no,body,member_count,status,created,modified)
        VALUES (@exam,'archive-group',1,'Fixture material ![plot](media:{figure_code})',2,'DRAFT',
                UTC_TIMESTAMP(6),UTC_TIMESTAMP(6));
    SET @grp=LAST_INSERT_ID();
    INSERT INTO question_group_members (question_group_version_id,position,exam_question_id,question_version_id,question_id)
        SELECT @grp,IF(q.code='group-archive-a',1,2),i.id,i.question_version_id,i.question_id
        FROM exam_questions i JOIN questions q ON q.id=i.question_id WHERE i.exam_version_id=@exam;
    INSERT INTO question_group_media (question_group_version_id,media_asset_id)
        SELECT @grp,id FROM media_assets WHERE code='{figure_code}';
""".encode())
# Back up a second publication on the same date, alongside an already preserved legacy issue.
extra_job = "e8c09856-2036-432e-8158-014c58cef5dc"
extra_bytes = b"second publication fixture"
extra_digest = hashlib.sha256(extra_bytes).hexdigest()
extra_path = drive_work / f"aut017-{extra_digest}.zip"
extra_path.write_bytes(extra_bytes)
extra_path.chmod(0o600)
sql(f"""
    UPDATE aut_jobs SET status='ABANDONED',
        issued_conditions=JSON_SET(issued_conditions,'$.closed',JSON_OBJECT('check',JSON_OBJECT('state','ABSENT')))
        WHERE request_uuid='{job_id}';
    INSERT INTO aut_jobs(request_uuid,reservation_group_uuid,profile_id,scheduled_on,question_count,
        issued_revision_id,issued_conditions,status)
    SELECT '{extra_job}','{extra_job}',profile_id,scheduled_on,1,issued_revision_id,
        JSON_OBJECT('environment','staging','production_date','2025-10-01','day_sha256','{extra_digest}',
            'publication_kind','ad_hoc','publication_sequence',2,'retry_source_uuid','{job_id}',
            'entry',JSON_OBJECT('order',1),
            'publication',JSON_OBJECT('zip_original',JSON_OBJECT('size',{len(extra_bytes)},'sha256Checksum','{extra_digest}'))),
        'ISSUING' FROM aut_jobs WHERE request_uuid='{job_id}';
""".encode())
# Preserve a confirmed AUT-018 issue and retained result with no queue reference in the same backup.
single_job = "61dd3033-c447-4e82-be4d-5b77b5249c8c"
single_bytes = b"single request publication fixture"
single_digest = hashlib.sha256(single_bytes).hexdigest()
single_path = drive_work / f"aut017-{single_digest}.zip"
single_path.write_bytes(single_bytes)
single_path.chmod(0o600)
with BytesIO() as buffer:
    with ZipFile(buffer, "w") as archive:
        archive.writestr("manifest.json", json.dumps({"format": "aut018-result-1"}))
    single_result = buffer.getvalue()
single_result_hash = hashlib.sha256(single_result).hexdigest()
single_result_path = drive_work / f"in-aut017-{single_result_hash}.zip"
single_result_path.write_bytes(single_result)
single_result_path.chmod(0o600)
sql(f"""
    INSERT INTO aut_jobs(request_uuid,reservation_group_uuid,profile_id,scheduled_on,question_count,
        issued_revision_id,issued_conditions,status)
    SELECT '{single_job}','{single_job}',profile_id,DATE_ADD(scheduled_on,INTERVAL 1 DAY),1,issued_revision_id,
        JSON_OBJECT('format','aut018-request-1','environment','staging','production_date','2025-10-02',
            'day_sha256','{single_digest}','publication_kind','nightly','publication_sequence',1,
            'confirmed_at','2025-10-01T19:00:00.000000Z',
            'entry',JSON_OBJECT('request_uuid','{single_job}'),
            'closed',JSON_OBJECT('check',JSON_OBJECT('state','UNCONFIRMED')),
            'receipt_waiting',JSON_OBJECT('result',JSON_OBJECT('size',{len(single_result)},
                'sha256Checksum','{single_result_hash}')),
            'publication',JSON_OBJECT(
                'zip_original',JSON_OBJECT('size',{len(single_bytes)},'sha256Checksum','{single_digest}'),
                'zip_file',JSON_OBJECT('size',{len(single_bytes)},'sha256Checksum','{single_digest}'))),
        'ABANDONED' FROM aut_jobs WHERE request_uuid='{job_id}';
""".encode())
catalog_record = backup("manual")
catalog_id = catalog_record["backup_id"]
backup("restore", catalog_id)
restored_catalog = private / "archive-restores" / catalog_id
assert (restored_catalog / image.relative_to(sandbox)).read_bytes() == image_bytes
catalog_manifest = json.loads((restored_catalog / private.name / "backup-archive-work/manifest.json").read_text())
assert catalog_manifest["migration"].split(",")[-1] == "20261222000001"
assert len(catalog_manifest["migration"].split(",")) == 25
aut_manifest = restored_catalog / private.name / "backup-archive-work/aut017-preservation.json"
aut_record = json.loads(aut_manifest.read_text())
assert aut_record["unconfirmed"] == {extra_job: ["ISSUING"]} and aut_record["temporary_work"] is True
assert aut_record["files"][issue_path.name] == issue_digest
assert (restored_catalog / issue_path.relative_to(sandbox)).read_bytes() == issue_bytes
assert aut_record["files"][extra_path.name] == extra_digest
assert aut_record["files"][single_path.name] == single_digest
assert (restored_catalog / single_path.relative_to(sandbox)).read_bytes() == single_bytes
assert aut_record["files"][single_result_path.name] == single_result_hash
restored_single_result = restored_catalog / single_result_path.relative_to(sandbox)
assert restored_single_result.read_bytes() == single_result
assert (restored_catalog / extra_path.relative_to(sandbox)).read_bytes() == extra_bytes
assert not (restored_catalog / temporary.relative_to(sandbox)).exists()
assert (restored_catalog / figure_path.relative_to(sandbox)).read_bytes() == figure
assert aut_record["files"][figure_evidence_path.name] == figure_evidence_hash
restored_evidence = restored_catalog / figure_evidence_path.relative_to(sandbox)
assert restored_evidence.read_bytes() == figure_evidence
with ZipFile(restored_evidence) as archive:
    assert archive.read(figure_member) == figure
    assert archive.read(review_member) == shared_review
sql((restored_catalog / private.name / "backup-archive-work/database.sql").read_bytes(),
    name=restore_db, client="restore")
assert sql(b"SELECT COUNT(*) FROM cake_migrations;"
           b"SELECT m.code,i.status FROM materials m JOIN material_images i ON i.id=m.material_image_id;"
           b"SELECT enabled,daily_question_limit FROM aut_system_settings;"
           b"SELECT title,starts_at,status FROM announcements;",
           name=restore_db, client="restore") == b"25\narchive-book\tDRAFT\n0\t50\nBackup announcement\t2030-12-17 00:00:00\tPUBLISHED\n"
assert sql(f"SELECT LOWER(HEX(content_hash)),storage_path FROM media_assets WHERE code='{figure_code}'".encode(),
           name=restore_db, client="restore").decode().strip() == f"{figure_hash}\t{figure_storage}"
restored_group = sql(b"""SELECT g.code,g.version_no,gm.position,q.code,v.version_no,LOWER(HEX(a.content_hash))
    FROM question_group_versions g JOIN question_group_members gm ON gm.question_group_version_id=g.id
    JOIN questions q ON q.id=gm.question_id JOIN question_versions v ON v.id=gm.question_version_id
    JOIN question_group_media media ON media.question_group_version_id=g.id
    JOIN media_assets a ON a.id=media.media_asset_id ORDER BY gm.position""", name=restore_db, client="restore")
assert restored_group.decode().splitlines() == [
    f"archive-group\t1\t1\tgroup-archive-a\t1\t{figure_hash}",
    f"archive-group\t1\t2\tgroup-archive-b\t1\t{figure_hash}",
], restored_group
isolated_aut_readback = r"""
    require 'config/environment.php';
    require 'vendor/autoload.php';
    $db = new Cake\Database\Connection([
        'driver' => Cake\Database\Driver\Mysql::class,
        'database' => 'heibon-salaryman_workbooks_rst', 'username' => 'archive_restore',
        'password' => getenv('AUT017_FIXTURE_RESTORE_PASSWORD'), 'encoding' => 'utf8mb4',
        'unix_socket' => getenv('DEV004_MYSQL_SOCKET'), 'timezone' => 'UTC',
    ]);
    $record = App\Service\Drive\Aut017Preservation::verifyRestored($db, $argv[1], $argv[2], 'staging');
    echo json_encode($record['unconfirmed'], JSON_THROW_ON_ERROR);
"""
isolated_aut_command = ["php", "-r", isolated_aut_readback, str(restored_catalog / private.name), str(aut_manifest)]
isolated_aut_env = os.environ | {"AUT017_FIXTURE_RESTORE_PASSWORD": restore_pass}
checked = subprocess.run(isolated_aut_command, cwd=root, env=isolated_aut_env, capture_output=True)
assert checked.returncode == 0, checked.stderr.decode().replace(restore_pass, "[redacted]")[-1200:]
assert json.loads(checked.stdout) == {extra_job: ["ISSUING"]}
restored_evidence.write_bytes(b"altered evidence")
altered = subprocess.run(isolated_aut_command, cwd=root, env=isolated_aut_env, capture_output=True)
assert altered.returncode != 0 and b"aut017_backup_mismatch" in altered.stdout + altered.stderr
restored_evidence.write_bytes(figure_evidence)
restored_single_result.write_bytes(b"altered single result")
altered = subprocess.run(isolated_aut_command, cwd=root, env=isolated_aut_env, capture_output=True)
assert altered.returncode != 0 and b"aut017_backup_mismatch" in altered.stdout + altered.stderr
restored_single_result.write_bytes(single_result)
sql(f"UPDATE aut_jobs SET question_count=2 WHERE request_uuid='{job_id}'".encode(), name=restore_db, client="restore")
changed = subprocess.run(isolated_aut_command, cwd=root, env=isolated_aut_env, capture_output=True)
assert changed.returncode != 0 and b"aut017_backup_mismatch" in changed.stdout + changed.stderr
sql(f"DELETE FROM aut_jobs WHERE request_uuid IN ('{extra_job}','{single_job}'); "
    f"UPDATE aut_jobs SET status='ISSUING',issued_conditions=JSON_REMOVE(issued_conditions,'$.receipt_waiting','$.closed') "
    f"WHERE request_uuid='{job_id}'".encode())
extra_path.unlink()
single_path.unlink()
single_result_path.unlink()
print("PASS staging generation 25 archive: catalog, registered PNG, AUT evidence PNG, and altered file rejection")

# An orphan from an interrupted registration must stop both backup and the coordinator.
orphan = image.parent / ("material-" + "f" * 64 + ".png")
orphan.write_bytes(image_bytes)
backup("daily", expected="media-inventory")
clear_test_stops()
catalog_head = git("rev-parse", "HEAD")
catalog_target = next_target()
result = automatic(catalog_target)
assert result["failed_step"] == "backup-readback" and result["child_phase"] == "media-inventory", result
assert git("rev-parse", "HEAD") == catalog_head and not (private / "deployment.json").exists()
assert (private / "write-window").exists() and (private / "aut-queue.stop").exists()
assert orphan.read_bytes() == image_bytes and image.read_bytes() == image_bytes
print("PASS orphaned material image stops daily and automatic predeploy without deleting media")

# Run the same coordinator with real AUT settings, issued originals and reserved jobs in MySQL.
orphan.unlink()
shutil.rmtree(private / "deploy-aut")
git("merge", "--ff-only", "origin/main")
shutil.copytree(source / "tools/content/skills/shikakumo-preregistration",
                root / "tools/content/skills/shikakumo-preregistration", dirs_exist_ok=True)
git("add", "tools/content/skills/shikakumo-preregistration")
catalog_head = fixture_commit()
write_json(private / "success.json", {"commit": catalog_head, "at": "2026-12-18T00:00:00+00:00"})
target = next_target()
pending = private / "deploy-auto.pending.json"


def auto_command(case="", extra_env=None):
    return ["php", runner, "auto"], os.environ | {"AUTO_FIXTURE_CASE": case} | (extra_env or {})


def auto(case="", reason=None, extra_env=None):
    argv, env = auto_command(case, extra_env)
    started = datetime.now(timezone.utc).replace(microsecond=0)
    p = subprocess.run(argv, cwd=root, env=env, capture_output=True)
    finished = datetime.now(timezone.utc)
    assert all(secret not in p.stdout + p.stderr for secret in (key, password.encode(), b"SECRET_DO_NOT_PRINT"))
    assert ("START select-target" in p.stderr.decode())
    for line in p.stderr.decode().splitlines():
        if line.startswith("FAIL staging runner:"):
            continue
        progress = re.fullmatch(r"(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}) JST (START|OK|FAIL|WAIT|RUNNING) .+", line)
        assert progress is not None, line
        observed = datetime.fromisoformat(progress[1]).replace(tzinfo=ZoneInfo("Asia/Tokyo"))
        assert started <= observed <= finished, line
    if not p.stdout:
        assert p.returncode != 0 and reason in p.stderr.decode(), (case, p.returncode, p.stderr)
        return None
    record = json.loads(p.stdout)
    assert (p.returncode == 0) == (reason is None), (case, record, p.stderr)
    if reason is not None:
        assert reason in (record.get("reason"), record.get("child_phase")), (case, record)
    assert record["duration_ms"] >= 0 and record["target"] == target
    for field in ("started_at", "finished_at"):
        recorded = datetime.fromisoformat(record[field])
        assert recorded.utcoffset() == timedelta(0) and started <= recorded <= finished, record[field]
    assert re.fullmatch(r"deploy-run-\d{8}T\d{6}Z-[0-9a-f]{16}\.json", record["run_id"])
    assert json.loads((private / record["run_id"]).read_bytes()) == record
    if case == "wait":
        assert b"WAIT target-main-ci" in p.stderr
        assert b"START sync-aut-settings" in p.stderr and b"OK resume" in p.stderr
    return record


clear_test_stops()
for case, reason in [("ci", "ci_failed"), ("timeout", "ci_timeout"), ("", "aut_unresolved_requests")]:
    auto(case, reason)
    assert not pending.exists() and not (private / "write-window").exists()
auto(reason="environment_mismatch", extra_env={"APP_ENV": "production"})
assert git("rev-parse", "HEAD") == catalog_head
(root / "dirty-test").touch()
auto(reason="checkout_not_clean_main")
(root / "dirty-test").unlink()
shutil.rmtree(temporary)
sql(f"UPDATE aut_jobs SET status='ABANDONED',issued_conditions=JSON_SET(issued_conditions,"
    f"'$.recovery_check',JSON_OBJECT('state','ABSENT'),'$.entry',"
    f"JSON_OBJECT('skill_sha','{catalog_head}','quality_rule','AUT012-PRE-1.0')) WHERE request_uuid='{job_id}'".encode())
reserved_id = "c6c63117-a66b-4a78-8f90-d4ac20a5500d"
sql(f"INSERT INTO aut_jobs (request_uuid,reservation_group_uuid,profile_id,scheduled_on,question_count,status)"
    f" SELECT '{reserved_id}','{reserved_id}',profile_id,'2099-01-01',3,'RESERVED'"
    f" FROM aut_jobs WHERE request_uuid='{job_id}';".encode())
sql(f"UPDATE aut_system_settings SET enabled=1,daily_question_limit=43,skill_version='{catalog_head}',"
    "quality_rule_version='UNSUPPORTED' WHERE id=1".encode())
auto(reason="aut_settings_mismatch")
assert not pending.exists()
sql(b"UPDATE aut_system_settings SET quality_rule_version='AUT012-PRE-1.0' WHERE id=1")
auto("night", "jobs_preflight_unconfirmed")
assert not pending.exists() and not (private / "write-window").exists()

# Check the actual deployment gate with a captured Drive inventory and a closed, reconciled execution.
evidence_bytes = b"retained evidence fixture"
evidence_sha = hashlib.sha256(evidence_bytes).hexdigest()
evidence = {"id": "fixtureEvidence", "parent": "fixturePending", "mimeType": "application/zip", "version": "7",
            "name": f"aut017-{job_id}-evidence.zip", "size": len(evidence_bytes), "sha256Checksum": evidence_sha}
(drive_work / f"in-aut017-{evidence_sha}.zip").write_bytes(evidence_bytes)
production_bytes = json.dumps({"rows": {"1": {}}, "revisions": {"1": 1}, "states": {"1": "PASS"}}).encode()
production_sha = hashlib.sha256(production_bytes).hexdigest()
(drive_work / f"production-aut017-{production_sha}.json").write_bytes(production_bytes)
comparison = {"artifacts": {"evidence": evidence, "production": {
    "size": len(production_bytes), "sha256Checksum": production_sha}},
    "attempt": job_id, "missing": None, "reason": None, "checked_at": "2026-12-18T00:00:00Z"}


def set_comparison(recovery):
    sql(f"UPDATE aut_jobs SET issued_conditions=JSON_SET(issued_conditions,'$.comparison_recovery',"
        f"CAST(CONVERT(0x{json.dumps(recovery).encode().hex()} USING utf8mb4) AS JSON)) "
        f"WHERE request_uuid='{job_id}'".encode())


set_comparison(comparison)
supplement = private / "deploy-aut"
supplement.mkdir(mode=0o700)
profile_stop = private / "aut-queue.stop"
profile_stop.write_text("before automatic deployment")
(private / "write-window").touch()
run_id = "deploy-run-20261218T000000Z-0123456789abcdef.json"
write_json(pending, {"target": target, "run_id": run_id})
metadata = {key: evidence[key] for key in ("name", "version", "id", "sha256Checksum", "mimeType")}
metadata.update(parents=[evidence["parent"]], size=str(evidence["size"]))


def add_verified_receipt(request_id, publication_format, original):
    attempt = request_id
    production_date = "2025-10-04" if publication_format == "aut018-request-1" else "2025-10-03"
    orig = {"size": len(issue_bytes), "sha256Checksum": issue_digest}
    issued = {"format": publication_format, "environment": "staging", "production_date": production_date,
              "day_sha256": issue_digest, "publication": {"zip_original": orig}}
    if publication_format == "aut018-request-1":
        issued["publication"]["zip_file"] = orig
        issued["confirmed_at"] = "2025-10-02T19:00:00Z"
    else:
        queue = b"retained queue fixture"
        queue_hash = hashlib.sha256(queue).hexdigest()
        queue_path = drive_work / f"aut017-{queue_hash}.json"
        queue_path.write_bytes(queue)
        queue_path.chmod(0o600)
        issued["confirmed_at"] = "2025-10-02T19:00:00Z"
        issued["queue_file"] = {"size": len(queue), "sha256Checksum": queue_hash}
        issued["publication"]["queue_original"] = issued["queue_file"]
    role = "result" if publication_format == "aut018-request-1" else "evidence"
    artifacts = {role: original, "verified": True, "production": {
        "size": len(production_bytes), "sha256Checksum": production_sha}}
    result = {"aut017": "aut017-registration-1", "request_id": request_id,
              "environment": "staging", "artifacts": artifacts}

    def json_sql(value):
        return f"CAST(CONVERT(0x{json.dumps(value).encode().hex()} USING utf8mb4) AS JSON)"

    sql(f"""
        INSERT INTO aut_registration_results(package_id,request_id,zip_sha256,status,actor,processed_at,duration_ms,result)
        VALUES ('{attempt}','{request_id}',UNHEX('{original['sha256Checksum']}'),'HELD','content-drive',
            UTC_TIMESTAMP(6),1,{json_sql(result)});
        SET @receipt=LAST_INSERT_ID();
        INSERT INTO aut_jobs(request_uuid,reservation_group_uuid,profile_id,scheduled_on,question_count,
            issued_revision_id,issued_conditions,status,registration_result_id)
        SELECT '{request_id}','{request_id}',profile_id,'{production_date}',1,issued_revision_id,
            {json_sql(issued)},'COMPLETED_ZERO',@receipt FROM aut_jobs WHERE request_uuid='{job_id}';
        SET @job=LAST_INSERT_ID();
        INSERT INTO aut_job_attempts(job_id,attempt_uuid,attempt_no,status,artifacts)
        VALUES (@job,'{attempt}',1,'COMPLETED_ZERO',{json_sql(artifacts)});
        UPDATE aut_jobs SET adopted_attempt_id=LAST_INSERT_ID() WHERE id=@job;
    """.encode())


legacy_received = "cbc63013-c3b4-4e7b-b1f0-82dab5783394"
legacy_evidence = evidence | {"id": "fixtureLegacyReceipt", "name": f"aut017-{legacy_received}-evidence.zip"}
add_verified_receipt(legacy_received, "aut017-day-1", legacy_evidence)


def stage_historical_sources(revision):
    present = subprocess.run(["git", "-C", source, "cat-file", "-e", f"{revision}^{{commit}}"], capture_output=True)
    repo = source if present.returncode == 0 else git("-C", source, "remote", "get-url", "origin")
    git("fetch", "-q", "--no-tags", "--depth=1", repo, revision)
    assert git("rev-parse", "FETCH_HEAD") == revision
    with tarfile.open(fileobj=BytesIO(run("git", "archive", revision, "src"))) as tree:
        tree.extractall(root, filter="data")


historical_releases = [
    "aa4bae62d07c69f6a142611531e9701736656599",
    "246df400b77336226793b35a5d11117cc426cd9c",
    "43dcfaec146e2995d0604f67fbc8022adda977ce",
]
with (private / "deploy.lock").open("r+b") as lock:
    fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
    settings_cmd = ["bash", "-c", 'exec 3<&"$1"; shift; exec "$@"', "test", str(lock.fileno()), "php",
                    private / f"deploy-tools-{target}/deploy-staging-settings.php"]

    def check_submissions(observed, phase=None, state=None, *, others=None, action="preserved"):
        files = {evidence["id"]: {"metadata": observed, "state": state}} | (others or {})
        write_json(supplement / "inventory.json", {"remote": {"folders": {evidence["parent"]: list(files)},
            "files": files}})
        command = [*settings_cmd, action, catalog_head, target, run_id]
        checked = subprocess.run(command, cwd=root, pass_fds=(lock.fileno(),),
                                 input=b"null", capture_output=True,
                                 env=os.environ | {"WORKBOOKS_DEPLOY_LOCK_FD": "3"})
        check = json.loads(checked.stdout)
        assert (checked.returncode == 0) == (phase is None), check
        if phase is not None:
            assert check["phase"] == phase, check
        return check

    check_submissions(metadata)
    check_submissions(metadata | {"version": "8"}, "aut_external_unconfirmed")
    check_submissions(metadata, "aut_external_unconfirmed", "UNCONFIRMED")
    set_comparison(comparison | {"missing": "completion"})
    check_submissions(metadata, "aut_unresolved_requests")
    set_comparison(comparison)
    expected_snapshot = check_submissions(metadata, action="snapshot")
    current_sources = sandbox / "current-src"
    (root / "src").rename(current_sources)
    try:
        for revision in historical_releases:
            stage_historical_sources(revision)
            try:
                old_package = root / "src/Service/Drive/Aut017Package.php"
                assert "const SINGLE" not in old_package.read_text()
                assert check_submissions(metadata, action="snapshot") == expected_snapshot, revision
            finally:
                shutil.rmtree(root / "src")
    finally:
        current_sources.rename(root / "src")
    print("PASS staging snapshots using the installed classes from PRs #173, #174 and #175 with legacy receipts")

    adopted = "73a387eb-63ea-4b8d-a56a-dbc574dd9b6f"
    accepted_result = {"id": "fixtureAcceptedResult", "parent": evidence["parent"], "version": "4",
                       "name": f"aut018-{adopted}-result.zip", "mimeType": "application/zip",
                       "size": len(single_result), "sha256Checksum": single_result_hash}
    single_result_path.write_bytes(single_result)
    single_result_path.chmod(0o600)
    add_verified_receipt(adopted, "aut018-request-1", accepted_result)
    accepted_metadata = {key: accepted_result[key] for key in ("name", "version", "id", "sha256Checksum", "mimeType")}
    accepted_metadata.update(parents=[accepted_result["parent"]], size=str(accepted_result["size"]))
    late_id = "fixtureLateResult"
    late = {"id": late_id, "name": f"aut018-{single_job}-result.zip", "parents": [evidence["parent"]]}
    sql(f"""
        INSERT INTO aut_jobs(request_uuid,reservation_group_uuid,profile_id,scheduled_on,question_count,
            issued_revision_id,issued_conditions,status)
        SELECT '{single_job}','{single_job}',profile_id,'2025-10-02',1,issued_revision_id,
            JSON_OBJECT('format','aut018-request-1','environment','staging','production_date','2025-10-02',
                'day_sha256','{issue_digest}','closed',JSON_OBJECT('check',JSON_OBJECT('state','ABSENT')),
                'publication',JSON_OBJECT('zip_original',JSON_OBJECT('size',{len(issue_bytes)},
                    'sha256Checksum','{issue_digest}'))),
            'ABANDONED' FROM aut_jobs WHERE request_uuid='{job_id}';
    """.encode())
    late_files = {late_id: {"metadata": late, "state": "UNCONFIRMED"}}
    receipt_id = accepted_result["id"]
    check_submissions(metadata, others=late_files | {receipt_id: {"metadata": accepted_metadata}})
    for field, value in {"id": "otherId", "version": "5", "name": late["name"], "parents": ["otherParent"],
                         "mimeType": "application/json", "size": "1", "sha256Checksum": "e" * 64}.items():
        altered = {receipt_id: {"metadata": accepted_metadata | {field: value}}}
        check_submissions(metadata, "aut_external_unconfirmed", others=late_files | altered)
    check_submissions(metadata, "aut_external_unconfirmed", others=late_files)
    sql(f"""
        SET @job=(SELECT id FROM aut_jobs WHERE request_uuid='{adopted}');
        UPDATE aut_jobs SET adopted_attempt_id=NULL,registration_result_id=NULL WHERE id=@job;
        DELETE FROM aut_job_attempts WHERE job_id=@job;
        DELETE FROM aut_jobs WHERE id=@job OR request_uuid='{single_job}';
        DELETE FROM aut_registration_results WHERE request_id='{adopted}';
    """.encode())
    single_result_path.unlink()
    print("PASS staging inventory checks all adopted AUT-018 result metadata and permits a late unadopted result")

pending.unlink()
(private / "write-window").unlink()
shutil.rmtree(supplement)

# The deploy coordinator stages the target tools while the preflight still autoloads the PR #175 sources.
git("merge", "--ff-only", "origin/main")
current_sources = sandbox / "current-src"
(root / "src").rename(current_sources)
stage_historical_sources(historical_releases[-1])
git("add", "-A", "src")
catalog_head = fixture_commit()
shutil.rmtree(root / "src")
current_sources.rename(root / "src")
git("add", "-A", "src")
target = next_target()
sql(f"UPDATE aut_system_settings SET skill_version='{catalog_head}' WHERE id=1".encode())
aut_rows = b"SELECT * FROM aut_jobs ORDER BY id; SELECT * FROM aut_profiles; SELECT * FROM aut_profile_revisions;"
before_rows = sql(aut_rows)
result = auto("wait", extra_env={"SHIKAKUMO_OWNER_STOP_CONFIRMED": "caller-value-ignored"})
assert result["aut_settings"] == {"previous_sha": catalog_head, "target": target, "result": "success"}
created_at = datetime.fromisoformat(result["backup"]["created_at"])
assert created_at.utcoffset() == timedelta(0)
assert result["backup"]["backup_id"].startswith(created_at.strftime("wba1-%Y%m%dT%H%M%SZ-"))
assert result["operation_state"] == "previous" and not pending.exists()
assert profile_stop.read_text() == "before automatic deployment" and not (private / "write-window").exists()
no_op = auto()
assert no_op["outcome"] == "already_deployed" and no_op["operation_state"] == "unchanged"
assert sql(aut_rows) == before_rows and issue_path.read_bytes() == issue_bytes
assert (drive_work / f"in-aut017-{evidence_sha}.zip").read_bytes() == evidence_bytes
assert (drive_work / f"production-aut017-{production_sha}.json").read_bytes() == production_bytes
assert sql(b"SELECT enabled, daily_question_limit, skill_version, quality_rule_version FROM aut_system_settings;") == (
    f"1\t43\t{target}\tAUT012-PRE-1.0\n".encode())
details, created = sql(b"SELECT details, created FROM admin_audit_logs "
                       b"WHERE action='aut-production-deploy' AND admin_id IS NULL;").decode().strip().split("\t")
audit = json.loads(details)
assert audit["previous_skill"] == catalog_head and audit["deployment"] == target and audit["run_id"] == result["run_id"]
assert audit["actor"] == "deploy-stg"
assert (datetime.fromisoformat(result["started_at"]) <= datetime.fromisoformat(created).replace(tzinfo=timezone.utc)
        < datetime.fromisoformat(result["finished_at"]) + timedelta(seconds=1))

# Each failure after fencing retains both stops and blocks unconditional retries.
target = next_target()
clear_test_stops()
argv, env = auto_command("main-moved")
moving = subprocess.Popen(argv, cwd=root, env=env, stdout=subprocess.PIPE, stderr=subprocess.PIPE)
for _ in range(100):
    if (private / "fixture-ci-pending").exists():
        break
    assert moving.poll() is None
    time.sleep(0.05)
assert (private / "fixture-ci-pending").exists()
target = git("-c", "user.name=Fixture", "-c", "user.email=fixture@example.invalid",
             "commit-tree", target + "^{tree}", "-p", target, "-m", "Main advanced while CI was pending")
git("push", "-q", "origin", target + ":refs/heads/main")
(private / "fixture-main-moved").touch()
output, _ = moving.communicate(timeout=12)
assert moving.returncode != 0 and json.loads(output)["reason"] == "main_moved"
assert not pending.exists() and not (private / "write-window").exists() and not profile_stop.exists()

key_path.rename(private / "fixture-auto-key")
result = auto(reason="child_failed")
assert result["failed_step"] == "backup-readback" and git("rev-parse", "HEAD") != target
assert pending.is_file() and (private / "write-window").is_file() and profile_stop.is_file()
(private / "fixture-auto-key").rename(key_path)
shutil.rmtree(private / "deploy-aut")
pending.unlink()
clear_test_stops()
for case, stage in [("migrations", "migrations"), ("smoke", "smoke")]:
    result = auto(case, "child_failed")
    assert result["failed_step"] == "apply-smoke" and result["apply_step"] == stage
    assert pending.is_file() and (private / "write-window").is_file() and profile_stop.is_file()
    auto(reason="unfinished_automatic_deployment")
    pending.unlink()  # fixture reset following an intentionally injected failure
    clear_test_stops()

interrupted_previous = git("rev-parse", "HEAD")
argv, env = auto_command("interrupt")
p = subprocess.Popen(argv, cwd=root, env=env, stdout=subprocess.PIPE, stderr=subprocess.PIPE)
for _ in range(100):
    if (private / "fixture-in-apply").exists():
        break
    assert p.poll() is None
    time.sleep(0.05)
assert (private / "fixture-in-apply").exists()
auto(reason="deploy_lock_unavailable")
p.kill()  # Simulate loss of the SSH launcher while apply is running.
(private / "fixture-end-apply").touch()
p.communicate(timeout=12)
assert p.returncode < 0 and pending.exists() and profile_stop.exists() and (private / "write-window").exists()
auto(reason="unfinished_automatic_deployment")
interrupted_run = json.loads(pending.read_bytes())["run_id"]
interrupted = json.loads((private / interrupted_run).read_bytes())
assert interrupted["reason"] == "launcher_interrupted"
assert git("rev-parse", "HEAD") == target
assert sql(b"SELECT skill_version FROM aut_system_settings;").decode().strip() == interrupted_previous
# Reset only this disposable fixture to run the independent settings failure scenario.
git("reset", "--hard", interrupted_previous)
write_json(private / "success.json", {"commit": interrupted_previous, "at": "2026-12-18T00:00:00+00:00"})
pending.unlink()
clear_test_stops()
result = auto("settings", "aut_settings_deployment")
assert result["failed_step"] == "sync-aut-settings" and result["aut_settings"]["result"] == "failure"
assert pending.is_file() and profile_stop.is_file() and (private / "write-window").is_file()
assert not (private / "fixture-restored").exists()
print("PASS automatic staging: JST progress, UTC JSON/backup/audit, CI wait/fail/timeout, night and pending gates,"
      " real AUT sync/audit, unchanged originals, no-op, failed DB update/smoke, interruption, double launch"
      " and settings failure")
