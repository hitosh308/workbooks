"""08D authoring, blind answer, evidence, and final duplicate checks."""

import re
import uuid

import batch
import aut017_contract as contracts
import aut017_evidence as evidence
import contract as c
from aut017_input import Capacity, PNG_REQUIRED, schema, validate_markdown
import aut017_media as media
from aut017_media import review_images
import aut017_groups as groups

class UntrustedReview(ValueError):
    pass


def check_shape(value, keys, error):
    c.require(isinstance(value, dict) and value.keys() == set(keys), error)


def project(request, slot, draft, shared=False):
    fmt, allocation = slot["format"], slot["allocation"]
    check_shape(draft, c.CONTENT_FIELDS, "S050 draft shape")
    number = slot["number"]
    question = draft | {"local_id": f"P{number:04}", "version_no": 1, "certification": request["certification"]}
    schema("content/import.schema.json#/$defs/question", question)
    c.require(draft["question_type"] == fmt["question_type"] and bool(draft["media"] or shared) == (fmt.get("media") == PNG_REQUIRED)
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
    validate_markdown(question)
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
    error = next(contracts.violations(contracts.solve_schema(blind), envelope["output"]), None)
    c.require(error is None, "independent answer binding")
    return {"input": blind, "response": envelope, "sha256": c.digest(envelope), "fixed_at": c.now()}


def valid_review(review, has_images=False, grouped=False, fixed_rights=False):
    extra_fields = ("images_seen",) if has_images else ()
    if fixed_rights:
        extra_fields += ("rights_assessment",)
    check_shape(review, (*batch.REVIEW_FIELDS, "rights", *extra_fields), "quality response fields")
    required = batch.CHECKS | media.CHECKS if has_images else batch.CHECKS
    if grouped:
        required = required | groups.CHECKS
    rows = review["checks"]
    c.require(isinstance(rows, list) and len(rows) == len(required), "required quality checks")
    for row in rows:
        check_shape(row, ("check_code", "result", "findings", "evidence"), "quality check fields")
        c.require(row["result"] in contracts.CHECK_RESULTS, "unknown quality check status")
    c.require({row["check_code"] for row in rows} == required and batch.review_text_valid(review), "quality evidence")
    c.require(isinstance(review["major_defects"], list) and len(review["major_defects"]) <= 100,
              "major defects shape")
    for issue in review["major_defects"]:
        check_shape(issue, ("id", "scope", "reason"), "major defect fields")
        c.code(issue["id"])
        c.require(issue["scope"] in ("ITEM", "BATCH") and c.text(issue["reason"])
                  and len(issue["reason"]) <= 12000, "major defect evidence")


def observed_accesses(event):
    """Use observations recorded by the tool caller, never timestamps supplied by a model."""
    accesses = event.get("observations", [])
    c.require(isinstance(accesses, list), "source observations must be a list")
    seen = set()
    for row in accesses:
        c.require(isinstance(row, dict) and batch.source_time(row.get("opened_at"), event["received_at"],
                                                              event["sent_at"]),
                  "MEASURED_TIME_MISSING_OR_MISMATCH")
        check_shape(row, ("id", "url", "location", "opened_at"), "source access fields")
        c.require(c.text(row["id"]) and row["id"] not in seen and batch.allowed_source_url(row["url"])
                  and c.text(row["location"]), "source access identity")
        seen.add(row["id"])
    return accesses


def official_inputs(references, catalog):
    return {str(index): {"fixed": ref,
                         "source": c.fields(catalog.get(ref.get("source_code"), {}), ("code", "title", "publisher", "url"))}
            for index, ref in enumerate(references, 1)}


def preflight_issues(ref, row, accesses):
    fixed, source = ref["fixed"], ref["source"]
    plan = fixed.get("viewing_plan")
    published = fixed["status"] == "PUBLISHED"
    if "UNAVAILABLE" in (fixed["status"], row["status"]):
        return ["OFFICIAL_ACCESS_UNAVAILABLE"]
    if fixed["status"] == "UNVERIFIED" or published and not plan:
        return ["OFFICIAL_SCOPE_INSUFFICIENT"]
    plan = plan or {"entry_location": fixed["scope"]}
    issues = []
    entry = {"url": source["url"], "location": plan["entry_location"]}
    if not evidence.viewed(entry, "NOTICE", accesses):
        issues.append("OFFICIAL_ACCESS_UNAVAILABLE")
    if row["complete"] is not True or row["range"] != fixed["scope"]:
        issues.append("OFFICIAL_SCOPE_INSUFFICIENT")
    if published and fixed["verification_mode"] == "ALL":
        expected = plan.get("items", {})
        locations = {(item["url"], item["location"]) for item in expected.values()}
        if (not expected or plan.get("searches") or row["items"].keys() != expected.keys()
                or len(locations) != len(expected) or plan.get("item_count") != len(expected)):
            issues.append("OFFICIAL_SCOPE_INSUFFICIENT")
        for ident, item in expected.items():
            if row["items"].get(ident) != evidence.position(item):
                if ident in row["items"]:
                    issues.append("REFERENCE_POSITION_MISMATCH")
            elif not evidence.viewed(item, item["view"], accesses):
                issues.append("OFFICIAL_SCOPE_INSUFFICIENT")
    elif published:
        if not plan.get("searches") or plan.get("items") or "item_count" in plan or any(
            not evidence.viewed(probe, "SEARCH", accesses) or not evidence.viewed(probe, probe["view"], accesses)
            for probe in plan.get("searches", [])
        ) or row["items"]:
            issues.append("OFFICIAL_SCOPE_INSUFFICIENT")
    return list(dict.fromkeys(issues))


def official_scope(requested, event, *, strict=False):
    c.require(event["output"].keys() == requested.keys(), "official reference coverage")
    accesses = observed_accesses(event)
    opened = {row["url"] for row in accesses}
    result = {}
    for ident, ref in requested.items():
        fixed = ref["fixed"]
        row = event["output"][ident]
        check_shape(row, ("status", "complete", "range", "method", "basis", "items"), "official scope response")
        c.require(row["status"] in contracts.OFFICIAL_STATUSES
                  and all(c.text(row[k]) for k in ("range", "method", "basis"))
                  and isinstance(row["items"], dict), "official scope evidence")
        all_items = fixed.get("verification_mode") == "ALL"
        issues = preflight_issues(ref, row, accesses) if strict or "viewing_plan" in fixed else []
        for item_id, item in row["items"].items():
            c.code(item_id)
            check_shape(item, ("url", "location"), "official item identity")
            if (item["url"], item["location"]) not in {(obs["url"], obs["location"]) for obs in accesses}:
                issues.append("REFERENCE_POSITION_MISMATCH")
        confirmed = (row["status"] == fixed["status"] and row["status"] in ("PUBLISHED", "NOT_PUBLISHED")
                     and row["complete"] is True and ref["source"].get("url") in opened
                     and bool(row["items"]) == all_items and not issues)
        result[ident] = ref | {"scope": row, "confirmed": confirmed}
        if not confirmed:
            result[ident]["issues"] = list(dict.fromkeys(issues or ["OFFICIAL_SCOPE_INSUFFICIENT"]))
    return result


def author_input(request, slot, catalog, previous):
    data = c.fields(request, ("certification", "exam")) | {
        "slot": slot, "sources": [catalog[code] for code in dict.fromkeys(
            row["source_code"] for row in slot["allocation"]["evidence"]
        )],
    }
    if previous:
        # Keep comparison originals and official materials outside the author's context.
        data["revision"] = {"draft": previous.get("author", {}).get("output"), "reason": previous["reason"],
                            "findings": previous.get("revision_findings", [])}
    return data


def freeze(request, slot, revision, event, previous, attempt=None, store=None):
    record = {"revision": revision, "author": event}
    try:
        authored = event["output"]
        figures = []
        group = slot.get("group")
        shared = None
        question_draft = authored
        if group:
            shared = groups.freeze(authored["shared_material"], attempt, group, revision, store)
            question_draft = {key: value for key, value in authored.items() if key != "shared_material"}
        if "figures" in question_draft:
            check_shape(question_draft, (*c.CONTENT_FIELDS, "figures"), "S050 draft and figures shape")
            draft, figures, images = media.freeze(question_draft, attempt, slot["number"], revision)
        else:
            draft = question_draft
        question, inclusion = project(request, slot, draft, shared and shared["media"])
        if figures:
            visible, _ = media.presentation(question, figures, shared_visible=bool(shared and shared["figures"]))
            for name, png in images.items():
                store(name, png)
    except Capacity as error:
        return record | {"state": "HELD", "reason": str(error)}
    except (KeyError, TypeError, ValueError, OSError) as error:
        return record | {"state": "FAIL", "reason": str(error)}
    record.update(question=question, inclusion=inclusion, question_sha256=c.digest(question), fixed_at=c.now())
    if figures:
        record["figures"] = figures
    record["blind"], record["mapping"] = blind_input(question)
    if figures:
        record["blind"]["images"] = visible
    if shared:
        record["shared_material"] = shared
        record["blind"]["shared_material"] = {
            "body": shared["body"], "sha256": groups.digest(shared),
        }
        if shared["figures"]:
            record["blind"].setdefault("images", []).extend(groups.images(shared))
    if previous and not shared and (previous.get("question_sha256") == record["question_sha256"]
                     or figures and previous["author"]["output"] == authored):
        record.pop("blind")
        record.pop("mapping")
        return record | {"state": "FAIL", "reason": "revision did not change the question"}
    return record


def disclose(record):
    question, sealed = record["question"], record["answer"]
    disclosure = {
        "answer_sha256": sealed["sha256"], "disclosed_at": c.now(), "explanation": question["explanation"],
        "choices": [{"id": ident["id"]} | c.fields(row, ("is_correct", "explanation"))
                    for ident, row in zip(record["mapping"], question["choices"])],
    }
    if "figures" in record:
        _, disclosure["images"] = media.presentation(
            question, record["figures"], shared_visible=bool(record.get("shared_material", {}).get("figures")),
        )
    return disclosure


def review_input(record, request, slot, catalog, peers=None):
    question = record["question"]
    grouped = "shared_material" in record
    checks = batch.CHECKS | media.CHECKS if groups.figures(record) else batch.CHECKS
    if grouped:
        checks = checks | groups.CHECKS
    return c.fields(request, ("certification", "exam")) | {
        "blind": record["blind"], "answer": record["answer"]["response"]["output"],
        "disclosure": record["disclosure"], "slot": slot, "sources": question["sources"],
        "source_catalog": [catalog[key] for key in dict.fromkeys(row["code"] for row in question["sources"])],
        "checks": sorted(checks),
    } | ({"figures": record["author"]["output"]["figures"],
          "media_assets": [figure["asset"] for figure in record["figures"]]} if question["media"] else {}) | (
        {"group_review": peers, "shared_material": record["shared_material"],
         "shared_source": record["author"]["output"]["shared_material"]} if grouped else {})


def evaluate_review(record, event, catalog, prompt=None):
    record["review"] = event
    review = event["output"]
    has_images = bool(groups.figures(record))
    try:
        valid_review(review, has_images, "shared_material" in record,
                     bool(prompt and "production_rights" in prompt))
    except (KeyError, TypeError, ValueError) as error:
        if "shared_material" not in record:
            raise
        return record | {"state": "HELD", "reason": str(error)}
    if has_images and not media.seen(review_images(prompt or record), review):
        return record | {"state": "HELD", "reason": "quality reviewer could not view every fixed image"}
    # Use the existing evidence checks for internal access and reuse. Publication is assessed separately.
    claims = review["rights"]
    sources = claims.get("sources", []) if isinstance(claims, dict) else []
    internal = claims
    if isinstance(sources, list) and isinstance(claims, dict) and "sources" in claims:
        internal = claims | {"sources": [
            {key: value for key, value in row.items() if key != "public_link"} if isinstance(row, dict) else row
            for row in sources
        ]}
    rights = batch.source_issues(record["question"], internal, record["fixed_at"], event["received_at"],
                                 {key: row["url"] for key, row in catalog.items()})
    if "source_time" in rights or "authorship_rights_time" in rights:
        rights.append("MEASURED_TIME_MISSING_OR_MISMATCH")
    if "source_reference_mismatch" in rights or "source_catalog" in rights:
        rights.append("REFERENCE_POSITION_MISMATCH")
    access = observed_accesses(event)
    observed = {(row["url"], row["location"], row["opened_at"]) for row in access}
    if not rights and any((row["url"], row["reference_location"], row["checked_at"]) not in observed for row in sources):
        positions = {(url, location) for url, location, _ in observed}
        if not prompt or "production_rights" not in prompt:
            rights.append("source_access_unobserved")
        elif any((row["url"], row["reference_location"]) not in positions for row in sources):
            rights.append("REFERENCE_POSITION_MISMATCH")
        else:
            rights.append("MEASURED_TIME_MISSING_OR_MISMATCH")
    opened = {row["url"] for row in access}
    if not rights and any(not public_link_confirmed(row, catalog[row["code"]], opened) for row in sources):
        rights.append("source_public_link")
    if prompt and "production_rights" in prompt:
        rights.extend(evidence.rights_issues(prompt["production_rights"], claims, access))
        for area in contracts.RIGHTS_ASSESSMENTS:
            assessment = review["rights_assessment"][area]
            if assessment["result"] != "PASS" or not c.text(assessment["basis"]):
                rights.append(f"RIGHTS_ASSESSMENT_{area.upper()}_{assessment['result']}")
    expected = {row["id"] for row in record["disclosure"]["choices"] if row["is_correct"]}
    answer = record["answer"]["response"]["output"]
    mismatch = set(answer["ids"]) != expected
    defects = review["major_defects"].copy()
    if mismatch:
        defects.append({"id": "AUT017-answer-mismatch", "scope": "ITEM", "reason": "independent answer mismatch"})
    record.update(defects=defects, answer_agrees=not mismatch, source_issues=rights)
    failed = [row for row in review["checks"] if row["result"] == "FAIL"]
    unchecked = [row["check_code"] for row in review["checks"] if row["result"] == "NOT_CHECKED"]
    if mismatch or failed or defects or any(issue.startswith("RIGHTS_ASSESSMENT_") and issue.endswith("_FAIL")
                                             for issue in rights):
        return record | {"state": "FAIL", "reason": "independent answer mismatch" if mismatch else "mandatory defect",
                         "revision_findings": [row["findings"] for row in failed]}
    if unchecked or rights or answer["concerns"]:
        return record | {"state": "HELD", "reason": "quality unconfirmed: " + ", ".join(
            [*unchecked, *rights, *(["independent concerns"] if answer["concerns"] else [])])}
    return record | {"state": "PASS", "reason": None}


def public_link_confirmed(claim, source, opened):
    public_url = source.get("public_url")
    if public_url is None:
        return "public_link" not in claim
    link = claim.get("public_link")
    return (batch.allowed_source_url(public_url) and public_url in opened
            and all(c.text(source.get(key)) for key in ("link_conditions", "link_basis"))
            and isinstance(link, dict) and link.keys() == {"url", "status", "terms", "basis"}
            and link["url"] == public_url and link["status"] == "PERMITTED"
            and all(c.text(link[key]) and len(link[key]) <= 12000 for key in ("terms", "basis")))


class Population:
    def __init__(self, rows, with_media=False, visual=False, grouped=False):
        self.with_media = with_media
        self.visual = visual
        self.grouped = grouped
        fields = ("body", "knowledge", "learning_goal", "comparison_media") if with_media else (
            "body", "knowledge", "learning_goal",
        )
        if visual:
            fields += ("comparison_version",)
        choice_fields = ("body",)
        if grouped:
            fields += ("shared_material", "question_type", "required_selection_count", "explanation", "sources")
            choice_fields += ("is_correct", "explanation")
        self.rows = {
            key: c.fields(row, fields) | {
                "choices": [c.fields(choice, choice_fields) for choice in row["choices"]]
            } for key, row in rows.items()
        }

        def neutral_image(text):
            return re.sub(r"!\[[^\]\n]*\]\(media:[A-Za-z0-9_-]{1,64}\)", "![](image)", text) if with_media else text

        self.keys = {key: c.normalized(neutral_image(row["body"]), [
            {"body": neutral_image(choice["body"])} for choice in row["choices"]
        ]) for key, row in self.rows.items()}
        self.exact = {key: self.exact_visual(row) if visual and "comparison_media" in row else self.keys[key]
                      for key, row in self.rows.items()}
        self.shared_text = {}
        if grouped:
            for key, row in self.rows.items():
                if "shared_material" in row:
                    shared = row["shared_material"]
                    digest = shared.get("material_sha256")
                    exact = self.exact[key]
                    self.exact[key] = (*exact, digest) if exact is not None and digest else None
                    self.shared_text[key] = batch.grams(neutral_image(shared["body"]))
        self.features = {key: (batch.grams(body), batch.grams(" ".join(choices)))
                         for key, (body, choices) in self.keys.items()}
        self.images = {key: {figure["sha256"] for figure in row.get("comparison_media", []) if figure.get("sha256")}
                       for key, row in self.rows.items()}
        self.hashes = {key: c.digest(row) for key, row in self.rows.items()}

    @staticmethod
    def exact_visual(row):
        images = {figure["code"]: figure["sha256"] for figure in row["comparison_media"]}
        if not images or None in images.values():
            return None

        def replace(text):
            return re.sub(r"(!\[[^\]\n]*\]\(media:)([A-Za-z0-9_-]{1,64})\)",
                          lambda match: "![](sha:" + images[match[2]] + ")" if match[2] in images else match[0], text)

        return c.normalized(replace(row["body"]), [{"body": replace(choice["body"])} for choice in row["choices"]])

    def extend(self, rows):
        added = Population(rows, self.with_media, self.visual, self.grouped)
        self.rows.update(added.rows)
        self.keys.update(added.keys)
        self.exact.update(added.exact)
        self.features.update(added.features)
        self.hashes.update(added.hashes)
        self.images.update(added.images)
        self.shared_text.update(added.shared_text)

    def candidates(self, key, local):
        body, choices = local.features[key]
        row = local.rows[key]
        matches = {}
        for population in (self, local):
            for ident, (other_body, other_choices) in population.features.items():
                if key == ident:
                    continue
                exact = local.exact[key] is not None and local.exact[key] == population.exact[ident]
                if (local.keys[key] == population.keys[ident] or exact or local.images[key] & population.images[ident]
                        or batch.similar(body, other_body) or batch.similar(choices, other_choices)
                        or (key in local.shared_text and ident in population.shared_text
                            and batch.similar(local.shared_text[key], population.shared_text[ident])) or any(
                            row.get(field) is not None and row[field] == population.rows[ident].get(field)
                            for field in ("knowledge", "learning_goal")
                        )):
                    matches[ident] = "EXACT" if exact else "SIMILAR"
        return matches


def evaluate_comparison(matches, published, event, proofs=None):
    proofs = proofs or {}
    record = {"matches": matches, "event": event}
    if "EXACT" in matches.values():
        return record | {"state": "FAIL", "reason": "mechanical duplicate"}
    try:
        output = event["output"]
        check_shape(output, ("semantic", "official"), "comparison fields")
        c.require(output["semantic"].keys() == matches.keys(), "semantic candidate coverage")
        verdicts = []
        for ident, item in output["semantic"].items():
            fields = ("result", "goal", "conditions", "basis", "distractors")
            if ident in proofs and "media_evidence" in item:
                fields += ("media_evidence",)
            check_shape(item, fields, "semantic verdict fields")
            c.require(all(c.text(item[key]) for key in ("goal", "conditions", "basis", "distractors")),
                      "semantic comparison rationale")
            verdict = item["result"]
            if ident in proofs and (proofs[ident] is None or item.get("media_evidence") != proofs[ident]):
                verdict = "NOT_CHECKED"
            verdicts.append(verdict)
        c.require(output["official"].keys() == published.keys(), "official reference coverage")
        for ident, ref in published.items():
            official_check(ref, output["official"][ident], event, verdicts)
        c.require(all(result in contracts.COMPARISON_RESULTS for result in verdicts), "comparison status")
    except (KeyError, TypeError, AttributeError, ValueError) as error:
        return record | {"state": "HELD", "reason": f"comparison unconfirmed: {error}"}
    if "FOUND" in verdicts:
        return record | {"state": "FAIL", "reason": "semantic or official duplicate"}
    if "NOT_CHECKED" in verdicts:
        return record | {"state": "HELD", "reason": "comparison unconfirmed"}
    return record | {"state": "PASS", "reason": None}


def official_check(ref, entry, event, verdicts):
    check_shape(entry, ("method", "range", "complete", "selected", "outstanding", "searched"), "official comparison fields")
    c.require(c.text(entry["method"]) and c.text(entry["range"])
              and isinstance(entry["selected"], dict) and isinstance(entry["outstanding"], list)
              and all(map(c.text, entry["outstanding"])) and isinstance(entry["searched"], list)
              and all(map(c.text, entry["searched"])), "official coverage evidence")
    if entry["complete"] is not True or entry["outstanding"]:
        verdicts.append("NOT_CHECKED")
    selected = entry["selected"]
    expected = ref["scope"]["items"]
    exhaustive = ref["fixed"]["verification_mode"] == "ALL"
    if exhaustive:
        c.require(selected.keys() == expected.keys(), "ALL official item coverage")
    access = observed_accesses(event)
    observed = {(row["url"], row["location"]): row for row in access}
    searched = set(entry["searched"])
    observed_by_id = {row["id"]: row["url"] for row in access}
    plan = ref["fixed"].get("viewing_plan")
    if plan:
        c.require(entry["range"] == ref["fixed"]["scope"], "OFFICIAL_SCOPE_INSUFFICIENT")
        if not exhaustive:
            c.require(all(evidence.viewed(probe, "SEARCH", access)
                          and evidence.viewed(probe, probe["view"], access)
                          and evidence.view_id("SEARCH", probe) in searched
                          for probe in plan["searches"]), "OFFICIAL_SCOPE_INSUFFICIENT")
    c.require(searched <= observed_by_id.keys(), "unobserved official search")
    if not exhaustive:
        # Require the actual search entry point, without an inventory of excluded items.
        c.require(ref["source"]["url"] in {observed_by_id[ident] for ident in searched},
                  "candidate search source not observed")
    locations = set()
    for ident, item in selected.items():
        c.code(ident)
        check_shape(item, ("url", "location", "result", "basis"), "official comparison result fields")
        position = c.fields(item, ("url", "location"))
        pair = (item["url"], item["location"])
        c.require(pair in observed and pair not in locations and c.text(item["basis"])
                  and (not exhaustive or expected[ident] == position), "REFERENCE_POSITION_MISMATCH")
        if plan and exhaustive:
            c.require(evidence.viewed(item, plan["items"][ident]["view"], access), "OFFICIAL_SCOPE_INSUFFICIENT")
        elif plan:
            modes = {probe["view"] for probe in plan["searches"] if probe["url"] == item["url"]}
            c.require(ident == evidence.position_id("item", item) and modes and (
                evidence.viewed(item, "TEXT_AND_IMAGE", access)
                or modes == {"TEXT"} and evidence.viewed(item, "TEXT", access)
            ), "REFERENCE_POSITION_MISMATCH")
        locations.add(pair)
        verdicts.append(item["result"])
