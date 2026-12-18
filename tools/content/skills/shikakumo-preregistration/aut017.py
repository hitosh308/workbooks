"""Run the AUT-017 production path in a private, single-task workspace."""

import argparse
import collections
import io
import os
import re
import subprocess
import sys
import tempfile
import uuid
import zipfile
from pathlib import Path

import batch
import contract as c
import produce as p
from aut017_input import (Capacity, Day, DRIVE_ID, IDENTITY, JSON_LIMIT, LIMIT, VERSION, members, s050, schema, within)
from aut017_quality import Population, UntrustedReview, Worker, WorkerUnavailable, compare, publisher_scope, run_revision

COMPLETION = "aut017-completion-1"
EVIDENCE = "aut017-evidence-1"
ZIP_MIME = "application/zip"
ARCHIVE_LIMIT = 32 * c.MIB
OUTCOMES = ("PASS", "HELD", "FAIL", "UNPRODUCED")


class Pending(ValueError):
    pass


def zip_bytes(payloads, limit):
    within(sum(map(len, payloads.values())) <= limit, "evidence expansion exceeds capacity")
    within(len(payloads) <= 20000, "evidence members exceed capacity")
    with io.BytesIO() as output:
        with zipfile.ZipFile(output, "w", compression=zipfile.ZIP_DEFLATED, compresslevel=6) as archive:
            for name, raw in payloads.items():
                bounded_json(raw)
                archive.writestr(zipfile.ZipInfo(name), raw, compress_type=zipfile.ZIP_DEFLATED)
        result = output.getvalue()
    within(len(result) <= limit, "evidence transfer exceeds capacity")
    return result


def names(binding):
    request = binding["request_uuid"]
    return {kind: f"aut017-{request}-{kind}.zip" for kind in ("completion", "evidence")}


def outcome(slot, history):
    if not history:
        return {"number": slot, "state": "UNPRODUCED", "reason": "production did not start"}
    latest = history[-1]
    if latest["state"] == "UNPRODUCED" and any("author" in row for row in history[:-1]):
        return {"number": slot, "state": "HELD", "reason": latest["reason"]}
    return {"number": slot, "state": latest["state"], "reason": latest["reason"]}


def completion(binding, slots, history):
    accepted = [history[row["number"]][-1] for row in slots if row["state"] == "PASS"]
    if not accepted:
        return None
    count = len(accepted)
    within(count * 2 <= 1000, "S050 row limit")
    document = {"manifest": {"package_id": binding["attempt_id"], "schema_version": "1.0",
                            "created_at": binding["started_at"], "created_by": "shikakumo-preregistration",
                            "files": ["content.json"], "expected_counts": {"questions": count, "exam_questions": count}},
                "questions": [row["question"] for row in accepted], "exam_questions": [row["inclusion"] for row in accepted]}
    schema("content/import.schema.json", document)
    raw = c.json_bytes(document)
    within(len(raw) <= 2 * c.MIB, "S050 JSON exceeds 2 MiB")
    bounded_json(raw)
    s050("content", raw)
    manifest = {"format": COMPLETION, "binding": binding, "files": {"content.json": c.file_record(raw)},
                "passed_slots": [row["number"] for row in slots if row["state"] == "PASS"]}
    schema("content/aut017-completion-1.schema.json", manifest)
    return p.completion_zip({"manifest.json": manifest, "content.json": document})


def bounded_json(raw):
    try:
        c.parse(raw)
    except ValueError as error:
        if "contract limits" in str(error):
            raise Capacity(str(error)) from error
        raise


def apply_comparisons(worker, shared, key_prefix, history, produced, official, previous=None):
    local = Population({f"{key_prefix}/{number}": row for number, row in produced.items()})
    saved = {}
    for number, revisions in history.items():
        if not revisions or revisions[-1]["state"] != "PASS":
            continue
        row = revisions[-1]
        key = f"{key_prefix}/{number}"
        matches = shared.candidates(key, local)
        fingerprints = {key: local.hashes[key]} | {
            ident: local.hashes[ident] for ident in matches if ident in local.hashes
        }
        comparison = (previous or {}).get(number)
        if comparison and comparison["matches"] == matches and comparison["fingerprints"] == fingerprints:
            result = comparison
        else:
            result = compare(worker, key, shared, local, official, matches) | {"fingerprints": fingerprints}
        saved[number] = result
        if row.get("comparison") is not None and row["comparison"] != result:
            row["initial_comparison"] = row["comparison"]
        row["comparison"] = result
        row.update(c.fields(result, ("state", "reason")))
    return saved


def produced_rows(history, slots):
    rows = {}
    for number, revisions in history.items():
        for record in reversed(revisions):
            draft = record.get("author", {}).get("output")
            if not isinstance(draft, dict):
                continue
            try:
                c.normalized(draft.get("body"), draft.get("choices"))
            except ValueError:
                continue
            rows[number] = draft | {"learning_goal": slots[number]["allocation"]["learning_goal"]}
            break
    return rows


def quality_summary(slots, history, batch_reason):
    detected = {(number if issue["scope"] == "ITEM" else None, issue["id"])
                for number, revisions in history.items() for row in revisions for issue in row.get("defects", [])}
    counts = collections.Counter(row["state"] for row in slots)
    return {
        "slots": slots, "counts": {state: counts[state] for state in OUTCOMES},
        "batch_hold": batch_reason,
        "quality_summary": {"detected_major_defects": len(detected), "residual_major_defects": {
            "passed": 0 if counts["PASS"] else None, "registration": None, "publication": None
        }},
    }


def manufacture(day, request, catalog, binding, worker, home, shared):
    settings = request["settings"]
    formats = {row["code"]: row for row in settings["formats"]}
    slots = {row["number"]: {"number": row["number"], "format": formats[row["format_code"]],
                             "allocation": settings["allocations"][row["allocation"] - 1]} for row in request["plan"]}
    history = {number: [] for number in slots}
    # Support and earlier originals are referenced by hash once. Individual comparisons reference row IDs.
    population = {"method": batch.METHOD, "count": len(shared.rows), "sha256": c.digest(shared.hashes),
                  "registered": day.proof["counts"]["questions"], "prior": len(day.rows) - day.proof["counts"]["questions"],
                  "earlier_same_day": len(shared.rows) - len(day.rows)}
    key = binding["request_uuid"]
    official, hold = [], None
    try:
        if not c.freshness(day.proof["acquired_at"], day.proof["generated_at"], day.started, day.started):
            raise UntrustedReview("shared support is stale or future-dated")
        publisher_scope(worker, settings["official_references"], catalog, official)
        if any(not row.get("confirmed") for row in official):
            raise UntrustedReview("official publication scope could not be confirmed")
        for number, slot in slots.items():
            history[number].append(run_revision(worker, home / str(number) / "1", request, slot, catalog, 1))
            if history[number][-1].get("untrusted") or common_defect(history):
                break
        hold = common_defect(history)
        if hold is None:
            produced = produced_rows(history, slots)
            first = apply_comparisons(worker, shared, key, history, produced, official)
            for number, revisions in history.items():
                if revisions and revisions[-1]["state"] == "FAIL":
                    revisions.append(run_revision(worker, home / str(number) / "2", request, slots[number], catalog, 2,
                                                  revisions[0]))
                    if revisions[-1].get("untrusted") or common_defect(history):
                        break
            hold = common_defect(history)
            final_rows = produced_rows(history, slots)
            if hold is None and final_rows != produced:
                # A revision can change the comparison of another question whose content stayed fixed.
                apply_comparisons(worker, shared, key, history, final_rows, official, first)
    except (TypeError, KeyError, AttributeError, RuntimeError, ValueError) as error:
        hold = str(error)
    produced = produced_rows(history, slots)
    statuses = [outcome(number, revisions) for number, revisions in history.items()]
    if hold:
        hold_slots(statuses, history)
    try:
        completed = completion(binding, statuses, history)
    except (Capacity, RuntimeError) as error:
        hold = str(error)
        hold_slots(statuses, history)
        completed = None
    capsule = c.json_bytes({"official": official, "population": population,
                            "local_rows": {str(number): c.digest(row) for number, row in produced.items()},
                            "support": day.proof, "drive_observation": day.observation})
    documents = {"inputs.json": capsule}
    for number, revisions in history.items():
        for row in revisions:
            documents[f"slots/{number}/{row['revision']}.json"] = c.json_bytes(row)
    for name, raw in documents.items():
        target = home / name
        target.parent.mkdir(parents=True, exist_ok=True)
        p.atomic(target, raw)
    return statuses, history, hold, produced, completed, documents


def common_defect(history):
    untrusted = next((row["reason"] for revisions in history.values() for row in revisions if row.get("untrusted")), None)
    if untrusted:
        return untrusted
    return next((issue["reason"] for revisions in history.values() for row in revisions
                 for issue in row.get("defects", []) if issue["scope"] == "BATCH"), None)


def hold_slots(slots, history):
    for row in slots:
        row["state"] = "HELD" if any("author" in rev for rev in history[row["number"]]) else "UNPRODUCED"
        row["reason"] = "batch_hold"


def evidence(binding, result, documents, completed, receipt):
    summary = {"format": "aut017-result-1", "binding": binding} | result
    summary_raw = c.json_bytes(summary)
    bounded_json(summary_raw)
    schema("content/aut017-evidence-1.schema.json#/$defs/result", summary)
    payloads = {"result.json": summary_raw} | documents
    manifest = {"format": EVIDENCE, "binding": binding, "method": c.WORK_PROCESS,
                "completion": None if completed is None else c.file_record(completed) | {"readback": receipt},
                "files": {name: c.file_record(raw) for name, raw in payloads.items()}}
    schema("content/aut017-evidence-1.schema.json", manifest)
    raw = c.json_bytes(manifest)
    within(len(raw) <= 4 * c.MIB, "evidence index exceeds capacity")
    return zip_bytes({"manifest.json": raw} | payloads, ARCHIVE_LIMIT)


def observed_file(record, folder, name):
    c.require(record["name"] == name and record["parents"] == [folder] and record["mimeType"] == ZIP_MIME
              and record["trashed"] is False and DRIVE_ID.fullmatch(record["id"]) and VERSION.fullmatch(record["version"])
              and type(record["size"]) is int and 0 < record["size"] <= ARCHIVE_LIMIT, "submission observation mismatch")


def inspect(transport, folder, prefix, filenames):
    inventory = transport.inventory(folder, prefix)
    if inventory["folder_id"] != folder or inventory["complete"] is not True:
        raise Pending("submission inventory unconfirmed")
    matches = {}
    for record in inventory["files"]:
        name = record["name"]
        if not name.startswith(prefix):
            continue
        if name not in filenames or name in matches:
            raise Pending("ambiguous existing submission")
        observed_file(record, folder, name)
        matches[name] = record
    return matches


def readback(transport, folder, name, expected, observed):
    observed_file(observed, folder, name)
    raw, after = transport.read(observed["id"], ARCHIVE_LIMIT)
    if observed != after or c.file_record(raw) != c.file_record(expected) or c.file_record(raw) != {
        "size": observed["size"], "sha256": observed["sha256Checksum"]
    }:
        raise Pending("submission readback differs")
    return {"file_id": observed["id"], "version": observed["version"], "folder_id": folder, "name": name}


def submit(transport, folder, prefix, filenames, name, raw, journal):
    before = inspect(transport, folder, prefix, filenames)
    if name not in before:
        if journal.exists():
            raise Pending("prior upload outcome unconfirmed")
        p.save(journal, c.file_record(raw))
        try:
            transport.upload(folder, name, raw)
        except (OSError, WorkerUnavailable):
            # An upload error can arrive after creation. Only a fresh list and byte readback establish success.
            pass
    observed = inspect(transport, folder, prefix, filenames).get(name)
    if observed is None:
        raise Pending("submission outcome unconfirmed")
    return readback(transport, folder, name, raw, observed)


def local_original(path, descriptor):
    size = descriptor["size"]
    c.require(type(size) is int and 0 < size <= 100 * c.MIB and path.stat().st_size == size,
              "local attempt original size changed")
    with path.open("rb") as stream:
        raw = stream.read(size + 1)
    c.require(c.file_record(raw) == descriptor, "local attempt original changed")
    return raw


class Production:
    def __init__(self, day, root, worker, transport):
        self.day, self.root, self.worker, self.transport = day, root, worker, transport
        root.mkdir(mode=0o700, parents=True, exist_ok=True)

    def run(self):
        shared = Population(self.day.rows)
        outcomes = []
        blocked = None
        for request, original, catalog in self.day.requests:
            if blocked:
                outcomes.append({"request_uuid": request["request_uuid"], "state": "BLOCKED",
                                 "reason": f"earlier request originals unconfirmed: {blocked}"})
                continue
            try:
                result, rows = self.run_one(request, original, catalog, shared)
            except (Pending, ValueError, OSError, KeyError, TypeError) as error:
                outcomes.append({"request_uuid": request["request_uuid"], "state": "BLOCKED", "reason": str(error)})
                # A later request needs this request's produced comparison originals.
                blocked = request["request_uuid"]
                continue
            outcomes.append(result)
            shared.extend({f"same-day/{request['request_uuid']}/{number}": row for number, row in rows.items()})
        return outcomes

    def run_one(self, request, original, catalog, shared):
        folder = request["submission"]["folder_id"]
        prefix = f"aut017-{request['request_uuid']}-"
        filenames = names(request)
        home = self.root / request["request_uuid"]
        pin = c.fields(request, ("environment", "production_date", *IDENTITY)) | {
            "request_zip_sha256": original, "originals": self.day.originals,
            "verification": "SIMULATED" if self.worker.simulated else "AI_WORK_PROCESS",
        }
        remote = inspect(self.transport, folder, prefix, filenames.values())
        index = home / "prepared.json"
        if index.exists():
            saved = p.load(index)
            binding = saved["binding"]
            c.require(c.fields(binding, pin) == pin, "existing attempt has a different fixed request")
            payloads = {}
            for name, descriptor in saved["files"].items():
                c.require(re.fullmatch(r"inputs\.json|slots/[1-9][0-9]{0,2}/[12]\.json|"
                                       r"result\.json|produced\.json|completion\.zip", name),
                          "unexpected local attempt member")
                payloads[name] = local_original(home / name, descriptor)
            result = c.parse(payloads.pop("result.json"))
            rows = c.parse(payloads.pop("produced.json"))
            completed = payloads.pop("completion.zip", None)
        else:
            if remote or home.exists():
                raise Pending("existing or partial attempt requires its original local evidence")
            home.mkdir(mode=0o700)
            binding = pin | {"attempt_id": str(uuid.uuid4()), "started_at": self.day.started}
            p.save(home / "attempt.json", binding)
            statuses, history, hold, rows, completed, payloads = manufacture(
                self.day, request, catalog, binding, self.worker, home, shared
            )
            result = quality_summary(statuses, history, hold)
            try:
                budget_receipt = {"file_id": "x" * 128, "version": "9" * 20, "name": filenames["completion"],
                                  "folder_id": folder}
                evidence(binding, result, payloads, completed, budget_receipt if completed else None)
            except Capacity as error:
                reason = str(error)
                hold_slots(statuses, history)
                result = quality_summary(statuses, history, reason)
                result["local_only"] = {name: c.file_record(raw) for name, raw in payloads.items()}
                # Oversized originals are kept privately by hash, never dropped to qualify a question.
                payloads = {}
                completed = None
                evidence(binding, result, payloads, None, None)
            rows = {str(number): row for number, row in rows.items()}
            stored = payloads | {"result.json": c.json_bytes(result), "produced.json": c.json_bytes(rows)}
            if completed is not None:
                stored["completion.zip"] = completed
            for name, raw in stored.items():
                p.atomic(home / name, raw)
            p.save(index, {"binding": binding, "files": {name: c.file_record(raw) for name, raw in stored.items()}})
        if filenames["completion"] in remote and completed is None:
            raise Pending("unexpected completion for zero accepted questions")
        if filenames["evidence"] in remote and completed is not None and filenames["completion"] not in remote:
            raise Pending("evidence exists without the completion archive")
        receipt = None
        if completed is not None:
            receipt = submit(self.transport, folder, prefix, filenames.values(), filenames["completion"], completed,
                             home / "completion-send.json")
        archive_path = home / "evidence.zip"
        if archive_path.exists():
            archive = local_original(archive_path, p.load(home / "evidence-original.json"))
            archived = c.parse(members(archive, {"manifest.json", "result.json", *payloads}, ARCHIVE_LIMIT)["manifest.json"])
            recorded = archived["completion"]
            if receipt is not None and (recorded is None or
                c.fields(recorded["readback"], ("file_id", "folder_id", "name")) !=
                c.fields(receipt, ("file_id", "folder_id", "name")) or
                int(receipt["version"]) < int(recorded["readback"]["version"])):
                raise Pending("completion readback changed since evidence was fixed")
        else:
            archive = evidence(binding, result, payloads, completed, receipt)
            p.atomic(archive_path, archive)
            p.save(home / "evidence-original.json", c.file_record(archive))
        proof = submit(self.transport, folder, prefix, filenames.values(), filenames["evidence"], archive,
                       home / "evidence-send.json")
        return ({"request_uuid": request["request_uuid"], "attempt_id": binding["attempt_id"], "state": "SUBMITTED",
                 "verification": binding["verification"], "counts": result["counts"], "batch_hold": result["batch_hold"],
                 "completion": receipt, "evidence": proof}, rows)


def process_worker(command):
    def invoke(role, payload):
        # Adapter runs outside the authoring directory. The solve role receives only the blind input over stdin.
        process_env = os.environ.copy()
        process_env.pop("AUT017_DRIVE_TOKEN", None)
        with tempfile.TemporaryDirectory(prefix="aut017-worker-") as private, tempfile.TemporaryFile() as stdout:
            try:
                subprocess.run(command, cwd=private, input=c.json_bytes({"role": role, "input": payload}),
                               stdout=stdout, stderr=subprocess.DEVNULL, check=True, timeout=300, env=process_env)
            except (OSError, subprocess.SubprocessError) as error:
                raise WorkerUnavailable(f"{role}: worker did not return a confirmed response") from error
            within(stdout.tell() <= JSON_LIMIT, f"{role}: response exceeds capacity")
            stdout.seek(0)
            return c.parse(stdout.read(JSON_LIMIT + 1))
    return invoke


def main():
    from aut017_drive import Drive
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--trust", type=Path, required=True)
    parser.add_argument("--workspace", type=Path, required=True)
    parser.add_argument("--inventory-only", action="store_true")
    parser.add_argument("worker", nargs=argparse.REMAINDER)
    args = parser.parse_args()
    started = c.now()
    trust = p.load(args.trust)
    trust["skill_sha"] = batch.checked_commit(require_clean=True)
    resources = Path(__file__).resolve().parents[4] / "resources"
    changes = subprocess.check_output(["git", "status", "--porcelain", "--untracked-files=all", "--",
                                       "content", "catalog"], cwd=resources)
    c.require(not changes, "fixed input and output schemas changed")
    drive = Drive(os.environ["AUT017_DRIVE_TOKEN"])
    for attempt in range(2):
        raw, day_raw, observation = drive.publication(trust)
        try:
            day = Day(raw, day_raw, observation, trust, started)
            break
        except ValueError as error:
            moving = str(error) in {"day ZIP reference mismatch", "aut017-requests.zip: Drive observation mismatch",
                                    "aut017-queue.json: Drive observation mismatch"}
            if attempt or not moving:
                raise
    if args.inventory_only:
        print(c.json_bytes([c.fields(row, IDENTITY) for row, _, _ in day.requests]).decode())
        return
    command = args.worker[1:] if args.worker and args.worker[0] == "--" else args.worker
    if not command:
        command = [sys.executable, "-B", str(Path(__file__).with_name("aut017_codex.py").resolve())]
    result = Production(day, args.workspace, Worker(process_worker(command), False), drive).run()
    print(c.json_bytes(result).decode())
    raise SystemExit(1 if any(row["state"] == "BLOCKED" for row in result) else 0)


if __name__ == "__main__":
    main()
