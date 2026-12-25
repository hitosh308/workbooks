"""Fixed review policy and identifiers for observations made by the coordinator."""

from pathlib import Path

import batch
import contract as c
import produce as p

POLICY = p.load(Path(__file__).with_name("rights-policy-chatgpt-consumer-2026-01-01.json"))
ERR02_SKILL = "e5a317b242593eb3cf123571e6500f82bdc9ab57"
LEGACY_QUALITY_CONTRACT = "aut018-rights-1"
QUALITY_CONTRACT = "aut018-rights-2"
VIEW_KINDS = ("TEXT", "TEXT_AND_IMAGE", "SEARCH", "NOTICE")


def issued_policy(request):
    if "quality_contract" in request:
        return request["quality_contract"]["policy"]
    return POLICY if request.get("skill_sha") == ERR02_SKILL else None


def position(row):
    return c.fields(row, ("url", "location"))


def position_id(prefix, row):
    return prefix + "-" + c.digest(position(row))[:32]


def viewed(row, kind, observations):
    fixed = position(row)
    ident = view_id(kind, row)
    return any(obs["id"] == ident and position(obs) == fixed for obs in observations)


def view_id(kind, row):
    identity = position(row)
    if "query" in row:
        identity["query"] = row["query"]
    return "view-" + kind + "-" + c.digest(identity)[:32]


def observe(data):
    """Stamp at a confirmed viewing/check operation, outside AI response JSON."""
    fields = {"url", "location"}
    c.require(batch.allowed_source_url(data.get("url")) and c.text(data.get("location")), "observation identity")
    if "kind" in data:
        kind = data["kind"]
        c.require(kind in VIEW_KINDS, "unknown viewing operation")
        fields.add("kind")
        if kind == "SEARCH" or kind != "NOTICE" and "query" in data:
            fields.add("query")
            c.require(c.text(data.get("query")), "search requires the observed query")
        c.require(data.keys() == fields, "unexpected viewing evidence field")
        ident = view_id(kind, data)
    else:
        c.require(data.keys() == fields | {"id"}, "unexpected observation field")
        ident = data["id"]
        c.require(c.text(ident) and not ident.startswith("view-"), "observation identifier")
    observation = {"id": ident, **position(data), "opened_at": c.now()}
    if data.get("kind") in ("TEXT", "TEXT_AND_IMAGE") and "query" not in data:
        return {"observation": observation, "candidate_id": position_id("item", data)}
    return {"observation": observation}


def rights_location(number, revision):
    return f"output-rights:P{number:04}:r{revision}"


def rights_input(record, number, policy):
    author = record["author"]
    return {
        "policy": policy,
        "production": author.get("production"),
        "author_context_id": author["context_id"],
        "author_output_sha256": c.digest(author["output"]),
        "rights_location": rights_location(number, record["revision"]),
    }


def rights_issues(fixed, claims, access):
    issues = []
    policy = fixed["policy"]
    production = fixed["production"]
    if (not isinstance(production, dict) or production.get("service") != policy["service"]
            or production.get("account_terms") != policy["id"]
            or production.get("collection") != "TERMS_COMPLIANT_CHATGPT"):
        issues.append("AI_SERVICE_RIGHTS_UNCONFIRMED")
    if (not isinstance(production, dict) or production.get("context_id") != fixed["author_context_id"]
            or production.get("method") != "NEW_FROM_FIXED_PLAN" or not c.text(production.get("basis"))
            or not isinstance(production.get("outputs"), dict)
            or production["outputs"].get(fixed["rights_location"]) != fixed["author_output_sha256"]):
        issues.append("ITEM_PRODUCTION_RIGHTS_UNCONFIRMED")
    claim = claims["authorship_rights"]
    if claim["status"] != "PERMITTED":
        issues.append("ITEM_PRODUCTION_RIGHTS_UNCONFIRMED")
    if not any(row["id"] == fixed["rights_location"] and row["location"] == fixed["rights_location"]
               and row["url"] == policy["sources"]["policy-terms"]["url"]
               and row["opened_at"] == claims["rights_checked_at"] for row in access):
        issues.append("MEASURED_TIME_MISSING_OR_MISMATCH")
    return list(dict.fromkeys(issues))


def attest_author(event, output, revision, receipt):
    """Bind an observed account/production attestation to the unmodified response."""
    c.require(receipt.keys() == {"service", "account_terms", "collection", "method", "basis"}
              and all(map(c.text, receipt.values())) and c.text(event.get("context_id")), "production observation")
    c.instant(event["received_at"])
    return receipt | {
        "context_id": event["context_id"],
        "outputs": {rights_location(int(number), revision): c.digest(draft) for number, draft in output.items()
                    if number.isascii() and number.isdigit() and 1 <= int(number) <= 500},
    }
