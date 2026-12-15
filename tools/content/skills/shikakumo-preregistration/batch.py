"""AUT-013 local batch stages. Drive reads and final uploads use the Work connector."""
import argparse
import fcntl
import io
import ipaddress
import json
import os
import re
import subprocess
import uuid
import zipfile
from collections import Counter
from pathlib import Path
from urllib.parse import unquote_to_bytes, urlsplit

import approved_request as approved
import contract as c
import produce as p
import work_queue as w

RULE = c.RULE | {"rule_version": "AUT012-PRE-1.0", "approval_ref": "AUT010-J18"}
CHECKS = {"REQUIRED_" + code for code in (
    "ANSWER_ACCURACY", "ANSWER_UNIQUENESS", "EXPLANATION_ACCURACY", "CLARITY", "SOURCE_VALIDITY",
    "SYLLABUS_ALIGNMENT", "DUPLICATION_COPYRIGHT", "DATA_REGISTRATION")}
METHOD = "nfkc-casefold-bigram-jaccard-55-v1"
REFERENCE_FIELDS = ("code", "reference_location", "purpose")
RIGHTS_FIELDS = {"sources", "authorship_rights", "rights_checked_at"}
REVIEW_FIELDS = ("checks", "recommendations", "major_defects", "suitability_evidence")
OBSERVATION = {"generation", "file_id", "parent_id", "worker", "started_at", "downloaded_at"}
VERSIONS = ("version", "after_version")


def allowed_source_url(url):
    """Check the HTTPS and host restrictions used by QuestionMarkdown::isAllowedLink."""
    if (not isinstance(url, str) or len(url) > 2048 or not url.isascii() or not url.startswith("https://")
            or "\\" in url or re.search(rb"[\x00-\x20\x7f]", unquote_to_bytes(url))):
        return False
    try:
        parts = urlsplit(url)
        if not parts.hostname or parts.username is not None:
            return False
        _ = parts.port  # urlsplit only validates the numeric port when accessed.
        authority = re.fullmatch(r"(?:\[[0-9a-fA-F:.]+\]|[^:]+)(?::[0-9]{0,5})?", parts.netloc)
        if authority is None:
            return False
        if parts.netloc.startswith("["):
            return bool(ipaddress.IPv6Address(parts.hostname))
        hostname = parts.hostname.removesuffix(".")
        return len(hostname) <= 253 and all(re.fullmatch(
            r"[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?", label) for label in hostname.split("."))
    except ValueError:
        return False


def source_issues(question, rights, fixed_at, reviewed_at, catalog):
    """Validate without altering fixed references or the independent review response."""
    def permitted(value):
        return (isinstance(value, dict) and value.keys() == {"status", "terms", "basis"}
                and value["status"] == "PERMITTED"
                and all(c.text(value[key]) and len(value[key]) <= 12000 for key in ("terms", "basis")))

    if not isinstance(rights, dict) or rights.keys() != RIGHTS_FIELDS or not isinstance(rights["sources"], list):
        return ["source_shape"]
    expected = {tuple(row[field] for field in REFERENCE_FIELDS) for row in question["sources"]}
    sources = rights["sources"]
    issues = []
    if (not any(ref[2] in ("ANSWER", "EXPLANATION") for ref in expected)
            or len(expected) != len(question["sources"])):
        issues.append("source_fixed_references")
    if not 1 <= len(sources) <= 500 or len(sources) != len(question["sources"]):
        issues.append("source_count")
    if not permitted(rights["authorship_rights"]):
        issues.append("authorship_rights")
    if not source_time(rights["rights_checked_at"], reviewed_at, fixed_at):
        issues.append("authorship_rights_time")
    observed = set()
    for row in sources:
        if (not isinstance(row, dict) or row.keys() != set(REFERENCE_FIELDS) | {"url", "basis", "checked_at", "rights"}
                or not all(c.text(row[key]) and len(row[key]) <= limit
                           for key, limit in zip(REFERENCE_FIELDS, (64, 255, 32)))):
            issues.append("source_shape")
            continue
        ref = tuple(row[key] for key in REFERENCE_FIELDS)
        if ref in observed:
            issues.append("source_repeated")
        observed.add(ref)
        if not allowed_source_url(row["url"]):
            issues.append("source_url")
        if row["code"] not in catalog or catalog[row["code"]] != row["url"]:
            issues.append("source_catalog")
        if not source_time(row["checked_at"], reviewed_at):
            issues.append("source_time")
        if not permitted(row["rights"]) or not c.text(row["basis"]) or len(row["basis"]) > 12000:
            issues.append("source_rights")
    if observed != expected:
        issues.append("source_reference_mismatch")
    return list(dict.fromkeys(issues))


def source_time(value, latest, earliest=None):
    try:
        instant = c.instant(value)
    except ValueError:
        return False
    return (earliest is None or c.instant(earliest) <= instant) and instant <= c.instant(latest)


def support_observation(request, raw, observation):
    pinned = request["support"]
    digest = c.sha(raw)
    c.require(observation.get("worker") == request["created_by"]
              and observation.get("file_id") == pinned["drive_file_id"]
              and observation.get("parent_id") == pinned["drive_parent_id"]
              and digest == pinned["zip_sha256"] and len(raw) == pinned["zip_size"], "support observation")
    measured = {key: observation.get(key) for key in VERSIONS}
    require_support_versions(pinned["drive_version"], measured)
    return observation | measured | {"zip_size": len(raw), "zip_sha256": digest}


def require_support_versions(floor, measured):
    c.require(isinstance(floor, str) and re.fullmatch("[1-9][0-9]*", floor), "support issuance")
    # A connector may omit either reading. Never copy the issued version into a Work observation.
    for key in VERSIONS:
        value = measured[key]
        if value is not None:
            c.require(isinstance(value, str) and re.fullmatch("[1-9][0-9]*", value)
                      and (len(value), value) >= (len(floor), floor), "support version")
            floor = value


def require_empty_submissions(queue, inventory):
    request = queue["request"]
    number = queue.get("number")
    c.require(isinstance(inventory, dict) and type(number) is int and number > 0
              and type(inventory.get("queue_number")) is int and inventory["queue_number"] == number
              and inventory.get("request_sha256") == request["request_sha256"]
              and inventory.get("run_id") == request["run_id"], "submission inventory binding")
    for role in ("completion", "evidence"):
        folder = request.get(role + "_folder_id")
        listing = inventory.get(role)
        c.require(isinstance(folder, str) and w.DRIVE_ID.fullmatch(folder)
                  and isinstance(listing, dict) and listing.get("folder_id") == folder
                  and listing.get("complete") is True and isinstance(listing.get("names"), list),
                  "submission inventory incomplete")
        c.require(not listing["names"], "existing submission: leave this run for receipt")


def start(root, queue, raw, observation, commit, inventory, *, launch=None, production=None, originals=None):
    request = queue["request"]
    pinned = request["support"]
    official = queue["official_examples"]
    policy = request["evidence_policy"]
    is_approved = request.get("format") == approved.FORMAT
    c.require(queue["state"] == "READY" and w.RUN.fullmatch(request["run_id"])
              and request["skill_commit"] == commit and re.fullmatch(r"[a-f0-9]{40}", commit)
              and queue["environment"] == request["environment"] == "staging"
              and request["generation"] == queue["generation"] == observation["generation"]
              and request["requested"] == 50 and set(request["plan"]) == {f"P{i:04}" for i in range(1, 51)}
              and all(slot["choice_count"] == 4 for slot in request["plan"].values())
              and request["request_sha256"] == c.digest({k: v for k, v in request.items() if k != "request_sha256"})
              and policy["method"] == c.WORK_PROCESS and policy["rule"] == c.EVIDENCE_RULE
              and policy["official_mode"] in ("RETAINED_ORIGINAL", c.PUBLIC_REFERENCE)
              and request["official_sha256"] == c.digest(official)
              and (policy["official_mode"] != c.PUBLIC_REFERENCE or c.digest(official) == policy["official_index_sha256"]),
              "request, generation, rule, official inventory or skill mismatch")
    if is_approved:
        c.require(queue["format"] == approved.QUEUE and production is not None
                  and not {"attempt_id", "package_id"} & request.keys()
                  and OBSERVATION <= observation.keys() <= OBSERVATION | set(VERSIONS), "approved input format")
        approved.verify_request(request, launch)
        snapshot = approved.verify_original(request, production, CHECKS)
        derived = approved.official_population(request, snapshot["official_index"], originals)
        c.require(official == derived, "official comparison differs from fixed index")
        c.require(pinned["mime_type"] == "application/zip"
                  and all(w.DRIVE_ID.fullmatch(pinned[key]) for key in ("drive_file_id", "drive_parent_id")),
                  "support issuance")
    else:
        c.require(queue["format"] == "aut-drive-queue-2" and request["format"] == "aut-production-request-2"
                  and c.fields(request, RULE) == RULE and launch is None and production is None and originals is None,
                  "legacy input format or scope")
    require_empty_submissions(queue, inventory)
    manifest, authoring, coverage, projection = c.read_support(raw, "staging", batch=True)
    verified = c.now()
    observation = support_observation(request, raw, observation)
    c.require(pinned["manifest"] == manifest
              and c.instant(manifest["generated_at"]) <= c.instant(request["prepared_at"])
              <= c.instant(observation["started_at"]) <= c.instant(observation["downloaded_at"]) <= c.instant(verified),
              "support observation")
    support = support_identity(manifest) | {"verified_at": verified, "use_started_at": c.now()}
    c.require(c.freshness(*[support[k] for k in ("acquired_at", "generated_at", "verified_at", "use_started_at")]),
              "support stale")
    p.validate_plan(request, authoring, coverage)
    if is_approved:
        approved.verify_plan(request, snapshot, authoring, coverage)
    request = request | {"attempt_id": str(uuid.uuid4()), "package_id": str(uuid.uuid4())}
    (root / "objects").mkdir(mode=0o700)
    (root / "questions").mkdir(mode=0o700)
    p.atomic(root / "support.zip", raw)
    run = {"request": request, "support": support, "observation": observation, "official": official}
    if is_approved:
        run["launch"] = launch
    p.save(root / "run.json", run)
    return {"prefix": request["run_id"] + "-" + request["attempt_id"],
            "incomplete": projection.get("incomplete", []), "groups": [
        {key: request["plan"][key] for key in sorted(request["plan"])[i:i+10]} for i in range(0, 50, 10)]}


def support_identity(manifest):
    return c.fields(manifest, ("format", "snapshot_id", "comparison_digest", "acquired_at", "generated_at")) | {
        "projection_sha256": manifest["files"]["comparison-content.json"]["sha256"]}


def load_run(root):
    run = p.load(root / "run.json")
    request = run["request"]
    if request.get("format") == approved.FORMAT or "launch" in run:
        approved.verify_request(request, run.get("launch"))
        c.require(request["official_sha256"] == c.digest(run["official"]), "fixed official comparison changed")
        support, observation = run["support"], run["observation"]
        pinned = request["support"]
        expected = support_identity(pinned["manifest"])
        c.require(c.fields(support, expected) == expected
                  and c.freshness(*[support[k] for k in ("acquired_at", "generated_at", "verified_at", "use_started_at")])
                  and observation["generation"] == request["generation"]
                  and observation["worker"] == request["created_by"]
                  and observation["file_id"] == pinned["drive_file_id"]
                  and observation["parent_id"] == pinned["drive_parent_id"]
                  and c.fields(observation, ("zip_sha256", "zip_size")) == c.fields(pinned, ("zip_sha256", "zip_size"))
                  and c.instant(support["generated_at"]) <= c.instant(request["prepared_at"])
                  <= c.instant(observation["started_at"]) <= c.instant(observation["downloaded_at"])
                  <= c.instant(support["verified_at"]), "fixed support observation changed")
        require_support_versions(pinned["drive_version"], observation)
    return run


def submission_identity(request):
    keys = c.APPROVED_IDENTITY if request.get("format") == approved.FORMAT else c.BATCH_IDENTITY
    return c.fields(request, keys)


def catalogs(root, request):
    raw = w.read_file(root / "support.zip")
    c.require(c.sha(raw) == request["support"]["zip_sha256"], "local support changed")
    return c.read_support(raw, "staging", batch=True)[1:]


def freeze(root, revision, drafts):
    request = load_run(root)["request"]
    c.require(revision in (1, 2) and drafts and drafts.keys() <= request["plan"].keys(), "revision or slots")
    support = catalogs(root, request)[:2]
    for ident, data in drafts.items():
        if revision == 2:
            previous = p.load(p.revision_path(root, ident, 1) / "review.json")
            c.require(previous["review"]["decision"] in ("FAIL", "HELD"), "cannot revise a pass")
        p.project(request, ident, data["question"], *support)
    groups = {}
    for ident, data in sorted(drafts.items()):
        group = (int(ident[1:]) - 1) // 10
        groups.setdefault(group, []).append(p.freeze(root, ident, revision, data, catalogs=support))
    for group, blind in groups.items():
        p.save(root / f"blind-{revision}-{group}.json", blind)
    return groups


def seal(root, revision, group, event):
    """Only return the release after every received answer in the bundle is durable."""
    c.require(revision in (1, 2) and group in range(5), "group")
    load_run(root)
    bundle = p.load(root / f"blind-{revision}-{group}.json")
    answers = {v["question_id"]: v for v in event["responses"]}
    c.require(len(answers) == len(event["responses"]) and answers.keys() <= {v["question_id"] for v in bundle}
              and event["distribution"] == bundle, "unexpected answer or delivery")
    entries = {}
    for i in range(1 + group * 10, 11 + group * 10):
        ident = f"P{i:04}"
        if (p.revision_path(root, ident, revision) / "fixed.json").exists():
            entries[ident] = p.fixed_target(root, ident, revision)["blind"]
    c.require(list(entries.values()) == bundle, "bundle changed")
    delivery = root / f"delivery-{revision}-{group}.json"
    for earlier in root.glob("delivery-*.json"):
        if earlier != delivery:
            c.require(p.load(earlier)["reviewer"]["context_id"].casefold() != event["reviewer"]["context_id"].casefold(),
                      "reviewer conversation cannot be reused")
    p.save(delivery, event)
    selected = []
    for ident, blind in entries.items():
        response = answers.get(blind["question_id"])
        if response is None:
            continue
        data = c.fields(event, ("reviewer", "work_launch", "distributed_at", "received_at")) | {
            "question_id": blind["question_id"], "ids": response["ids"], "distributed_sha256": c.digest(blind),
            "distribution": p.preserve(root, c.json_bytes(blind), "work"),
            "response": p.preserve(root, c.json_bytes(response), "work")}
        p.seal(root, ident, revision, data)
        selected.append(ident)
    return {ident: {"release": p.disclose(root, ident, revision),
                    "sources": p.fixed_target(root, ident, revision)["question"]["sources"]} for ident in selected}


def review(root, revision, reports):
    c.require(revision in (1, 2), "revision limit")
    request = load_run(root)["request"]
    authoring, _, _ = catalogs(root, request)
    catalog = {row["code"]: row["url"] for row in authoring["sources"]}
    c.require(reports.keys() <= request["plan"].keys(), "review target outside issued plan")
    decisions, records, deliveries = {}, {}, {}
    for ident, event in reports.items():
        home = p.revision_path(root, ident, revision)
        fixed, answer, release = [p.load(home / name) for name in ("fixed.json", "answer.json", "disclosure.json")]
        output = event["output"]
        c.require(output.keys() == set(REVIEW_FIELDS) | {"rights"} and len(output["checks"]) == 8
                  and {row["check_code"] for row in output["checks"]} == CHECKS
                  and all(row["result"] in ("PASS", "FAIL", "NOT_CHECKED") and c.text(row["findings"])
                          and row["evidence"] for row in output["checks"]), "eight mandatory checks")
        c.require(event["reviewer_context_id"] == answer["review"]["reviewer"]["context_id"]
                  and event["sent"] == release and c.instant(release["disclosed_at"]) <= c.instant(event["sent_at"])
                  <= c.instant(event["received_at"]) <= c.instant(c.now()), "review context or release")
        results = {row["result"] for row in output["checks"]}
        correct = [choice["id"] for choice in release["choices"] if choice["is_correct"]]
        failed = "FAIL" in results or correct != answer["fixed_answer"]["ids"] or output["major_defects"]
        rights = output["rights"]
        concerns = c.parse(p.preserved(root, answer["originals"]["response"])).get("concerns")
        held = ("NOT_CHECKED" in results or c.text(concerns) or not review_text_valid(output)
                or source_issues(fixed["question"], rights, fixed["history"]["fixed_at"], event["received_at"], catalog))
        decision = "FAIL" if failed else "HELD" if held else "PASS"
        record = answer["review"] | c.fields(output, REVIEW_FIELDS) | {
            "disclosed_at": release["disclosed_at"], "reviewed_at": event["received_at"], "decision": decision}
        history = answer["history"] | c.fields(record, ("disclosed_at", "reviewed_at", "decision")) | {
            "disclosure_sha256": c.digest(release), "review_sha256": c.digest(record)}
        group = (int(ident[1:]) - 1) // 10
        if group not in deliveries:
            deliveries[group] = p.load(root / f"delivery-{revision}-{group}.json")
        entry = {"target": fixed["target"], "review": record, "history": history, "b": event}
        verify_review_original(root, fixed, answer, release, entry, deliveries[group])
        path = home / "review.json"
        if path.exists():
            c.require(c.digest(p.load(path)) == c.digest(entry), "immutable review differs")
        else:
            records[path] = entry
        decisions[ident] = decision
    for path, entry in records.items():
        p.save(path, entry)
    return decisions


def review_text_valid(output):
    def text(value):
        return c.text(value) and len(value) <= 12000

    recommendations = output["recommendations"]
    return (text(output["suitability_evidence"]) and isinstance(recommendations, list)
            and len(recommendations) <= 100 and all(map(text, recommendations))
            and all(text(row["findings"]) and isinstance(row["evidence"], list)
                    and 1 <= len(row["evidence"]) <= 100 and all(map(text, row["evidence"]))
                    for row in output["checks"]))


def grams(value):
    return {value[i:i+2] for i in range(max(1, len(value)-1))}


def similar(left, right):
    return len(left & right) * 100 >= len(left | right) * 55


def candidates(root, *, run=None, support=None):
    run = run or load_run(root)
    request = run["request"]
    authoring, _, projection = support if support is not None else catalogs(root, request)
    targets = p.batch_targets(root, request)
    rows = {f"{name}/{i}": row for name, values in (
        ("registered", authoring["questions"]), ("prior", projection["rows"]),
        ("official", run["official"].get("rows", []))) for i, row in enumerate(values)}
    for ident, entry in targets.items():
        rows[ident] = entry["question"] | {"learning_goal": request["plan"][ident]["learning_goal"]}
    return compare_rows(rows, targets), rows


def compare_rows(rows, targets):
    keys = {key: c.normalized(row["body"], row["choices"]) for key, row in rows.items()}
    features = {key: (grams(body), grams(" ".join(choices))) for key, (body, choices) in keys.items()}
    pairs = {}
    for ident in targets:
        body, choices = features[ident]
        for key, row in rows.items():
            if key == ident:
                continue
            exact = keys[key] == keys[ident]
            if (exact or similar(body, features[key][0]) or similar(choices, features[key][1])
                    or any(rows[ident][k] == row.get(k) for k in ("knowledge", "learning_goal"))):
                pairs.setdefault(ident, {})[key] = "EXACT" if exact else "SIMILAR"
    return {"method": METHOD, "count": len(rows), "population_sha256": c.digest(rows),
            "targets": {k: v["target"] for k, v in targets.items()}, "pairs": pairs}


def public_checked(official, records):
    if official["format"] != "aut-official-public-reference-1":
        return True

    def clear(record, source, size):
        return (isinstance(record, dict) and len(record) == size and record.get("id") == source["id"]
                and record.get("result") == "CLEAR" and c.text(record.get("basis")))

    return (isinstance(records, list) and len(records) == len(official["sources"])
            and all(clear(row, source, 4) and isinstance(row.get("examples"), list)
                    and len(row["examples"]) == len(source["examples"])
                    and all(clear(a, b, 3) for a, b in zip(row["examples"], source["examples"]))
                    for row, source in zip(records, official["sources"])))


def verify_review_original(root, fixed, answer, release, entry, delivery):
    """Structural and independence failures make a submission unsafe across the batch."""
    question, blind, target = fixed["question"], fixed["blind"], fixed["target"]
    history = answer["history"]
    response = c.parse(p.preserved(root, answer["originals"]["response"]))
    received = {row["question_id"]: row for row in delivery["responses"]}
    context = delivery["reviewer"]["context_id"]
    c.require(delivery["work_launch"]["inherited_context"] == "NONE"
              and delivery["work_launch"]["reviewer_context_id"] == context == history["reviewer_context_id"]
              and history["reviewer_id"].lower() != history["author_id"].lower()
              and context.lower() != history["author_context_id"].lower()
              and c.instant(delivery["work_launch"]["launched_at"]) <= c.instant(history["distributed_at"])
              and c.instant(history["fixed_at"]) <= c.instant(history["distributed_at"])
              <= c.instant(history["received_at"]) <= c.instant(history["answered_at"])
              < c.instant(release["disclosed_at"]), "independent delivery timeline")
    c.require(blind in delivery["distribution"] and response == received.get(blind["question_id"])
              and history["blind_sha256"] == c.digest(blind)
              and blind == c.parse(p.preserved(root, answer["originals"]["distribution"]))
              and response["ids"] == answer["fixed_answer"]["ids"] == answer["review"]["independent_answer_ids"]
              and answer["fixed_answer"]["reviewer_id"] == history["reviewer_id"]
              and answer["fixed_answer"]["reviewer_context_id"] == context
              and answer["observation"] == c.fields(delivery, ("reviewer", "work_launch", "distributed_at", "received_at")) | {
                  "question_id": blind["question_id"], "ids": response["ids"], "distributed_sha256": c.digest(blind),
              } | answer["originals"]
              and c.fields(history, ("distributed_at", "received_at")) == c.fields(delivery, ("distributed_at", "received_at"))
              and c.fields(history, fixed["history"]) == fixed["history"]
              and answer["review"]["target"] == target and answer["review"]["reviewer"] == delivery["reviewer"]
              and answer["review"]["author"] == fixed["input"]["author"]
              and answer["neutral_mapping"] == fixed["neutral_mapping"]
              and history["answer_sha256"] == answer["review"]["answer_sha256"] == c.answer_digest(answer["review"], answer, history)
              and release == c.disclosure(answer["review"] | {"disclosed_at": release["disclosed_at"]},
                                          answer | {"blind": blind}, question), "fixed answer or disclosure binding")
    if entry is not None:
        event = entry["b"]
        record = answer["review"] | c.fields(event["output"], REVIEW_FIELDS) | {
            "disclosed_at": release["disclosed_at"], "reviewed_at": event["received_at"],
            "decision": entry["review"]["decision"],
        }
        c.require(event["output"].keys() == set(REVIEW_FIELDS) | {"rights"}
                  and entry["target"] == target and entry["review"] == record
                  and record["decision"] in ("PASS", "HELD", "FAIL")
                  and event["reviewer_context_id"] == context and event["sent"] == release
                  and c.instant(release["disclosed_at"]) <= c.instant(event["sent_at"])
                  <= c.instant(event["received_at"]) <= c.instant(c.now())
                  and entry["history"] == history | c.fields(record, ("disclosed_at", "reviewed_at", "decision")) | {
                      "disclosure_sha256": c.digest(release), "review_sha256": c.digest(record),
                  }, "independent review binding")
        if record["decision"] == "PASS":
            correct = [choice["id"] for choice in release["choices"] if choice["is_correct"]]
            checks = {row["check_code"] for row in record["checks"] if row["result"] == "PASS"}
            c.require(response["ids"] == correct and not c.text(response.get("concerns"))
                      and len(record["checks"]) == 8 and checks == CHECKS and not record["major_defects"],
                      "PASS contradicts independent evidence")


def verify_blind(fixed):
    """Tie each neutral choice to the actual question, including on non-PASS slots."""
    question, blind, mapping = fixed["question"], fixed["blind"], fixed["neutral_mapping"]
    original = {row["code"]: row["body"] for row in question["choices"]}
    mapping_ids = {row["id"]: row["code"] for row in mapping["choices"]}
    private_ids = set(original) | {fixed["target"]["import_id"], fixed["target"]["production_id"]}
    c.require(blind.keys() == {"question_id", "question_type", "required_selection_count", "body", "choices"}
              and len(blind["choices"]) == len(mapping_ids) == len(mapping["choices"]) == len(original) == 4
              and mapping["production_id"] == fixed["target"]["production_id"]
              and mapping["question_id"] == blind["question_id"] and blind["question_id"] not in private_ids
              and blind["question_id"] not in mapping_ids and not (mapping_ids.keys() & private_ids)
              and c.fields(blind, ("question_type", "required_selection_count", "body"))
                  == c.fields(question, ("question_type", "required_selection_count", "body"))
              and list(mapping_ids.values()) == list(original)
              and blind["choices"] == [{"id": ident, "body": original[code]} for ident, code in mapping_ids.items()],
              "blind content or choice mapping differs from fixed question")


def finish(root, comparison):
    run = load_run(root)
    req, support = run["request"], run["support"]
    manifest = req["support"]["manifest"]
    authoring, coverage, projection = catalogs(root, req)
    catalog = {row["code"]: row["url"] for row in authoring["sources"]}
    c.require(req["request_sha256"] == c.digest({k: v for k, v in req.items()
                                                if k not in {"request_sha256", "package_id", "attempt_id"}})
              and req["official_sha256"] == c.digest(run["official"]), "request or official comparison binding")
    machine, _ = candidates(root, run=run, support=(authoring, coverage, projection))
    c.require(comparison["machine"] == machine
              and c.instant(comparison["checked_at"]) <= c.instant(c.now()), "stale comparison")
    log = p.preserve(root, c.json_bytes(comparison), "work")
    identity = submission_identity(req)
    is_approved = req["format"] == approved.FORMAT
    version = 3 if is_approved else 2
    reasons = dict(comparison.get("reasons", {}))
    items, reviews, questions, inclusions, slots, finals, records, defects = [], [], [], [], {}, {}, {}, {}
    delivery_files = {path.stem: path for path in root.glob("delivery-*.json")}
    delivered = {key: p.load(path) for key, path in delivery_files.items()}
    contexts = {value["reviewer"]["context_id"].lower() for value in delivered.values()}
    c.require(len(contexts) == len(delivered), "reviewer conversation cannot be reused")
    deliveries = {key: p.preserve(root, path.read_bytes(), "work") for key, path in delivery_files.items()}
    bundles, timeline = {}, {}
    bodies = set()
    for ident in sorted(req["plan"]):
        target = machine["targets"].get(ident)
        if not target:
            slots[ident] = "UNPRODUCED"
            continue
        records[ident] = []
        history = []
        for revision in range(1, target["production_revision"]+1):
            home = p.revision_path(root, ident, revision)
            refs = {name: p.preserve(root, (home / f"{name}.json").read_bytes(), "work")
                    for name in ("fixed", "answer", "disclosure", "review") if (home / f"{name}.json").exists()}
            records[ident].append(refs)
            fixed = p.load(home / "fixed.json")
            question, inclusion = p.project(req, ident, fixed["input"]["question"], authoring, coverage)
            frozen = fixed["target"]
            c.require(question == fixed["question"] and inclusion == fixed["inclusion"]
                      and frozen["production_id"] == ident and frozen["production_revision"] == revision
                      and frozen["content_hash"] == c.content_digest(question)
                      and frozen["scope_hash"] == c.scope_digest(question, inclusion, req | {"support": support})
                      and fixed["history"]["support_sha256"] == c.digest(support)
                      and fixed["history"]["author_context_id"].lower() not in contexts,
                      "frozen content, plan or author context changed")
            if is_approved:
                expected_target = c.fields(req, ("environment", "certification", "exam")) | {
                    "import_id": inclusion["question"], "import_version_no": inclusion["version_no"],
                    "knowledge": question["knowledge"], "domains": sorted(inclusion["domains"])}
                c.require(c.fields(frozen, expected_target) == expected_target, "review target outside issued scope")
            verify_blind(fixed)
            group = f"delivery-{revision}-{(int(ident[1:]) - 1) // 10}"
            bundles.setdefault(group, []).append(fixed["blind"])
            latest = p.load(home / "review.json") if "review" in refs else None
            if "answer" in refs or "disclosure" in refs or latest is not None:
                c.require("answer" in refs and "disclosure" in refs and group in delivered, "incomplete independent originals")
                answer = p.load(home / "answer.json")
                release = p.load(home / "disclosure.json")
                verify_review_original(root, fixed, answer, release, latest, delivered[group])
                timeline.setdefault(group, []).append((c.instant(answer["history"]["answered_at"]),
                                                       c.instant(release["disclosed_at"])))
            c.require(revision == 1 or (history and history[-1]["decision"] != "PASS"
                      and c.instant(history[-1]["reviewed_at"]) < c.instant(fixed["history"]["fixed_at"])
                      and history[-1]["content_hash"] != frozen["content_hash"]), "invalid revision chain")
            if latest:
                for issue in latest["review"]["major_defects"]:
                    c.require(issue.keys() == {"scope", "id", "reason", "stage", "at"}
                              and issue["scope"] in ("ITEM", "BATCH") and c.text(issue["reason"])
                              and issue["stage"] in ("AUTHOR", "A", "B") and issue["id"][0].isalpha()
                              and c.instant(issue["at"]) <= c.instant(latest["review"]["reviewed_at"])
                              and (issue["id"] not in defects or (defects[issue["id"]]["scope"] == issue["scope"]
                                   and defects[issue["id"]]["production_id"] == ident)), "issue scope")
                    defects.setdefault(c.code(issue["id"]), issue | {"production_id": ident, "revision": revision})
                history.append(latest["history"] | ({"archive": p.reference(refs["review"])}
                               if revision < target["production_revision"] else {}))
        finals[ident] = refs["fixed"]
        slots[ident] = latest["review"]["decision"] if latest else "HELD"
        if latest:
            issues = source_issues(fixed["question"], latest["b"]["output"]["rights"], fixed["history"]["fixed_at"],
                                   latest["review"]["reviewed_at"], catalog)
            if not review_text_valid(latest["b"]["output"]):
                issues.append("review_text")
            if issues and slots[ident] != "FAIL":
                slots[ident] = "HELD"
                reasons[ident] = "mechanical_review " + " ".join(issues)
        if slots[ident] != "PASS":
            continue
        verdicts = comparison["semantic"].get(ident, {})
        expected = machine["pairs"].get(ident, {})
        if "EXACT" in expected.values() or any(v["result"] == "FOUND" for v in verdicts.values()):
            slots[ident] = "FAIL"
            continue
        if verdicts.keys() != expected.keys() or any(v["result"] != "CLEAR" for v in verdicts.values()):
            slots[ident] = "HELD"
            continue
        context = latest["review"]["reviewer"]["context_id"]
        if (any(v.get("context_id") != context or not all(c.text(v.get(k)) for k in
                ("goal", "conditions", "basis", "distractors")) for v in verdicts.values())
                or c.instant(latest["review"]["reviewed_at"]) > c.instant(comparison["checked_at"])
                or not public_checked(run["official"], comparison.get("public", {}).get(ident))):
            slots[ident] = "HELD"
            continue
        if fixed["question"]["body"] in bodies:
            slots[ident] = "FAIL"
            reasons[ident] = "duplicate_question_body"
            continue
        bodies.add(fixed["question"]["body"])
        answer = p.load(home / "answer.json")
        items.append(c.fields(fixed, ("target", "blind", "neutral_mapping")) | latest["b"]["output"]["rights"] | {
            "history": history, "comparison_sha256": log["sha256"], "fixed_answer": answer["fixed_answer"],
            "attestation": {"reporter_id": req["created_by"], "separate_conversations": True,
                            "answer_hidden_until_fixed": True, "statement": "WORK_PROCESS"}})
        reviews.append(latest["review"])
        questions.append(fixed["question"])
        inclusions.append(fixed["inclusion"])
    for group, delivery in delivered.items():
        bundle = bundles.get(group, [])
        keys = {row["question_id"] for row in bundle}
        response_ids = [row["question_id"] for row in delivery["responses"]]
        c.require(bundle and bundle == delivery["distribution"] and len(keys) == len(bundle)
                  and len(set(response_ids)) == len(response_ids) and set(response_ids) <= keys, "delivery scope")
    for times in timeline.values():
        c.require(max(answer for answer, _ in times) < min(release for _, release in times),
                  "answers were not all fixed before group disclosure")
    c.require(reasons.keys() <= slots.keys() and all(c.text(reasons.get(key)) for key, value in slots.items()
              if value != "PASS"), "state a reason for every excluded or unproduced slot")
    common = [v for v in defects.values() if v["scope"] == "BATCH"]
    if common:
        for ident, decision in slots.items():
            if decision == "PASS":
                slots[ident] = "HELD"
                reasons[ident] = common[0]["reason"]
        items, questions, inclusions = [], [], []
    for issue in defects.values():
        issue["disposition"] = slots[issue["production_id"]]
        if issue["scope"] == "BATCH":
            issue["affected"] = sorted(finals)
    counts = Counter(slots.values())
    totals = {"requested": 50, "produced": 50-counts["UNPRODUCED"], "passed": len(items),
              "held": counts["HELD"], "failed": counts["FAIL"]}
    created = c.now()
    result = {"counts": totals, "zip_sha256": None, "quality_summary": {"detected_major_defects": len(defects),
              "residual_major_defects": {"passed": None if not items else 0, "registration": None, "publication": None}}}
    if items:
        c.require(len(questions) == len({r.get("local_id", r.get("code")) for r in questions})
                  and 2 * len(questions) <= 1000, "S050 registration identity or count")
        proof = {"identity": support, "environment": req["environment"], "registered_versions": manifest["counts"]["questions"],
                 "authoring_sha256": manifest["files"][c.AUTHORING]["sha256"],
                 "coverage_sha256": manifest["files"][c.COVERAGE]["sha256"]}
        payloads = {"content.json": {"manifest": {"package_id": req["package_id"], "schema_version": "1.0",
                    "created_by": req["created_by"], "created_at": created, "files": ["content.json"],
                    "expected_counts": {"questions": len(items), "exam_questions": len(items)}},
                    "questions": questions, "exam_questions": inclusions},
                    "reviews.json": identity | {"format": f"aut-reviews-{version}", "reviews": reviews, "created_at": created},
                    "evidence.json": identity | {"format": f"aut-evidence-{version}", "items": items, "created_at": created, "support": proof,
                                      "quality_summary": result["quality_summary"]}}
        header = identity | {"format": f"aut-content-{version}", "created_at": created, "support": support, "counts": totals,
                             "files": {k: c.file_record(c.json_bytes(v)) for k, v in payloads.items()}}
        raw = p.completion_zip({"manifest.json": header} | payloads)
        p.atomic(root / "completion.zip", raw)
        result["zip_sha256"] = c.sha(raw)
    result["batch_hold"] = bool(common)
    result["unproduced"] = counts["UNPRODUCED"]
    p.save(root / "result.json", result)
    p.save(root / "dispositions.json", {"format": f"aut-dispositions-{version}",
           "slots": slots, "defects": defects, "reasons": reasons})
    external = {"format": f"aut-external-evidence-{version}", "binding": identity,
                "method": c.WORK_PROCESS, "comparison": log, "items": records, "final_records": finals,
                "support": support, "observation": run["observation"], "deliveries": deliveries}
    if is_approved:
        external["production_ref"] = req["production_ref"]
    p.save(root / "external-evidence.json", external)
    return result


def evidence(root, completion_id=None, readback=None):
    request = load_run(root)["request"]
    result = p.load(root / "result.json")
    completion = None
    if result["counts"]["passed"]:
        c.require(w.DRIVE_ID.fullmatch(completion_id or "") and readback == (root / "completion.zip").read_bytes()
                  and c.sha(readback) == result["zip_sha256"], "completion read-back")
        completion = {"id": completion_id, **c.file_record(readback)}
    else:
        c.require(completion_id is None and readback is None, "zero passes")
    is_approved = request.get("format") == approved.FORMAT
    version = 3 if is_approved else 2
    binding = submission_identity(request)
    submission = binding | {"format": f"aut-drive-submission-{version}", "completion": completion,
                  "slots": p.load(root / "dispositions.json")["slots"], "fixed_at": c.now()}
    files = {name: w.read_file(root / name, limit) for name, limit in (
        ("result.json", 262144), ("dispositions.json", 4*c.MIB), ("external-evidence.json", 4*c.MIB))}
    if is_approved:
        if completion:
            with zipfile.ZipFile(io.BytesIO(readback)) as archive:
                header = c.parse(archive.read("manifest.json"))
            c.require(header["format"] == "aut-content-3" and c.fields(header, binding) == binding
                      and header["counts"] == result["counts"], "completion binding")
        external = c.parse(files["external-evidence.json"])
        c.require(external["format"] == "aut-external-evidence-3"
                  and external["binding"] == binding
                  and external["production_ref"] == request["production_ref"], "evidence binding")
        submission["files"] = {name: c.file_record(raw) for name, raw in files.items()}
    files["submission.json"] = c.json_bytes(submission)
    c.require(len(files["submission.json"]) <= 16384, "submission size")
    for path in (root / "objects").iterdir():
        raw = w.read_file(path)
        c.require(path.name == "sha-" + c.sha(raw), "original changed")
        c.parse(raw)
        files["objects/" + path.name] = raw
    raw = w.archive_bytes(files)
    c.require(len(raw) <= w.LIMIT, "compressed evidence bound")
    p.atomic(root / "evidence.zip", raw)
    return c.file_record(raw)


def checked_commit(*, require_clean):
    directory = Path(__file__).parent
    if require_clean:
        status = subprocess.check_output(["git", "status", "--porcelain", "--untracked-files=all", "--", "."],
                                         cwd=directory)
        c.require(not status, "fixed skill checkout changed")
    return subprocess.check_output(["git", "rev-parse", "HEAD"], cwd=directory, text=True).strip()


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("root", type=Path)
    parser.add_argument("step", choices=["start", "freeze", "seal", "review", "compare", "finish", "evidence", "confirm"])
    parser.add_argument("input", type=Path, nargs="?")
    parser.add_argument("--revision", type=int, default=1)
    parser.add_argument("--group", type=int)
    parser.add_argument("--completion-id")
    parser.add_argument("--launch", type=Path)
    parser.add_argument("--production-original", type=Path)
    parser.add_argument("--official-originals", type=Path)
    args = parser.parse_args()
    os.umask(0o077)
    root = args.root
    root.mkdir(parents=True, exist_ok=True)
    with (root / "lock").open("a") as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        if args.step != "start":
            request = load_run(root)["request"]
            if request.get("format") == approved.FORMAT:
                c.require(checked_commit(require_clean=True) == request["skill_commit"], "fixed skill mismatch")
        if args.step == "start":
            data = p.load(args.input)
            commit = checked_commit(require_clean=data["queue"]["request"].get("format") == approved.FORMAT)
            return start(root, data["queue"], w.read_file(Path(data["support_path"])), data["observation"],
                         commit, data.get("submission_inventory"),
                         launch=p.load(args.launch) if args.launch else None,
                         production=w.read_file(args.production_original, 8*c.MIB) if args.production_original else None,
                         originals=args.official_originals)
        if args.step == "freeze":
            return freeze(root, args.revision, p.load(args.input))
        if args.step == "seal":
            return seal(root, args.revision, args.group, p.load(args.input))
        if args.step == "review":
            return review(root, args.revision, p.load(args.input))
        if args.step == "compare":
            machine, rows = candidates(root)
            return {"machine": machine, "rows": rows}
        if args.step == "finish":
            return finish(root, p.load(args.input))
        if args.step == "confirm":
            raw = w.read_file(args.input)
            c.require(raw == (root / "evidence.zip").read_bytes(), "unconfirmed submission")
            return c.file_record(raw) | {"confirmed_at": c.now()}
        return evidence(root, args.completion_id, w.read_file(args.input) if args.input else None)


if __name__ == "__main__":
    print(json.dumps(main(), ensure_ascii=False))
