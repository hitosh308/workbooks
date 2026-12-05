"""Kill isolated PHP workers at the withdrawal proof consumption boundaries."""
import fcntl
import json
import os
from pathlib import Path
import select
import signal
import subprocess
from hashlib import sha256
from tempfile import TemporaryDirectory


def exercise_crashes(args, fixture, state_file):
    original = state_file.read_bytes()
    for point, read, retry, continuations in (
        ("A", "verified", "consumed", 1),
        ("B", "503", "503", 0),
        ("C", "absent", "403", 0),
        ("D", "absent", "403", 0),
        ("E", "absent", "403", 1),
    ):
        with TemporaryDirectory(dir=state_file.parent.parent) as state, TemporaryDirectory(dir="/dev/shm") as witness:
            records = Path(state, "records")
            latest = Path(witness, "latest")
            marker = Path(state, "continued")
            records.write_bytes(original)
            latest.write_text(sha256(original).hexdigest())
            Path(witness, "lock").touch()
            env = os.environ | {"WITHDRAWAL_TEST_STATE": state, "WITHDRAWAL_TEST_WITNESS": witness}
            request = fixture | {"marker": str(marker)}
            child = subprocess.Popen(
                args, stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True,
                env=env | {"WITHDRAWAL_CRASH_POINT": point},
            )
            try:
                child.stdin.write(json.dumps(request) + "\n")
                child.stdin.flush()
                assert select.select([child.stdout], [], [], 15)[0], point
                assert child.stdout.readline().strip() == "ready", point
                child.stdin.write("start\n")
                child.stdin.flush()
                assert select.select([child.stdout], [], [], 15)[0], point
                assert child.stdout.readline().strip() == f"at:{point}", point
                child.kill()
                assert child.wait(timeout=10) == -signal.SIGKILL
            finally:
                if child.poll() is None:
                    child.kill()
                    child.wait()
                child.stdin.close()
                child.stdout.close()

            def restart(data, expected):
                restarted = subprocess.run(args, input=json.dumps(data) + "\nstart\n", text=True,
                                           capture_output=True, timeout=15, check=True, env=env)
                assert restarted.stdout == f"ready\n{expected}\n", (point, restarted.stdout)

            restart(request | {"mode": "read"}, read)
            if point == "B":
                assert records.read_bytes() == original
                assert latest.read_text() != sha256(original).hexdigest()
            restart(request, retry)
            restart(request, "503" if point == "B" else "403")
            calls = marker.read_text().splitlines() if marker.exists() else []
            assert calls == ["continued"] * continuations
            if point == "D":
                restart(request | {"mode": "restart"}, "started")
                restart(request, "403")
                data = json.loads(records.read_text())["records"]
                assert data[f"consumed:{fixture['operation']}"]["status"] == "consumed"
                assert any(record.get("status") == "started" for record in data.values())
            assert records.exists() and latest.exists()
    print("STEP2-C PASS: SIGKILL at A–E, restart reads, retry and continuation counts")


def exercise_update_races(args, fixture, state_file, reset_logout_fixture):
    original = state_file.read_bytes()
    for update in ("restart", "cancel", "logout"):
        for first_mode, second_mode in ((update, "confirm"), ("confirm", update)):
            with TemporaryDirectory(dir=state_file.parent.parent) as state, \
                 TemporaryDirectory(dir="/dev/shm") as witness:
                Path(state, "records").write_bytes(original)
                Path(witness, "latest").write_text(sha256(original).hexdigest())
                Path(witness, "lock").touch()
                marker = Path(state, "continued")
                env = os.environ | {"WITHDRAWAL_TEST_STATE": state, "WITHDRAWAL_TEST_WITNESS": witness}

                def launch(mode, pause=False):
                    worker = subprocess.Popen(
                        args, stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True,
                        env=env | ({"WITHDRAWAL_CRASH_POINT": "R" if mode == "logout" else "B"} if pause else {}),
                    )
                    data = fixture | {"marker": str(marker), "mode": mode}
                    worker.stdin.write(json.dumps(data) + "\n")
                    worker.stdin.flush()
                    assert select.select([worker.stdout], [], [], 15)[0]
                    assert worker.stdout.readline().strip() == "ready"
                    worker.stdin.write("start\n")
                    worker.stdin.flush()
                    return worker

                first = launch(first_mode, pause=True)
                workers = [first]
                try:
                    assert select.select([first.stdout], [], [], 15)[0]
                    assert first.stdout.readline().strip() == ("at:R" if first_mode == "logout" else "at:B")
                    second = launch(second_mode)
                    workers.append(second)
                    assert not select.select([second.stdout], [], [], 0.25)[0]
                    changed = {"restart": "started", "cancel": "cancelled", "logout": "revoked"}[update]
                    first_result = first.communicate(input="continue\n", timeout=15)[0].strip()
                    second_result = second.communicate(timeout=15)[0].strip()
                    assert (first.returncode, second.returncode) == (0, 0)
                    rejected = "401" if update == "logout" else "403"
                    expected = (changed, rejected) if first_mode == update else ("consumed", changed)
                    assert (first_result, second_result) == expected, (first_mode, first_result, second_result)
                    assert marker.exists() == (first_mode == "confirm")
                finally:
                    for worker in workers:
                        if worker.poll() is None:
                            worker.kill()
                        worker.wait(timeout=10)
                    if update == "logout":
                        reset_logout_fixture()
    print("STEP2-C PASS: proof consumption vs. restart/cancel/logout in both process orders")


def exercise_wait_deadline(args, fixture, state_file):
    original = state_file.read_bytes()
    witness = Path(os.environ["WITHDRAWAL_TEST_WITNESS"])
    original_latest = (witness / "latest").read_bytes()
    worker = subprocess.Popen(
        args, stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True,
        env=os.environ | {"WITHDRAWAL_CRASH_POINT": "L"},
    )
    try:
        worker.stdin.write(json.dumps(fixture) + "\n")
        worker.stdin.flush()
        assert select.select([worker.stdout], [], [], 15)[0]
        assert worker.stdout.readline().strip() == "ready"
        worker.stdin.write("start\n")
        worker.stdin.flush()
        assert select.select([worker.stdout], [], [], 15)[0]
        assert worker.stdout.readline().strip() == "at:L"
        with (witness / "lock").open("rb") as lock:
            fcntl.flock(lock, fcntl.LOCK_EX)
            worker.stdin.write("continue\n")
            worker.stdin.flush()
            assert not select.select([worker.stdout], [], [], 0.25)[0]
        assert worker.communicate(timeout=15)[0].strip() == "409"
        assert worker.returncode == 0
        assert state_file.read_bytes() == original
        assert (witness / "latest").read_bytes() == original_latest
        assert not Path(fixture["marker"]).exists()
    finally:
        if worker.poll() is None:
            worker.kill()
        worker.wait(timeout=10)
    print("STEP2-C PASS: deadline rechecked after waiting for the file lock")
