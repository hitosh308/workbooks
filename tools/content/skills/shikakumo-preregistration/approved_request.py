"""Verify the AUT-016-B originals before using the shared AUT-012 production stages."""
import re
from pathlib import Path

import contract as c

FORMAT = c.APPROVED_REQUEST
QUEUE = "aut-drive-queue-3"
RULE = "AUT012-PRE-1.0"
IDENTITY = ("environment", "certification", "exam", "rule_version", "approval_ref", "skill_commit")
LAUNCH = ("environment", "generation", "request_sha256", "created_by", "skill_commit")
SLOT = ("knowledge", "domains", "difficulty", "choice_count", "learning_goal", "syllabus_ids")


def verify_request(request, launch):
    issued = {key: value for key, value in request.items() if key not in {"attempt_id", "package_id"}}
    c.require(issued.keys() == set(IDENTITY) | {
        "format", "plan", "evidence_policy", "official_sha256", "approval_sha256", "production_ref",
        "prepared_at", "request_id", "generation", "run_id", "created_by", "requested", "conditions",
        "support", "completion_folder_id", "evidence_folder_id", "request_sha256",
    } and issued["format"] == FORMAT and issued["environment"] == "staging"
        and issued["rule_version"] == RULE and isinstance(launch, dict)
        and launch == c.fields(issued, LAUNCH)
        and re.fullmatch(r"[a-f0-9]{40}", issued["skill_commit"])
        and re.fullmatch(r"run-[a-f0-9]{32}", issued["run_id"])
        and issued["request_sha256"] == c.digest({k: v for k, v in issued.items() if k != "request_sha256"}),
        "approved request or launch binding")
    for key in ("request_id", "generation", "created_by", "certification", "exam", "approval_ref"):
        c.code(issued[key])
    for key in ("certification", "approval_ref"):
        c.require(re.fullmatch(r"[A-Za-z][A-Za-z0-9_-]{0,63}", issued[key]), "approval code")
    c.require(isinstance(issued["conditions"], str), "issued conditions")


def verify_original(request, raw, checks):
    reference = request["production_ref"]
    c.require(reference.keys() == {"sha256", "sheet_version"} and c.sha(raw) == reference["sha256"]
              and (reference["sheet_version"] is None
                   or re.fullmatch(r"[0-9]+", reference["sheet_version"])), "fixed production original")
    snapshot = c.parse(raw)
    c.require(snapshot.keys() == {"profile_id", "allocation", "original", "approval", "official_index"}
              and "version" not in snapshot["original"], "fixed production original")
    approval = snapshot["approval"]
    c.require(c.digest(approval) == request["approval_sha256"]
              and c.fields(approval, IDENTITY) == c.fields(request, IDENTITY)
              and approval["enabled"] is True and approval["media"] == "NONE"
              and approval["masters"] == "EXISTING_ONLY"
              and isinstance(approval["required_checks"], list)
              and sorted(approval["required_checks"]) == sorted(checks), "fixed approval identity or policy")
    prepared = c.instant(request["prepared_at"])
    c.require(c.instant(approval["starts_at"]) <= prepared
              and (approval["stops_at"] is None or prepared < c.instant(approval["stops_at"])),
              "approval issuance window")
    c.require(request["evidence_policy"] == {"rule": c.EVIDENCE_RULE, "method": c.WORK_PROCESS,
              **c.fields(approval, ("official_mode", "official_index_sha256"))}, "official approval policy")
    return snapshot


def official_population(request, index, originals):
    policy = request["evidence_policy"]
    public = policy["official_mode"] == c.PUBLIC_REFERENCE
    c.require(policy["official_mode"] in {c.PUBLIC_REFERENCE, "RETAINED_ORIGINAL"}
              and index["format"] == ("aut-official-public-reference-1" if public else "aut-official-example-index-1")
              and index["status"] == "VERIFIED" and c.digest(index) == policy["official_index_sha256"]
              and c.fields(index, ("certification", "exam")) == c.fields(request, ("certification", "exam"))
              and c.instant(index["acquired_at"]) <= c.instant(request["prepared_at"])
              and index["sources"] and 0 <= index["count"] <= 500, "approved official index")
    rows = {}
    for source in index["sources"]:
        if public:
            c.require(source["result"] == "REFERENCE_PERMITTED"
                      and c.instant(source["checked_at"]) <= c.instant(index["acquired_at"]),
                      "official public reference")
        else:
            sha = source["sha256"]
            size = source["size"]
            c.require(originals is not None and re.fullmatch(r"[a-f0-9]{64}", sha)
                      and source["original"] == "sha-" + sha and 0 < size <= 32 * c.MIB,
                      "official retained original")
            with (Path(originals) / ("aut-official-original-" + sha)).open("rb") as handle:
                raw = handle.read(size + 1)
            c.require(len(raw) == size and c.sha(raw) == sha, "official retained original bytes")
        c.require(source["count"] == len(source["examples"]), "official source count")
        for example in source["examples"]:
            ident = c.code(example["id"])
            c.require(ident not in rows, "repeated official example")
            if public:
                rows[ident] = None
            else:
                projection = c.fields(example, ("id", "revision", "body"))
                projection["choices"] = [{"body": body} for body in example["choices"]]
                rows[ident] = projection | {"sha256": c.digest(projection)}
    c.require(index["count"] == len(rows), "official example count")
    if public:
        return index
    return {"format": "aut-comparison-population-1", "population": "official_examples",
            **c.fields(index, ("certification", "exam", "basis", "acquired_at")),
            "rows": [rows[key] for key in sorted(rows)]}


def verify_plan(request, snapshot, authoring, coverage):
    """Replay QueueProfile::plan against the selected allocation and pinned coverage."""
    pair = c.fields(request, ("certification", "exam"))

    def in_scope(row):
        return all(row.get(key) == value for key, value in pair.items())

    def populated_rows(rows):
        return (row for row in rows[1:] if any(cell != "" for cell in row))

    original = snapshot["original"]
    profile = snapshot["profile_id"]
    c.require([row for row in populated_rows(original["profiles"]) if row[1:3] == list(pair.values()) and row[5]]
              == [[profile, *pair.values(), "SINGLE_CHOICE", 4, True, 50]], "fixed profile scope")
    allocation = snapshot["allocation"]
    rows = [
        dict(zip(SLOT + ("weight",), (knowledge, c.parse(domains.encode()), difficulty, 4,
                                      goal, c.parse(syllabus.encode()), weight)))
        for ident, knowledge, domains, difficulty, goal, syllabus, weight in populated_rows(original["allocations"])
        if ident == profile
    ]

    def unordered_lists(row):
        return row | {key: sorted(row[key]) for key in ("domains", "syllabus_ids")}

    c.require(0 < len(allocation) <= 100 and list(map(unordered_lists, allocation)) == list(map(unordered_lists, rows))
              and all(type(row["weight"]) is int and 1 <= row["weight"] <= 100 for row in allocation),
              "fixed allocation")
    c.require(any(row["code"] == pair["certification"] for row in authoring["certifications"])
              and sum(row["certification"] == pair["certification"] and row["code"] == pair["exam"]
                      for row in authoring["exam_versions"]) == 1, "authoring scope")
    domains = {row["code"] for row in authoring["exam_domains"] if in_scope(row)}
    knowledge = {row["code"] for row in authoring["knowledge_items"]}
    counts = {row["knowledge"]: row["active_inclusions"] for row in coverage["exam_knowledge"] if in_scope(row)}
    links = {(row["domain"], row["knowledge"]) for row in coverage["domain_knowledge"] if in_scope(row)}
    c.require(all(row["knowledge"] in counts and row["knowledge"] in knowledge and set(row["domains"]) <= domains
                  and all((domain, row["knowledge"]) in links for domain in row["domains"]) for row in allocation),
              "fixed allocation scope")
    weights = [row["weight"] for row in allocation]
    total = sum(weights)
    scores = [0] * len(weights)
    plan = {}
    for number in range(1, 51):
        scores = [score + weight for score, weight in zip(scores, weights)]
        best = max(range(len(scores)), key=lambda i: (scores[i], -counts[allocation[i]["knowledge"]]))
        scores[best] -= total
        counts[allocation[best]["knowledge"]] += 1
        plan[f"P{number:04}"] = c.fields(allocation[best], SLOT) | {"sort_order": number, "practice_only": False}
    c.require(c.digest(plan) == c.digest(request["plan"]), "issued allocation differs from the fixed plan")
