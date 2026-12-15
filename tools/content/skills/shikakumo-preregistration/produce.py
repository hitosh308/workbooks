#!/usr/bin/env python3
"""Local production stages. The caller supplies actual Work/Drive observations."""

import argparse
import fcntl
import io
import os
import re
import shutil
import sys
import tempfile
import uuid
import zipfile
from collections import Counter
from pathlib import Path

import contract as c


def load(path, limit=16 * c.MIB):
    with Path(path).open("rb") as stream:
        raw = stream.read(limit + 1)
    c.require(0 < len(raw) <= limit, "document size")
    return c.parse(raw)


def atomic(path, raw):
    """Publish once. Preserve the first bytes on identical retries and refuse replacement."""
    with tempfile.NamedTemporaryFile(dir=path.parent) as tmp:
        tmp.write(raw)
        tmp.flush()
        os.fsync(tmp.fileno())
        try:
            os.link(tmp.name, path)
        except FileExistsError:
            c.require(path.read_bytes() == raw, "immutable record differs")
        sync(path.parent)


def sync(directory):
    descriptor = os.open(directory, os.O_RDONLY)
    try:
        os.fsync(descriptor)
    finally:
        os.close(descriptor)


def save(path, value):
    atomic(path, c.json_bytes(value))


def reference(record):
    return c.fields(record, ("reference", "sha256"))


def preserve(root, raw, origin):
    checksum = c.sha(raw)
    ref = "sha-" + checksum
    atomic(root / "objects" / ref, raw)
    return {"reference": ref, "version": "1", "origin": c.code(origin)} | c.file_record(raw)



def preserved(root, record):
    ref = record["reference"]
    c.require(re.fullmatch(r"sha-[a-f0-9]{64}", ref) and ref == "sha-" + record["sha256"], "opaque artifact reference")
    path = root / "objects" / ref
    c.require(path.stat().st_size == record["size"] and 0 < record["size"] <= 100 * c.MIB, "artifact size")
    raw = path.read_bytes()
    c.require(c.file_record(raw) == c.fields(record, ("size", "sha256")), "artifact digest")
    return raw

def begin(root, request, path):
    c.require(all(request.get(k) == v for k, v in c.RULE.items()), "formal scope")
    c.require(str(uuid.UUID(request["package_id"])) == request["package_id"]
              and re.fullmatch(r"[0-9a-f]{40}", request["skill_commit"]), "fixed package and commit required")
    if "evidence_policy" in request:
        policy = request["evidence_policy"]
        c.require(policy.keys() == {"rule", "method", "official_mode", "official_index_sha256"}
                  and policy["rule"] == c.EVIDENCE_RULE
                  and policy["method"] in (c.WORK_PROCESS, "PLATFORM", "INDEPENDENT_WITNESS")
                  and policy["official_mode"] in (c.PUBLIC_REFERENCE, "RETAINED_ORIGINAL")
                  and re.fullmatch(r"[a-f0-9]{64}", policy["official_index_sha256"]), "unknown evidence policy")
    for key in ("request_id", "run_id", "created_by"):
        c.code(request[key])
    c.require(type(request["requested"]) is int and 1 <= request["requested"] <= 500, "request quantity")
    if (root / "run.json").exists():
        run = load(root / "run.json")
        c.require(run["request"] == request, "different request")
        return run["support"]
    with Path(path).open("rb") as stream:
        limit = request.get("support_limit", 32 * c.MIB)
        c.require(type(limit) is int and 0 < limit <= 100 * c.MIB, "support limit")
        raw = stream.read(limit + 1)
    manifest, authoring, coverage = c.read_support(raw, request["environment"], limit)
    reference_info = request["support"]
    c.require(c.fields(manifest, ("snapshot_id", "comparison_digest")) == c.fields(
        reference_info, ("snapshot_id", "comparison_digest")) and reference_info["sha256"] == c.sha(raw)
        and reference_info["size"] == len(raw) and reference_info["mime_type"] == "application/zip",
        "pinned support archive mismatch")
    for key in ("file_id", "parent_id", "version"):
        c.require(isinstance(reference_info[key], str) and re.fullmatch(r"[A-Za-z0-9_-]{1,128}", reference_info[key]),
                  "invalid Drive support metadata")
    c.require(reference_info["version"] == reference_info["before_version"] == reference_info["after_version"],
              "support version changed")
    verified = c.now()
    c.require(c.instant(manifest["generated_at"]) <= c.instant(reference_info["downloaded_at"]) <= c.instant(verified),
              "support download order")
    original = preserve(root, raw, "support")
    started = c.now()
    c.require(c.freshness(manifest["acquired_at"], manifest["generated_at"], verified, started), "support freshness")
    # The first use is this validation of the production plan against the verified support.
    validate_plan(request, authoring, coverage)
    support = c.fields(manifest, ("snapshot_id", "comparison_digest", "acquired_at", "generated_at")) | {
        "verified_at": verified, "use_started_at": started}
    save(root / "run.json", {"request": request, "support": support, "original": original,
                             "support_manifest": manifest, "downloaded_at": reference_info["downloaded_at"]})
    return support


def support_data(root, run):
    raw = preserved(root, run["original"])
    return c.read_support(raw, run["request"]["environment"], run["request"].get("support_limit", 32 * c.MIB))


def validate_plan(request, authoring, coverage):
    cert, exam = request["certification"], request["exam"]
    active = {"DRAFT", "PUBLISHED"}
    c.require(any(row["certification"] == cert and row["status"] in active for row in coverage["certifications"])
              and any((row["certification"], row["exam"]) == (cert, exam) and row["status"] in active
                      for row in coverage["exam_versions"]), "unknown/inactive certification or exam")
    relations = {(row["domain"], row["knowledge"]) for row in authoring["domain_knowledge"]
                 if (row["certification"], row["exam"]) == (cert, exam)}
    domains = {row["domain"] for row in coverage["exam_domains"]
               if (row["certification"], row["exam"]) == (cert, exam) and row["status"] in active}
    knowledge = {row["knowledge"] for row in coverage["knowledge_items"] if row["status"] in active}
    plan = request["plan"]
    c.require(isinstance(plan, dict) and len(plan) == request["requested"], "plan quantity")
    for ident, slot in plan.items():
        c.code(ident)
        row = slot["domains"]
        c.require(slot.get("practice_only") is False and row and len(row) == len(set(row))
                  and set(row) <= domains and slot["knowledge"] in knowledge
                  and all((domain, slot["knowledge"]) in relations for domain in row)
                  and slot.get("difficulty") in {"BASIC", "STANDARD", "ADVANCED"}
                  and type(slot.get("choice_count")) is int and 2 <= slot["choice_count"] <= 20
                  and c.text(slot.get("learning_goal")) and bool(slot.get("syllabus_ids"))
                  and all(c.text(item) for item in slot["syllabus_ids"])
                  and type(slot["sort_order"]) is int and 0 <= slot["sort_order"] <= 2147483647,
                  "invalid plan assignment")


def project(request, prod_id, draft, authoring, coverage):
    slot = request["plan"][prod_id]
    permitted = set(c.CONTENT_FIELDS) | {"local_id", "code", "version_no", "update", "change_type", "change_reason"}
    c.require(set(c.CONTENT_FIELDS) | {"version_no"} <= draft.keys() <= permitted, "S050 question fields")
    c.require(draft["question_type"] == "SINGLE" and draft["media"] == [] and draft["knowledge"] == slot["knowledge"]
              and draft["difficulty"] == slot["difficulty"] and type(draft["shuffle_enabled"]) is bool and c.text(draft["body"]) and c.text(draft["explanation"])
              and (draft["required_selection_count"] is None or type(draft["required_selection_count"]) is int
                   and draft["required_selection_count"] == 1), "out of scope question")
    choices = draft["choices"]
    c.require(len(choices) == slot["choice_count"] and len(choices) == len({c.code(choice["code"]) for choice in choices})
              and sum(choice["is_correct"] is True for choice in choices) == 1
              and all(choice.keys() == {"code", "body", "explanation", "is_correct"}
                      and type(choice["is_correct"]) is bool and c.text(choice["body"])
                      and c.text(choice["explanation"]) for choice in choices), "choice shape")
    sources = {row["code"]: row["url"] for row in authoring["sources"]}
    refs = draft["sources"]
    c.require(any(row["purpose"] in ("ANSWER", "EXPLANATION") for row in refs)
              and all(row.keys() == {"code", "reference_location", "purpose"} and row["code"] in sources
                      and c.text(row["reference_location"]) and c.text(row["purpose"]) for row in refs),
              "existing sources with precise anchors required")
    if request.get("format") == c.APPROVED_REQUEST:
        scope = {row["source"] for row in authoring["exam_sources"]
                 if (row["certification"], row["exam"]) == (request["certification"], request["exam"])
                 and (row["domain"] is None or row["domain"] in slot["domains"])}
        c.require(all(row["code"] in scope for row in refs), "source outside issued exam or domains")
    cert = request["certification"]
    import_id = c.code(draft.get("local_id", draft.get("code")))
    version = draft["version_no"]
    c.require(type(version) is int and 1 <= version <= 2147483647
              and (("local_id" in draft) != ("code" in draft)), "invalid registration identity")
    if "local_id" in draft:
        c.require(version == 1 and not draft.get("update") and not {"change_type", "change_reason"} & draft.keys(),
                  "new question must start at version 1")
    else:
        versions = [row["version_no"] for row in authoring["questions"]
                    if row["certification"] == cert and row["code"] == import_id]
        c.require(versions and version == max(versions) + 1 and draft.get("update") is True
                  and draft.get("change_type") in ("MINOR", "SCORING") and c.text(draft.get("change_reason"))
                  and any(row["certification"] == cert and row["question"] == import_id
                          and row["status"] in {"DRAFT", "PUBLISHED"} for row in coverage["question_states"]),
                  "existing question requires its next version and update reason")
    return draft | {"certification": cert}, {
        "question": import_id, "version_no": version, "certification": cert, "exam": request["exam"],
        "domains": slot["domains"], "sort_order": slot["sort_order"],
    }


def revision_path(root, ident, revision):
    c.require(1 <= revision <= 3, "at most two revisions")
    return root / "questions" / c.code(ident) / str(revision)


def freeze(root, ident, revision, data, *, catalogs=None):
    run = load(root / "run.json")
    request = run["request"]
    home = revision_path(root, ident, revision)
    if (home / "fixed.json").exists():
        existing = load(home / "fixed.json")
        c.require(existing["input"] == data, "fixed input differs")
        return existing["blind"]
    authoring, coverage = catalogs or support_data(root, run)[1:]
    question, inclusion = project(request, ident, data["question"], authoring, coverage)
    author = data["author"]
    fixed_at = c.now()
    history = {"revision": revision, "fixed_at": fixed_at, "support_sha256": c.digest(run["support"]),
               "author_id": c.code(author["id"]), "author_context_id": c.code(author["context_id"])}
    if revision > 1:
        previous = load(revision_path(root, ident, revision - 1) / "review.json")
        c.require(previous["review"]["decision"] != "PASS"
                  and c.instant(previous["review"]["reviewed_at"]) < c.instant(fixed_at)
                  and c.text(data.get("reason")), "cannot revise a passed target or omit the reason")
        c.require(previous["target"]["import_id"] == inclusion["question"]
                  and previous["target"]["import_version_no"] == inclusion["version_no"]
                  and previous["target"]["content_hash"] != c.content_digest(question), "revision changed target or no content")
        history["reason"] = data["reason"]
    target = c.fields(request, ("environment", "certification", "exam")) | {
        "production_id": ident, "production_revision": revision, "content_hash": c.content_digest(question),
        "scope_hash": c.scope_digest(question, inclusion, request | {"support": run["support"]}),
        "import_id": inclusion["question"], "import_version_no": inclusion["version_no"],
        "knowledge": question["knowledge"], "domains": sorted(inclusion["domains"]),
    }
    history.update(c.fields(target, ("content_hash", "scope_hash")))
    blind_id = "Q-" + uuid.uuid4().hex
    order = [choice["code"] for choice in question["choices"]]
    mapping = {"question_id": blind_id, "production_id": ident, "choices": [
        {"id": "C-" + uuid.uuid4().hex, "code": choice} for choice in order]}
    blind = c.fields(question, ("question_type", "required_selection_count", "body")) | {
        "question_id": blind_id, "choices": [
            {"id": identity["id"], "body": choice["body"]}
            for identity, choice in zip(mapping["choices"], question["choices"])]}
    home.mkdir(parents=True, exist_ok=True)
    save(home / "fixed.json", {"target": target, "question": question, "inclusion": inclusion,
                             "blind": blind, "neutral_mapping": mapping, "history": history, "input": data})
    return blind


def fixed_target(root, ident, revision):
    return load(revision_path(root, ident, revision) / "fixed.json")


def seal(root, ident, revision, data):
    home = revision_path(root, ident, revision)
    if (home / "answer.json").exists():
        record = load(home / "answer.json")
        c.require(record["observation"] == data, "cannot replace a fixed answer")
        return {"answer_sha256": record["review"]["answer_sha256"]}
    record = fixed_target(root, ident, revision)
    clock = c.now()
    history = record["history"] | c.fields(data, ("distributed_at", "received_at"))
    c.require(c.instant(history["fixed_at"]) <= c.instant(history["distributed_at"])
              <= c.instant(history["received_at"]) <= c.instant(clock)
              and c.digest(record["blind"]) == data["distributed_sha256"], "delivery/receipt mismatch")
    reviewer = data["reviewer"]
    reviewer_id = c.code(reviewer["id"])
    context_id = c.code(reviewer["context_id"])
    author_contexts = set()
    for number in range(1, revision + 1):
        fixed = fixed_target(root, ident, number)
        author_contexts.add(fixed["history"]["author_context_id"].lower())
        if number < revision:
            previous = load(revision_path(root, ident, number) / "review.json")
            old = previous["review"]["reviewer"]["context_id"].lower()
            c.require(context_id.lower() != old and history["author_context_id"].lower() != old,
                      "previous reviewer context reused")
    c.require(context_id.lower() not in author_contexts
              and reviewer_id.lower() != history["author_id"].lower(), "author and reviewer must be separate")
    if load(root / "run.json")["request"].get("evidence_policy", {}).get("method") == c.WORK_PROCESS:
        launch = data.get("work_launch")
        c.require(isinstance(launch, dict) and launch.get("inherited_context") == "NONE"
                  and launch.get("reviewer_context_id") == context_id and launch.get("launched_at")
                  and c.instant(launch["launched_at"]) <= c.instant(history["distributed_at"]),
                  "actual new reviewer launch is required before sealing")
    originals = c.fields(data, ("distribution", "response"))
    distributed = c.parse(preserved(root, originals["distribution"]))
    response = c.parse(preserved(root, originals["response"]))
    ids = data["ids"]
    c.require(distributed == record["blind"] and {"question_id", "ids"} <= response.keys() <= {
        "question_id", "ids", "concerns"} and response["question_id"] == data["question_id"]
        and response["ids"] == ids and isinstance(response.get("concerns", ""), str), "delivered or received bytes differ")
    c.require(data["question_id"] == record["blind"]["question_id"] and isinstance(ids, list) and len(ids) == 1
              and set(ids) <= {choice["id"] for choice in record["blind"]["choices"]}, "invalid independent answer")
    answer = {"ids": ids, "reviewer_id": reviewer_id, "reviewer_context_id": context_id}
    history.update(reviewer_id=reviewer_id, reviewer_context_id=context_id, blind_sha256=c.digest(record["blind"]),
                   answered_at=clock)
    review = {"target": record["target"], "independent_answer_ids": ids, "answered_at": clock,
              "author": record["input"]["author"], "reviewer": reviewer}
    item = {"neutral_mapping": record["neutral_mapping"], "fixed_answer": answer}
    review["answer_sha256"] = history["answer_sha256"] = c.answer_digest(review, item, history)
    save(home / "answer.json", item | {"review": review, "history": history, "observation": data, "originals": originals})
    return {"answer_sha256": review["answer_sha256"]}


def disclose(root, ident, revision):
    home = revision_path(root, ident, revision)
    record = fixed_target(root, ident, revision)
    fixed = load(home / "answer.json")
    review = fixed["review"]
    c.require(c.answer_digest(review, fixed, fixed["history"]) == review["answer_sha256"]
              and c.digest(record["blind"]) == fixed["history"]["blind_sha256"]
              and c.content_digest(record["question"]) == record["target"]["content_hash"]
              and review["target"] == record["target"], "fixed answer or target changed")
    # This timestamp is the earliest authorized disclosure; it cannot be moved on retry.
    path = home / "disclosure.json"
    if path.exists():
        released = load(path)
        expected = c.disclosure(review | {"disclosed_at": released["disclosed_at"]}, fixed | {"blind": record["blind"]}, record["question"])
        c.require(released == expected, "disclosure changed")
        return released
    clock = c.now()
    c.require(c.instant(review["answered_at"]) < c.instant(clock), "disclosure must follow fixation")
    data = c.disclosure(review | {"disclosed_at": clock}, fixed | {"blind": record["blind"]}, record["question"])
    save(path, data)
    return data


def population(path, name, request):
    document = load(path)
    c.require(document["format"] == "aut-comparison-population-1" and document["population"] == name
              and all(document[key] == request[key] for key in ("certification", "exam"))
              and c.text(document["basis"]) and c.instant(document["acquired_at"]) <= c.instant(c.now()),
              "comparison population identity and documented scope required")
    rows = document["rows"]
    c.require(isinstance(rows, list) and len(rows) == len({(row["id"], row["revision"]) for row in rows})
              and all(c.text(row["body"]) and isinstance(row["choices"], list) and row["choices"]
                      and re.fullmatch(r"[a-f0-9]{64}", row["sha256"]) and c.text(row["id"])
                      and type(row["revision"]) is int and row["revision"] > 0 for row in rows), "population rows")
    return document


def public_comparison(root, request, target, assessment, history, sent_at, reviewed_at):
    source = Path(assessment["file"]).read_bytes()
    inventory = c.parse(source)
    checksum = c.sha(source)
    c.require(inventory["format"] == "aut-official-public-reference-1"
              and c.digest(inventory) == request["evidence_policy"]["official_index_sha256"]
              and all(inventory[key] == request[key] for key in ("certification", "exam")),
              "public source inventory differs from the approved inventory")
    raw_review = Path(assessment["review_file"]).read_bytes()
    report = c.parse(raw_review)
    c.require(report.keys() == {"format", "target_sha256", "source_sha256", "reviewer_id", "reviewer_context_id",
                                "checked_at", "basis", "sources"}
              and report["format"] == "aut-official-public-review-1"
              and report["target_sha256"] == target["scope_hash"] and report["source_sha256"] == checksum
              and all(report[key] == history[key] for key in ("reviewer_id", "reviewer_context_id"))
              and sent_at is not None and c.instant(inventory["acquired_at"]) <= c.instant(report["checked_at"])
              and c.instant(sent_at) <= c.instant(report["checked_at"]) <= c.instant(reviewed_at)
              and c.text(report["basis"]) and isinstance(report["sources"], list)
              and len(report["sources"]) == len(inventory["sources"]), "incomplete public source review")
    results = set()
    for reviewed, expected in zip(report["sources"], inventory["sources"]):
        c.require(reviewed.keys() == {"id", "result", "basis", "examples"} and reviewed["id"] == expected["id"]
                  and isinstance(reviewed["examples"], list) and len(reviewed["examples"]) == len(expected["examples"]),
                  "public source coverage differs")
        for example, identifier in zip(reviewed["examples"], expected["examples"]):
            c.require(example.keys() == {"id", "result", "basis"} and example["id"] == identifier["id"],
                      "public example identification differs")
        for finding in [reviewed, *reviewed["examples"]]:
            c.require(finding["result"] in ("CLEAR", "FOUND", "WARN", "NOT_CHECKED") and c.text(finding["basis"]),
                      "public source review requires actual findings")
            results.add(finding["result"])
    result = next(value for value in ("FOUND", "NOT_CHECKED", "WARN", "CLEAR") if value in results)
    original = preserve(root, source, "official_examples")
    log = preserve(root, raw_review, "work")
    return {"scope": c.POPULATIONS["official_examples"], "source_reference": original["reference"],
            "acquired_at": inventory["acquired_at"], "count": inventory["count"], "sha256": checksum,
            "method": c.PUBLIC_REFERENCE, "basis": report["basis"], "result": result,
            "comparison_log": reference(log)}, log, original


def work_process(root, run, history, record, sealed, evaluation, result, rights, sent_at):
    launch = sealed["observation"].get("work_launch")
    review_output = evaluation.get("review_output")
    received_at = evaluation.get("review_received_at")
    if (not launch or not review_output or not received_at or sent_at is None
            or not c.instant(sent_at) <= c.instant(received_at) <= c.instant(history["reviewed_at"])
            or review_output.get("origin") != "work"):
        return None
    output = c.parse(preserved(root, review_output))
    expected = c.fields(result, ("suitability_evidence", "ratings", "major_defects", "critical_findings", "checks")) | {
        "format": "aut-independent-review-output-1", "reviewer_id": history["reviewer_id"],
        "reviewer_context_id": history["reviewer_context_id"], "question_id": record["blind"]["question_id"],
        "disclosure_sha256": history["disclosure_sha256"],
    }
    if output != expected:
        return None
    events = [
        {"event": name, "at": sent_at if name == "disclosed" else history[clock],
         "sha256": history[digest] if digest else c.digest(sealed["fixed_answer"]["ids"])}
        for name, clock, digest in (
            ("target_fixed", "fixed_at", "scope_hash"), ("distributed", "distributed_at", "blind_sha256"),
            ("answer_received", "received_at", None), ("answer_fixed", "answered_at", "answer_sha256"),
            ("disclosed", "disclosed_at", "disclosure_sha256"),
        )
    ]
    process = c.fields(history, ("author_id", "author_context_id", "reviewer_id", "reviewer_context_id", "revision")) | {
        "format": "aut-work-process-1", "run_id": run["request"]["run_id"],
        "production_id": record["target"]["production_id"], "launched_at": launch["launched_at"], "inherited_context": launch["inherited_context"],
        "review_received_at": received_at, "disclosure_sent_at": sent_at, "events": events,
        "review_output": review_output, "rights_sha256": c.digest(rights),
    }
    return process


def comparisons(root, run, record, assessments):
    checks, logs, populations = {}, {}, {}
    question = record["question"]
    target = record["target"]
    expected = c.normalized(question["body"], question["choices"])
    for name, assessment in assessments.items():
        if name == "registered":
            manifest, authoring, _ = support_data(root, run)
            rows = authoring["questions"]
            snapshot = run["original"]["reference"]
            acquired_at = manifest["acquired_at"]
            checksum = manifest["files"][c.AUTHORING]["sha256"]
        else:
            source = Path(assessment["file"]).read_bytes()
            document = population(assessment["file"], name, run["request"])
            c.require(document == c.parse(source), "population bytes changed")
            original = populations[name] = preserve(root, source, name)
            rows = document["rows"]
            snapshot, checksum = original["reference"], original["sha256"]
            acquired_at = document["acquired_at"]
        matches, excluded = [], []
        for row in rows:
            row_id = row.get("id", row.get("code"))
            version = row.get("revision", row.get("version_no"))
            same_production = name == "work_in_progress" and row.get("package_id") == run["request"]["package_id"] \
                and row_id == target["production_id"]
            if same_production or (name == "registered" and "code" in question and row.get("code") == question["code"]
                                   and row["certification"] == question["certification"]):
                excluded.append({"id": row_id, "revision": version})
                continue
            if c.normalized(row["body"], row["choices"]) == expected or row["body"] == question["body"]:
                matches.append({"id": row_id, "revision": version})
        semantic = assessment["semantic_result"]
        c.require(semantic in ("CLEAR", "WARN", "FOUND", "NOT_CHECKED") and c.text(assessment["semantic_basis"])
                  and assessment.get("source_sha256") == checksum, "semantic assessment must bind to the population")
        result = "FOUND" if matches else semantic
        log = {"format": "aut-duplicate-comparison-1", "population": name, "count": len(rows),
               "source_sha256": checksum, "target_sha256": target["scope_hash"], "result": result,
               "semantic_basis": assessment["semantic_basis"], "matches": matches, "excluded_as_same": excluded}
        logs[name] = preserve(root, c.json_bytes(log), "work")
        checks[name] = {"scope": c.POPULATIONS[name], "source_reference": snapshot, "acquired_at": acquired_at,
                        "count": len(rows), "sha256": checksum, "method": "body and NFKC casefold whitespace + semantic",
                        "basis": assessment["semantic_basis"], "result": result, "comparison_log": reference(logs[name])}
    return checks, logs, populations


def review(root, ident, revision, evaluation):
    home = revision_path(root, ident, revision)
    if (home / "review.json").exists():
        saved = load(home / "review.json")
        c.require(saved["input"] == evaluation, "review already fixed")
        return saved["review"]["decision"]
    run = load(root / "run.json")
    record = fixed_target(root, ident, revision)
    sealed = load(home / "answer.json")
    released = load(home / "disclosure.json")
    disclosure_original = evaluation["disclosure_original"]
    c.require(c.parse(preserved(root, disclosure_original)) == released, "disclosed bytes differ from the fixed disclosure")
    originals = sealed["originals"] | {"disclosure": disclosure_original}
    result = sealed["review"] | c.fields(evaluation, ("suitability_evidence", "ratings", "major_defects",
                                                        "critical_findings", "checks"))
    clock = c.now()
    c.require(c.instant(released["disclosed_at"]) <= c.instant(clock), "invalid evaluation time")
    result.update(c.score(result["ratings"]), disclosed_at=released["disclosed_at"], reviewed_at=clock)
    correct = {choice["id"] for choice in released["choices"] if choice["is_correct"]}
    findings, checks = result["critical_findings"], result["checks"]
    c.require(findings.keys() == c.NG and len(checks) == len(c.CHECKS)
              and {check["check_code"] for check in checks} == set(c.CHECKS), "missing or duplicate quality checks")
    c.require(all(value["result"] in ("CLEAR", "FOUND", "NOT_CHECKED") and c.text(value["reason"])
                  for value in findings.values())
              and all(check["result"] in ("PASS", "WARN", "FAIL", "NOT_CHECKED", "N/A")
                      and c.text(check["findings"]) and check["evidence"] and all(map(c.text, check["evidence"]))
                      for check in checks)
              and c.text(result["suitability_evidence"]), "quality rationale required")
    rights = c.fields(evaluation, ("sources", "authorship_rights", "rights_checked_at"))
    _, authoring, _ = support_data(root, run)
    catalog = {row["code"]: row["url"] for row in authoring["sources"]}
    rights_ok = rights.get("authorship_rights", {}).get("status") == "PERMITTED" and all(
        c.text(rights["authorship_rights"].get(key)) for key in ("terms", "basis"))
    rights_ok = rights_ok and c.instant(record["history"]["fixed_at"]) <= c.instant(rights["rights_checked_at"]) <= c.instant(clock)
    refs = ("code", "reference_location", "purpose")
    checked = rights.get("sources", [])
    authority = evaluation.get("authority_artifacts", {})
    authority_sources = authority.get("sources", {})
    authority_ok = (bool(authority.get("official_scope")) and set(authority_sources) == {
        source["code"] for source in record["question"]["sources"]})
    if authority_ok:
        for artifact in [authority["official_scope"], *authority_sources.values()]:
            preserved(root, artifact)
    rights_ok = rights_ok and authority_ok and sorted(c.digest(c.fields(row, refs)) for row in checked) == sorted(
        c.digest(row) for row in record["question"]["sources"]) and all(
        row["url"] == catalog[row["code"]] and c.instant(row["checked_at"]) <= c.instant(clock)
        and c.text(row["basis"]) and row["rights"]["status"] == "PERMITTED"
        and all(c.text(row["rights"].get(key)) for key in ("terms", "basis")) for row in checked)
    duplicates, logs, populations = {}, {}, {}
    assessments = evaluation.get("populations")
    policy = run["request"].get("evidence_policy", {})
    public = policy.get("official_mode") == c.PUBLIC_REFERENCE
    if assessments:
        c.require(assessments.keys() == c.POPULATIONS.keys(), "three comparison populations required")
        mechanical = {name: value for name, value in assessments.items() if not (public and name == "official_examples")}
        duplicates, logs, populations = comparisons(root, run, record, mechanical)
    execution = evaluation["execution"]
    independent = evaluation.get("independent_observation")
    captured = evaluation.get("execution_originals", {})
    for kind in ("agent_launch", "conversation_separation", "run"):
        c.require(execution[kind]["status"] in ("CAPTURED", "NOT_CHECKED"), "unknown execution observation")
        if execution[kind]["status"] == "CAPTURED":
            c.require(kind in captured and reference(captured[kind]) == execution[kind]["artifact"],
                      "missing execution original")
        else:
            c.require(c.text(execution[kind]["reason"]), "missing reason for unobserved execution")
    sent_at = independent.get("disclosure_sent_at") if isinstance(independent, dict) else None
    evidence_ok = sent_at is not None and c.instant(released["disclosed_at"]) <= c.instant(sent_at) <= c.instant(clock) and all(
        independent.get(key) == expected for key, expected in {
            "inherited_context": "NONE", "reviewer_context_id": result["reviewer"]["context_id"],
            "answer_sha256": result["answer_sha256"], "disclosure_sha256": c.digest(released),
        }.items())
    if public and assessments and evidence_ok:
        name = "official_examples"
        duplicates[name], logs[name], populations[name] = public_comparison(
            root, run["request"], record["target"], assessments[name], sealed["history"], sent_at, clock)
    history = sealed["history"] | c.fields(result, ("disclosed_at", "reviewed_at")) | {
        "disclosure_sha256": c.digest(released)}
    work = policy.get("method") == c.WORK_PROCESS
    process = work_process(root, run, history, record, sealed, evaluation,
                           result, rights, sent_at) if work else None
    evidence_ok = evidence_ok and (not work or process is not None)
    failed = (set(result["independent_answer_ids"]) != correct or bool(result["major_defects"]) or result["score"] < 90
              or any(value["result"] == "FOUND" for value in findings.values())
              or any(check["result"] == "FAIL" for check in checks)
              or any(check["result"] == "FOUND" for check in duplicates.values()))
    response = c.parse(preserved(root, originals["response"]))
    passed = (not failed and rights_ok and evidence_ok and bool(duplicates) and not c.text(response.get("concerns"))
              and duplicates.keys() == c.POPULATIONS.keys()
              and all(check["result"] == "CLEAR" for check in duplicates.values())
              and all(value["result"] == "CLEAR" for value in findings.values())
              and all((check["result"] == "N/A" and c.text(check.get("reason"))) if check["check_code"] == "MEDIA_VALIDITY"
                      else check["result"] == "PASS" for check in checks))
    result["decision"] = "PASS" if passed else "FAIL" if failed else "HELD"
    history.update(decision=result["decision"], review_sha256=c.digest(result))
    work_artifact = {}
    if process is not None:
        process["events"].append({"event": "reviewed", "at": history["reviewed_at"], "sha256": history["review_sha256"]})
        work_artifact["work_process"] = preserve(root, c.json_bytes(process), "work")
    private = c.fields(record, ("target", "question", "inclusion", "blind", "neutral_mapping")) | {
        "history": history, "disclosure": released, "review": result, "fixed_answer": sealed["fixed_answer"],
        "rights": rights, "originals": originals, "authority_artifacts": authority,
    }
    original = preserve(root, c.json_bytes(private), "work")
    save(home / "review.json", private | {"original": original, "input": evaluation, "logs": logs,
                                        "execution_originals": captured, "populations": populations,
                                        "duplicate_checks": duplicates} | work_artifact)
    return result["decision"]


def batch_targets(root, request):
    targets = {}
    for ident in request["plan"]:
        locations = sorted((root / "questions" / ident).glob("*/fixed.json"))
        if locations:
            current = load(locations[-1])
            target = current["target"]
            c.require(target["production_id"] == ident
                      and target["production_revision"] == int(locations[-1].parent.name)
                      and target["content_hash"] == c.content_digest(current["question"]),
                      "final batch target differs from its fixed content")
            targets[ident] = c.fields(current, ("target", "question", "inclusion")) | {
                "fixed_at": current["history"]["fixed_at"]}
    return targets


def current_population(root, original, request, targets):
    """Match the frozen WIP snapshot against every final target, including held/failed work."""
    snapshot = c.parse(preserved(root, original))
    rows = [row for row in snapshot["rows"] if row.get("package_id") == request["package_id"]]
    members = {row["id"]: row for row in rows}
    if len(rows) != len(members) or members.keys() != targets.keys():
        return False
    return all(
        members[ident]["revision"] == record["target"]["production_revision"]
        and members[ident]["sha256"] == record["target"]["content_hash"]
        and c.fields(members[ident], ("body", "choices")) == c.fields(record["question"], ("body", "choices"))
        and c.instant(record["fixed_at"]) <= c.instant(snapshot["acquired_at"])
        for ident, record in targets.items()
    )


def wip_rechecks(home):
    return sorted((home / "wip-rechecks").glob("*.json"))


def recheck_wip(root, ident, revision, assessment):
    """Append a WIP-only check for a previously passed, unchanged target."""
    run = load(root / "run.json")
    request = run["request"]
    targets = batch_targets(root, request)
    home = revision_path(root, ident, revision)
    original = load(home / "review.json")
    c.require(original["review"]["decision"] == "PASS" and original["target"] == targets[ident]["target"],
              "WIP recheck requires an unchanged PASS review at the latest revision")
    checks, logs, populations = comparisons(root, run, targets[ident], {"work_in_progress": assessment})
    name = "work_in_progress"
    c.require(current_population(root, populations[name], request, targets),
              "WIP recheck requires a snapshot of every final batch revision")
    paths = wip_rechecks(home)
    entry = {
        "format": "aut-wip-recheck-1",
        "checked_at": c.now(),
        "target_sha256": original["target"]["scope_hash"],
        "review_sha256": original["history"]["review_sha256"],
        "population": populations[name],
        "comparison": logs[name],
        "check": checks[name],
    }
    c.require(c.instant(original["review"]["reviewed_at"]) < c.instant(entry["checked_at"]),
              "WIP recheck must follow the fixed review")
    artifact = preserve(root, c.json_bytes(entry), "work")
    path = home / "wip-rechecks"
    path.mkdir(exist_ok=True)
    save(path / f"{len(paths) + 1:08d}.json", {"artifact": artifact, "record": entry})
    return {"result": entry["check"]["result"], "artifact": artifact}


def ledger(root, request):
    """Snapshot all locally active, pending and held questions matching the environment."""
    rows = []
    for run_path in sorted(root.glob("*/run.json")):
        run = load(run_path)
        if run["request"]["environment"] != request["environment"]:
            continue
        home = run_path.parent
        registration = home / "registration.json"
        registered_passes = False
        if registration.exists():
            committed = load(registration)
            outcome = load(home / "complete" / "result.json")
            c.require(committed["status"] == "REGISTERED" and not committed["retryable"]
                      and committed["zip_sha256"] == outcome["zip_sha256"]
                      and all(committed[key] == run["request"][key] for key in ("request_id", "run_id", "package_id"))
                      and committed["counts"]["registered"] == outcome["counts"]["passed"],
                      "production ledger registration mismatch")
            registered_passes = True
        for item in sorted((home / "questions").iterdir()):
            revisions = sorted(item.glob("*/fixed.json"))
            if not revisions:
                continue
            record = load(revisions[-1])
            target = record["target"]
            state = "IN_PROGRESS"
            evaluation = revisions[-1].parent / "review.json"
            if evaluation.exists():
                decision = load(evaluation)["review"]["decision"]
                if decision == "PASS" and registered_passes:
                    continue
                state = {"PASS": "PENDING", "HELD": "HELD", "FAIL": "FAIL"}[decision]
                if state == "PENDING" and (home / "complete" / "queue-hold.json").exists():
                    state = "HELD"
            same_batch = run["request"]["package_id"] == request["package_id"]
            if state != "FAIL" or same_batch:
                row_id = item.name if same_batch else f'{run["request"]["package_id"]}-{item.name}'
                rows.append({"id": row_id, "revision": target["production_revision"],
                             "package_id": run["request"]["package_id"], "sha256": target["content_hash"],
                             "state": state, **c.fields(record["question"], ("body", "choices"))})
    return {"format": "aut-comparison-population-1", "population": "work_in_progress",
            "basis": "Inclusive cutoff of the private environment production ledger",
            "acquired_at": c.now(), "rows": rows, **c.fields(request, ("certification", "exam"))}


def completion_zip(documents):
    limits = {"manifest.json": 8192, "content.json": 2 * c.MIB,
              "reviews.json": 2 * c.MIB, "evidence.json": 12 * c.MIB}
    payloads = {name: c.json_bytes(value) for name, value in documents.items()}
    c.require(sum(map(len, payloads.values())) <= 16 * c.MIB
              and all(len(data) <= limits[name] for name, data in payloads.items()), "completion member size")
    with io.BytesIO() as destination:
        with zipfile.ZipFile(destination, "w") as archive:
            for name, data in payloads.items():
                c.parse(data)
                archive.writestr(name, data, compress_type=zipfile.ZIP_DEFLATED, compresslevel=6)
        result = destination.getvalue()
    c.require(len(result) <= 8 * c.MIB, "completion ZIP exceeds 8 MiB")
    return result


class WipRecheckRequired(ValueError):
    """A final batch cannot be released until WIP evidence is current and clear."""


def finish(root):
    final = root / "complete"
    if final.exists():
        return load(final / "result.json")
    run = load(root / "run.json")
    request, support = run["request"], run["support"]
    identity = c.fields(request, c.IDENTITY)
    items, reviews, questions, inclusions, dispositions = [], [], [], [], []
    index_items, populations = {}, {"work_in_progress": {}, "official_examples": {}}
    targets = batch_targets(root, request)
    policy = request.get("evidence_policy", {})
    work = policy.get("method") == c.WORK_PROCESS
    final_records = {}
    pending_rechecks = []
    for prod_id, current in targets.items():
        latest = current["target"]["production_revision"]
        final_records[prod_id] = preserve(root, c.json_bytes(current), "work")
        stages = [revision_path(root, prod_id, revision) / "review.json" for revision in range(1, latest + 1)]
        if not stages[-1].exists() or load(stages[-1])["review"]["decision"] != "PASS":
            evidence = final_records[prod_id]
            report = load(stages[-1]) if stages[-1].exists() else None
            decision = report["review"]["decision"] if report else "HELD"
            dispositions.append({"target": current["target"], "decision": decision,
                                 "reason": "品質条件を未充足" if report else "独立レビューが未完了",
                                 "review": reference(report["original"] if report else evidence),
                                 "evidence": reference(evidence)})
            continue
        archived = [load(stage) for stage in stages]
        if work and any("work_process" not in entry for entry in archived):
            dispositions.append({"target": current["target"], "decision": "HELD", "reason": "改訂の工程記録が不足",
                                 "review": reference(archived[-1]["original"]),
                                 "evidence": reference(final_records[prod_id])})
            continue
        last = archived[-1]
        c.require(last["target"] == current["target"] and
                  c.fields(last, ("question", "inclusion")) == c.fields(current, ("question", "inclusion")),
                  "final question differs from the fixed review")
        rechecks = wip_rechecks(stages[-1].parent)
        recheck = load(rechecks[-1]) if rechecks else None
        snapshot = last["populations"]["work_in_progress"]
        if recheck:
            record = recheck["record"]
            c.require(c.parse(preserved(root, recheck["artifact"])) == record
                      and record["target_sha256"] == current["target"]["scope_hash"]
                      and record["review_sha256"] == last["history"]["review_sha256"],
                      "WIP recheck does not belong to the fixed review")
            if record["check"]["result"] != "CLEAR":
                raise WipRecheckRequired(f"WIP recheck unresolved for {prod_id}")
            snapshot = record["population"]
        if not current_population(root, snapshot, request, targets):
            pending_rechecks.append(prod_id)
        for name, original in last["populations"].items():
            populations[name][original["reference"]] = original
        history = [entry["history"] | ({"archive": reference(entry["original"])} if entry is not last else {})
                   for entry in archived]
        index_items[prod_id] = {str(entry["history"]["revision"]): {
            "record": entry["original"], "execution": entry["execution_originals"], "comparisons": entry["logs"],
            "originals": entry["originals"], "authority_artifacts": entry["authority_artifacts"]}
            | ({"work_process": entry["work_process"]} if work else {}) for entry in archived}
        if recheck:
            index_items[prod_id][str(latest)]["wip_recheck"] = recheck["artifact"]
            populations["work_in_progress"][snapshot["reference"]] = snapshot
        evidence = c.fields(last, ("target", "blind", "neutral_mapping", "fixed_answer", "duplicate_checks")) | last["rights"]
        evidence.update(history=history, execution=last["input"]["execution"], attestation={
            "reporter_id": request["created_by"], "separate_conversations": True, "answer_hidden_until_fixed": True,
            "statement": ("Work process record. Originals and timeline are checked at intake." if work else
                          "Local production record. Subject to independent verification at intake.")})
        items.append(evidence)
        reviews.append(last["review"])
        questions.append(last["question"])
        inclusions.append(last["inclusion"])
    if pending_rechecks:
        raise WipRecheckRequired("WIP recheck required for " + ", ".join(sorted(set(pending_rechecks))))
    created = c.now()
    keys = [(row["certification"], row.get("code", row.get("local_id"))) for row in questions]
    normalized = {(body, tuple(choices)) for body, choices in
                   (c.normalized(row["body"], row["choices"]) for row in questions)}
    c.require(len(set(keys)) == len(keys) == len({row["body"] for row in questions}) == len(normalized),
              "duplicate output questions")
    counts = {"requested": request["requested"], "produced": len(questions) + len(dispositions),
              "passed": len(questions), "held": sum(row["decision"] == "HELD" for row in dispositions),
              "failed": sum(row["decision"] == "FAIL" for row in dispositions)}
    result = {
        "counts": counts, "zip_sha256": None, "registration_eligible": False,
        "unstarted": sorted(set(request["plan"]) - {row["target"]["production_id"] for row in dispositions} - set(index_items)),
        "allocation": {
            "planned_by_difficulty": dict(Counter(slot["difficulty"] for slot in request["plan"].values())),
            "passed_by_difficulty": dict(Counter(row["difficulty"] for row in questions)),
            "planned_by_domain": dict(Counter(domain for slot in request["plan"].values() for domain in slot["domains"])),
            "passed_by_domain": dict(Counter(domain for inclusion in inclusions for domain in inclusion["domains"])),
            "passed_correct_positions": dict(Counter(str(next(index for index, choice in enumerate(question["choices"], 1)
                                                               if choice["is_correct"])) for question in questions)),
            "passed_syllabus_ids": sorted({syllabus for item in items for syllabus in
                                           request["plan"][item["target"]["production_id"]]["syllabus_ids"]}),
        },
    }
    stage = Path(tempfile.mkdtemp(dir=root, prefix=".final-"))
    try:
        if questions:
            content = {"manifest": {"package_id": request["package_id"], "schema_version": "1.0",
                                    "created_by": request["created_by"], "created_at": created,
                                    "files": ["content.json"], "expected_counts": {
                                        "questions": len(questions), "exam_questions": len(inclusions)}},
                       "questions": questions, "exam_questions": inclusions}
            payloads = {"content.json": content, "reviews.json": identity | {
                "format": "aut-reviews-1", "reviews": reviews, "created_at": created}, "evidence.json": identity | {
                "format": "aut-evidence-1", "items": items, "created_at": created, "support": {
                    "environment": request["environment"], "identity": support,
                    "authoring_sha256": run["support_manifest"]["files"][c.AUTHORING]["sha256"],
                    "coverage_sha256": run["support_manifest"]["files"][c.COVERAGE]["sha256"],
                    "registered_versions": run["support_manifest"]["counts"]["questions"]}}}
            manifest = identity | {"format": "aut-content-1", "support": support, "counts": counts, "created_at": created,
                                   "files": {name: c.file_record(c.json_bytes(value)) for name, value in payloads.items()}}
            archive = completion_zip({"manifest.json": manifest} | payloads)
            atomic(stage / "completion.zip", archive)
            result["zip_sha256"] = c.sha(archive)
            save(stage / "external-evidence.json", {
                "format": "aut-external-evidence-1", "binding": identity | {
                    "requested": request["requested"], "snapshot_id": support["snapshot_id"],
                    "zip_sha256": result["zip_sha256"], "zip_size": len(archive)},
                "support": run["original"], "items": index_items, "populations": populations,
                "produced_ids": sorted(final_records), "final_records": final_records}
                | ({"evidence_policy": policy} if policy else {})
                | ({"work_support": {"downloaded_at": run["downloaded_at"],
                                     **c.fields(support, ("verified_at", "use_started_at"))}} if work else {}))
        if dispositions:
            save(stage / "dispositions.json", identity | {"format": "aut-dispositions-1", "items": dispositions,
                                                         "created_at": created})
        save(stage / "result.json", result)
        stage.rename(final)
        sync(root)
    finally:
        if stage.exists():
            shutil.rmtree(stage)
    return result



def hold_wip(root):
    """Finish only the unresolved WIP case as a hold and preserve the fixed originals."""
    try:
        return finish(root)
    except WipRecheckRequired as failure:
        reason = str(failure)
    run = load(root / "run.json")
    request = run["request"]
    targets = batch_targets(root, request)
    final = root / "complete"
    stage = Path(tempfile.mkdtemp(dir=root, prefix=".final-"))
    try:
        originals = {ident: preserve(root, c.json_bytes(record), "work") for ident, record in targets.items()}
        decisions = {}
        for ident, target in targets.items():
            revision = target["target"]["production_revision"]
            review_path = revision_path(root, ident, revision) / "review.json"
            decisions[ident] = "FAIL" if review_path.exists() and load(review_path)["review"]["decision"] == "FAIL" else "HELD"
        failed = sum(value == "FAIL" for value in decisions.values())
        counts = {"requested": request["requested"], "produced": len(targets), "passed": 0,
                  "held": len(targets) - failed, "failed": failed}
        result = {"counts": counts, "zip_sha256": None, "registration_eligible": False,
                  "unstarted": sorted(set(request["plan"]) - targets.keys())}
        save(stage / "result.json", result)
        save(stage / "queue-hold.json", c.fields(request, c.IDENTITY) | {
            "format": "aut-queue-hold-1", "reason": "WIP_RECHECK", "detail": reason,
            "final_records": originals, "decisions": decisions, "at": c.now()})
        stage.rename(final)
        sync(root)
    finally:
        if stage.exists():
            shutil.rmtree(stage)
    return result


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("store", type=Path, help="private environment ledger directory")
    parser.add_argument("run", type=c.code, help="trusted run ID")
    commands = parser.add_subparsers(dest="command", required=True)
    for name in ("begin", "fix", "seal", "disclose", "review", "recheck-wip", "ledger", "finish", "hold-wip", "preserve", "digest"):
        command = commands.add_parser(name)
        if name in ("fix", "seal", "disclose", "review", "recheck-wip"):
            command.add_argument("production_id", type=c.code)
            command.add_argument("revision", type=int)
        if name in ("begin", "fix", "seal", "review", "recheck-wip"):
            command.add_argument("input", type=Path)
        if name == "begin":
            command.add_argument("support", type=Path)
        if name in ("preserve", "digest"):
            command.add_argument("file", type=Path)
        if name == "preserve":
            command.add_argument("origin", type=c.code)
    args = parser.parse_args()
    os.umask(0o077)
    store = args.store.resolve()
    store.mkdir(parents=True, exist_ok=True, mode=0o700)
    c.require(store.stat().st_mode & 0o077 == 0, "private ledger permissions required")
    with (store / ".lock").open("ab") as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        root = store / args.run
        if args.command == "begin":
            request = load(args.input)
            c.require(request["run_id"] == args.run, "run directory must match request")
            (root / "objects").mkdir(parents=True, exist_ok=True)
            (root / "questions").mkdir(exist_ok=True)
            return begin(root, request, args.support)
        request = load(root / "run.json")["request"]
        c.require(args.command in ("finish", "hold-wip", "ledger") or not (root / "complete").exists(), "completed run is immutable")
        if args.command == "ledger":
            return ledger(store, request)
        if args.command == "finish":
            return finish(root)
        if args.command == "hold-wip":
            return hold_wip(root)
        if args.command == "digest":
            return {"sha256": c.digest(load(args.file))}
        if args.command == "preserve":
            c.require(0 < args.file.stat().st_size <= 100 * c.MIB, "artifact size")
            return preserve(root, args.file.read_bytes(), args.origin)
        handler = {"fix": freeze, "seal": seal, "disclose": disclose, "review": review,
                   "recheck-wip": recheck_wip}[args.command]
        extra = [load(args.input)] if hasattr(args, "input") else []
        return handler(root, args.production_id, args.revision, *extra)


if __name__ == "__main__":
    try:
        print(c.json_bytes(main()).decode())
    except (ValueError, KeyError, TypeError, OSError, zipfile.BadZipFile) as error:
        print(f"HELD ({type(error).__name__}): {error.args[0] if type(error) is ValueError else 'input or record unavailable'}",
              file=sys.stderr)
        sys.exit(1)
