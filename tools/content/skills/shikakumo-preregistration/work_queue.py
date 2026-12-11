"""Offline Work steps for files read from and submitted through the Drive and Sheets connectors."""

import argparse
import io
import os
import re
import stat
import subprocess
import sys
import uuid
import zipfile
from pathlib import Path

import contract as c
import produce as p

LIMIT = 32 * c.MIB
DRIVE_ID = re.compile(r"[A-Za-z0-9_-]{1,128}\Z")
RUN = re.compile(r"run-[a-f0-9]{32}\Z")
EXECUTION = re.compile(r"work-[a-f0-9]{32}\Z")
OBJECT = re.compile(r"objects/sha-[a-f0-9]{64}\Z")
STAGE = re.compile(r"questions/[A-Za-z0-9][A-Za-z0-9_-]{0,63}/[1-3]/(?:"
                   r"fixed\.json|answer\.json|disclosure\.json|review\.json|wip-rechecks/[0-9]{8}\.json)\Z")
COMPLETE = re.compile(r"complete/(?:result\.json|external-evidence\.json|dispositions\.json|"
                      r"queue-hold\.json|completion\.zip)\Z")
COLUMNS = ("state", "run_id", "package_id", "started_at", "ended_at", "produced", "passed", "held",
           "failed", "registered", "evidence_id", "completion_id", "result_id", "error", "archive_pending")


def read_file(path, limit=LIMIT):
    with path.open("rb") as stream:
        value = stream.read(limit + 1)
    c.require(0 < len(value) <= limit, "bounded file required")
    return value


def queue_read(first, second, generation):
    raw = read_file(first, 8 * c.MIB)
    c.require(raw == read_file(second, 8 * c.MIB), "queue changed between connector reads")
    queue = c.parse(raw)
    c.require(queue.get("format") == "aut-drive-queue-1" and queue.get("environment") == c.RULE["environment"]
              and queue.get("generation") == generation and type(queue.get("number")) is int
              and queue["number"] >= 1 and queue.get("entries") is not None, "unexpected queue generation")
    return queue, c.sha(raw)


def entry(queue, request_id=None):
    request_id = request_id or queue["active"]
    c.require(request_id is not None and request_id in queue["entries"], "queue request unavailable")
    return queue["entries"][request_id]


def binding(queue, selected):
    request = selected["request"]
    c.require(all(request.get(key) == value for key, value in c.RULE.items()) and RUN.fullmatch(request["run_id"]),
              "unexpected production scope")
    return {"environment": queue["environment"], "generation": queue["generation"],
            "run_id": request["run_id"], "package_id": request["package_id"], "request_sha256": c.digest(request)}


def grant(queue, selected):
    value = binding(queue, selected)
    c.require(selected["state"] in ("PRODUCING", "EXECUTION_ERROR") and selected.get("grant") is not None
              and EXECUTION.fullmatch(selected["session"]) and selected["grant"]["number"] < queue["number"]
              and isinstance(selected["request"].get("plan"), dict), "current execution has not been granted")
    return value | {"execution": selected["session"], "claim_sha256": selected["grant"]["file"]["sha256Checksum"]}


def claim(queue, checksum, execution):
    selected = entry(queue)
    c.require(selected["state"] in ("PRODUCING", "EXECUTION_ERROR") and selected["session"] == "server"
              and selected.get("grant") is None and isinstance(selected["request"].get("plan"), dict)
              and EXECUTION.fullmatch(execution), "no unclaimed ready request")
    return binding(queue, selected) | {
        "format": "aut-drive-claim-1", "execution": execution, "number": queue["number"], "queue_sha256": checksum,
    }


def prepare(queue, selected, store, support, file_id, downloaded_at):
    grant(queue, selected)
    request = selected["request"]
    frozen = request["support"]
    revision = subprocess.run(["git", "rev-parse", "HEAD"], cwd=Path(__file__).parent, check=True,
                              text=True, capture_output=True, timeout=10)
    c.require(revision.stdout.strip() == request["skill_commit"], "check out the granted Git SHA")
    raw = read_file(support, 100 * c.MIB)
    c.require(file_id == frozen["file_id"] and c.file_record(raw) == {"size": frozen["size"], "sha256": frozen["sha256"]},
              "the connector did not return the frozen support file")
    home = store / request["run_id"]
    (home / "objects").mkdir(mode=0o700, parents=True, exist_ok=True)
    (home / "questions").mkdir(mode=0o700, exist_ok=True)
    if (home / "run.json").exists():
        saved = p.load(home / "run.json")["request"]
        c.require({**saved, "support": frozen} == request, "restored request differs")
        return p.load(home / "run.json")["support"]
    return p.begin(home, request | {"support": frozen | {"downloaded_at": downloaded_at}}, support)


def allowed(name):
    return name in ("run.json", "registration.json") or any(
        expression.fullmatch(name) for expression in (OBJECT, STAGE, COMPLETE))


def archive_bytes(files):
    c.require(len(files) <= 20000 and sum(map(len, files.values())) <= LIMIT, "archive capacity")
    buffer = io.BytesIO()
    with zipfile.ZipFile(buffer, "w", zipfile.ZIP_DEFLATED) as archive:
        for name, raw in sorted(files.items()):
            member = zipfile.ZipInfo(name, date_time=(1980, 1, 1, 0, 0, 0))
            member.external_attr = (stat.S_IFREG | 0o600) << 16
            archive.writestr(member, raw, compress_type=zipfile.ZIP_DEFLATED)
    return buffer.getvalue()


def archive_members(raw):
    with zipfile.ZipFile(io.BytesIO(raw), "r") as archive:
        members = archive.infolist()
        c.require(0 < len(members) <= 20000 and sum(member.file_size for member in members) <= LIMIT,
                  "checkpoint capacity")
        output = {}
        for member in members:
            name = member.filename
            c.require(name not in output and (name == "checkpoint.json" or allowed(name)) and member.file_size > 0
                      and not member.flag_bits & 1 and stat.S_ISREG(member.external_attr >> 16),
                      "unrecognized or unsafe checkpoint entry")
            data = archive.read(member)
            c.require(not OBJECT.fullmatch(name) or name == "objects/sha-" + c.sha(data), "object bytes changed")
            output[name] = data
        return output


def unpack(raw, queue, selected):
    members = archive_members(raw)
    index = c.parse(members.pop("checkpoint.json"))
    for key, value in binding(queue, selected).items():
        c.require(index.get(key) == value, "another run's checkpoint")
    c.require(index["format"] == "aut-drive-checkpoint-1" and index["execution"] == selected["session"]
              and index["claim_sha256"] == selected["grant"]["file"]["sha256Checksum"]
              and type(index["sequence"]) is int and index["sequence"] > 0
              and type(index["queue_number"]) is int and index["queue_number"] <= queue["number"]
              and index["files"] == {name: c.file_record(data) for name, data in members.items()},
              "checkpoint digest, grant or queue version mismatch")
    request = c.parse(members["run.json"])["request"]
    normalized = request | {"support": {k: v for k, v in request["support"].items() if k != "downloaded_at"}}
    c.require(normalized == selected["request"], "checkpoint request differs from the granted request")
    return index, members


def checkpoint(queue, selected, store, previous):
    identity = grant(queue, selected)
    home = store / identity["run_id"]
    files = {path.relative_to(home).as_posix(): read_file(path) for path in home.rglob("*")
             if path.is_file() and allowed(path.relative_to(home).as_posix())}
    c.require("run.json" in files, "frozen run is required")
    number, predecessor = 1, None
    if previous is not None:
        old = read_file(previous)
        index, prior = unpack(old, queue, selected)
        c.require(all(files.get(key) == value for key, value in prior.items()), "checkpoint lost a fixed original")
        number, predecessor = index["sequence"] + 1, c.sha(old)
    index = identity | {"format": "aut-drive-checkpoint-1", "sequence": number,
                        "queue_number": queue["number"], "previous_sha256": predecessor,
                        "files": {name: c.file_record(raw) for name, raw in files.items()}}
    raw = archive_bytes(files | {"checkpoint.json": c.json_bytes(index)})
    unpack(raw, queue, selected)
    name = f"{identity['run_id']}-checkpoint-{number:08d}-{identity['execution']}.zip"
    return name, raw


def restore(queue, selected, store, paths):
    c.require(bool(paths), "the run has no preserved checkpoint")
    candidates = {}
    for path in paths:
        raw = read_file(path)
        index, members = unpack(raw, queue, selected)
        sequence = index["sequence"]
        digest = c.sha(raw)
        c.require(sequence not in candidates or candidates[sequence][0] == digest, "checkpoint fork")
        candidates[sequence] = (digest, index, members)
    prior, earlier, previous = None, {}, 0
    for number, (digest, index, newer) in sorted(candidates.items()):
        c.require(index["previous_sha256"] == prior and number == previous + 1
                  and all(newer.get(key) == value for key, value in earlier.items()),
                  "checkpoint chain is missing or changed")
        prior, earlier, previous = digest, newer, number
    home = store / selected["request"]["run_id"]
    (home / "questions").mkdir(mode=0o700, parents=True, exist_ok=True)
    (home / "objects").mkdir(mode=0o700, exist_ok=True)
    for key, value in earlier.items():
        path = home / key
        path.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
        p.atomic(path, value)
    return {"sequence": previous, "sha256": prior, "run_id": home.name}


def evidence(queue, selected, store, completion_id, completion_readback):
    identity = grant(queue, selected)
    home = store / identity["run_id"]
    complete = home / "complete"
    result = p.load(complete / "result.json")
    if result["zip_sha256"] is not None:
        c.require(isinstance(completion_id, str) and DRIVE_ID.fullmatch(completion_id) and completion_readback is not None
                  and c.sha(read_file(completion_readback, 8 * c.MIB)) == result["zip_sha256"],
                  "read back the actual uploaded completion before packaging evidence")
    else:
        c.require(completion_id is None and completion_readback is None, "zero-pass work has no completion")
    submission = identity | {"format": "aut-drive-submission-1", "completion_id": completion_id}
    files = {name: read_file(complete / name) for name in
             ("external-evidence.json", "result.json", "dispositions.json", "queue-hold.json")
             if (complete / name).is_file()}
    files.update({f"objects/{path.name}": read_file(path) for path in (home / "objects").glob("sha-*")})
    for name, contents in files.items():
        c.require(not name.startswith("objects/") or name == "objects/sha-" + c.sha(contents), "object bytes changed")
    return archive_bytes(files | {"submission.json": c.json_bytes(submission)})


def hold(queue, selected, store, reason):
    identity = grant(queue, selected)
    home = store / identity["run_id"]
    frozen = p.batch_targets(home, selected["request"]) if (home / "run.json").is_file() else {}
    objects = {f"objects/{path.name}": read_file(path) for path in (home / "objects").glob("sha-*")}
    finals = {}
    for ident, target in frozen.items():
        raw = c.json_bytes(target)
        ref = "sha-" + c.sha(raw)
        objects["objects/" + ref] = raw
        finals[ident] = {"reference": ref, **c.file_record(raw)}
    requested = selected["request"]["requested"]
    counts = {"requested": requested, "produced": len(frozen), "passed": 0, "held": len(frozen), "failed": 0}
    return archive_bytes(objects | {
        "result.json": c.json_bytes({"counts": counts, "zip_sha256": None, "registration_eligible": False}),
        "submission.json": c.json_bytes(identity | {"format": "aut-drive-submission-1", "completion_id": None}),
        "queue-hold.json": c.json_bytes(identity | {"format": "aut-queue-hold-1", "reason": reason,
                                                     "final_records": finals}),
    })


def cell(value):
    if type(value) is bool:
        return {"userEnteredValue": {"boolValue": value}}
    if type(value) is int:
        return {"userEnteredValue": {"numberValue": value}}
    return {"userEnteredValue": {"stringValue": value}}


def result_projection(queue, ledger, store=None, sheet_id=None):
    c.require(ledger == {} or (ledger.get("format") == "aut-registration-results-1"
                               and ledger.get("environment") == queue["environment"]), "unexpected results ledger")
    status = []
    moves = []
    for request_id, selected in (queue["entries"] or {}).items():
        request = selected.get("request", {})
        counts = selected.get("counts", {})
        result = selected.get("result", {})
        completion = selected.get("completion") or {}
        if selected["state"] in ("REGISTERED", "PARTIALLY_REGISTERED"):
            c.require(sum(row == result for row in ledger.get("results", [])) == 1
                      and all(result[key] == request[key] for key in ("run_id", "package_id", "request_id"))
                      and result["drive_file_id"] == completion["id"] and result["drive_version"] == completion["version"]
                      and result["zip_sha256"] == completion["sha256Checksum"] and result["retryable"] is False,
                      "committed result differs from Drive")
            if store is not None and (store / request["run_id"] / "run.json").is_file():
                p.save(store / request["run_id"] / "registration.json", result)
            if selected.get("archive_pending"):
                moves.append({"run_id": request["run_id"], **completion})
        row = selected | request | counts | {
            "registered": result.get("counts", {}).get("registered", 0),
            "evidence_id": (selected.get("evidence") or {}).get("id", ""),
            "completion_id": completion.get("id", ""), "result_id": result.get("result_id", ""),
        }
        if selected.get("archive_error") and not row.get("error"):
            row["error"] = selected["archive_error"]
        if selected["state"] in ("RESULT_UNSENT", "RESULT_UNKNOWN"):
            row["registered"], row["result_id"] = "", ""
        status.append({"range": f"Results!A{selected['sequence'] + 2}:P{selected['sequence'] + 2}",
                       "values": [[request_id, *(row.get(key, "") if row.get(key) is not None else "" for key in COLUMNS)]]})
    requests = []
    if sheet_id is not None:
        c.require(sheet_id >= 0, "native Results tab ID required")
        for row in status:
            start = int(row["range"].split("!", 1)[1].split(":", 1)[0][1:]) - 1
            requests.append({"updateCells": {
                "start": {"sheetId": sheet_id, "rowIndex": start, "columnIndex": 0},
                "rows": [{"values": [cell(value) for value in row["values"][0]]}],
                "fields": "userEnteredValue",
            }})
    return {"rows": status, "moves": moves, "requests": requests}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("queue", type=Path)
    parser.add_argument("queue_recheck", type=Path)
    parser.add_argument("generation", type=c.code)
    commands = parser.add_subparsers(dest="step", required=True)
    ask = commands.add_parser("claim")
    ask.add_argument("out", type=Path)
    ask.add_argument("--execution", default="work-" + uuid.uuid4().hex)
    begin = commands.add_parser("prepare")
    begin.add_argument("store", type=Path)
    begin.add_argument("support", type=Path)
    begin.add_argument("file_id")
    begin.add_argument("downloaded_at")
    save = commands.add_parser("checkpoint")
    save.add_argument("store", type=Path)
    save.add_argument("output_dir", type=Path)
    save.add_argument("--previous", type=Path)
    load = commands.add_parser("restore")
    load.add_argument("store", type=Path)
    load.add_argument("checkpoints", type=Path, nargs="+")
    load.add_argument("--request-id", type=c.code)
    pack = commands.add_parser("evidence")
    pack.add_argument("store", type=Path)
    pack.add_argument("out", type=Path)
    pack.add_argument("--completion-id")
    pack.add_argument("--completion-readback", type=Path)
    result = commands.add_parser("results")
    result.add_argument("results", type=Path)
    result.add_argument("--store", type=Path)
    result.add_argument("--sheet-id", type=int)
    stop = commands.add_parser("hold")
    stop.add_argument("store", type=Path)
    stop.add_argument("out", type=Path)
    stop.add_argument("reason", choices=("CHECKPOINT_MISSING", "CAPTURE_UNAVAILABLE", "WORK_INTERRUPTED"))
    official = commands.add_parser("official")
    official.add_argument("out", type=Path)
    args = parser.parse_args()
    os.umask(0o077)
    queue, checksum = queue_read(args.queue, args.queue_recheck, args.generation)
    if args.step == "results":
        return result_projection(queue, p.load(args.results), args.store, args.sheet_id)
    if args.step == "official":
        value = queue.get("official_examples")
        c.require(isinstance(value, dict), "official examples are not available for this run")
        policy = entry(queue)["request"].get("evidence_policy", {})
        if policy.get("official_mode") == c.PUBLIC_REFERENCE:
            c.require(value.get("format") == "aut-official-public-reference-1"
                      and c.digest(value) == policy["official_index_sha256"], "unapproved public source inventory")
        else:
            c.require(value.get("format") == "aut-comparison-population-1", "retained official examples required")
        p.save(args.out, value)
        return c.file_record(args.out.read_bytes())
    if args.step == "claim":
        data = claim(queue, checksum, args.execution)
        p.save(args.out, data)
        return data | {"name": f"{data['run_id']}-claim-{args.execution}.json"}
    selected = entry(queue, getattr(args, "request_id", None))
    args.store.mkdir(mode=0o700, parents=True, exist_ok=True)
    c.require(args.store.stat().st_mode & 0o077 == 0, "private Work store required")
    if args.step == "prepare":
        return prepare(queue, selected, args.store, args.support, args.file_id, args.downloaded_at)
    if args.step == "restore":
        return restore(queue, selected, args.store, args.checkpoints)
    if args.step == "checkpoint":
        name, raw = checkpoint(queue, selected, args.store, args.previous)
        p.atomic(args.output_dir / name, raw)
        return {"name": name, **c.file_record(raw)}
    raw = (hold(queue, selected, args.store, args.reason) if args.step == "hold"
           else evidence(queue, selected, args.store, args.completion_id, args.completion_readback))
    p.atomic(args.out, raw)
    return {"name": selected["request"]["run_id"] + "-evidence.zip", **c.file_record(raw)}


if __name__ == "__main__":
    try:
        print(c.json_bytes(main()).decode())
    except (ValueError, KeyError, OSError, zipfile.BadZipFile, subprocess.SubprocessError) as failure:
        print(f"AUT-008 held: {failure}", file=sys.stderr)
        sys.exit(1)
