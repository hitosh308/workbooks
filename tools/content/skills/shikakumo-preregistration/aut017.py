"""Run the AUT-017 production path in a private, single-task workspace."""

import argparse
import base64
import collections
import fcntl
import io
import json
import os
import subprocess
import uuid
import zipfile
from itertools import islice
from pathlib import Path

import batch
import contract as c
import produce as p
from aut017_input import (
    Capacity, Day, NoCurrentRequest, SingleRequest, SINGLE, IDENTITY, SINGLE_IDENTITY, JSON_LIMIT, JST, LIMIT, GROUP_COMPARISON, MEDIA_RULE, RESOURCES,
    contract_version,
    connector_file, drive_check, observed_file, schema, within,
)
import aut017_contract as contracts
import aut017_responses as responses
import aut017_quality as quality
import aut017_evidence as operations
import aut017_media as media
import aut017_groups as question_groups
import aut017_comparison_media as visual_media

ZIP_MIME = "application/zip"
ARCHIVE_LIMIT = 32 * c.MIB
RESULT = "aut018-result-1"
OUTCOMES = ("PASS", "HELD", "FAIL", "UNPRODUCED")


class Pending(ValueError):
    pass


def zip_bytes(payloads, limit, expanded=None, count=1003):
    within(sum(map(len, payloads.values())) <= (expanded or limit), "ZIP expansion exceeds capacity")
    within(len(payloads) <= count, "ZIP member count exceeds capacity")
    with io.BytesIO() as output:
        with zipfile.ZipFile(output, "w", compression=zipfile.ZIP_DEFLATED, compresslevel=6) as archive:
            for name, raw in payloads.items():
                image = media.IMAGE_PATH.fullmatch(name)
                if not image:
                    bounded_json(raw)
                archive.writestr(zipfile.ZipInfo(name), raw,
                                 compress_type=zipfile.ZIP_STORED if image else zipfile.ZIP_DEFLATED)
        result = output.getvalue()
    within(len(result) <= limit, "ZIP transfer exceeds capacity")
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


def completion_payloads(binding, slots, history, load_image, plan):
    accepted = [history[row["number"]][-1] for row in slots if row["state"] == "PASS"]
    if not accepted:
        return None
    count = len(accepted)
    version = contract_version(binding["quality_rule"])
    figures = {figure["asset"]["file"]: figure for row in accepted for figure in question_groups.figures(row)}
    images = {name: load_image(figure) for name, figure in figures.items()}
    groups = question_groups.projection(binding, plan, accepted)
    members = sum(len(group["members"]) for group in groups)
    within(count * 2 + len(figures) + len(groups) + members <= 1000 and len(images) <= 100, "S050 row or image limit")
    document = {"manifest": {"package_id": binding["attempt_id"], "schema_version": "1.0",
                            "created_at": binding["started_at"], "created_by": "shikakumo-preregistration",
                            "files": ["content.json"], "expected_counts": {"questions": count, "exam_questions": count}},
                "questions": [row["question"] for row in accepted], "exam_questions": [row["inclusion"] for row in accepted]}
    if version == 3:
        document["manifest"]["schema_version"] = "1.1"
        document["question_groups"] = groups
        document["manifest"]["expected_counts"].update(question_groups=len(groups), group_members=members)
    if figures:
        document["media_assets"] = [figure["asset"] for figure in figures.values()]
        document["manifest"]["files"].extend(images)
        document["manifest"]["expected_counts"]["media_assets"] = len(figures)
    schema("content/import.schema.json", document)
    raw = c.json_bytes(document)
    within(len(raw) <= 2 * c.MIB, "S050 JSON exceeds 2 MiB")
    bounded_json(raw)
    return {"content.json": raw} | images


def completion(binding, slots, history, load_image=None, plan=()):
    payloads = completion_payloads(binding, slots, history, load_image, plan)
    if payloads is None:
        return None
    version = contract_version(binding["quality_rule"])
    manifest = {"format": f"aut017-completion-{version}", "binding": binding,
                "files": {name: c.file_record(data) for name, data in payloads.items()},
                "passed_slots": [row["number"] for row in slots if row["state"] == "PASS"]}
    schema(f"content/aut017-completion-{version}.schema.json", manifest)
    if version == 1:
        return p.completion_zip({"manifest.json": manifest, "content.json": c.parse(payloads["content.json"])})
    index = c.json_bytes(manifest)
    within(len(index) <= 2 * c.MIB, "completion manifest exceeds capacity")
    return zip_bytes({"manifest.json": index} | payloads, 8 * c.MIB, expanded=16 * c.MIB, count=102)


def bounded_json(raw):
    try:
        c.parse(raw)
    except ValueError as error:
        if "contract limits" in str(error):
            raise Capacity(str(error)) from error
        raise


def official_format_error(issues, prefix=()):
    return {"phase": "official-format-error", "stage": "official", "errors": [
        {"field": [*prefix, *path], "expected": expected, "reason": reason}
        for path, expected, reason in issues
    ]}


def produced_rows(history, slots, visual=False):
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
            if visual:
                draft = {key: value for key, value in draft.items() if key not in ("comparison_media", "comparison_version")}
            if "figures" in record:
                draft = record["question"] | {"comparison_media": [
                    {"sha256": figure["bytes"]["sha256"], "data": authored["data"]}
                    for figure, authored in zip(record["figures"], draft["figures"])
                ]}
                if visual:
                    draft["comparison_version"] = {"local_id": draft["local_id"], "revision": record["revision"],
                                                   "sha256": record["question_sha256"]}
            if "group" in slots[number]:
                if "shared_material" in record:
                    shared = record["shared_material"]
                    authored = record["author"]["output"]["shared_material"]
                    draft = draft | {"shared_material": c.fields(shared, ("body", "media", "material_sha256"))}
                    if shared["figures"]:
                        draft["comparison_media"] = draft.get("comparison_media", []) + [
                            {"sha256": figure["bytes"]["sha256"], "data": spec["data"]}
                            for figure, spec in zip(shared["figures"], authored["figures"])
                        ]
                    draft["comparison_version"] = {"local_id": record["question"]["local_id"],
                                                   "revision": record["revision"],
                                                   "sha256": record["question_sha256"]}
                else:
                    draft = draft | {"shared_material": {"body": "", "media": []}}
                    draft.pop("comparison_version", None)
                    draft.pop("comparison_media", None)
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
    version = contract_version(binding["quality_rule"])
    schema_name = f"content/aut017-evidence-{version}.schema.json"
    summary = {"format": f"aut017-result-{version}", "binding": binding} | result
    summary_raw = c.json_bytes(summary)
    bounded_json(summary_raw)
    schema(schema_name + "#/$defs/result", summary)
    payloads = {"result.json": summary_raw} | documents
    manifest = {"format": f"aut017-evidence-{version}", "binding": binding, "method": c.WORK_PROCESS,
                "completion": None if completed is None else c.file_record(completed) | {"readback": receipt},
                "files": {name: c.file_record(raw) for name, raw in payloads.items()}}
    schema(schema_name, manifest)
    raw = c.json_bytes(manifest)
    within(len(raw) <= 4 * c.MIB, "evidence index exceeds capacity")
    return zip_bytes({"manifest.json": raw} | payloads, ARCHIVE_LIMIT)


def result_archive(binding, result, documents):
    manifest = {"format": RESULT, "binding": binding} | result | {
        "files": {name: c.file_record(raw) for name, raw in documents.items()},
    }
    schema("content/aut018-result-1.schema.json", manifest)
    raw = c.json_bytes(manifest)
    within(len(raw) <= 4 * c.MIB, "result manifest exceeds capacity")
    return zip_bytes({"manifest.json": raw} | documents, ARCHIVE_LIMIT, count=1002)


GROUP_SIZE = 10


def read(path, limit=LIMIT, *, allow_empty=False):
    with path.open("rb") as stream:
        raw = stream.read(limit + 1)
    within((allow_empty or len(raw) > 0) and len(raw) <= limit, "local input exceeds capacity")
    return raw


def write(path, data):
    path.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
    p.save(path, data)


def publication(root, day, simulated=False):
    """Cache only verified inputs for the duration of this single scheduled invocation."""
    pulled_at = day.acquired if isinstance(day, SingleRequest) else day.started
    c.require(c.freshness(day.proof["acquired_at"], day.proof["generated_at"], pulled_at, pulled_at),
              "shared support is stale or future-dated")
    root.mkdir(mode=0o700, parents=True, exist_ok=True)
    single = isinstance(day, SingleRequest)
    rows = day.rows
    visual = (day.request.get("media_comparison") in (visual_media.VERSION, GROUP_COMPARISON) if single else
              any(request.get("media_comparison") in (visual_media.VERSION, GROUP_COMPARISON)
                  for request, _, _ in day.requests))
    if visual:
        originals = day.support[3].get("registered_images", {})
        registry = visual_media.registered_images(originals)
        catalog = {row["code"]: row for row in day.support[1].get("media_assets", [])}
        rows = {ident: row | {"visual_media": visual_media.registered(row, catalog, registry)}
                if ident.startswith("registered/") else row for ident, row in rows.items()}
        write(root / "comparison-images.json", originals or {})
    p.atomic(root / "population.json", c.json_bytes(rows))
    record = {"support": day.proof, "comparison_incomplete": day.incomplete,
              "drive_observation": day.observation, "originals": day.originals,
              "started_at": day.started, "simulated": simulated}
    if single:
        write(root / "request.json", {"request": day.request, "catalog": selected_sources(day.request, day.catalog)})
        write(root / "day.json", record | {"publication_format": SINGLE,
              "request_uuid": day.request["request_uuid"], "request_acquired_at": day.acquired})
        return
    write(root / "day.json", record | {"requests": [request["request_uuid"] for request, _, _ in day.requests]})
    for request, original, catalog in day.requests:
        write(root / "requests" / f"{request['request_uuid']}.json", {
            "request": request, "original": original, "catalog": selected_sources(request, catalog),
        })


def selected_sources(request, catalog):
    codes = {ref["source_code"] for row in request["settings"]["allocations"] for ref in row["evidence"]}
    codes.update(ref["source_code"] for ref in request["settings"]["official_references"] if "source_code" in ref)
    return {code: catalog[code] for code in sorted(codes)}


def next_request(root):
    day = p.load(root / "day.json")
    if day.get("publication_format") == SINGLE:
        ident = day["request_uuid"]
        return None if (root / ident / "confirmed.json").exists() else Work(root, day, ident)
    for ident in day["requests"]:
        if not (root / ident / "confirmed.json").exists():
            return Work(root, day, ident)
    return None


def grouped(rows):
    groups = {}
    for number, value in rows.items():
        groups.setdefault(str((int(number) - 1) // GROUP_SIZE + 1), {})[str(number)] = value
    return groups


def inventory(data, folder, prefix, *, exact=False):
    c.require(data["folder_id"] == folder and data["complete"] is True and isinstance(data["files"], list),
              "submission inventory unconfirmed")
    found = {}
    for row in data["files"]:
        name = row["name"]
        if (name == prefix if exact else name.startswith(prefix)):
            c.require(c.text(row["id"]) and row["name"] not in found, "ambiguous existing submission")
            found[row["name"]] = row
    return found


def input_digest(delivery):
    return c.digest(c.fields(delivery, ("scope", "input")) if "scope" in delivery else delivery["input"])


def group_event(delivery, event, simulated, *, reviewer=None, contexts=None, blind=False):
    within(len(c.json_bytes(event)) <= JSON_LIMIT, "group response exceeds capacity")
    context = event["context_id"]
    c.require(c.text(context) and len(context) <= 255
              and (event["model"] is None or c.text(event["model"]))
              and event["simulated"] is simulated and event["input_sha256"] == input_digest(delivery)
              and c.instant(delivery["prepared_at"]) <= c.instant(event["sent_at"]) <= c.instant(event["received_at"])
              <= c.instant(c.now()), "group response identity or timeline")
    if reviewer is not None:
        c.require(context == reviewer["context_id"]
                  and c.instant(reviewer["received_at"]) <= c.instant(event["sent_at"]),
                  "reviewer context or sequence mismatch")
    if blind:
        launch = event["launch"]
        c.require(launch["inherited_context"] == "NONE" and launch["reviewer_context_id"] == context
                  and c.instant(launch["launched_at"]) <= c.instant(event["sent_at"])
                  and context.casefold() not in contexts
                  and not event.get("observations", []), "independent reviewer boundary")
        contexts.add(context.casefold())
    return quality.observed_accesses(event)


def event_item(event, output, observations=(), *, target=None):
    # A group's per-slot records retain the deliveries, response, and the observations used by that slot.
    return c.fields(event, ("context_id", "model", "launch", "simulated", "sent_at", "received_at", "input_sha256")) | {
        "output": output, "observations": list(observations),
    } | ({"target_sha256": c.digest(target)} if target is not None else {})


class Work:
    def __init__(self, root, day, ident):
        self.root, self.day, self.home = root, day, root / ident
        self.single = day.get("publication_format") == SINGLE
        spec = p.load(root / "request.json" if self.single else root / "requests" / f"{ident}.json")
        self.request, self.catalog = spec["request"], spec["catalog"]
        self.rights_policy = operations.issued_policy(self.request) if self.single else None
        self.direct_official = (self.single and
                                self.request.get("quality_contract", {}).get("format") == operations.QUALITY_CONTRACT)
        self.folder = self.request["submission"]["folder_id"]
        self.group_contract = self.request.get("media_comparison") == GROUP_COMPARISON
        self.visual = self.group_contract or self.request.get("media_comparison") == visual_media.VERSION
        self.groups = question_groups.membership(self.request["plan"])
        self.prefix = f"aut018-{ident}-result.zip" if self.single else f"aut017-{ident}-"
        identity = SINGLE_IDENTITY if self.single else IDENTITY
        self.binding = c.fields(self.request, ("environment", "production_date", *identity)) | {
            "originals": day["originals"], "started_at": day["started_at"],
            "verification": "SIMULATED" if day["simulated"] else "AI_WORK_PROCESS",
        }
        self.binding.update(c.fields(day, ("publication_format", "request_acquired_at")) if self.single else
                            {"request_zip_sha256": spec["original"]})
        self.files = {"result": self.prefix} if self.single else names(self.binding)
        settings = self.request["settings"]
        formats = {row["code"]: row for row in settings["formats"]}
        self.slots = {}
        for row in self.request["plan"]:
            fmt = formats[row["format_code"]]
            if "media" in row:
                fmt = fmt | {"media": row["media"]}
            self.slots[str(row["number"])] = {
                "number": row["number"], "format": fmt,
                "allocation": settings["allocations"][row["allocation"] - 1],
            } | ({"group": row["group"]} if "group" in row else {})

    def state_file(self, name):
        return self.home / (name + ".json")

    def start(self, data):
        c.require(not self.home.exists(), "existing local attempt")
        c.require(not inventory(data["inventory"], self.folder, self.prefix, exact=self.single),
                  "existing or partial submission")
        if not self.single:
            raw = read(Path(data["queue_readback"]), JSON_LIMIT)
            queue = self.day["originals"]["queue"]
            observed = data["queue_observation"]
            initial = self.day["drive_observation"]["queue"][0]
            connector_file(observed, raw, queue["file_id"], initial["parents"][0], initial["name"], initial["mimeType"],
                           self.request["environment"], "production-begin", "queue", queue["version"])
            actual = c.file_record(raw)
            drive_check("production-begin", "queue", queue["version"], observed.get("version"),
                        [key for key in ("size", "sha256") if actual[key] != queue[key]])
        self.home.mkdir(mode=0o700)
        write(self.state_file("attempt"), self.binding | {"attempt_id": str(uuid.uuid4())})
        requested = quality.official_inputs(self.request["settings"]["official_references"], self.catalog)
        return self.deliver("official", 0, {"1": requested})

    def deliver(self, stage, revision, groups):
        folder = self.home / str(revision) / stage
        deliveries = {}
        direct = stage == "official" and self.direct_official
        scoped = stage in ("author", "review", "recheck")
        attempt = p.load(self.state_file("attempt")) if scoped else None
        for group, data in groups.items():
            payload = {"input": data}
            if scoped:
                payload["scope"] = c.fields(attempt, ("request_uuid", "attempt_id")) | {
                    "stage": stage, "revision": revision, "group": int(group),
                }
            within(len(c.json_bytes(payload if scoped else data)) <= JSON_LIMIT, f"{stage}: group input exceeds capacity")
            contract = contracts.response_contract(stage, data)
            within(len(c.json_bytes(contract)) <= JSON_LIMIT, f"{stage}: response contract exceeds capacity")
            if direct:
                payload.update(confirmation_contract=contract, input_sha256=input_digest(payload))
            else:
                payload["response_contract"] = contract
            write(folder / f"{group}.json", {"prepared_at": c.now()} | payload)
            deliveries[group] = str(folder / f"{group}.json")
        write(self.state_file(f"{revision}-{stage}-groups"), list(deliveries))
        if direct:
            return {"phase": stage, "confirmation_input": deliveries["1"]}
        response = {"phase": stage, "revision": revision, "groups": deliveries}
        if stage in ("solve", "review") or stage == "recheck" and self.visual:
            attachments = {group: self.attachments(stage, data) for group, data in groups.items()}
            if any(attachments.values()):
                response["attachments"] = attachments
        return response

    def attachments(self, stage, data):
        images = {}
        if stage == "solve":
            figures = (image for item in data.values() for image in item.get("images", []))
        else:
            figures = (image for item in data["items"].values() for image in quality.review_images(item.get("quality", {})))
            if self.visual:
                images.update(self.comparison_attachments(data))
        for image in figures:
            self.read_image(image["file"], c.fields(image, ("size", "sha256")))
            images[image["code"]] = str(self.home / image["file"])
        return images

    def comparison_attachments(self, data):
        selected = visual_media.attachments(data)
        if not selected:
            return {}
        originals = c.parse(read(self.root / "comparison-images.json", JSON_LIMIT), bounded=False)
        attachments = {}
        for digest, expected in selected.items():
            raw = base64.b64decode(originals[digest]["base64"], validate=True)
            c.require(c.file_record(raw) == c.fields(expected, ("size", "sha256")),
                      "registered comparison image changed")
            path = self.root / expected["file"]
            path.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
            p.atomic(path, raw)
            attachments[digest] = str(path)
        return attachments

    def unavailable_comparison_files(self, data):
        unavailable = set()
        for image in visual_media.attachments(data).values():
            try:
                raw = read(self.root / image["file"], visual_media.IMAGE_LIMIT)
                if c.file_record(raw) != c.fields(image, ("size", "sha256")):
                    unavailable.add(image["file"])
            except (OSError, Capacity):
                unavailable.add(image["file"])
        return unavailable

    def store_image(self, name, png):
        c.require(media.IMAGE_PATH.fullmatch(name), "invalid image path")
        path = self.home / name
        path.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
        p.atomic(path, png)

    def read_image(self, name, expected):
        c.require(media.IMAGE_PATH.fullmatch(name), "invalid image path")
        raw = read(self.home / name, media.IMAGE_MAX)
        c.require(c.file_record(raw) == expected, "fixed image changed")
        return raw

    def figure_bytes(self, figure):
        return self.read_image(figure["asset"]["file"], figure["bytes"])

    def deliveries(self, phase, revision, events):
        groups = p.load(self.state_file(f"{revision}-{phase}-groups"))
        c.require(set(events) <= set(groups), "unexpected response group")
        for group in groups:
            yield group, p.load(self.home / str(revision) / phase / f"{group}.json"), events.get(group)

    def require_response_stage(self, stage, revision):
        c.require(self.state_file(f"{revision}-{stage}-groups").exists(), "response stage has not been issued")
        c.require(not any(self.state_file(name).exists() for name in (
            "prepared", "batch-hold", f"{revision}-{stage}-advancing",
        )), "response stage is closed")

    def response_round(self, stage, revision, events, corrected_events=None):
        """Check evidence before deciding whether an output error can be corrected."""
        self.require_response_stage(stage, revision)
        contexts, corrected_contexts = self.solve_contexts(revision) if stage == "solve" else (set(), set())
        reviewers = p.load(self.state_file(f"reviewers-{1 if stage == 'recheck' else revision}")) \
            if stage in ("review", "recheck") else {}
        previous_phase = {"solve": "frozen", "review": "disclosed", "recheck": "reviewed"}.get(stage)
        records = self.records(1 if stage == "recheck" else revision, previous_phase) if previous_phase else {}
        forbidden_author_contexts = set(p.load(self.state_file("review-contexts-1"))) \
            if stage == "author" and revision == 2 else set()
        checked, originals, pending, errors = {}, {}, {}, []
        for group, delivery, event in self.deliveries(stage, revision, events):
            try:
                c.require(event is not None, "event or actual conversation/timestamps missing")
                self.check_response_event(stage, delivery, event, reviewers.get(group), contexts, records)
                c.require(event["context_id"].casefold() not in forbidden_author_contexts,
                          "author reused an independent review context")
                output, issues = responses.inspect(stage, revision, group, delivery, event)
                if stage == "review" and issues:
                    c.require(not responses.reported_batch_defect(output), "batch-wide major defect in review")
                originals[group] = (delivery, event, output, issues)
                issued = responses.correction_path(self, stage, revision, group) / "issued.json"
                if issued.exists():
                    fixed = p.load(issued)
                    c.require(issues and fixed["delivery"] == c.digest(delivery), "correction delivery or original changed")
                    pending[group] = issued
            except (ValueError, KeyError, TypeError, AttributeError) as error:
                errors.append(self.evidence_error(stage, revision, group, error))
        if errors:
            return originals, pending, checked, errors
        if corrected_events is not None:
            expected = {group for group, (_, _, _, issues) in originals.items() if issues}
            c.require(pending and set(corrected_events) == expected == set(pending),
                      "corrected responses must match issued groups")
        for group, (delivery, event, output, issues) in originals.items():
            selected = event
            if corrected_events is not None and group in pending:
                selected = corrected_events[group]
                try:
                    self.check_response_event(stage, delivery, selected, reviewers.get(group),
                                              corrected_contexts, records)
                    output, issues = responses.corrected(self, stage, revision, group, event, selected, delivery)
                except (ValueError, KeyError, TypeError, AttributeError) as error:
                    errors.append(self.evidence_error(stage, revision, group, error))
                    continue
            errors.extend(issues)
            checked[group] = (selected, output, issues)
        return originals, pending, checked, errors

    def solve_contexts(self, revision):
        contexts = set(p.load(self.state_file(f"author-contexts-{revision}")))
        if revision == 2:
            contexts.update(p.load(self.state_file("review-contexts-1")))
        return contexts, contexts.copy()

    def check_response_event(self, stage, delivery, event, reviewer, contexts, records):
        if stage in ("review", "recheck"):
            c.require(reviewer is not None, "independent reviewer evidence is missing")
        group_event(delivery, event, self.day["simulated"], reviewer=reviewer,
                    contexts=contexts, blind=stage == "solve")
        if stage == "solve":
            by_id = {row["blind"]["question_id"]: row for row in records.values() if "blind" in row}
            launched = c.instant(event["launch"]["launched_at"])
            c.require(all(launched >= c.instant(by_id[key]["fixed_at"]) for key in delivery["input"]),
                      "independent reviewer launched before the question was fixed")
        elif stage in ("review", "recheck"):
            for key in delivery["input"]["items"]:
                row = records[key]
                earlier = row["disclosure"]["disclosed_at"] if stage == "review" else row["review"]["received_at"]
                c.require(c.instant(earlier) <= c.instant(event["sent_at"]), "review or recheck sent out of sequence")

    @staticmethod
    def evidence_error(stage, revision, group, error):
        return {"stage": stage, "revision": revision, "group": group, "problem_id": None, "field": [],
                "expected": "fixed input, original response, actual conversation and operation evidence",
                "reason": str(error), "recoverable": False, "batch_stop": True}

    def process_responses(self, action, stage, revision, events, corrected_events, *, validate=False):
        original_record = self.state_file(f"{revision}-{stage}-correction-originals")
        event_hashes = {group: c.file_record(c.json_bytes(event)) for group, event in events.items()}
        if original_record.exists() and p.load(original_record) != event_hashes:
            originals, pending, checked = {}, {}, {}
            errors = [self.evidence_error(stage, revision, None, "original round changed after correction was requested")]
        else:
            originals, pending, checked, errors = self.response_round(stage, revision, events, corrected_events)
        fatal_errors = [issue for issue in errors if issue.get("batch_stop")]
        if validate:
            return {"phase": "validation", "stage": stage, "revision": revision, "valid": not errors,
                    "batch_stop": bool(fatal_errors), "correction_pending": list(pending), "errors": errors}
        if fatal_errors:
            for group, event in (corrected_events or {}).items():
                if group in pending:
                    group_errors = checked[group][2] if group in checked else fatal_errors
                    responses.record_correction(self, stage, revision, group, event, group_errors)
            return self.stop_response(action, stage, revision, events, fatal_errors[0]["reason"])
        if errors and corrected_events is None:
            if pending:
                return {"phase": "correction-pending", "stage": stage, "revision": revision, "groups": list(pending)}
            write(original_record, event_hashes)
            prepared = {}
            for group, (delivery, event, _, issues) in originals.items():
                if issues:
                    prepared[group] = responses.prepare(self, stage, revision, group, delivery, event, issues)
                    write(responses.correction_path(self, stage, revision, group) / "issued.json",
                          {"issued_at": c.now(), "delivery": c.digest(delivery)})
            return {"phase": "correct", "stage": stage, "revision": revision, "groups": prepared}
        if corrected_events is not None:
            for group, event in corrected_events.items():
                responses.record_correction(self, stage, revision, group, event, checked[group][2])
        write(self.state_file(f"{revision}-{stage}-advancing"), {"stage": stage})
        resolved = {}
        blocked_authors = {}
        for group, (event, output, issues) in checked.items():
            if issues:
                if stage == "author":
                    # Prefer the original authored content for comparison if the correction did not succeed.
                    _, original_event, original, _ = originals[group]
                    blocked_authors[group] = (event["context_id"], responses.comparison_drafts(
                        original_event, original, event, output,
                    ))
                continue
            resolved[group] = {key: value for key, value in event.items()
                               if key not in ("raw_output", "sent_prompt", "prompt_sha256")} | {"output": output}
        if stage == "official":
            return self.official(resolved)
        if stage == "author":
            return self.freeze(revision, resolved, blocked_authors)
        if stage == "solve":
            return self.seal(revision, resolved, rejected={
                group: originals[group][1]["context_id"] for group in originals.keys() - resolved.keys()
            })
        return self.review(revision, resolved, stage, rejected=originals.keys() - resolved.keys())

    def stop_response(self, action, stage, revision, events, reason):
        write(self.state_file("unconfirmed-event"), {"phase": action, "revision": revision,
              "responses": {group: c.file_record(c.json_bytes(event)) for group, event in events.items()}})
        return self.hold(reason, stage=stage)

    def official(self, events):
        _, delivery, event = next(self.deliveries("official", 0, events))
        if event is None:
            return self.hold("official scope unconfirmed", stage="official")
        group_event(delivery, event, self.day["simulated"])
        access = quality.observed_accesses(event)
        scope = quality.official_scope(delivery["input"], event["output"], access, strict=self.rights_policy is not None)
        return self.finish_official(scope, event_item(event, None, access))

    def submit_official(self, path):
        raw = read(path, JSON_LIMIT, allow_empty=True)
        try:
            data = c.parse(raw)
        except json.JSONDecodeError as error:
            result = official_format_error([((), "valid JSON object", error.msg)])
            result["errors"][0].update(line=error.lineno, column=error.colno)
            return result
        except ValueError as error:
            return official_format_error([((), "valid UTF-8 JSON object", str(error))])
        return self.confirm_official(data)

    def confirm_official(self, data):
        _, delivery, _ = next(self.deliveries("official", 0, {}))
        requested = quality.official_inputs(self.request["settings"]["official_references"], self.catalog)
        digest = c.digest(requested)
        issues = list(islice(contracts.violations(contracts.OFFICIAL_CONFIRMATION, data), 20))
        if issues:
            return official_format_error(issues)
        c.require(delivery["input"] == requested and data["input_sha256"] == digest, "fixed official input changed")
        access = quality.observed_between(data["observations"], delivery["prepared_at"], c.now())
        contract = contracts.response_contract("official", requested)
        issues = list(islice(contracts.violations(contract["schema"], data["results"]), 20))
        if issues:
            return official_format_error(issues, prefix=("results",))
        scope = quality.official_scope(requested, data["results"], access, strict=True)
        write(self.state_file("0-official-advancing"), {"stage": "official"})
        return self.finish_official(scope, {"input_sha256": digest, "checked_at": c.now(), "observations": access})

    def finish_official(self, scope, observation):
        write(self.state_file("official"), {"scope": scope, "event": observation})
        if any(not row["confirmed"] for row in scope.values()):
            return self.hold("official scope unconfirmed", stage="official")
        return self.authoring(1, self.slots)

    def authoring(self, revision, targets, initial=None):
        return self.deliver("author", revision, grouped({
            number: quality.author_input(self.request, self.slots[number], self.catalog,
                                         initial.get(number) if initial else None)
            for number in targets
        }))

    def freeze(self, revision, events, blocked_authors=None):
        drafts = {}
        authors = {}
        previous = self.records(1, "reviewed") if revision == 2 else {}
        preceding = p.load(self.state_file("author-contexts-1")) if revision == 2 else []
        attempt = p.load(self.state_file("attempt"))["attempt_id"]
        for group, delivery, event in self.deliveries("author", revision, events):
            blocked = (blocked_authors or {}).get(group)
            if blocked is not None:
                authors[group] = blocked[0].casefold()
            response = {} if event is None else event["output"]
            if event is not None:
                group_event(delivery, event, self.day["simulated"])
                authors[group] = event["context_id"].casefold()
                c.require(response.keys() <= delivery["input"].keys(), "unexpected authored slot")
            for number, item in delivery["input"].items():
                if number not in response:
                    if blocked is not None and number in blocked[1]:
                        # Retain comparable drafts with evidence from the event that supplied them.
                        source, draft = blocked[1][number]
                        drafts[number] = {
                            "revision": revision, "state": "HELD", "reason": "author format correction failed",
                            "format_hold": True, "author": event_item(source, draft, target=item),
                        }
                    else:
                        drafts[number] = {"revision": revision, "state": "UNPRODUCED", "reason": "author output missing"}
                        if blocked is not None:
                            drafts[number]["format_hold"] = True
                    continue
                authored = event_item(event, response[number], target=item)
                if self.rights_policy is not None and isinstance(event.get("production"), dict):
                    authored["production"] = event["production"]
                drafts[number] = quality.freeze(self.request, self.slots[number], revision, authored,
                                                 previous.get(number), attempt, self.store_image)
        for numbers in self.groups.values():
            members = [drafts[str(n)] for n in numbers if str(n) in drafts]
            if members and (len(members) != len(numbers)
                            or any("shared_material" not in row or row["shared_material"] != members[0].get("shared_material")
                                   for row in members)):
                for row in members:
                    if "author" not in row or row.get("state") == "HELD":
                        continue
                    for key in ("shared_material", "question", "inclusion", "question_sha256", "blind", "mapping", "figures"):
                        row.pop(key, None)
                    row.update(state="FAIL", reason="group material or member is missing or inconsistent")
        review_contexts = p.load(self.state_file("review-contexts-1")) if revision == 2 else []
        c.require(not set(authors.values()) & set(review_contexts), "author reused an independent review context")
        write(self.state_file(f"author-contexts-{revision}"), sorted(set(authors.values()) | set(preceding)))
        self.save_records(revision, "frozen", drafts)
        blind = {number: row["blind"] for number, row in drafts.items()
                 if "blind" in row and row.get("state") != "FAIL"}
        return self.deliver("solve", revision, {
            group: {row["question_id"]: row for row in entries.values()} for group, entries in self.review_groups(blind).items()
        })

    def seal(self, revision, events, rejected=None):
        frozen = self.records(revision, "frozen")
        contexts = set(p.load(self.state_file(f"author-contexts-{revision}")))
        if revision == 2:
            contexts.update(p.load(self.state_file("review-contexts-1")))
        rejected = rejected or {}
        isolated = {context.casefold() for context in rejected.values()}
        contexts.update(isolated)
        reviewers = {}
        identities = {row["blind"]["question_id"]: number for number, row in frozen.items() if "blind" in row}
        for group, delivery, event in self.deliveries("solve", revision, events):
            by_id = {ident: identities[ident] for ident in delivery["input"]}
            responses = {} if event is None else event["output"]
            if event is not None:
                group_event(delivery, event, self.day["simulated"], contexts=contexts, blind=True)
                launched = c.instant(event["launch"]["launched_at"])
                c.require(launched >= max(c.instant(frozen[number]["fixed_at"]) for number in by_id.values()),
                          "independent reviewer launched before the question was fixed")
                c.require(responses.keys() <= by_id.keys(), "unexpected independent response")
                reviewers[group] = event_item(event, None)
                isolated.add(event["context_id"].casefold())
            for ident, number in by_id.items():
                row = frozen[number]
                if ident not in responses:
                    row.update(state="HELD", reason="independent answer format correction failed" if group in rejected
                               else "independent answer missing")
                    if group in rejected:
                        row["format_hold"] = True
                    continue
                images = row["blind"].get("images", [])
                if images and not media.seen(images, responses[ident]):
                    row.update(state="HELD", reason="independent reviewer could not view every fixed image",
                               unavailable_answer=event_item(event, responses[ident]))
                    continue
                for image in images:
                    self.read_image(image["file"], c.fields(image, ("size", "sha256")))
                row["answer"] = quality.seal(row["blind"], event_item(event, responses[ident]))
        # The whole round's blind answers are immutable before any disclosure file is created.
        self.save_records(revision, "sealed", frozen)
        write(self.state_file(f"review-contexts-{revision}"), sorted(isolated))
        write(self.state_file(f"reviewers-{revision}"), reviewers)
        blocked = {str(n) for numbers in self.groups.values()
                   if any("answer" not in frozen.get(str(n), {}) for n in numbers) for n in numbers}
        for number, row in frozen.items():
            if "answer" in row and number not in blocked:
                row["disclosure"] = quality.disclose(row)
            elif "answer" in row:
                row.update(state="HELD", reason="another member has no fixed independent answer")
        self.save_records(revision, "disclosed", frozen)
        history = self.history(revision, "disclosed")
        return self.comparisons("review", revision, history, [n for n, row in frozen.items() if "disclosure" in row])

    def review_groups(self, rows):
        return {number: {number: row} for number, row in rows.items()} if self.groups else grouped(rows)

    def review_peers(self, key, history):
        group = self.slots[key].get("group")
        if not group:
            return None
        peers = []
        for i, number in enumerate(self.groups[group["id"]], 1):
            row = history[str(number)][-1]
            peers.append({"position": i, "question": row["question"], "images": [
                c.fields(figure["asset"], ("file", "code")) | figure["bytes"] for figure in row.get("figures", [])
            ]})
        return peers

    def shared(self):
        base = c.parse(read(self.root / "population.json", 100 * c.MIB), bounded=False)
        if self.visual:
            base = {ident: (row | row.get("visual_media", {})) if ident.startswith("registered/")
                    else visual_media.produced(row) for ident, row in base.items()}
        shared = quality.Population(base, self.group_contract or self.binding["quality_rule"] == MEDIA_RULE, self.visual,
                                    self.group_contract)
        if self.single:
            return shared
        for ident in self.day["requests"][:self.request["order"] - 1]:
            home = self.root / ident
            confirmed = p.load(home / "confirmed.json")
            raw = read(home / "produced.json", 100 * c.MIB)
            c.require(c.file_record(raw) == confirmed["produced"], "earlier comparison original changed")
            earlier = c.parse(raw, bounded=False)
            shared.extend({f"same-day/{ident}/{number}": visual_media.produced(row) if self.visual else row
                           for number, row in earlier.items()})
        return shared

    def comparisons(self, phase, revision, history, targets):
        slots = {int(k): v for k, v in self.slots.items()}
        existing = produced_rows({int(k): v for k, v in history.items()}, slots, self.visual)
        shared = self.shared()
        local = quality.Population({str(k): visual_media.produced(v) if self.visual else v
                                    for k, v in existing.items()}, shared.with_media, self.visual, self.group_contract)
        pool = shared.rows | local.rows
        official = p.load(self.state_file("official"))["scope"]
        published = {key: row for key, row in official.items() if row["scope"]["status"] == "PUBLISHED"}
        declarations, prompts = {}, {}
        for group, selected in self.review_groups({key: history[key][-1] for key in targets}).items():
            items, candidates = {}, {}
            for key, row in selected.items():
                matches = shared.candidates(key, local)
                hashes = {key: local.hashes[key]} | {ident: local.hashes[ident] for ident in matches if ident in local.hashes}
                declaration = {"matches": matches, "fingerprints": hashes}
                if self.visual and "EXACT" not in matches.values():
                    proofs = visual_media.proofs(matches, local.rows[key], pool)
                    if proofs:
                        declaration["media_evidence"] = proofs
                if phase == "recheck" and c.fields(row["comparison"], declaration) == declaration:
                    continue
                declarations[key] = declaration
                item = {"candidate_ids": list(matches)}
                if phase == "review":
                    item["quality"] = quality.review_input(row, self.request, self.slots[key], self.catalog,
                                                            self.review_peers(key, history))
                    if self.rights_policy is not None:
                        item["quality"]["production_rights"] = operations.rights_input(row, int(key), self.rights_policy)
                else:
                    item["target"] = local.rows[key]
                if "media_evidence" in declaration:
                    item["media_evidence"] = declaration["media_evidence"]
                if self.group_contract or "media_evidence" in declaration:
                    item["target"] = local.rows[key]
                if "EXACT" not in matches.values():
                    candidates.update({ident: pool[ident] for ident in matches})
                else:
                    item["candidate_ids"] = []
                    item["mechanical_duplicate"] = True
                items[key] = item
            if items:
                prompts[group] = {"items": items, "candidate_rows": candidates, "official": published}
        write(self.state_file(f"{revision}-{phase}-comparisons"), declarations)
        write(self.state_file("population"), population_evidence(shared, self.day))
        return self.deliver(phase, revision, prompts)

    def review(self, revision, events, phase="review", rejected=()):
        current = self.records(revision, "disclosed") if phase == "review" else self.records(1, "reviewed")
        if phase == "recheck":
            for key in self.records(2, "reviewed"):
                current.pop(key, None)
        context_revision = revision if phase == "review" else 1
        reviewers = p.load(self.state_file(f"reviewers-{context_revision}"))
        declarations = p.load(self.state_file(f"{revision}-{phase}-comparisons"))
        for group, delivery, event in self.deliveries(phase, revision, events):
            delivered = delivery["input"]
            unavailable = self.unavailable_comparison_files(delivered) if self.visual else set()
            response = {} if event is None else event["output"]
            if event is not None:
                group_event(delivery, event, self.day["simulated"], reviewer=reviewers[group])
                c.require(response.keys() <= delivery["input"]["items"].keys(), "unexpected reviewed slot")
            for key, target in delivery["input"]["items"].items():
                row = current[key]
                if phase == "recheck":
                    row["initial_comparison"] = row.pop("comparison")
                if key not in response:
                    row.update(state="HELD", reason="quality or comparison evidence missing")
                    if group in rejected:
                        row.update(reason=f"{phase} format correction failed", format_hold=True)
                    continue
                output = response[key]
                if phase == "review":
                    claims = output["quality"].get("rights", {})
                    refs = claims.get("sources", []) if isinstance(claims, dict) else []
                    refs = {(x.get("url"), x.get("reference_location")) for x in refs if isinstance(x, dict)
                            and c.text(x.get("url")) and c.text(x.get("reference_location"))}
                    public_urls = {self.catalog[ref["code"]].get("public_url") for ref in row["question"]["sources"]}
                    fixed_rights = target["quality"].get("production_rights")
                    if fixed_rights is not None:
                        row["production_rights"] = fixed_rights
                    access = [obs for obs in event.get("observations", []) if
                              (obs["url"], obs["location"]) in refs or obs["url"] in public_urls
                              or (fixed_rights is not None and obs["id"] == fixed_rights["rights_location"])]
                    current[key] = row = quality.evaluate_review(
                        row, event_item(event, output["quality"], access, target=target), self.catalog, target["quality"],
                    )
                declaration = declarations[key]
                if row["state"] == "PASS":
                    official = delivered["official"]
                    proofs = declaration.get("media_evidence", {}).copy()
                    for ident in proofs:
                        figures = delivered["candidate_rows"][ident].get("comparison_media", [])
                        if any(figure.get("file") in unavailable for figure in figures):
                            proofs[ident] = None
                    assessment = quality.evaluate_comparison(declaration["matches"], official, event_item(
                        event, output["comparison"], comparison_access(official, output["comparison"], event), target=target,
                    ), proofs)
                    row["comparison"] = assessment | declaration
                    row.update(c.fields(assessment, ("state", "reason")))
        self.save_records(revision, "rechecked" if phase == "recheck" else "reviewed", current)
        if phase == "recheck":
            return self.finish()
        history = self.history(revision, "reviewed")
        common = common_defect(history)
        if common:
            return self.hold(common, stage=phase)
        if revision == 1:
            failed = {key: row for key, row in current.items() if row["state"] == "FAIL"}
            for numbers in self.groups.values():
                keys = [str(n) for n in numbers]
                if any("author" in current.get(key, {}) for key in keys) and any(
                    current[key]["state"] != "PASS" for key in keys
                ) and not any(current[key].get("format_hold") for key in keys):
                    failed.update({key: current[key] for key in keys})
                else:
                    for key in keys:
                        failed.pop(key, None)
            return self.authoring(2, sorted(failed, key=int), current) if failed else self.finish()
        initial = self.records(1, "reviewed")
        checks = [key for key in initial.keys() - current.keys() if initial[key]["state"] == "PASS"]
        pending = self.comparisons("recheck", 2, history, sorted(checks, key=int))
        return pending if pending["groups"] else self.finish()

    def save_records(self, revision, phase, rows):
        for group, records in grouped(rows).items():
            write(self.home / str(revision) / phase / f"{group}.json", records)
        write(self.state_file(f"{revision}-{phase}-index"), list(rows))

    def records(self, revision, phase):
        index = self.state_file(f"{revision}-{phase}-index")
        if not index.exists():
            return {}
        result = {}
        for group in grouped(dict.fromkeys(p.load(index))):
            result.update(p.load(self.home / str(revision) / phase / f"{group}.json"))
        return result

    def history(self, revision=2, phase="reviewed"):
        rows = {key: [] for key in self.slots}
        for number in range(1, revision + 1):
            final = self.records(number, phase if number == revision else "reviewed")
            if number == 1 and phase == "reviewed":
                final.update(self.records(2, "rechecked"))
            if not final and self.state_file("batch-hold").exists():
                for stage in ("disclosed", "sealed", "frozen"):
                    final = self.records(number, stage)
                    if final:
                        break
            for key, row in final.items():
                rows[key].append(row)
        return rows

    def hold(self, reason, stage=None):
        write(self.state_file("batch-hold"), {"reason": reason} | ({"stage": stage} if stage else {}))
        return self.finish()

    def finish(self):
        if self.single:
            c.require(not self.state_file("send-result").exists(), "prior upload outcome unconfirmed")
        binding = p.load(self.state_file("attempt"))
        history = self.history()
        rows = {int(k): v for k, v in history.items()}
        hold = self.state_file("batch-hold")
        reason = p.load(hold)["reason"] if hold.exists() else None
        statuses = [outcome(key, revision) if "state" in (revision[-1] if revision else {}) else
                    {"number": key, "state": "UNPRODUCED", "reason": "production did not complete"}
                    for key, revision in rows.items()]
        if reason:
            hold_slots(statuses, rows)
        question_groups.status(self.groups, statuses)
        completed = None
        try:
            if self.single:
                completion_payloads(binding, statuses, rows, self.figure_bytes, self.request["plan"])
            else:
                completed = completion(binding, statuses, rows, self.figure_bytes, self.request["plan"])
        except (Capacity, RuntimeError) as error:
            reason = str(error)
            hold_slots(statuses, rows)
            completed = None
        produced = produced_rows(rows, {int(k): v for k, v in self.slots.items()}, self.visual)
        p.atomic(self.home / "produced.json", c.json_bytes({str(key): row for key, row in produced.items()}))
        population = self.state_file("population")
        official = self.state_file("official")
        official_report = p.load(official) if official.exists() else {"scope": {}, "event": None}
        report = {
            "official": [{"reference": int(key), "observed": row["scope"]["status"]} | row
                         for key, row in official_report["scope"].items()],
            "official_observation": official_report["event"],
            "population": p.load(population) if population.exists() else population_evidence(self.shared(), self.day),
            "support": self.day["support"], "comparison_incomplete": self.day["comparison_incomplete"],
            "drive_observation": self.day["drive_observation"],
            "local_rows": {str(k): c.digest(row) for k, row in produced.items()},
        }
        revisions = [row for history in rows.values() for row in history]
        final = [history[-1] if history else {} for history in rows.values()]
        report["quality_progress"] = {
            "reviewed_revisions": sum("review" in row for row in revisions),
            "comparison_not_run_revisions": sum("review" in row and "comparison" not in row
                                                and "initial_comparison" not in row for row in revisions),
            "comparison_passed_revisions": sum(row.get("comparison", {}).get("state") == "PASS" for row in revisions),
            "final_slots_without_comparison": sum("comparison" not in row for row in final),
            "final_slots_comparison_unconfirmed": sum(row.get("comparison", {}).get("state") == "HELD" for row in final),
        }
        unconfirmed = self.state_file("unconfirmed-event")
        if unconfirmed.exists():
            report["unconfirmed_event"] = p.load(unconfirmed)
        corrections = responses.summary(self)
        stopped_stage = p.load(hold).get("stage") if hold.exists() else None
        if corrections["requested"] or stopped_stage:
            report["response_corrections"] = corrections | {"stopped_stage": stopped_stage}
        documents = {"inputs.json": c.json_bytes(report)}
        for number, revisions in rows.items():
            for row in revisions:
                documents[f"slots/{number}/{row['revision']}.json"] = c.json_bytes(row)
                for figure in question_groups.figures(row):
                    documents[figure["asset"]["file"]] = self.figure_bytes(figure)
        result = quality_summary(statuses, rows, reason)
        if corrections["requested"] or stopped_stage:
            write(self.state_file("response-corrections"), report["response_corrections"])
        if self.single:
            path = self.home / self.files["result"]
            p.atomic(path, result_archive(binding, result, documents))
            write(self.state_file("prepared"), {"counts": result["counts"]})
            return {"phase": "send-result", "path": str(path)}
        try:
            receipt = {"file_id": "x" * 128, "version": "9" * 20, "name": self.files["completion"], "folder_id": self.folder}
            evidence(binding, result, documents, completed, receipt if completed else None)
        except Capacity as error:
            hold_slots(statuses, rows)
            result = quality_summary(statuses, rows, str(error))
            result["local_only"] = {name: c.file_record(raw) for name, raw in documents.items()}
            completed = None
        for name, raw in documents.items():
            path = self.home / name
            path.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
            p.atomic(path, raw)
        write(self.state_file("prepared"), {"result": result, "has_completion": completed is not None,
                                            "files": {name: c.file_record(raw) for name, raw in documents.items()}})
        if completed is not None:
            p.atomic(self.home / self.files["completion"], completed)
            return {"phase": "send-completion", "path": str(self.home / self.files["completion"])}
        return self.make_evidence(binding, result, documents, None, None)

    def make_evidence(self, binding, result, documents, completed, receipt):
        if result.get("local_only"):
            documents = {}
        raw = evidence(binding, result, documents, completed, receipt)
        path = self.home / self.files["evidence"]
        p.atomic(path, raw)
        return {"phase": "send-evidence", "path": str(path)}

    def send(self, kind, data):
        c.require(kind in self.files, "submission format differs from the issued request")
        path = self.home / self.files[kind]
        raw = read(path)
        found = inventory(data, self.folder, self.prefix, exact=self.single)
        receipt = self.state_file("completion-receipt")
        expected = {self.files["completion"]: p.load(receipt)["file_id"]} if receipt.exists() else {}
        if found.keys() != expected.keys() or any(found[name]["id"] != ident for name, ident in expected.items()):
            raise Pending("existing or partial submission")
        journal = self.state_file(f"send-{kind}")
        c.require(not journal.exists(), "prior upload outcome unconfirmed")
        write(journal, c.file_record(raw))
        return {"phase": "upload-and-readback", "folder_id": self.folder, "path": str(path)}

    def confirm(self, kind, data):
        c.require(kind in self.files, "submission format differs from the issued request")
        path = self.home / self.files[kind]
        original = read(path)
        pin = p.load(self.state_file(f"send-{kind}"))
        found = inventory(data["inventory"], self.folder, self.prefix, exact=self.single)
        if self.single and not found:
            return {"phase": "submission-pending", "request_uuid": self.request["request_uuid"]}
        raw = read(Path(data["path"]))
        c.require(c.file_record(raw) == c.file_record(original) == pin, "submission readback differs")
        ident = found[path.name]["id"]
        before, after = data["observation"]
        version = observed_file(before, after, raw, ident, self.folder, path.name, ZIP_MIME,
                                self.request["environment"], "submission-readback", kind)
        receipt = {"file_id": ident, "version": version, "folder_id": self.folder, "name": path.name}
        prepared = p.load(self.state_file("prepared"))
        if self.single:
            return self.submitted(receipt, prepared["counts"])
        if kind == "completion":
            c.require(found.keys() == {path.name}, "unexpected concurrent submission")
            write(self.state_file("completion-receipt"), receipt)
            documents = {name: read(self.home / name) for name in prepared["files"]}
            c.require(all(c.file_record(raw) == prepared["files"][name] for name, raw in documents.items()),
                      "evidence originals changed")
            return self.make_evidence(p.load(self.state_file("attempt")), prepared["result"], documents, original, receipt)
        expected = {path.name}
        completion_receipt = self.state_file("completion-receipt")
        if prepared["has_completion"]:
            completion_id = p.load(completion_receipt)["file_id"]
            expected.add(self.files["completion"])
            c.require(found[self.files["completion"]]["id"] == completion_id, "completion changed before confirmation")
        c.require(found.keys() == expected, "unexpected concurrent submission")
        return self.submitted(receipt, prepared["result"]["counts"])

    def submitted(self, receipt, counts):
        outcome = {"phase": "submitted", "receipt": receipt, "counts": counts,
                   "produced": c.file_record(read(self.home / "produced.json", 100 * c.MIB))}
        correction_report = self.state_file("response-corrections")
        if correction_report.exists():
            outcome["response_corrections"] = p.load(correction_report)
        write(self.state_file("confirmed"), outcome)
        return outcome


def population_evidence(shared, day):
    method = "nfkc-casefold-bigram-jaccard-55-media-v1" if shared.with_media else batch.METHOD
    if shared.visual:
        method = visual_media.METHOD
    if shared.grouped:
        method = "nfkc-casefold-bigram-jaccard-55-group-v1"
    return {"method": method, "count": len(shared.rows), "sha256": c.digest(shared.hashes),
            "registered": day["support"]["counts"]["questions"],
            "prior": sum(key.startswith("prior/") for key in shared.rows),
            "earlier_same_day": sum(key.startswith("same-day/") for key in shared.rows)}


def comparison_access(official, output, event):
    selected = {(row["url"], row["location"]) for item in output.get("official", {}).values()
                for row in item.get("selected", {}).values()}
    if not official:
        return []
    searched = {ident for item in output.get("official", {}).values() for ident in item.get("searched", [])}
    for key, ref in official.items():
        searched_here = output.get("official", {}).get(key, {}).get("searched", [])
        for probe in ref["fixed"].get("viewing_plan", {}).get("searches", []):
            if operations.view_id("SEARCH", probe) in searched_here:
                searched.add(operations.view_id(probe["view"], probe))
    return [row for row in event.get("observations", []) if row["id"] in searched
            or (row["url"], row["location"]) in selected]


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("root", type=Path)
    parser.add_argument("action", choices=("start", "begin", "observe", "attest-author", "validate", "official", "freeze", "seal", "review", "recheck", "hold",
                                             "send-result", "confirm-result",
                                             "send-completion", "send-evidence", "confirm-completion", "confirm-evidence"))
    parser.add_argument("input", type=Path)
    parser.add_argument("--revision", type=int, choices=(1, 2), default=1)
    parser.add_argument("--stage", choices=("official", "author", "solve", "review", "recheck"))
    parser.add_argument("--corrected", type=Path)
    args = parser.parse_args()
    if (args.action == "validate") != bool(args.stage):
        parser.error("--stage is required only for validate")
    if args.action == "observe":
        print(c.json_bytes(operations.observe(p.load(args.input))).decode())
        return
    if args.action == "attest-author":
        data = p.load(args.input)
        event = data["event"]
        c.require("raw_output" in event, "actual author response is required")
        output, error = responses.response_output(event)
        c.require(error is None and isinstance(output, dict), "actual author response is not a JSON object")
        result = operations.attest_author(event, output, args.revision, data["receipt"])
        print(c.json_bytes(result).decode())
        return
    # All state-changing CLI operations for a private workspace use the same lock.
    if args.action == "start":
        args.root.mkdir(mode=0o700, parents=True, exist_ok=True)
    directory = os.open(args.root, os.O_RDONLY)
    try:
        fcntl.flock(directory, fcntl.LOCK_EX)
        execute(args)
    finally:
        os.close(directory)


def event_files(folder):
    events = {}
    for path in sorted(folder.iterdir()):
        c.require(path.suffix == ".json" and path.stem.isascii() and path.stem.isdigit(), "unexpected event file")
        events[path.stem] = p.load(path, limit=JSON_LIMIT)
    return events


def require_skill_checkout(expected):
    c.require(batch.checked_commit(require_clean=True) == expected, "fixed skill checkout changed")
    changes = subprocess.check_output(["git", "status", "--porcelain", "--untracked-files=all", "--",
                                       "content", "catalog"], cwd=RESOURCES)
    c.require(not changes, "fixed input and output schemas changed")


def execute(args):
    if args.action == "start":
        c.require(not (args.root / "day.json").exists(), "existing verified publication")
        data = p.load(args.input)
        trust = data["trust"]
        require_skill_checkout(trust["skill_sha"])
        started, now = c.instant(data["started_at"]), c.instant(c.now())
        c.require(started <= now and started.astimezone(JST).date() == now.astimezone(JST).date(),
                  "production start is not on the current JST day")
        if data.get("publication_format") == SINGLE:
            try:
                day = SingleRequest(read(Path(data["request_path"]), allow_empty=True), data["observation"],
                                    trust, data["started_at"], data["request_acquired_at"])
            except NoCurrentRequest:
                print(c.json_bytes({"phase": "no-current-request"}).decode())
                return
            publication(args.root, day)
            print(c.json_bytes({"phase": "begin", "request_uuid": day.request["request_uuid"]}).decode())
            return
        c.require("publication_format" not in data, "unsupported publication format")
        day = Day(read(Path(data["queue_path"]), JSON_LIMIT), read(Path(data["day_path"])),
                  data["observation"], trust, data["started_at"])
        publication(args.root, day)
        print(c.json_bytes({"phase": "begin", "requests": [r["request_uuid"] for r, _, _ in day.requests]}).decode())
        return
    work = next_request(args.root)
    c.require(work is not None, "no pending request")
    if not work.day["simulated"]:
        require_skill_checkout(work.request["skill_sha"])
    stages = {"official": "official", "freeze": "author", "seal": "solve", "review": "review", "recheck": "recheck"}
    if args.action in stages or args.action == "validate":
        stage = args.stage or stages[args.action]
        revision = 0 if stage == "official" else 2 if stage == "recheck" else args.revision
        validating = args.action == "validate"
        direct_confirmation = stage == "official" and work.direct_official
        # A repeated or out-of-order command must never overwrite a completed stage or submission.
        if not validating:
            work.require_response_stage(stage, revision)
        events = {}
        try:
            if direct_confirmation:
                c.require(not validating and args.corrected is None,
                          "use official with the coordinator's confirmation JSON")
                value = work.submit_official(args.input)
            else:
                events = event_files(args.input)
                corrected = event_files(args.corrected) if args.corrected is not None else None
                value = work.process_responses(args.action, stage, revision, events, corrected, validate=validating)
        except (OSError, ValueError, KeyError, TypeError, AttributeError, RuntimeError) as error:
            if validating:
                value = {"phase": "validation", "stage": stage, "revision": revision, "valid": False,
                         "batch_stop": True, "errors": [work.evidence_error(stage, revision, None, error)]}
            elif direct_confirmation:
                value = work.hold(str(error), stage=stage)
            else:
                value = work.stop_response(args.action, stage, revision, events, str(error))
    else:
        data = p.load(args.input)
        if args.action == "begin":
            value = work.start(data)
        elif args.action == "hold":
            c.require(not work.state_file("prepared").exists(), "result already prepared")
            c.require(data.get("stage") is None or data["stage"] in stages.values(), "unknown stopped stage")
            value = work.hold(data["reason"], stage=data.get("stage"))
        else:
            method, kind = args.action.split("-", 1)
            value = {"send": work.send, "confirm": work.confirm}[method](kind, data)
    print(c.json_bytes(value).decode())


if __name__ == "__main__":
    main()
