"""08D authoring, blind answer, evidence, and final duplicate checks."""

import uuid

import batch
import contract as c
import produce as p
from aut017_input import Capacity, JSON_LIMIT, s050, schema, within

STATUSES = {"PASS", "FAIL", "NOT_CHECKED"}


class UntrustedReview(ValueError):
    pass


class WorkerUnavailable(ValueError):
    pass


def check_shape(value, keys, error):
    c.require(isinstance(value, dict) and value.keys() == set(keys), error)


def project(request, slot, draft):
    fmt, allocation = slot["format"], slot["allocation"]
    check_shape(draft, c.CONTENT_FIELDS, "S050 draft shape")
    number = slot["number"]
    question = draft | {"local_id": f"P{number:04}", "version_no": 1, "certification": request["certification"]}
    schema("content/import.schema.json#/$defs/question", question)
    c.require(draft["question_type"] == fmt["question_type"] and draft["media"] == []
              and draft["knowledge"] == allocation["knowledge_code"] and draft["difficulty"] == allocation["difficulty"]
              and draft["required_selection_count"] == fmt["required_selection_count"], "question outside fixed plan")
    choices = draft["choices"]
    correct = sum(row["is_correct"] is True for row in choices)
    c.require(len(choices) == fmt["choice_count"] == len({row["code"] for row in choices})
              and fmt["correct_count"]["min"] <= correct <= fmt["correct_count"]["max"], "choice count or answer count")
    expected = {(row["source_code"], row["reference_location"]) for row in allocation["evidence"]}
    refs = draft["sources"]
    c.require(any(row["purpose"] in ("ANSWER", "EXPLANATION") for row in refs)
              and all((row["code"], row["reference_location"]) in expected for row in refs), "source outside fixed allocation")
    c.require(all("\0" not in value for value in (draft["body"], draft["explanation"], *(
        row[key] for row in choices for key in ("body", "explanation")
    ))), "invalid question text")
    s050("question", c.json_bytes(question))
    return question, {"question": question["local_id"], "version_no": 1, "certification": request["certification"],
                      "exam": request["exam"], "domains": allocation["domain_codes"], "sort_order": number}


def blind_input(question):
    mapping = [{"id": "C-" + uuid.uuid4().hex, "code": row["code"]} for row in question["choices"]]
    blind = c.fields(question, ("body", "question_type", "required_selection_count")) | {
        "question_id": "Q-" + uuid.uuid4().hex,
        "choices": [{"id": ident["id"], "body": row["body"]} for ident, row in zip(mapping, question["choices"])],
    }
    return blind, mapping


def seal(blind, envelope):
    answer = envelope["output"]
    check_shape(answer, ("question_id", "ids", "concerns"), "independent answer fields")
    ids = answer["ids"]
    c.require(answer["question_id"] == blind["question_id"] and isinstance(ids, list)
              and all(isinstance(ident, str) for ident in ids) and len(ids) == len(set(ids))
              and set(ids) <= {row["id"] for row in blind["choices"]}
              and isinstance(answer["concerns"], list) and all(map(c.text, answer["concerns"])),
              "independent answer binding")
    return {"input": blind, "response": envelope, "sha256": c.digest(envelope), "fixed_at": c.now()}


def valid_review(review):
    check_shape(review, (*batch.REVIEW_FIELDS, "rights"), "quality response fields")
    rows = review["checks"]
    c.require(isinstance(rows, list) and len(rows) == len(batch.CHECKS), "eight required quality checks")
    for row in rows:
        check_shape(row, ("check_code", "result", "findings", "evidence"), "quality check fields")
        c.require(row["result"] in STATUSES, "unknown quality check status")
    c.require({row["check_code"] for row in rows} == batch.CHECKS and batch.review_text_valid(review), "quality evidence")
    c.require(isinstance(review["major_defects"], list) and len(review["major_defects"]) <= 100,
              "major defects shape")
    for issue in review["major_defects"]:
        check_shape(issue, ("id", "scope", "reason"), "major defect fields")
        c.code(issue["id"])
        c.require(issue["scope"] in ("ITEM", "BATCH") and c.text(issue["reason"])
                  and len(issue["reason"]) <= 12000, "major defect evidence")


def publisher_scope(worker, references, catalog, observed):
    for index, ref in enumerate(references, 1):
        if ref["status"] in ("UNVERIFIED", "UNAVAILABLE"):
            observed.append({"reference": index, "fixed": ref, "observed": ref["status"]})
            continue
        source = c.fields(catalog[ref["source_code"]], ("code", "title", "publisher", "url"))
        payload = {"reference": index, "fixed": ref, "source": source}
        event = worker.call("official_inventory", payload)
        output = event["output"]
        check_shape(output, ("status", "range", "complete", "method", "basis", "documents", "item_ids"), "official inventory fields")
        c.require(output["status"] in ("PUBLISHED", "NOT_PUBLISHED", "UNVERIFIED", "UNAVAILABLE")
                  and all(c.text(output[key]) for key in ("range", "method", "basis"))
                  and isinstance(output["documents"], list) and isinstance(output["item_ids"], list),
                  "official inventory evidence")
        for doc in output["documents"]:
            check_shape(doc, ("url", "location"), "publisher document fields")
            c.require(batch.allowed_source_url(doc["url"]) and c.text(doc["location"]), "publisher document evidence")
        ids = output["item_ids"]
        for ident in ids:
            c.code(ident)
        c.require(len(ids) == len(set(ids)), "duplicate official item identifier")
        status = output["status"]
        observed_urls = set(event.get("publisher_urls", []))
        reported_urls = {doc["url"] for doc in output["documents"]}
        checked = (output["complete"] is True and reported_urls <= observed_urls and status == ref["status"] and status in ("PUBLISHED", "NOT_PUBLISHED")
                   and any(doc["url"] == source["url"] for doc in output["documents"])
                   and bool(ids) == (status == "PUBLISHED"))
        observed.append(payload | {"event": event, "observed": status, "confirmed": checked})


class Worker:
    """The adapter must return the provider's actual fresh context ID and isolation attestation."""

    def __init__(self, invoke, simulated):
        self.invoke = invoke
        self.simulated = simulated
        self.contexts = set()

    def call(self, role, payload):
        sent = c.now()
        within(len(c.json_bytes(payload)) <= JSON_LIMIT, f"{role}: input exceeds capacity")
        response = self.invoke(role, payload)
        received = c.now()
        within(len(c.json_bytes(response)) <= JSON_LIMIT, f"{role}: response exceeds capacity")
        try:
            keys = {"context_id", "model", "fresh_context", "simulated", "output"}
            if role in ("official_inventory", "compare"):
                keys.add("publisher_urls")
            check_shape(response, keys, "worker envelope")
            urls = response.get("publisher_urls", [])
            c.require(isinstance(urls, list) and all(batch.allowed_source_url(url) for url in urls),
                      "invalid publisher access evidence")
            ident = response["context_id"]
            c.require(c.text(ident) and len(ident) <= 255 and ident.casefold() not in self.contexts
                      and (response["model"] is None or c.text(response["model"]))
                      and response["fresh_context"] is True and response["simulated"] is self.simulated,
                      "worker context reuse or isolation missing")
        except (TypeError, ValueError) as error:
            raise UntrustedReview(str(error)) from error
        self.contexts.add(ident.casefold())
        return response | {"sent_at": sent, "received_at": received, "input_sha256": c.digest(payload)}


def run_revision(worker, home, request, slot, catalog, revision, previous=None):
    author_input = c.fields(request, ("certification", "exam")) | {
        "slot": slot, "sources": [catalog[code] for code in dict.fromkeys(
            row["source_code"] for row in slot["allocation"]["evidence"]
        )],
    }
    if previous:
        # Only the authoring/quality findings travel back. Official text and comparison input never do.
        author_input["revision"] = {"draft": previous["author"]["output"], "reason": previous["reason"],
                                    "findings": previous.get("revision_findings", [])}
    record = {"revision": revision}
    try:
        record["author"] = worker.call("author", author_input)
    except WorkerUnavailable as error:
        return record | {"state": "UNPRODUCED", "reason": str(error)}
    draft = record["author"]["output"]
    try:
        question, inclusion = project(request, slot, draft)
    except Capacity as error:
        return record | {"state": "HELD", "reason": str(error)}
    except (KeyError, TypeError, ValueError) as error:
        return record | {"state": "FAIL", "reason": str(error)}
    record.update(question=question, inclusion=inclusion, question_sha256=c.digest(question), fixed_at=c.now())
    if previous and previous.get("question_sha256") == record["question_sha256"]:
        return record | {"state": "FAIL", "reason": "revision did not change the question"}
    blind, mapping = blind_input(question)
    record.update(blind=blind, mapping=mapping)
    home.mkdir(parents=True, exist_ok=True)
    p.save(home / "fixed.json", record)
    try:
        answer = worker.call("solve", blind)
        sealed = seal(blind, answer)
    except WorkerUnavailable as error:
        return record | {"state": "HELD", "reason": str(error)}
    except (KeyError, TypeError, ValueError) as error:
        if isinstance(error, Capacity):
            raise
        return record | {"state": "HELD", "reason": f"independent answer: {error}", "untrusted": True}
    p.save(home / "answer.json", sealed)
    # No correct answer or explanation leaves the controller before this atomic write.
    release = {
        "answer_sha256": sealed["sha256"], "disclosed_at": c.now(), "explanation": question["explanation"],
        "choices": [{"id": ident["id"]} | c.fields(row, ("is_correct", "explanation"))
                    for ident, row in zip(mapping, question["choices"])],
    }
    review_input = c.fields(request, ("certification", "exam")) | {
        "blind": blind, "answer": sealed["response"]["output"], "disclosure": release, "slot": slot,
        "sources": question["sources"], "source_catalog": author_input["sources"], "checks": sorted(batch.CHECKS),
        "review_started_at": c.now(),
    }
    record.update(answer=sealed, disclosure=release)
    p.save(home / "disclosure.json", release)
    try:
        event = worker.call("review", review_input)
        record["review"] = event
        valid_review(event["output"])
    except WorkerUnavailable as error:
        return record | {"state": "HELD", "reason": str(error)}
    except (KeyError, TypeError, ValueError) as error:
        if isinstance(error, Capacity):
            raise
        return record | {"state": "HELD", "reason": f"quality evidence: {error}", "untrusted": True}

    review = event["output"]
    rights = batch.source_issues(question, review["rights"], record["fixed_at"], event["received_at"],
                                 {key: row["url"] for key, row in catalog.items()})
    expected = {row["id"] for row in release["choices"] if row["is_correct"]}
    mismatch = set(answer["output"]["ids"]) != expected
    defects = review["major_defects"].copy()
    if mismatch:
        defects.append({"id": "AUT017-answer-mismatch", "scope": "ITEM", "reason": "independent answer mismatch"})
    record.update(defects=defects, answer_agrees=not mismatch, source_issues=rights)
    failed = [row for row in review["checks"] if row["result"] == "FAIL"]
    unchecked = [row["check_code"] for row in review["checks"] if row["result"] == "NOT_CHECKED"]
    if mismatch or failed or defects:
        # The reviewer provides author-facing findings only in the quality phase, with no official question text.
        return record | {"state": "FAIL", "reason": "independent answer mismatch" if mismatch else "mandatory defect",
                         "revision_findings": [row["findings"] for row in failed]}
    if unchecked or rights or answer["output"]["concerns"]:
        return record | {"state": "HELD", "reason": "quality unconfirmed: " + ", ".join(
            [*unchecked, *rights, *(["independent concerns"] if answer["output"]["concerns"] else [])])}
    return record | {"state": "PASS", "reason": None}


class Population:
    def __init__(self, rows):
        self.rows = {
            key: c.fields(row, ("body", "knowledge", "learning_goal")) | {
                "choices": [c.fields(choice, ("body",)) for choice in row["choices"]]
            } for key, row in rows.items()
        }
        self.keys = {key: c.normalized(row["body"], row["choices"]) for key, row in self.rows.items()}
        self.features = {key: (batch.grams(body), batch.grams(" ".join(choices)))
                         for key, (body, choices) in self.keys.items()}
        self.hashes = {key: c.digest(row) for key, row in self.rows.items()}

    def extend(self, rows):
        added = Population(rows)
        self.rows.update(added.rows)
        self.keys.update(added.keys)
        self.features.update(added.features)
        self.hashes.update(added.hashes)

    def candidates(self, key, local):
        body, choices = local.features[key]
        row = local.rows[key]
        matches = {}
        for population in (self, local):
            for ident, (other_body, other_choices) in population.features.items():
                if key == ident:
                    continue
                exact = local.keys[key] == population.keys[ident]
                if exact or batch.similar(body, other_body) or batch.similar(choices, other_choices) or any(
                    row.get(field) is not None and row[field] == population.rows[ident].get(field)
                    for field in ("knowledge", "learning_goal")
                ):
                    matches[ident] = "EXACT" if exact else "SIMILAR"
        return matches


def compare(worker, key, shared, local, official, matches):
    if "EXACT" in matches.values():
        return {"matches": matches, "state": "FAIL", "reason": "mechanical duplicate"}
    published = [row for row in official if row["observed"] == "PUBLISHED"]
    if not matches and not published:
        return {"matches": matches, "state": "PASS", "reason": None}
    data = {
        "target": local.rows[key], "official": published,
        "candidates": {ident: shared.rows[ident] if ident in shared.rows else local.rows[ident] for ident in matches},
    }
    try:
        event = worker.call("compare", data)
    except WorkerUnavailable as error:
        return {"matches": matches, "state": "HELD", "reason": str(error)}
    record = {"matches": matches, "event": event}
    try:
        output = event["output"]
        check_shape(output, ("semantic", "official"), "comparison fields")
        c.require(output["semantic"].keys() == matches.keys(), "semantic candidate coverage")
        verdicts = []
        for item in output["semantic"].values():
            check_shape(item, ("result", "goal", "conditions", "basis", "distractors"), "semantic verdict fields")
            c.require(all(c.text(item[key]) for key in ("goal", "conditions", "basis", "distractors")),
                      "semantic comparison rationale")
            verdicts.append(item["result"])
        c.require(output["official"].keys() == {str(row["reference"]) for row in published}, "official reference coverage")
        for ref in published:
            official_check(ref, output["official"][str(ref["reference"])], set(event["publisher_urls"]), verdicts)
        c.require(all(result in {"CLEAR", "FOUND", "NOT_CHECKED"} for result in verdicts), "comparison status")
    except (KeyError, TypeError, AttributeError, ValueError) as error:
        return record | {"state": "HELD", "reason": f"comparison unconfirmed: {error}"}
    if "FOUND" in verdicts:
        return record | {"state": "FAIL", "reason": "semantic or official duplicate"}
    if "NOT_CHECKED" in verdicts:
        return record | {"state": "HELD", "reason": "comparison unconfirmed"}
    return record | {"state": "PASS", "reason": None}


def official_check(ref, entry, accessed, verdicts):
    check_shape(entry, ("method", "range", "selected", "excluded"), "official comparison fields")
    c.require(c.text(entry["method"]) and c.text(entry["range"]), "official method or range missing")
    mode = ref["fixed"]["verification_mode"]
    selected, excluded = entry["selected"], entry["excluded"]
    ids = set(ref["event"]["output"]["item_ids"])
    c.require(isinstance(selected, dict) and isinstance(excluded, dict)
              and not selected.keys() & excluded.keys() and selected.keys() | excluded.keys() == ids
              and (mode != "ALL" or not excluded) and all(map(c.text, excluded.values())), "official item coverage")
    documents = {row["url"] for row in ref["event"]["output"]["documents"]}
    for item in selected.values():
        check_shape(item, ("url", "location", "result", "basis"), "official comparison result fields")
        c.require(item["url"] in documents & accessed and c.text(item["location"]) and c.text(item["basis"]),
                  "official problem location missing")
        verdicts.append(item["result"])
