"""Deterministic AUT-008 Work steps. This CLI does not create questions or attest to observations."""

import argparse
import fcntl
import io
import json
import os
import re
import subprocess
import sys
import tempfile
import uuid
import zipfile
from pathlib import Path
from urllib.error import HTTPError
from urllib.parse import quote, urlencode
from urllib.request import HTTPRedirectHandler, Request, build_opener

import contract as c
import produce as p

DRIVE = "https://www.googleapis.com/drive/v3/files"
UPLOAD = "https://www.googleapis.com/upload/drive/v3/files"
SHEETS = "https://sheets.googleapis.com/v4/spreadsheets/"
MIME = "application/zip"
LIMIT = 32 * c.MIB
FIELDS = "id,name,parents,trashed,mimeType,size,sha256Checksum,version,properties"
SUCCESS = {"REGISTERED", "PARTIALLY_REGISTERED"}
FINAL = SUCCESS | {"HELD", "REJECTED"}
COLUMNS = ("state", "run_id", "package_id", "started_at", "ended_at", "produced", "passed", "held",
           "failed", "registered", "evidence_id", "completion_id", "result_id", "error", "archive_pending")
ID = re.compile(r"[A-Za-z0-9_-]{1,128}\Z")


class RejectRedirect(HTTPRedirectHandler):
    """A bearer token is valid only for the configured Google endpoints."""

    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


class Work:
    def __init__(self, root, profile):
        self.root = root
        self.profile = profile
        c.require(profile["environment"] == "staging" and profile["format"] == "aut-work-profile-1",
                  "staging Work profile required")
        keys = ("exchange_folder_id", "request_folder_id", "queue_sheet_id", "status_sheet_id",
                "support_folder_id", "support_file_id",
                "pending_folder_id", "results_folder_id", "results_file_id", "processed_folder_id",
                "evidence_folder_id")
        ids = [profile[key] for key in keys]
        c.require(len(set(ids)) == len(ids) and all(isinstance(x, str) and ID.fullmatch(x) for x in ids),
                  "distinct fixed Drive IDs required")
        c.require(re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9_.-]{0,127}", profile["ssh_host"]), "invalid SSH alias")
        self.limit = profile.get("max_bytes", LIMIT)
        c.require(type(self.limit) is int and 0 < self.limit <= 100 * c.MIB, "invalid byte limit")
        self.opener = build_opener(RejectRedirect())

    def receiver(self, operation, data=None):
        process = subprocess.run(
            ["ssh", "-o", "BatchMode=yes", "-o", "StrictHostKeyChecking=yes", "-o", "ClearAllForwardings=yes",
             "-o", "ConnectTimeout=15", "-T", self.profile["ssh_host"], "queue-" + operation],
            input=c.json_bytes(data or {}), stdout=subprocess.PIPE, stderr=subprocess.PIPE, check=False, timeout=620)
        if process.returncode:
            category = "receiver_unconfirmed"
            for line in process.stderr.splitlines():
                try:
                    event = c.parse(line)
                    if event.get("result") == "failed":
                        category = c.code(event["error"])
                except (ValueError, TypeError, KeyError, AttributeError):
                    continue
            raise ValueError(category)
        c.require(0 < len(process.stdout) <= 8 * c.MIB, "receiver result capacity")
        return c.parse(process.stdout)

    def google(self, method, url, query=None, raw=None, mime=None, limit=262144, missing=False):
        token = os.environ.get("AUT008_WORK_BEARER", "")
        c.require(re.fullmatch(r"[A-Za-z0-9._~+/=-]{1,8192}", token), "Work OAuth credential unavailable")
        headers = {"Authorization": "Bearer " + token, "Accept-Encoding": "identity"}
        if mime:
            headers["Content-Type"] = mime
        request = Request(url + ("?" + urlencode(query) if query else ""), data=raw, headers=headers, method=method)
        try:
            with self.opener.open(request, timeout=45) as response:
                result = response.read(limit + 1)
        except HTTPError as failure:
            failure.close()
            if missing and failure.code == 404:
                return None
            raise ValueError(f"Google HTTP {failure.code}") from None
        c.require(len(result) <= limit, "Google response capacity")
        return result

    def metadata(self, ident, missing=False):
        c.require(ID.fullmatch(ident), "invalid Drive ID")
        raw = self.google("GET", DRIVE + "/" + ident, {"fields": FIELDS, "supportsAllDrives": "true"}, missing=missing)
        return None if raw is None else c.parse(raw)

    def identity(self, record, ident, mime, parent=None, name=None):
        c.require(record["id"] == ident and record["mimeType"] == mime and record["trashed"] is False
                  and (parent is None or record["parents"] == [parent])
                  and (name is None or record["name"] == name)
                  and record.get("properties", {}).get("workbooks_environment", "staging") == "staging",
                  "Drive target or environment mismatch")

    def folder(self, role):
        environment_root = self.profile["exchange_folder_id"]
        folder = self.profile[role + "_folder_id"]
        mime = "application/vnd.google-apps.folder"
        self.identity(self.metadata(environment_root), environment_root, mime)
        self.identity(self.metadata(folder), folder, mime, environment_root)
        return folder

    def readback(self, record, ident, mime, parent, name, expected=None):
        self.identity(record, ident, mime, parent, name)
        c.require(re.fullmatch(r"[1-9][0-9]{0,19}", record["version"])
                  and int(record["size"]) <= self.limit, "invalid Drive media metadata")
        raw = self.google("GET", DRIVE + "/" + ident, {"alt": "media", "supportsAllDrives": "true"}, limit=self.limit)
        c.require(c.sha(raw) == record["sha256Checksum"] and len(raw) == int(record["size"])
                  and self.metadata(ident) == record and (expected is None or raw == expected),
                  "Drive read-back or version mismatch")
        return raw

    def generate(self, count):
        result = c.parse(self.google("GET", DRIVE + "/generateIds", {"count": count, "space": "drive", "type": "files"}))
        ids = result["ids"]
        c.require(len(ids) == len(set(ids)) == count and all(ID.fullmatch(ident) for ident in ids), "invalid allocated IDs")
        return ids

    def upload(self, role, artifact, name, raw):
        ident = artifact["id"]
        c.require(self.artifact(ident, raw) == artifact, "reserved bytes changed")
        parent = self.folder(role)
        before = self.metadata(ident, missing=True)
        if before is None:
            boundary = "aut008-" + uuid.uuid4().hex
            metadata = c.json_bytes({"id": ident, "name": name, "parents": [parent], "mimeType": MIME,
                                     "properties": {"workbooks_environment": "staging"}})
            header = ("--" + boundary + "\r\n").encode()
            wire = (header + b"Content-Type: application/json; charset=UTF-8\r\n\r\n" + metadata + b"\r\n"
                    + header + b"Content-Type: application/zip\r\n\r\n" + raw + b"\r\n"
                    + ("--" + boundary + "--\r\n").encode())
            # An interrupted response leaves the reserved ID intact. The next attempt reads that exact ID first.
            self.google("POST", UPLOAD, {"uploadType": "multipart", "supportsAllDrives": "true"},
                        wire, "multipart/related; boundary=" + boundary)
            before = self.metadata(ident)
        self.readback(before, ident, MIME, parent, name, raw)
        return before["version"]

    @staticmethod
    def artifact(ident, raw):
        return {"id": ident, "size": len(raw), "sha256Checksum": c.sha(raw)}

    def head(self):
        revision = subprocess.run(["git", "rev-parse", "HEAD"], cwd=Path(__file__).parent,
                                  check=True, text=True, capture_output=True, timeout=10)
        return revision.stdout.strip()

    def prepare(self, entry):
        request = entry["request"]
        c.require(request["skill_commit"] == self.head(), "check out the receiver's fixed GitHub SHA")
        run_id = c.code(request["run_id"])
        home = self.root / "ledger" / run_id
        if (home / "run.json").exists():
            previous = p.load(home / "run.json")["request"]
            c.require(c.fields(previous, c.IDENTITY) == c.fields(request, c.IDENTITY)
                      and previous["plan"] == request["plan"]
                      and {k: previous["support"][k] for k in request["support"]} == request["support"],
                      "local run differs from receiver")
            return {"state": "RESUME", "request": previous, "store": str(home.parent)}
        support_id = self.profile["support_file_id"]
        parent = self.folder("support")
        record = self.metadata(support_id)
        raw = self.readback(record, support_id, MIME, parent, "support.zip")
        downloaded = c.now()
        manifest, _, _ = c.read_support(raw, request["environment"], self.limit)
        plan = self.receiver("plan", self.session(entry) | {"snapshot_id": manifest["snapshot_id"]})["request"]
        c.require(plan["support"]["version"] == record["version"]
                  and plan["support"]["file_id"] == support_id and plan["support"]["parent_id"] == parent,
                  "receiver support pin differs from actual download")
        safe_request = plan | {"support": plan["support"] | {"downloaded_at": downloaded}, "support_limit": self.limit}
        with (home.parent / ".lock").open("ab") as lock:
            fcntl.flock(lock, fcntl.LOCK_EX)
            (home / "objects").mkdir(parents=True, exist_ok=True)
            (home / "questions").mkdir(exist_ok=True)
            with tempfile.NamedTemporaryFile(dir=self.root) as support:
                support.write(raw)
                support.flush()
                p.begin(home, safe_request, support.name)
        return {"state": "PREPARED", "request": safe_request, "store": str(home.parent)}

    @staticmethod
    def session(entry):
        return {"session": entry["session"], "run_id": entry["request"]["run_id"]}

    def status(self, request_id):
        return self.receiver("state", {"request_id": request_id})

    def read_result(self, entry):
        ident = self.profile["results_file_id"]
        parent = self.folder("results")
        raw = self.readback(self.metadata(ident), ident, "application/json", parent, "results.json")
        ledger = c.parse(raw)
        result = entry["result"]
        c.require(ledger.get("environment") == "staging" and ledger.get("format") == "aut-registration-results-1"
                  and sum(record == result for record in ledger["results"]) == 1, "committed Drive result mismatch")
        file = entry["completion"]
        request = entry["request"]
        c.require(all(result[key] == request[key] for key in ("request_id", "run_id", "package_id"))
                  and result["drive_file_id"] == file["id"] and result["drive_version"] == file["version"]
                  and result["zip_sha256"] == file["sha256Checksum"] and result["retryable"] is False,
                  "result identity mismatch")

    def remember_registration(self, entry):
        if entry["state"] in SUCCESS:
            path = self.root / "ledger" / entry["request"]["run_id"] / "registration.json"
            c.require(path.parent.is_dir(), "restore the prior Work ledger before continuing")
            if path.exists():
                c.require(p.load(path) == entry["result"], "local registration receipt differs")
            else:
                p.save(path, entry["result"])

    def archive(self, entry):
        self.read_result(entry)
        if not entry.get("archive_pending"):
            return entry
        parent = self.folder("processed")
        pending = self.folder("pending")
        file = entry["completion"]
        ident = file["id"]
        name = entry["request"]["run_id"] + "-completion.zip"
        record = self.metadata(ident)
        c.require(record["parents"] in ([pending], [parent])
                  and record["sha256Checksum"] == file["sha256Checksum"] and int(record["size"]) == file["size"],
                  "archive target changed")
        self.readback(record, ident, MIME, record["parents"][0], name)
        if record["parents"] == [pending]:
            c.require(record["version"] == file["version"], "pending version changed")
            self.google("PATCH", DRIVE + "/" + ident,
                        {"addParents": parent, "removeParents": pending, "supportsAllDrives": "true"},
                        b"{}", "application/json")
            record = self.metadata(ident)
        c.require(record["sha256Checksum"] == file["sha256Checksum"], "archived bytes changed")
        self.readback(record, ident, MIME, parent, name)
        return self.receiver("archived", {"request_id": entry["input"]["request_id"],
                                          "session": entry["session"], "version": record["version"]})

    def project(self, entry):
        sheet = self.profile["status_sheet_id"]
        self.identity(self.metadata(sheet), sheet, "application/vnd.google-apps.spreadsheet", self.folder("request"))
        row = entry["sequence"] + 2
        target = quote(f"Results!A{row}:P{row}", safe="")
        request = entry.get("request", {})
        counts = entry.get("counts", {})
        result = entry.get("result", {})
        fields = entry | request | counts | {"registered": result.get("counts", {}).get("registered", 0),
                                             "evidence_id": (entry.get("evidence") or {}).get("id", ""),
                                             "completion_id": (entry.get("completion") or {}).get("id", ""),
                                             "result_id": result.get("result_id", "")}
        previous = c.parse(self.google("GET", SHEETS + sheet + "/values/" + target))
        c.require(not previous.get("values") or previous["values"][0][0] == entry["input"]["request_id"],
                  "managed result row was reassigned")
        values = [fields[key] if fields.get(key) is not None else "" for key in COLUMNS]
        raw = c.json_bytes({"values": [[entry["input"]["request_id"], *values]]})
        self.google("PUT", SHEETS + sheet + "/values/" + target, {"valueInputOption": "RAW"}, raw, "application/json")
        returned = c.parse(self.google("GET", SHEETS + sheet + "/values/" + target,
                                       {"valueRenderOption": "UNFORMATTED_VALUE"}))["values"]
        c.require(len(returned) == 1 and returned[0] + [""] * (len(COLUMNS) + 1 - len(returned[0]))
                  == [entry["input"]["request_id"], *values], "spreadsheet read-back mismatch")

    def reconcile(self, entry):
        # Sheet delivery and the move can be retried independently from production or DB registration.
        if entry["state"] in FINAL and "result" in entry:
            self.read_result(entry)
            self.remember_registration(entry)
        if "input" in entry:
            self.project(entry)
        if entry["state"] in FINAL and "result" in entry:
            if entry["state"] in SUCCESS and entry.get("archive_pending"):
                entry = self.archive(entry)
                self.project(entry)
        return entry

    def reserve(self, entry):
        home = self.root / "ledger" / entry["request"]["run_id"]
        result = p.load(home / "complete" / "result.json")
        if entry.get("reservation"):
            return entry
        completion = None
        ids = self.generate(2 if result["zip_sha256"] else 1)
        if result["zip_sha256"]:
            raw = (home / "complete" / "completion.zip").read_bytes()
            c.require(c.sha(raw) == result["zip_sha256"] and len(raw) <= 8 * c.MIB, "completion changed")
            completion = self.artifact(ids[1], raw)
        return self.receiver("reserve", self.session(entry) | {
            "evidence_id": ids[0], "completion": completion, "counts": result["counts"]})

    def completion(self, entry):
        entry = self.reserve(entry)
        artifact = entry["reservation"]["completion"]
        run = entry["request"]["run_id"]
        if artifact is None:
            return {"completion_version": None}
        raw = (self.root / "ledger" / run / "complete" / "completion.zip").read_bytes()
        version = self.upload("pending", artifact, run + "-completion.zip", raw)
        return {"completion_version": version, "drive_file_id": artifact["id"]}

    def submit(self, entry, observation):
        run = entry["request"]["run_id"]
        home = self.root / "ledger" / run
        entry = self.reserve(entry)
        completion = self.completion(entry)
        if completion["completion_version"] is not None:
            c.require(observation is not None and (observation / "observation.json").is_file()
                      and (observation / "observation.sig").is_file(), "independent observation missing")
            signed = p.load(observation / "observation.json", limit=4194304)["intake"]["binding"]
            c.require(signed["drive_file_id"] == completion["drive_file_id"]
                      and signed["drive_version"] == completion["completion_version"], "observed Drive version changed")
        archive = home / "outbound-evidence.zip"
        if not archive.exists():
            p.atomic(archive, evidence_archive(home, observation, self.limit))
        raw = archive.read_bytes()
        expected = self.artifact(entry["reservation"]["evidence_id"], raw)
        self.receiver("seal", self.session(entry) | {"evidence": expected})
        version = self.upload("evidence", expected, run + "-evidence.zip", raw)
        entry = self.receiver("submit", self.session(entry) | completion | {"evidence_version": version})
        self.project(entry)
        return entry


def evidence_archive(home, observation, limit):
    paths = {file.name: file for file in (home / "complete").glob("*.json")}
    for file in (home / "objects").glob("sha-*"):
        c.require(re.fullmatch("sha-[a-f0-9]{64}", file.name), "invalid object name")
        paths["objects/" + file.name] = file
    if observation is not None:
        paths.update({name: observation / name for name in ("observation.json", "observation.sig")})
    c.require(len(paths) <= 20000 and sum(path.stat().st_size for path in paths.values()) <= limit, "evidence capacity")
    buffer = io.BytesIO()
    with zipfile.ZipFile(buffer, "w", zipfile.ZIP_DEFLATED) as archive:
        for name, path in sorted(paths.items()):
            raw = path.read_bytes()
            if name.startswith("objects/"):
                c.require(name == "objects/sha-" + c.sha(raw), "object bytes changed")
            info = zipfile.ZipInfo(name, date_time=(1980, 1, 1, 0, 0, 0))
            info.external_attr = 0o100600 << 16
            archive.writestr(info, raw, compress_type=zipfile.ZIP_DEFLATED)
    raw = buffer.getvalue()
    c.require(len(raw) <= limit, "evidence capacity")
    return raw


def save_launch(path, value):
    """Update the private pointer after preserving the receiver's immutable run."""
    with tempfile.NamedTemporaryFile(dir=path.parent, delete=False) as temp:
        staged = Path(temp.name)
        try:
            temp.write(c.json_bytes(value))
            temp.flush()
            os.fsync(temp.fileno())
            os.replace(staged, path)
            p.sync(path.parent)
        finally:
            staged.unlink(missing_ok=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("store", type=Path)
    parser.add_argument("profile", type=Path)
    parser.add_argument("step", choices=("claim", "prepare", "official", "completion", "submit", "reconcile", "note"))
    parser.add_argument("--observation", type=Path)
    parser.add_argument("--request-id", type=c.code, help="reconcile a previous run")
    parser.add_argument("--reason", type=c.code)
    parser.add_argument("--owner-review", action="store_true")
    args = parser.parse_args()
    os.umask(0o077)
    args.store.mkdir(mode=0o700, parents=True, exist_ok=True)
    c.require(args.store.stat().st_mode & 0o077 == 0, "private Work store required")
    work = Work(args.store.resolve(), p.load(args.profile))
    with (work.root / ".queue-lock").open("ab") as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        state = work.root / "launch.json"
        if not state.exists():
            save_launch(state, {"session": "work-" + uuid.uuid4().hex})
        launch = p.load(state)
        entry = work.status(launch["request_id"]) if "request_id" in launch else {"state": "IDLE"}
        if args.step == "reconcile":
            return work.reconcile(work.status(args.request_id) if args.request_id else entry)
        if args.step == "claim":
            if entry["state"] in FINAL:
                if "result" in entry:
                    work.read_result(entry)
                    work.remember_registration(entry)
                work.project(entry)
                if entry.get("archive_pending"):
                    try:
                        work.project(work.archive(entry))
                    except (ValueError, OSError, subprocess.SubprocessError) as failure:
                        print(f"Archive pending for {entry['input']['request_id']}: {failure}", file=sys.stderr)
                launch = {"session": "work-" + uuid.uuid4().hex}
                save_launch(state, launch)
            entry = work.receiver("claim", {"session": launch["session"]})
            if "input" in entry:
                save_launch(state, launch | {"request_id": entry["input"]["request_id"]})
                work.project(entry)
            return entry
        if args.step == "official":
            return work.receiver("official")
        c.require(entry["state"] in {"PRODUCING", "EXECUTION_ERROR"} or (
            args.step == "submit" and entry["state"] in FINAL | {"REGISTRATION_WAIT", "RESULT_UNKNOWN", "RESULT_UNSENT"}),
            "another step or receiver reconciliation is required")
        if args.step == "note":
            c.require(args.reason is not None, "an error category is required")
            return work.reconcile(work.receiver("note", work.session(entry) | {
                "reason": args.reason, "retryable": not args.owner_review}))
        if args.step == "prepare":
            return work.prepare(entry)
        if args.step == "completion":
            return work.completion(entry)
        if entry["state"] not in {"PRODUCING", "EXECUTION_ERROR"}:
            return work.reconcile(entry)
        return work.submit(entry, args.observation)


if __name__ == "__main__":
    try:
        print(json.dumps(main(), ensure_ascii=False))
    except (ValueError, KeyError, OSError, subprocess.SubprocessError) as failure:
        print(f"AUT-008 held: {failure}", file=sys.stderr)
        sys.exit(1)
