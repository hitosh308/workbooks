"""Exercise ledger transitions with isolated MySQL clocks and independent PHP workers."""
from hashlib import sha256
import json
import os
from pathlib import Path
import select
import signal
import subprocess
from tempfile import TemporaryDirectory


def exercise_transitions(state_file, consume_args, fixture):
    worker = Path(__file__).resolve().parents[1] / "Deletion" / "transition.php"
    incarnation = fixture["handoff"]["generation"]
    operation = fixture["operation"]
    other_generation = "a0000000-0000-4000-8000-000000000002"
    other_operation = "b0000000-0000-4000-8000-000000000002"
    base = {"generation": incarnation, "operation": operation, "authenticated": 1000, "expires": 1300, "now": 1001}

    with TemporaryDirectory(dir=state_file.parent.parent) as objects, TemporaryDirectory(dir="/dev/shm") as witness:
        args = ["php", str(worker), objects, witness]

        def request(action, **fields):
            return json.dumps(base | {"action": action} | fields) + "\n"

        def run(action, **fields):
            result = subprocess.run(args, input=request(action, **fields), text=True, capture_output=True, timeout=15)
            assert result.returncode == 0, (action, result.stderr)
            return json.loads(result.stdout)

        def pause(action, **fields):
            child = subprocess.Popen(args, stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
                                     text=True)
            child.stdin.write(request(action, **fields))
            child.stdin.flush()
            if select.select([child.stdout], [], [], 15)[0] and child.stdout.readline() == "paused\n":
                return child
            child.kill()
            _, errors = child.communicate(timeout=5)
            raise AssertionError((action, errors))

        def finish(child):
            output, errors = child.communicate("continue\n", timeout=15)
            assert child.returncode == 0, errors
            return json.loads(output)

        def kill(child):
            child.kill()
            child.communicate(timeout=15)
            assert child.returncode == -signal.SIGKILL

        initial_flow = {"generation": 0, "deletionInProgress": False}

        # Explicit resets affect only this disposable fixture witness.
        root = run("init")
        assert run("access") == "absent"
        assert run("prepare", root=root, now=1300) == "rejected"
        assert run("prepare", root=root, authenticated=1002) == "rejected"
        assert run("prepare", root=root) is True
        prepared = run("inspect")
        assert prepared["access"] == "prepared" and prepared["record"][2] == "PREPARED"
        assert run("prepare", root=prepared["root"]) is True
        assert run("inspect") == prepared
        assert run("prepare", root=prepared["root"], generation=other_generation) == "rejected"

        assert run("flow") == initial_flow
        kill(pause("pending", root=prepared["root"], pause="before"))
        assert run("inspect") == prepared
        kill(pause("pending", root=prepared["root"], pause="after"))
        pending = run("inspect")
        assert pending["access"] == "pending"
        assert pending["pending"] == pending["root"][2]
        assert run("authorize", root=pending["root"], version=pending["pending"], late=1300) == "rejected"
        assert run("inspect") == pending
        assert run("flow") == initial_flow
        assert run("retire", root=pending["root"], version=pending["pending"]) == "rejected"

        delayed = pause("authorize", root=pending["root"], version=pending["pending"], pause="before")
        assert run("clear", root=pending["root"], version=pending["pending"]) is True
        assert finish(delayed) is False
        cleared = run("inspect")
        assert cleared["access"] == "prepared"
        assert run("pending", root=cleared["root"]) == "rejected"
        assert run("retire", root=cleared["root"], now=1300) is True
        assert run("access") == "absent"
        assert run("prepare", root=run("inspect")["root"], authenticated=1300, expires=1600, now=1301) == "rejected"
        assert run("prepare", root=run("inspect")["root"], operation=other_operation,
                   authenticated=1300, expires=1600, now=1301) is True
        assert run("inspect")["record"][0] == other_operation

        root = run("init")
        assert run("prepare", root=root) is True
        assert run("pending", root=run("inspect")["root"], now=1002) is True
        pending = run("inspect")
        assert run("authorize", root=pending["root"], version=pending["pending"], now=1001) == "rejected"
        delayed = pause("authorize", root=pending["root"], version=pending["pending"], now=1002, pause="before")
        assert run("retire", root=pending["root"], version=pending["pending"], now=1300) is True
        assert finish(delayed) is False
        assert run("access") == "absent"

        root = run("init")
        assert run("prepare", root=root) is True
        assert run("pending", root=run("inspect")["root"], unknown=True) == "unknown"
        pending = run("inspect")
        assert pending["access"] == "pending"
        assert run("prepare", root=pending["root"], generation=other_generation, operation=other_operation) is True
        advanced = run("inspect")
        assert advanced["access"] == "pending"
        assert run("authorize", root=pending["root"], version=pending["pending"]) is False
        assert run("authorize", root=advanced["root"], version=pending["pending"]) == "rejected"
        assert run("clear", root=advanced["root"], version=pending["pending"]) is True
        assert run("flow") == initial_flow

        root = run("init")
        assert run("prepare", root=root) is True
        assert run("pending", root=run("inspect")["root"]) is True
        pending = run("inspect")
        delayed = pause("clear", root=pending["root"], version=pending["pending"], pause="before")
        assert run("authorize", root=pending["root"], version=pending["pending"], unknown=True) == "unknown"
        assert finish(delayed) is False
        authorized = run("inspect")
        assert authorized["access"] == "authorized" and authorized["record"][3] == 1001
        assert run("flow") == {"generation": 1, "deletionInProgress": True}
        assert run("authorize", root=authorized["root"], now=1300) is True
        assert run("inspect") == authorized
        assert run("clear", root=authorized["root"], version=pending["pending"]) == "rejected"
        assert run("prepare", root=authorized["root"], operation=other_operation) == "rejected"

        (Path(objects) / authorized["root"][3]).write_bytes(b"corrupt")
        assert run("access") == "unavailable"
        assert run("flow") == "unavailable"
        (Path(witness) / "latest").unlink()
        assert run("access") == "unavailable"
        assert run("flow") == "unavailable"

    # A distinct ledger and proof copy exercise STEP2's actual consumption callback.
    with TemporaryDirectory(dir=state_file.parent.parent) as objects, TemporaryDirectory(dir="/dev/shm") as witness,          TemporaryDirectory(dir=state_file.parent.parent) as proof, TemporaryDirectory(dir="/dev/shm") as proof_witness:
        args = ["php", str(worker), objects, witness]
        run("init")
        original = state_file.read_bytes()
        Path(proof, "records").write_bytes(original)
        Path(proof_witness, "latest").write_text(sha256(original).hexdigest())
        Path(proof_witness, "lock").touch()
        payload = json.dumps(fixture | {"ledger": [objects, witness], "marker": str(Path(proof, "continued"))})
        env = os.environ | {"WITHDRAWAL_TEST_STATE": proof, "WITHDRAWAL_TEST_WITNESS": proof_witness}
        result = subprocess.run(consume_args, input=payload + "\nstart\n", text=True,
                                capture_output=True, timeout=15, env=env)
        assert result.returncode == 0 and result.stdout == "ready\nconsumed\n", (result.stdout, result.stderr)
        snapshot = run("inspect")
        assert snapshot["access"] == "authorized"
        assert snapshot["record"][:3] == [operation, incarnation, "AUTHORIZED"]
        assert state_file.read_bytes() == original
    print("STEP3-B PASS: MySQL freshness, durable handoff, CAS fences, crashes and reconciliation")
