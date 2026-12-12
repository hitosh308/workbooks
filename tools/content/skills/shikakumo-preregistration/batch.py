"""AUT-013 local batch stages. Drive reads and final uploads use the Work connector."""
import argparse
import fcntl
import json
import os
import re
import subprocess
import uuid
from collections import Counter
from pathlib import Path

import contract as c
import produce as p
import work_queue as w

RULE = c.RULE | {"rule_version": "AUT012-PRE-1.0", "approval_ref": "AUT010-J18"}
CHECKS = {"REQUIRED_" + code for code in (
    "ANSWER_ACCURACY", "ANSWER_UNIQUENESS", "EXPLANATION_ACCURACY", "CLARITY", "SOURCE_VALIDITY",
    "SYLLABUS_ALIGNMENT", "DUPLICATION_COPYRIGHT", "DATA_REGISTRATION")}
METHOD = "nfkc-casefold-bigram-jaccard-55-v1"


def support_observation(request, raw, observation):
    pinned = request["support"]
    digest = c.sha(raw)
    c.require(observation.get("worker") == request["created_by"]
              and observation.get("file_id") == pinned["drive_file_id"]
              and observation.get("parent_id") == pinned["drive_parent_id"]
              and digest == pinned["zip_sha256"] and len(raw) == pinned["zip_size"], "support observation")
    floor = pinned["drive_version"]
    c.require(isinstance(floor, str) and re.fullmatch("[1-9][0-9]*", floor), "support issuance")
    # A connector may omit either reading. Never copy the issued version into a Work observation.
    measured = {key: observation.get(key) for key in ("version", "after_version")}
    for value in measured.values():
        if value is not None:
            c.require(isinstance(value, str) and re.fullmatch("[1-9][0-9]*", value)
                      and (len(value), value) >= (len(floor), floor), "support version")
            floor = value
    return observation | measured | {"zip_size": len(raw), "zip_sha256": digest}


def start(root, queue, raw, observation, commit):
    request = queue["request"]
    pinned = request["support"]
    official = queue["official_examples"]
    policy = request["evidence_policy"]
    c.require(queue["format"] == "aut-drive-queue-2" and queue["state"] == "READY"
              and request["format"] == "aut-production-request-2" and w.RUN.fullmatch(request["run_id"])
              and c.fields(request, RULE) == RULE and request["skill_commit"] == commit
              and queue["environment"] == request["environment"]
              and request["generation"] == queue["generation"] == observation["generation"]
              and request["requested"] == 50 and set(request["plan"]) == {f"P{i:04}" for i in range(1, 51)}
              and all(slot["choice_count"] == 4 for slot in request["plan"].values())
              and request["request_sha256"] == c.digest({k: v for k, v in request.items() if k != "request_sha256"})
              and policy["method"] == c.WORK_PROCESS and policy["rule"] == c.EVIDENCE_RULE
              and policy["official_mode"] in ("RETAINED_ORIGINAL", c.PUBLIC_REFERENCE)
              and request["official_sha256"] == c.digest(official)
              and (policy["official_mode"] != c.PUBLIC_REFERENCE or c.digest(official) == policy["official_index_sha256"]),
              "request, generation, rule, official inventory or skill mismatch")
    manifest, authoring, coverage, projection = c.read_support(raw, "staging", batch=True)
    verified = c.now()
    observation = support_observation(request, raw, observation)
    c.require(pinned["manifest"] == manifest
              and c.instant(manifest["generated_at"]) <= c.instant(request["prepared_at"])
              <= c.instant(observation["started_at"]) <= c.instant(observation["downloaded_at"]) <= c.instant(verified), "support observation")
    support = c.fields(manifest, ("format", "snapshot_id", "comparison_digest", "acquired_at", "generated_at")) | {
        "projection_sha256": manifest["files"]["comparison-content.json"]["sha256"],
        "verified_at": verified, "use_started_at": c.now()}
    c.require(c.freshness(*[support[k] for k in ("acquired_at", "generated_at", "verified_at", "use_started_at")]),
              "support stale")
    p.validate_plan(request, authoring, coverage)
    request = request | {"attempt_id": str(uuid.uuid4()), "package_id": str(uuid.uuid4())}
    (root / "objects").mkdir(mode=0o700)
    (root / "questions").mkdir(mode=0o700)
    p.atomic(root / "support.zip", raw)
    p.save(root / "run.json", {"request": request, "support": support, "observation": observation, "official": official})
    return {"prefix": request["run_id"] + "-" + request["attempt_id"],
            "incomplete": projection.get("incomplete", []), "groups": [
        {key: request["plan"][key] for key in sorted(request["plan"])[i:i+10]} for i in range(0, 50, 10)]}


def catalogs(root, request):
    raw = w.read_file(root / "support.zip")
    c.require(c.sha(raw) == request["support"]["zip_sha256"], "local support changed")
    return c.read_support(raw, "staging", batch=True)[1:]


def freeze(root, revision, drafts):
    request = p.load(root / "run.json")["request"]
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
    decisions = {}
    for ident, event in reports.items():
        home = p.revision_path(root, ident, revision)
        fixed, answer, release = [p.load(home / name) for name in ("fixed.json", "answer.json", "disclosure.json")]
        output = event["output"]
        required = {"checks", "recommendations", "major_defects", "suitability_evidence", "rights"}
        c.require(output.keys() == required and len(output["checks"]) == 8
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
        held = ("NOT_CHECKED" in results or c.text(concerns) or not rights.get("sources")
                or rights.get("authorship_rights", {}).get("status") != "PERMITTED"
                or any(row["rights"]["status"] != "PERMITTED" for row in rights.get("sources", [])))
        decision = "FAIL" if failed else "HELD" if held else "PASS"
        record = answer["review"] | c.fields(output, required - {"rights"}) | {
            "disclosed_at": release["disclosed_at"], "reviewed_at": event["received_at"], "decision": decision}
        history = answer["history"] | c.fields(record, ("disclosed_at", "reviewed_at", "decision")) | {
            "disclosure_sha256": c.digest(release), "review_sha256": c.digest(record)}
        p.save(home / "review.json", {"target": fixed["target"], "review": record, "history": history, "b": event})
        decisions[ident] = decision
    return decisions


def grams(value):
    return {value[i:i+2] for i in range(max(1, len(value)-1))}


def similar(left, right):
    return len(left & right) * 100 >= len(left | right) * 55


def candidates(root):
    run = p.load(root / "run.json")
    request = run["request"]
    authoring, _, projection = catalogs(root, request)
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

    def clear(record, source):
        return record.get("id") == source["id"] and record.get("result") == "CLEAR" and c.text(record.get("basis"))

    return (isinstance(records, list) and len(records) == len(official["sources"])
            and all(clear(row, source) and len(row["examples"]) == len(source["examples"])
                    and all(clear(a, b) for a, b in zip(row["examples"], source["examples"]))
                    for row, source in zip(records, official["sources"])))


def finish(root, comparison):
    run = p.load(root / "run.json")
    req, support = run["request"], run["support"]
    manifest = req["support"]["manifest"]
    machine, _ = candidates(root)
    c.require(comparison["machine"] == machine
              and c.instant(comparison["checked_at"]) <= c.instant(c.now()), "stale comparison")
    log = p.preserve(root, c.json_bytes(comparison), "work")
    identity = c.fields(req, c.BATCH_IDENTITY)
    items, reviews, questions, inclusions, slots, finals, records, defects = [], [], [], [], {}, {}, {}, {}
    deliveries = {path.stem: p.preserve(root, path.read_bytes(), "work") for path in root.glob("delivery-*.json")}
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
            latest = p.load(home / "review.json") if "review" in refs else None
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
        answer = p.load(home / "answer.json")
        items.append(c.fields(fixed, ("target", "blind", "neutral_mapping")) | latest["b"]["output"]["rights"] | {
            "history": history, "comparison_sha256": log["sha256"], "fixed_answer": answer["fixed_answer"],
            "attestation": {"reporter_id": req["created_by"], "separate_conversations": True,
                            "answer_hidden_until_fixed": True, "statement": "WORK_PROCESS"}})
        reviews.append(latest["review"])
        questions.append(fixed["question"])
        inclusions.append(fixed["inclusion"])
    reasons = comparison.get("reasons", {})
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
                    "reviews.json": identity | {"format": "aut-reviews-2", "reviews": reviews, "created_at": created},
                    "evidence.json": identity | {"format": "aut-evidence-2", "items": items, "created_at": created, "support": proof,
                                      "quality_summary": result["quality_summary"]}}
        header = identity | {"format": "aut-content-2", "created_at": created, "support": support, "counts": totals,
                             "files": {k: c.file_record(c.json_bytes(v)) for k, v in payloads.items()}}
        raw = p.completion_zip({"manifest.json": header} | payloads)
        p.atomic(root / "completion.zip", raw)
        result["zip_sha256"] = c.sha(raw)
    result["batch_hold"] = bool(common)
    result["unproduced"] = counts["UNPRODUCED"]
    p.save(root / "result.json", result)
    p.save(root / "dispositions.json", {"format": "aut-dispositions-2", "slots": slots, "defects": defects, "reasons": reasons})
    p.save(root / "external-evidence.json", {"format": "aut-external-evidence-2", "binding": identity,
           "method": c.WORK_PROCESS, "comparison": log, "items": records, "final_records": finals,
           "support": support, "observation": run["observation"], "deliveries": deliveries})
    return result


def evidence(root, completion_id=None, readback=None):
    request = p.load(root / "run.json")["request"]
    result = p.load(root / "result.json")
    completion = None
    if result["counts"]["passed"]:
        c.require(w.DRIVE_ID.fullmatch(completion_id or "") and readback == (root / "completion.zip").read_bytes()
                  and c.sha(readback) == result["zip_sha256"], "completion read-back")
        completion = {"id": completion_id, **c.file_record(readback)}
    else:
        c.require(completion_id is None and readback is None, "zero passes")
    submission = c.fields(request, c.BATCH_IDENTITY) | {"format": "aut-drive-submission-2", "completion": completion,
                  "slots": p.load(root / "dispositions.json")["slots"], "fixed_at": c.now()}
    files = {"submission.json": c.json_bytes(submission)}
    for name, limit in (("result.json", 262144), ("dispositions.json", 4*c.MIB), ("external-evidence.json", 4*c.MIB)):
        files[name] = w.read_file(root / name, limit)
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


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("root", type=Path)
    parser.add_argument("step", choices=["start", "freeze", "seal", "review", "compare", "finish", "evidence", "confirm"])
    parser.add_argument("input", type=Path, nargs="?")
    parser.add_argument("--revision", type=int, default=1)
    parser.add_argument("--group", type=int)
    parser.add_argument("--completion-id")
    args = parser.parse_args()
    os.umask(0o077)
    root = args.root
    root.mkdir(parents=True, exist_ok=True)
    with (root / "lock").open("a") as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        if args.step == "start":
            data = p.load(args.input)
            commit = subprocess.check_output(["git", "rev-parse", "HEAD"], cwd=Path(__file__).parent, text=True).strip()
            return start(root, data["queue"], w.read_file(Path(data["support_path"])), data["observation"], commit)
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
