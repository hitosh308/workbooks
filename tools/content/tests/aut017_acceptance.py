"""AUT-017 mechanical acceptance. All model calls here are simulated."""

import base64
import copy
import os
import subprocess
import sys
import tempfile
import unittest
import uuid
from datetime import timedelta
from pathlib import Path
from unittest.mock import patch

HERE = Path(__file__).resolve().parent
SKILL = HERE.parent / "skills" / "shikakumo-preregistration"
sys.path.insert(0, str(SKILL))

import aut017
import aut017_media
import aut017_comparison_media as comparison_media
import batch
import contract as c
from aut017_input import Capacity, Day, LIMIT, GROUP_COMPARISON, GROUP_RULE, MEDIA_RULE, NO_MEDIA, PNG_REQUIRED, RESOURCES, members, schema
from aut017_input import JST, NoCurrentRequest, SINGLE, SingleRequest
from aut017_quality import Population, project

SHA = "b" * 40
STARTED = "2031-01-06T00:00:00.000000Z"
TRUST = {"environment": "staging", "queue_id": "queue-fixture", "day_id": "day-fixture",
         "parent_id": "source-fixture", "folder_id": "staging-submissions-fixture", "skill_sha": SHA}


def encode(files):
    with aut017.io.BytesIO() as output:
        with aut017.zipfile.ZipFile(output, "w", compression=aut017.zipfile.ZIP_DEFLATED) as archive:
            for key, value in files.items():
                archive.writestr(key, c.json_bytes(value) if isinstance(value, dict) else value)
        return output.getvalue()


def specs(counts):
    first = c.parse((RESOURCES / "content/aut017-request-1.example.json").read_bytes())
    units = []
    for order, count in enumerate(counts, 1):
        request = copy.deepcopy(first)
        request.update(order=order, request_uuid=str(uuid.UUID(int=order)), question_count=count)
        if order > 1:
            request.update(certification=f"other-{order}", exam=f"edition-{order}")
            request["settings"]["exam_version_code"] = request["exam"]
        settings = request["settings"]
        allocation = settings["allocations"][0]
        del allocation["format_codes"]
        for choices, code in ((3, "three"), (4, "four"), (5, "five"), (5, "multi")):
            is_multi = code == "multi"
            settings["formats"].append({"code": code, "question_type": "MULTIPLE" if is_multi else "SINGLE",
                                        "choice_count": choices, "weight": 1, "required_selection_count": 2 if is_multi else None,
                                        "correct_count": {"min": 2 if is_multi else 1, "max": 2 if is_multi else 1}})
        request["plan"] = [{"number": i, "format_code": settings["formats"][(i - 1) % 5]["code"], "allocation": 1}
                           for i in range(1, count + 1)]
        units.append(request)
    return units


def support(requests, registered=(), prior=(), incomplete=(), media_assets=(), registered_images=None,
            registered_groups=(), source_link=None, captured=None):
    fmt = "support-2"
    counts = {key: 0 for key in ("logical_questions", "inclusions", "published_active_inclusions")}
    totals = counts | {"versions": len(registered)}
    coverage = {"format": "coverage-1", "totals": totals, "certifications": [], "exam_versions": [], "exam_domains": [],
                "knowledge_items": [], "exam_knowledge": [], "domain_knowledge": []}
    authoring = {"format": "authoring-1", "questions": list(registered), "sources": [], "exam_sources": []}
    if any(request["quality_rule"] == GROUP_RULE for request in requests):
        authoring.update(format="authoring-2", question_groups=list(registered_groups))
    if media_assets:
        authoring["media_assets"] = list(media_assets)
    for request in requests:
        cert, exam = request["certification"], request["settings"]["exam_version_code"]
        pair = {"certification": cert, "exam": exam}
        state = {"status": "DRAFT"}
        coverage["certifications"].append({"certification": cert} | state)
        coverage["exam_versions"].append(pair | state)
        for allocation in request["settings"]["allocations"]:
            knowledge = allocation["knowledge_code"]
            coverage["knowledge_items"].append({"knowledge": knowledge} | state)
            coverage["exam_knowledge"].append(pair | {"knowledge": knowledge, "active_inclusions": 0})
            for domain in allocation["domain_codes"]:
                coverage["exam_domains"].append(pair | {"domain": domain} | state)
                coverage["domain_knowledge"].append(pair | {"domain": domain, "knowledge": knowledge})
            for row in allocation["evidence"]:
                code = row["source_code"]
                if not any(source["code"] == code for source in authoring["sources"]):
                    authoring["sources"].append({"code": code, "source_type": "OFFICIAL", "title": "架空資料",
                                                 "url": "https://example.org/publisher", "publisher": "架空機関"}
                                                | (source_link or {}))
                authoring["exam_sources"].append(pair | {"source": code, "domain": row["domain_code"],
                                                         "reference_location": row["reference_location"]})
    author, coverage_raw = map(c.json_bytes, (authoring, coverage))
    projection = {"format": "aut-comparison-2", "cutoff": captured or "2031-01-05T23:30:00.000000Z",
                  "counts": dict(aut017.collections.Counter(row["state"] for row in prior)), "mapped_count": 0}
    comparison = projection | {"rows": list(prior), "incomplete": list(incomplete), "registered_originals": [],
                               "registered": {"count": len(registered), "sha256": c.sha(author)}}
    if registered_images:
        comparison["registered_images"] = registered_images
    docs = {c.AUTHORING: author, c.COVERAGE: coverage_raw, "comparison-content.json": c.json_bytes(comparison)}
    manifest = {"format": fmt, "environment": "staging", "snapshot_id": "0" * 32,
                "acquired_at": projection["cutoff"], "generated_at": captured or "2031-01-05T23:40:00.000000Z",
                "counts": counts | {k: len(v) for k, v in authoring.items() if k != "format"},
                "files": {k: c.file_record(v) for k, v in docs.items()},
                "comparison_digest": c.comparison_digest(c.sha(author), c.sha(coverage_raw)), "projection": projection}
    return encode({"manifest.json": manifest} | docs)


def metadata(folder, ident, name, mime, raw, version="1"):
    return {"id": ident, "name": name, "mimeType": mime, "parents": [folder], "trashed": False, "version": version,
            "size": len(raw), "sha256Checksum": c.sha(raw), "properties": {"workbooks_environment": "staging"}}


def publication(requests, *, override=None, registered=(), prior=(), incomplete=(),
                media_assets=(), registered_images=None, registered_groups=(), source_link=None):
    files = {"support.zip": support(requests, registered, prior, incomplete, media_assets, registered_images,
                                   registered_groups, source_link)}
    descriptor = c.file_record(files["support.zip"]) | {"path": "support.zip"}
    context = c.fields(requests[0], ("environment", "production_date"))
    entries = []
    for request in requests:
        request.update(profile_sha256=c.digest(request["settings"]), support=descriptor)
        if override:
            override(request)
        entry = c.fields(request, aut017.IDENTITY)
        path = f"requests/{request['request_uuid']}.zip"
        raw = encode({"request.json": request})
        files[path] = raw
        entries.append(entry | {"request": c.file_record(raw) | {"path": path}})
    manifest = context | {"format": "aut017-day-1", "support": descriptor, "requests": entries}
    day = encode(files | {"manifest.json": manifest})
    queue = c.json_bytes(manifest | {"format": "aut017-queue-1", "day_zip": c.file_record(day) | {
        "version": "1", "file_id": TRUST["day_id"],
    }})
    observations = {
        "queue": [metadata(TRUST["parent_id"], TRUST["queue_id"], "aut017-queue.json", "application/json", queue)] * 2,
        "day": [metadata(TRUST["parent_id"], TRUST["day_id"], "aut017-requests.zip", "application/zip", day)] * 2,
    }
    return queue, day, observations


def single_vector(request, captured, *, legacy=False):
    fields = c.fields(request, ("settings", "plan", "media_comparison"))
    if not legacy:
        fields["quality_contract"] = request.get("quality_contract", {
            "format": aut017.operations.LEGACY_QUALITY_CONTRACT, "policy": aut017.operations.POLICY,
        })
    payload = c.json_bytes(fields)
    files = {"request.json": payload, "support.zip": support([request], captured=captured)}
    manifest = c.fields(request, ("environment", "production_date", *aut017.SINGLE_IDENTITY))
    manifest.update(format=SINGLE, profile_sha256=c.digest(request["settings"]),
                    files={name: c.file_record(data) for name, data in files.items()})
    return encode(files | {"manifest.json": manifest})


def observe_single(raw, trust, version="1"):
    file = metadata(trust["parent_id"], trust["request_id"], "aut017-requests.zip", "application/zip", raw, version)
    return {"request_zip": [file, file.copy()]}


class DriveFixture:
    def __init__(self, lose=(), id_prefix="fixture"):
        self.id_prefix = id_prefix
        self.files = {}
        self.calls = []
        self.reads = []
        self.lose = set(lose)
        self.not_created = set()
        self.complete = True

    def inventory(self, folder, prefix):
        return {"folder_id": folder, "complete": self.complete,
                "files": [meta.copy() for meta, _ in self.files.values() if meta["name"].startswith(prefix)]}

    def upload(self, folder, filename, raw):
        self.calls.append(filename)
        kind = filename.rsplit("-", 1)[1].split(".")[0]
        if kind not in self.not_created:
            ident = f"{self.id_prefix}-{len(self.calls)}"
            self.files[ident] = (metadata(folder, ident, filename, "application/zip", raw), raw)
        if kind in self.lose or kind in self.not_created:
            raise OSError("fixture response lost")

    def read(self, ident, limit):
        self.reads.append(ident)
        meta, raw = self.files[ident]
        return raw, meta.copy()


def draft(slot, title):
    fmt, allocation = slot["format"], slot["allocation"]
    return {"body": title, "knowledge": allocation["knowledge_code"], "difficulty": allocation["difficulty"],
            "question_type": fmt["question_type"], "explanation": "根拠資料の分類を適用する。",
            "required_selection_count": fmt["required_selection_count"], "shuffle_enabled": True, "media": [],
            "sources": [{"code": row["source_code"], "reference_location": row["reference_location"], "purpose": "ANSWER"}
                        for row in allocation["evidence"]],
            "choices": [{"code": str(index + 1), "body": f"選択肢{index + 1}", "explanation": "分類規則による。",
                         "is_correct": index < fmt["correct_count"]["min"]} for index in range(fmt["choice_count"])]}


def figure(slot):
    data = [
        {"kind": "bar", "title": "Monthly totals", "x_label": "Month", "y_label": "Items",
         "points": [["Apr", 4], ["May", 8], ["Jun", 12]]},
        {"kind": "scatter", "title": "Distance and duration", "x_label": "Distance (km)", "y_label": "Duration (min)",
         "points": [[2, 4], [4, 4], [6, 8], [8, 12]]},
        {"kind": "diagram", "title": "Input and storage",
         "nodes": [{"id": "A", "label": "Input", "column": 0, "row": 0},
                   {"id": "B", "label": "Process", "column": 1, "row": 1},
                   {"id": "C", "label": "Storage", "column": 2, "row": 2}],
         "edges": [["A", "B"], ["B", "C"]]},
    ][(slot - 1) % 3]
    return {"data": data, "origin": "ORIGINAL", "alt_text": "試験用の図表",
            "rights_notes": "隔離試験で作成したオリジナルの図表"}


def media_specs(count=5, mixed=False, strict=True):
    [request] = specs([count])
    request["quality_rule"] = MEDIA_RULE
    if strict:
        request["media_comparison"] = comparison_media.VERSION
    for fmt in request["settings"]["formats"]:
        fmt["media"] = NO_MEDIA if mixed and fmt["code"] == "three" else PNG_REQUIRED
    formats = {fmt["code"]: fmt["media"] for fmt in request["settings"]["formats"]}
    for slot in request["plan"]:
        slot["media"] = formats[slot["format_code"]]
    return [request]


class AI:
    def __init__(self):
        self.roles = []
        self.reuse = False
        self.mismatch = False
        self.mismatch_first_only = False
        self.review_mode = None
        self.question_seed = ""
        self.official_mode = None
        self.official_visible = None
        self.probe_missing = set()
        self.zero_candidates = False
        self.probe_other_query = False
        self.production_policy = aut017.operations.POLICY
        self.production_mode = None
        self.distinct = False
        self.same_body = False
        self.nominal = False
        self.work_modes = {}
        self.correction_certification = None
        self.figure_failure = None
        self.unviewable = False
        self.correct_figure = False
        self.image_alignment_failure = None
        self.unreadable_candidate = None
        self.corrupt_candidate = None
        self.unreadable_recheck = False
        self.duplicate_candidate = None
        self.group_quality_failure = None
        self.group_media = False
        self.hold_at_solve = False
        self.question_alphabet = None

    def question_text(self, value):
        digest = c.sha(value.encode())
        return digest.translate(self.question_alphabet) if self.question_alphabet else digest

    def official_results(self, data, viewed):
        output = {}
        for key, row in data.items():
            status = self.official_mode if self.official_mode in ("UNVERIFIED", "UNAVAILABLE") else row["fixed"]["status"]
            url = row["source"]["url"]
            fixed = row["fixed"]
            plan = fixed.get("viewing_plan", {})
            entry = plan.get("entry_location", fixed["scope"])
            viewed({"url": url, "location": entry}, "NOTICE")
            items = {}
            for probe in plan.get("searches", []):
                if self.official_mode != "no-search":
                    viewed(probe, "SEARCH")
                if self.official_mode != "no-probe-view":
                    viewed(probe, probe["view"])
            if fixed.get("verification_mode") == "ALL":
                expected = plan.get("items", {
                    f"source-Q{i}": {"url": url, "location": str(i), "view": "TEXT"} for i in range(1, 3)
                })
                for index, (ident, position) in enumerate(expected.items()):
                    if self.official_visible is not None and index >= self.official_visible:
                        break
                    viewed(position, "TEXT" if self.official_mode == "no-images" else position["view"])
                    items[ident] = aut017.operations.position(position)
            output[key] = {"status": status, "range": row["fixed"]["scope"], "complete": True,
                           "method": "fixture", "basis": "fixture", "items": items}
        return output

    def official_confirmation(self, delivery):
        observations = {}

        def viewed(row, kind):
            operation = c.fields(row, ("url", "location", "query")) | {"kind": kind}
            observation = aut017.operations.observe(operation)["observation"]
            observations.setdefault(observation["id"], observation)

        results = self.official_results(delivery["input"], viewed)
        return {"input_sha256": delivery["input_sha256"], "results": results,
                "observations": list(observations.values())}

    def __call__(self, role, delivery, group, revision):
        data = delivery["input"]
        self.roles.append((role, data))
        sent = c.now()
        context = f"fixture-{role}-{len(self.roles)}"
        if role in ("review", "recheck"):
            context = self.contexts[(1 if role == "recheck" else revision, group)]
        if self.reuse and role in ("author", "solve"):
            context = "reused"
        observations = []

        def opened(url, location, ident=None):
            moment = c.now()
            if self.review_mode != "unobserved" or role != "review":
                ident = ident or f"open-{len(observations)}"
                if not any(row["id"] == ident for row in observations):
                    observations.append({"id": ident, "url": url, "location": location, "opened_at": moment})
            return moment

        def viewed(row, kind):
            ident = aut017.operations.view_id(kind, row)
            opened(row["url"], row["location"], ident)

        output = {}
        if role == "official":
            output = self.official_results(data, viewed)
        elif role == "author":
            for key, row in data.items():
                assert "official_references" not in row and "official" not in row
                number = row["slot"]["number"]
                title = "共通の問題文" if self.same_body else f"{row['certification']}の問題文{number}"
                if row.get("revision") and not self.same_body:
                    title += "。条件を限定した改訂"
                item = draft(row["slot"], title)
                if self.distinct:
                    identity = f"{self.question_seed}{row['certification']}-{number}" if self.nominal else number
                    item["body"] = self.question_text(f"fixture-title-{identity}")
                    if number == 1 and row["certification"] == self.correction_certification:
                        item["body"] += "・修正済み" if row.get("revision") else "・要修正"
                    for index, choice in enumerate(item["choices"]):
                        choice["body"] = self.question_text(f"fixture-choice-{identity}-{index}")
                if row["slot"]["format"].get("media") == PNG_REQUIRED:
                    item["media"] = ["figure-1", "figure-2", "figure-3"]
                    item["figures"] = [figure(number), figure(number + 1), figure(number + 2)]
                    item["body"] += "\n\n![](media:figure-1)"
                    item["choices"][-1]["body"] += "\n\n![](media:figure-2)"
                    item["explanation"] += "\n\n![](media:figure-3)"
                    if self.figure_failure == number:
                        item["figures"][0]["data"]["kind"] = "unsupported"
                    if self.correct_figure and number == 1 and revision == 2:
                        item["figures"][0]["data"]["points"][0][1] = 9
                if "group" in row["slot"]:
                    material = {"body": "| 観測 | 値 |\n| --- | --- |\n| A | 4 |\n\n```python\nn = 4\n```",
                                "media": []}
                    if revision == 2:
                        material["body"] += "\n\n範囲を明確化。"
                    if self.group_media and row["slot"]["format"].get("media") == PNG_REQUIRED:
                        item.pop("figures")
                        item["media"] = []
                        for obj, field in ((item, "body"), (item["choices"][-1], "body"), (item, "explanation")):
                            obj[field] = obj[field].split("\n\n![]")[0]
                        material["body"] += "\n\n![](media:figure-1)"
                        material.update(media=["figure-1"], figures=[figure(revision)])
                    item["shared_material"] = material
                if self.group_media:
                    for spec in [*item.get("figures", []), *item.get("shared_material", {}).get("figures", [])]:
                        spec["data"]["title"] = "Group fixture " + spec["data"]["title"]
                output[key] = item
        elif role == "solve":
            self.contexts[(revision, group)] = context
            for key, row in data.items():
                if "shared_material" in row:
                    assert len(data) == 1
                    assert row["shared_material"].keys() == {"body", "sha256"}
                assert set(row) - {"images", "shared_material"} == {"question_id", "body", "question_type", "required_selection_count", "choices"}
                assert key == row["question_id"] and key.startswith("Q-")
                assert all(choice.keys() == {"id", "body"} for choice in row["choices"])
                count = row["required_selection_count"] or 1
                wrong = self.mismatch and (not self.mismatch_first_only or row["body"].split("\n")[0].endswith("問題文1"))
                start = int((wrong and "改訂" not in row["body"]) or row["body"].endswith("・要修正"))
                output[key] = {"question_id": key, "ids": [x["id"] for x in row["choices"][start:start+count]], "concerns": []}
                if "images" in row:
                    assert len(row["images"]) == (1 if self.group_media and "shared_material" in row else 2)
                    output[key]["images_seen"] = {} if self.unviewable else {
                        image["code"]: image["sha256"] for image in row["images"]
                    }
        else:
            for key, row in data["items"].items():
                comparison = self.comparison(row, data, opened, observations, role)
                output[key] = {"comparison": comparison}
                if role == "review":
                    output[key]["quality"] = self.review(row["quality"], opened)
        event = {"context_id": context, "model": "mechanical-fixture", "simulated": not self.nominal, "output": output,
                 "sent_at": sent, "received_at": c.now(), "input_sha256": aut017.input_digest(delivery), "observations": observations}
        if role == "author" and self.production_mode != "no-provenance":
            policy = self.production_policy
            event["production"] = aut017.operations.attest_author(event, output, revision, {
                "service": "unapproved-fixture" if self.production_mode == "unapproved" else policy["service"],
                "account_terms": "unconfirmed" if self.production_mode == "no-policy" else policy["id"],
                "collection": "unconfirmed" if self.production_mode == "no-channel" else "TERMS_COMPLIANT_CHATGPT",
                "method": "NEW_FROM_FIXED_PLAN", "basis": "隔離した起動・入力・応答",
            })
        if role == "solve":
            event["launch"] = {"reviewer_context_id": context, "inherited_context": "NONE", "launched_at": sent}
            if self.hold_at_solve:
                event["launch"]["inherited_context"] = "PARENT"
        return event

    def review(self, data, opened):
        assert data["disclosure"]["answer_sha256"]
        rights = {"status": "PERMITTED", "terms": "fixture", "basis": "fixture"}
        checks = [{"check_code": code, "result": "PASS", "findings": "fixture", "evidence": ["fixture"]}
                  for code in data["checks"]]
        defects = []
        if data["slot"]["number"] == self.group_quality_failure:
            next(check for check in checks if check["check_code"] == "SHARED_MATERIAL")["result"] = "FAIL"
        if data["slot"]["number"] == self.image_alignment_failure and "images" in data["blind"]:
            next(check for check in checks if check["check_code"] == "MEDIA_QUESTION_ALIGNMENT")["result"] = "FAIL"
        mode = self.work_modes.get(data["certification"], self.review_mode)
        if mode == "all-held" or mode == "item" and data["slot"]["number"] == 1:
            checks[0]["result"] = "NOT_CHECKED"
        if mode == "batch":
            defects.append({"id": "common", "scope": "BATCH", "reason": "共通根拠が不正確"})
        catalog = {row["code"]: row for row in data["source_catalog"]}
        sources = []
        for row in data["sources"]:
            source = catalog[row["code"]]
            url = source["url"]
            checked = opened(url, row["reference_location"])
            claim = row | {"url": url, "basis": "fixture", "checked_at": checked, "rights": rights}
            if source.get("public_url") and mode != "unconfirmed-link":
                public = source["public_url"]
                if public != url and mode != "unobserved-link":
                    opened(public, "公開リンク先")
                claim["public_link"] = {"url": public} | rights
                if mode == "wrong-link":
                    claim["public_link"]["url"] = url
            sources.append(claim)
        output = {"checks": checks, "recommendations": ["参考改善"], "suitability_evidence": "fixture",
                  "major_defects": defects, "rights": {"authorship_rights": rights, "rights_checked_at": c.now(), "sources": sources}}
        if "production_rights" in data:
            fixed = data["production_rights"]
            location = fixed["rights_location"]
            measured = None
            if self.production_mode != "no-clock":
                measured = opened(fixed["policy"]["sources"]["policy-terms"]["url"], location, location)
            output["rights"]["rights_checked_at"] = measured
            output["rights_assessment"] = {area: {"result": "PASS", "basis": "隔離fixtureで確認"}
                                           for area in aut017.contracts.RIGHTS_ASSESSMENTS}
            if self.production_mode == "copy":
                output["rights_assessment"]["third_party"]["result"] = "FAIL"
            if self.production_mode == "prohibited-material":
                output["rights_assessment"]["materials"]["result"] = "FAIL"
            if self.production_mode == "unverified":
                output["rights"]["authorship_rights"] = rights | {"status": "UNVERIFIED"}
        if "images" in data["blind"]:
            output["images_seen"] = {image["code"]: image["sha256"] for image in aut017.quality.review_images(data)}
        return output

    def comparison(self, row, data, opened, observations, role):
        semantic = {key: {"result": "CLEAR", "goal": "fixture", "conditions": "fixture",
                          "basis": "fixture", "distractors": "fixture"} for key in row["candidate_ids"]}
        for ident, proof in row.get("media_evidence", {}).items():
            if proof is None or ident == self.unreadable_candidate or (role == "recheck" and self.unreadable_recheck):
                semantic[ident]["result"] = "NOT_CHECKED"
            else:
                semantic[ident]["media_evidence"] = proof
                if ident == self.duplicate_candidate:
                    semantic[ident]["result"] = "FOUND"
        official = {}
        for key, ref in data["official"].items():
            url = ref["source"]["url"]
            plan = ref["fixed"].get("viewing_plan")
            if plan:
                searched = []
                for probe in plan.get("searches", []):
                    probe_id = aut017.operations.view_id("SEARCH", probe)
                    opened(probe["url"], probe["location"], probe_id)
                    searched.append(probe_id)
                    if role not in self.probe_missing:
                        actual = probe | {"query": "異なる検索条件"} if self.probe_other_query else probe
                        opened(actual["url"], actual["location"], aut017.operations.view_id(actual["view"], actual))
                selected = {}
                expected = plan.get("items", {})
                if not expected and not self.zero_candidates:
                    views = {probe["view"] for probe in plan.get("searches", []) if probe["url"] == url}
                    view = "TEXT_AND_IMAGE" if "TEXT_AND_IMAGE" in views else "TEXT"
                    candidate = {"url": url, "location": "1", "view": view}
                    expected = {aut017.operations.position_id("item", candidate): candidate}
                for ident, item in expected.items():
                    position = aut017.operations.position(item)
                    if self.official_mode == "move" or role == "recheck" and self.official_mode == "move-recheck":
                        position = position | {"location": "wrong-position"}
                    if self.official_mode != "unobserved-position":
                        opened(position["url"], position["location"],
                               aut017.operations.position_id("view-" + item["view"], position))
                    selected[ident] = position | {"result": "CLEAR", "basis": "fixture"}
                official[key] = {"method": "fixture", "range": ref["fixed"]["scope"], "complete": True,
                                 "selected": selected, "searched": searched, "outstanding": []}
                continue
            opened(url, "公開元")
            searched = [observations[-1]["id"]] if observations else []
            opened(url, "1")
            selected = {"source-Q1": {"url": url, "location": "1", "result": "CLEAR", "basis": "fixture"}}
            if ref["fixed"]["verification_mode"] == "ALL" and self.official_mode != "skip-one":
                opened(url, "2")
                selected["source-Q2"] = selected["source-Q1"] | {"location": "2" if self.official_mode != "move" else "1"}
            official[key] = {"method": "fixture", "range": "fixture", "complete": True, "selected": selected,
                             "searched": searched, "outstanding": ["candidate-not-checked"] if self.official_mode == "outstanding" else []}
        return {"semantic": semantic, "official": official}


class FormatAI(AI):
    """Exercise the real response contract with simulated calls and an explicit retry."""

    def __init__(self, faults, *, recovered=True):
        super().__init__()
        self.distinct = True
        self.faults = faults
        self.recovered = recovered
        self.corrections = []
        self.originals = {}

    def __call__(self, role, delivery, group, revision):
        event = super().__call__(role, delivery, group, revision)
        fault = self.faults.get((role, revision, group))
        if fault:
            self.originals[role, revision, group] = copy.deepcopy(event)
            fault(event["output"])
        event["raw_output"] = c.json_bytes(event.pop("output")).decode()
        return event

    def correct(self, role, delivery, group, revision, correction):
        before = self.originals[role, revision, group]
        assert correction["context_id"] == before["context_id"]
        prompt = Path(correction["path"]).read_text()
        if role == "solve":
            assert not Path(correction["path"]).parents[3].joinpath("review").exists()
            assert "disclosure" not in prompt and "is_correct" not in prompt and "explanation" not in prompt
        self.corrections.append((role, revision, group))
        event = super().__call__(role, delivery, group, revision)
        event["context_id"] = before["context_id"]
        if role == "solve":
            event["launch"] = before["launch"]
            self.contexts[revision, group] = before["context_id"]
        if role == "author" and "production" in event:
            event["production"]["context_id"] = before["context_id"]
        if not self.recovered:
            self.faults[role, revision, group](event["output"])
        event["raw_output"] = c.json_bytes(event.pop("output")).decode()
        return event | {"sent_prompt": prompt, "prompt_sha256": correction["prompt_sha256"]}


def bad_concerns(value):
    def fault(output):
        next(iter(output.values()))["concerns"] = value

    return fault


def run_work(root, vector, drive, ai, cli=False, *, trust=TRUST, started=STARTED, acquired=None, checked=False,
             official_retries=()):
    queue, raw, observation = vector
    single = acquired is not None
    queue_path = root / "queue.json"
    if single:
        day = SingleRequest(raw, observation, trust, started, acquired)
    else:
        day = Day(queue, raw, observation, trust, started)
    aut017.publication(root, day, simulated=not ai.nominal)
    if not single:
        queue_path.write_bytes(queue)
    results = []
    count = 0

    def event_directory(events):
        nonlocal count
        count += 1
        path = root / f"cli-input-{count}"
        path.mkdir()
        for group, event in events.items():
            (path / f"{group}.json").write_bytes(c.json_bytes(event))
        return path

    def action(name, data, revision=1, *, stage=None, corrected=None):
        nonlocal count
        if name in ("freeze", "seal", "review", "recheck", "validate") or (
                name == "official" and not work.direct_official):
            path = event_directory(data)
        else:
            count += 1
            path = root / f"cli-input-{count}"
            path.write_bytes(data if isinstance(data, bytes) else c.json_bytes(data))
        env = os.environ | {"PHP_CLI": "/fixture/php-is-unavailable"}
        command = [sys.executable, "-B", str(SKILL / "aut017.py"), str(root), name, str(path),
                   "--revision", str(max(revision, 1))]
        if stage:
            command += ["--stage", stage]
        if corrected is not None:
            command += ["--corrected", str(event_directory(corrected))]
        return c.parse(subprocess.check_output(command, env=env))

    while (work := aut017.next_request(root)) is not None:
        def inventory():
            return drive.inventory(work.folder, work.prefix)

        context = {"inventory": inventory()}
        if not single:
            queue_readback = observation["queue"][1].copy()
            if queue_readback.get("version") is not None:
                queue_readback["version"] = str(int(queue_readback["version"]) + 1)
            context.update(queue_readback=str(queue_path), queue_observation=queue_readback)
        try:
            step = action("begin", context) if cli else work.start(context)
        except (ValueError, KeyError) as error:
            results.append({"state": "BLOCKED", "reason": str(error)})
            break
        ai.contexts = {}
        completed = None
        while step["phase"] != "submitted":
            phase = step["phase"]
            if phase.startswith("send-"):
                kind = phase.split("-")[1]
                path = Path(step["path"])
                action("send-" + kind, inventory()) if cli else work.send(kind, inventory())
                try:
                    drive.upload(work.folder, path.name, path.read_bytes())
                except OSError:
                    pass
                found = inventory()
                entries = [x for x in found["files"] if x["name"] == path.name]
                if not entries:
                    if single:
                        check = {"inventory": found}
                        pending = action("confirm-result", check) if cli else work.confirm(kind, check)
                        assert pending["phase"] == "submission-pending"
                    results.append({"state": "BLOCKED", "reason": "upload unconfirmed", "work": work})
                    return results
                meta = entries[0]
                payload, after = drive.read(meta["id"], LIMIT)
                returned = root / "returned.zip"
                returned.write_bytes(payload)
                context = {"path": str(returned), "inventory": found, "observation": [meta, after]}
                step = action("confirm-" + kind, context) if cli else work.confirm(kind, context)
                if kind == "completion":
                    completed = aut017.p.load(work.state_file("completion-receipt"))
                continue
            if phase == "official" and "confirmation_input" in step:
                confirmation = ai.official_confirmation(aut017.p.load(Path(step["confirmation_input"])))
                for malformed, expected_field in official_retries:
                    saved = {path: path.read_bytes() for path in work.home.rglob("*") if path.is_file()}
                    retry = action("official", malformed(copy.deepcopy(confirmation)))
                    assert retry["phase"] == "official-format-error", retry
                    assert expected_field in [error["field"] for error in retry["errors"]], retry
                    if not expected_field:
                        assert retry["errors"][0]["line"] == 1 and retry["errors"][0]["column"] > 0, retry
                    assert saved == {path: path.read_bytes() for path in work.home.rglob("*") if path.is_file()}
                step = action("official", confirmation) if cli else work.confirm_official(confirmation)
                continue
            revision = step["revision"]
            for group, attachments in step.get("attachments", {}).items():
                inputs = aut017.p.load(Path(step["groups"][group]))["input"]
                expected = ([image for row in inputs.values() for image in row.get("images", [])] if phase == "solve"
                            else [image for row in inputs["items"].values()
                                  for image in aut017.quality.review_images(row.get("quality", {}))])
                files = {row["code"]: row for row in expected}
                if phase in ("review", "recheck"):
                    files.update(comparison_media.attachments(inputs))
                assert set(attachments) == files.keys()
                for code, image in files.items():
                    raw = Path(attachments[code]).read_bytes()
                    assert raw.startswith(b"\x89PNG\r\n\x1a\n") and c.file_record(raw) == c.fields(image, ("size", "sha256"))
                    if code == ai.corrupt_candidate:
                        Path(attachments[code]).write_bytes(b"altered comparison attachment")
            events = {group: ai(phase, aut017.p.load(Path(path)), group, revision) for group, path in step["groups"].items()}
            try:
                if cli or checked:
                    name = {"author": "freeze", "solve": "seal"}.get(phase, phase)

                    def process(*, validate=False, corrected=None):
                        if cli:
                            return action("validate" if validate else name, events, revision,
                                          stage=phase if validate else None, corrected=corrected)
                        return work.process_responses(name, phase, revision, events, corrected, validate=validate)

                    if isinstance(ai, FormatAI):
                        snapshot = {p: c.file_record(p.read_bytes()) for p in work.home.rglob("*") if p.is_file()}
                        result = process(validate=True)
                        assert result["phase"] == "validation"
                        assert snapshot == {p: c.file_record(p.read_bytes()) for p in work.home.rglob("*") if p.is_file()}
                        ai.validation = getattr(ai, "validation", []) + [result]
                    advanced = process()
                    if advanced["phase"] == "correct":
                        assert process()["phase"] == "correction-pending"
                        corrected = {group: ai.correct(phase, aut017.p.load(Path(step["groups"][group])),
                                                       group, revision, correction)
                                     for group, correction in advanced["groups"].items()}
                        advanced = process(corrected=corrected)
                        assert advanced["phase"] not in ("correct", "correction-pending")
                    step = advanced
                elif phase == "official":
                    step = work.official(events)
                elif phase == "recheck":
                    step = work.review(2, events, "recheck")
                else:
                    step = {"author": work.freeze, "solve": work.seal, "review": work.review}[phase](revision, events)
            except (ValueError, KeyError, TypeError, AttributeError, RuntimeError) as error:
                step = work.hold(str(error))
        results.append(step | {"request_uuid": work.request["request_uuid"], "completion": completed})
    return results


def inspect_archives(drive, outcome):
    files = list(drive.files.values())
    archives = {}
    for meta, raw in files:
        if not meta["name"].startswith((f"aut017-{outcome['request_uuid']}-", f"aut018-{outcome['request_uuid']}-")):
            continue
        kind = meta["name"].rsplit("-", 1)[1][:-4]
        with aut017.zipfile.ZipFile(aut017.io.BytesIO(raw)) as archive:
            archives[kind] = (raw, {name: archive.read(name) if aut017_media.IMAGE_PATH.fullmatch(name)
                                     else c.parse(archive.read(name)) for name in archive.namelist()})
    single = "result" in archives
    ev = archives["result" if single else "evidence"][1]
    header = ev["manifest.json"]
    result = header if single else ev["result.json"]
    schema(f"content/{header['format']}.schema.json", header)
    if not single:
        schema(f"content/{header['format']}.schema.json#/$defs/result", result)
        assert header["binding"] == result["binding"]
    assert result["binding"]["verification"] == "SIMULATED"
    assert {r["number"] for r in result["slots"]} == set(range(1, result["binding"]["question_count"] + 1))
    for key, value in header["files"].items():
        # These JSON members retain the exact serialized bytes.
        assert c.file_record(ev[key] if isinstance(ev[key], bytes) else c.json_bytes(ev[key])) == value
    if "completion" in archives:
        raw, completed = archives["completion"]
        complete_header = completed["manifest.json"]
        schema(f"content/{complete_header['format']}.schema.json", complete_header)
        assert complete_header["binding"] == header["binding"]
        assert c.fields(header["completion"], ("size", "sha256")) == c.file_record(raw)
        assert header["completion"]["readback"] == outcome["completion"]
        questions = completed["content.json"]["questions"]
        assert len(questions) == result["counts"]["PASS"]
        assert [int(row["local_id"][1:]) for row in questions] == complete_header["passed_slots"]
        assert c.file_record(c.json_bytes(completed["content.json"])) == complete_header["files"]["content.json"]
        for file in complete_header["files"].keys() - {"content.json"}:
            assert ev[file] == completed[file] and c.file_record(completed[file]) == complete_header["files"][file]
    elif single:
        assert set(archives) == {"result"} and set(ev) == {"manifest.json", *header["files"]}
        for slot in result["slots"]:
            number = slot["number"]
            if slot["state"] == "PASS":
                row = ev.get(f"slots/{number}/2.json", ev[f"slots/{number}/1.json"])
                assert row["inclusion"]["sort_order"] == number and row["state"] == "PASS"
    else:
        assert header["completion"] is None
    return archives, result


class Acceptance(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)
        self.drive = DriveFixture()
        self.ai = AI()

    def produce(self, requests, **kwargs):
        return run_work(self.root, publication(requests, **kwargs), self.drive, self.ai)

    def test_day_and_plan_boundaries(self):
        for count in (1, 50, 500):
            vector = publication(specs([count]))
            day = Day(*vector, TRUST, STARTED)
            self.assertEqual(len(day.requests[0][0]["plan"]), count)
            with self.assertRaises(Capacity):
                Day(*vector, TRUST, STARTED, limit=100)
        for fn in (lambda r: r["plan"].pop(), lambda r: r["plan"][0].update(format_code="invalid"),
                   lambda r: r["plan"][0].update(allocation=2), lambda r: r.update(profile_sha256="1"*64)):
            with self.assertRaises(ValueError):
                Day(*publication(specs([2]), override=fn), TRUST, STARTED)
        constrained = specs([2])
        constrained[0]["settings"]["allocations"][0]["format_codes"] = ["true-false"]
        with self.assertRaisesRegex(ValueError, "compatible allocation"):
            Day(*publication(constrained), TRUST, STARTED)

    def test_input_accepts_monotonic_drive_versions_with_verified_bytes(self):
        queue, day, observation = publication(specs([1]))
        observation["day"] = [row | {"version": version} for row, version in zip(observation["day"], ("6", "7"))]
        observation["queue"] = [row | {"version": version} for row, version in zip(observation["queue"], ("8", "9"))]
        verified = Day(queue, day, observation, TRUST, STARTED)
        self.assertEqual(verified.originals["day_zip"], c.parse(queue)["day_zip"])
        self.assertEqual(verified.originals["queue"]["version"], "9")
        for rows, reason in ((list(reversed(observation["day"])), "version"),
                             ([observation["day"][0], observation["day"][1] | {"sha256Checksum": "0"*64}], "sha256Checksum"),
                             ([observation["day"][0], observation["day"][1] | {"sha256Checksum": None}], "sha256Checksum")):
            with self.assertRaisesRegex(ValueError, reason):
                Day(queue, day, observation | {"day": rows}, TRUST, STARTED)

    def test_input_tamper_stale_environment_versions_and_zip(self):
        queue, day, observation = publication(specs([1]))
        for bad in (queue+b" ", day+b" "):
            with self.assertRaises(ValueError):
                Day(bad if bad.startswith(b"{") else queue, bad if bad.startswith(b"PK") else day,
                    observation, TRUST, STARTED)
        for overrides in ({"environment": "production"}, {"queue_id": "different-queue"}, {"skill_sha": "a"*40}):
            with self.assertRaises(ValueError):
                Day(queue, day, observation, TRUST | overrides, STARTED)
        with self.assertRaises(ValueError):
            Day(queue, day, observation, TRUST, "2031-01-06T15:00:00Z")
        queue = c.json_bytes(c.parse(queue) | {"day_zip": c.parse(queue)["day_zip"] | {"version": "2"}})
        wrong = observation | {"queue": [row | {"size": len(queue), "sha256Checksum": c.sha(queue)}
                                         for row in observation["queue"]]}
        with self.assertRaisesRegex(ValueError, "day ZIP reference"):
            Day(queue, day, wrong, TRUST, STARTED)
        with self.assertRaisesRegex(ValueError, "ZIP member"):
            members(encode({"../x": b"x"}), {"content.json"}, LIMIT)

    def test_five_formats_order_and_earlier_request(self):
        results = self.produce(specs([5, 2]))
        self.assertEqual([result["counts"]["PASS"] for result in results], [5, 2], results)
        self.assertEqual([role for role, _ in self.ai.roles].count("official"), 2)
        first, _ = inspect_archives(self.drive, results[0])
        questions = first["completion"][1]["content.json"]["questions"]
        self.assertEqual([len(row["choices"]) for row in questions], [2, 3, 4, 5, 5])
        self.assertEqual([sum(choice["is_correct"] for choice in row["choices"]) for row in questions], [1, 1, 1, 1, 2])
        second, _ = inspect_archives(self.drive, results[1])
        self.assertEqual(second["evidence"][1]["inputs.json"]["population"]["earlier_same_day"], 5)
        self.assertTrue(any(key.startswith("same-day/") for role, data in self.ai.roles if role == "review"
                            for key in data["candidate_rows"]))
        request = specs([5])[0]
        settings = request["settings"]
        slot = {"number": 5, "format": settings["formats"][4], "allocation": settings["allocations"][0]}
        question = draft(slot, "test")
        question["choices"][1]["is_correct"] = False
        with self.assertRaisesRegex(ValueError, "answer count"):
            project(request, slot, question)
        question["choices"][1]["is_correct"] = True
        question["body"] = "![画像](https://example.org/image.png)"
        with self.assertRaisesRegex(ValueError, "Markdown or media"):
            project(request, slot, question)

    def test_group_revision_and_isolated_shared_images(self):
        [request] = specs([3])
        request.update(format="aut017-request-3", quality_rule=GROUP_RULE, media_comparison=GROUP_COMPARISON)
        settings = request["settings"]
        settings["question_groups"] = {"percentage": 67, "sizes": [2]}
        settings["formats"][0]["media"] = PNG_REQUIRED
        first = request["plan"][0]["format_code"]
        for index, row in enumerate(request["plan"]):
            row["media"] = PNG_REQUIRED if index < 2 else NO_MEDIA
            if index < 2:
                row.update(format_code=first, group={"id": "g-1", "size": 2, "position": index + 1})
        self.ai.group_media = self.ai.mismatch = self.ai.mismatch_first_only = True
        [outcome] = self.produce([request])
        archives, result = inspect_archives(self.drive, outcome)
        self.assertEqual(result["counts"]["PASS"], 3, result)
        content = archives["completion"][1]["content.json"]
        self.assertEqual(content["manifest"]["schema_version"], "1.1")
        self.assertEqual([x["question"] for x in content["question_groups"][0]["members"]], ["P0001", "P0002"])
        evidence = archives["evidence"][1]
        self.assertEqual(len(content["media_assets"]), 1)
        for revision in (1, 2):
            rows = [evidence[f"slots/{n}/{revision}.json"] for n in (1, 2)]
            self.assertEqual(rows[0]["shared_material"], rows[1]["shared_material"])
            self.assertEqual(len({row["answer"]["response"]["context_id"] for row in rows}), 2)
            self.assertLessEqual(max(row["answer"]["fixed_at"] for row in rows),
                                 min(row["disclosure"]["disclosed_at"] for row in rows))
        self.assertNotEqual(evidence["slots/2/1.json"]["blind"]["shared_material"],
                            evidence["slots/2/2.json"]["blind"]["shared_material"])
        self.assertNotIn("slots/3/2.json", evidence)

    def test_group_partial_result_keeps_independent_and_rejects_wrong_order(self):
        [request] = specs([3])
        request.update(format="aut017-request-3", quality_rule=GROUP_RULE, media_comparison=GROUP_COMPARISON)
        request["settings"]["question_groups"] = {"percentage": 70, "sizes": [2]}
        for index in range(2):
            request["plan"][index].update(format_code=request["plan"][0]["format_code"],
                                          group={"id": "g-1", "size": 2, "position": index + 1})
        self.ai.group_quality_failure = 1
        [outcome] = self.produce([request])
        archives, result = inspect_archives(self.drive, outcome)
        self.assertEqual([row["state"] for row in result["slots"]], ["FAIL", "HELD", "PASS"], result)
        self.assertEqual(archives["completion"][1]["content.json"]["question_groups"], [])
        request["plan"][0]["group"]["position"] = 2
        with self.assertRaisesRegex(ValueError, "fixed group membership"):
            Day(*publication([request]), TRUST, STARTED)

    def test_independent_request_compares_registered_group_material(self):
        [request] = specs([1])
        request.update(format="aut017-request-3", quality_rule=GROUP_RULE, media_comparison=GROUP_COMPARISON)
        plan = request["settings"]
        slot = {"number": 1, "format": plan["formats"][0], "allocation": plan["allocations"][0]}
        registered = draft(slot, f"{request['certification']}の問題文1") | {
            "certification": "other-cert", "code": "prior-member", "version_no": 1,
        }
        material = {"certification": "other-cert", "body": "以前の比較資料", "media": [],
                    "material_sha256": "a" * 64, "members": [{"question": "prior-member", "version_no": 1}]}
        [outcome] = self.produce([request], registered=[registered], registered_groups=[material])
        archives, result = inspect_archives(self.drive, outcome)
        self.assertEqual(result["counts"]["PASS"], 1, result)
        evidence = archives["evidence"][1]["slots/1/1.json"]["comparison"]
        self.assertEqual(evidence["matches"], {"registered/1": "SIMILAR"})
        self.assertIn("registered/1", evidence["media_evidence"])
        review = next(data for stage, data in self.ai.roles if stage == "review")
        self.assertEqual(review["candidate_rows"]["registered/1"]["shared_material"]["body"], "以前の比較資料")

    def test_failed_group_keeps_another_group_and_independent_question(self):
        [request] = specs([5])
        request.update(format="aut017-request-3", quality_rule=GROUP_RULE, media_comparison=GROUP_COMPARISON)
        request["settings"]["question_groups"] = {"percentage": 80, "sizes": [2]}
        for index in range(4):
            head = index // 2 * 2
            request["plan"][index].update(format_code=request["plan"][head]["format_code"],
                                          group={"id": f"g-{head // 2 + 1}", "size": 2, "position": index % 2 + 1})
        self.ai.group_quality_failure = 1
        [outcome] = self.produce([request])
        archives, result = inspect_archives(self.drive, outcome)
        self.assertEqual([row["state"] for row in result["slots"]], ["FAIL", "HELD", "PASS", "PASS", "PASS"])
        content = archives["completion"][1]["content.json"]
        self.assertEqual([row["local_id"] for row in content["questions"]], ["P0003", "P0004", "P0005"])
        self.assertEqual([[m["question"] for m in group["members"]] for group in content["question_groups"]],
                         [["P0003", "P0004"]])

    def test_media_generation_blind_delivery_and_correction(self):
        self.ai.mismatch = self.ai.mismatch_first_only = self.ai.correct_figure = True
        [outcome] = self.produce(media_specs())
        archives, result = inspect_archives(self.drive, outcome)
        self.assertEqual(result["counts"]["PASS"], 5, result)
        evidence = archives["evidence"][1]
        first, second = [evidence[f"slots/1/{revision}.json"] for revision in (1, 2)]
        self.assertEqual(first["state"], "FAIL")
        self.assertNotEqual(first["figures"][0]["bytes"]["sha256"], second["figures"][0]["bytes"]["sha256"])
        self.assertNotEqual(first["answer"]["response"]["context_id"], second["answer"]["response"]["context_id"])
        self.assertEqual(evidence["manifest.json"]["format"], "aut017-evidence-2")
        self.assertEqual(len(archives["completion"][1]["content.json"]["media_assets"]), 15)
        self.assertEqual(len([key for key in evidence if aut017_media.IMAGE_PATH.fullmatch(key)]), 18)

    def test_media_comparison_ignores_codes_but_compares_question_intent(self):
        base = {"body": "Read the maximum value. ![](media:first)",
                "choices": [{"body": "8"}, {"body": "12"}], "comparison_media": [{"sha256": "a" * 64}]}
        duplicate = base | {"body": "Read the maximum value. ![](media:recolored)",
                            "comparison_media": [{"sha256": "b" * 64}]}
        other = base | {"body": "Find the month with a total of eight. ![](media:third)",
                        "choices": [{"body": "April"}, {"body": "May"}]}
        population = Population({"1": base, "2": duplicate, "3": other}, with_media=True)
        self.assertEqual(population.candidates("1", population), {"2": "EXACT", "3": "SIMILAR"})

    def test_visual_registered_duplicate_and_distinct_questions(self):
        [request] = media_specs(1)
        knowledge = request["settings"]["allocations"][0]["knowledge_code"]
        source = figure(1)
        php = os.environ.get("PHP_CLI", "php")
        original = subprocess.check_output([php, SKILL / "aut017_s050.php", "figure"],
                                           input=c.json_bytes(source["data"]))
        recolored = subprocess.check_output([php, "-r", """
            $png = imagecreatefromstring(stream_get_contents(STDIN));
            for ($y = 0; $y < imagesy($png); $y++) {
                for ($x = 0; $x < imagesx($png); $x++) {
                    imagesetpixel($png, $x, $y, imagecolorat($png, $x, $y) ^ 0x123456);
                }
            }
            imagepng($png);
        """], input=original)
        different = subprocess.check_output([php, SKILL / "aut017_s050.php", "figure"],
                                            input=c.json_bytes(source["data"] | {"points": [["Apr", 6], ["May", 8]]}))
        second_chart = subprocess.check_output([php, SKILL / "aut017_s050.php", "figure"],
                                               input=c.json_bytes(figure(2)["data"]))
        self.assertNotEqual(c.sha(original), c.sha(recolored))
        for mode, png, should in (("recolored", recolored, "FAIL"), ("same-image", original, "PASS"),
                                  ("new-conditions", different, "PASS"), ("unavailable", different, "HELD"),
                                  ("unviewed", different, "HELD"), ("local-change", different, "HELD"),
                                  ("unapproved-code", different, "HELD")):
            with self.subTest(mode=mode), tempfile.TemporaryDirectory() as root:
                sha = c.sha(png)
                assets = [{"code": code, "sha256": c.sha(raw), "mime_type": "image/png"}
                          for code, raw in (("registered-chart", png), ("registered-other", second_chart))]
                images = {c.sha(raw): {"size": len(raw), "mime": "image/png",
                                       "base64": base64.b64encode(raw).decode(), "codes": [asset["code"]]}
                          for asset, raw in zip(assets, (png, second_chart))}
                if mode == "unavailable":
                    del images[sha]
                if mode == "unapproved-code":
                    images[sha]["codes"] = ["different-authorized-code"]
                stem = ("登録図から異なる観測期間を判断する。" if mode == "same-image"
                        else f"{request['certification']}の問題文1")
                row = {"code": "registered-question", "version_no": 2, "content_hash": "a" * 64,
                       "body": stem + "\n\n![](media:registered-chart)", "knowledge": knowledge,
                       "choices": [{"body": "選択肢1"}, {"body": "選択肢2\n\n![](media:registered-other)"}],
                       "media": [asset["code"] for asset in assets], "sources": []}
                vector = publication([copy.deepcopy(request)], registered=[row], media_assets=assets,
                                     registered_images=images)
                ai, drive = AI(), DriveFixture()
                ai.duplicate_candidate = "registered/1" if mode == "recolored" else None
                ai.unreadable_candidate = "registered/1" if mode == "unviewed" else None
                ai.corrupt_candidate = sha if mode == "local-change" else None
                [outcome] = run_work(Path(root), vector, drive, ai)
                archives, result = inspect_archives(drive, outcome)
                self.assertEqual(result["counts"][should], 1, result)
                comparison = archives["evidence"][1]["slots/1/1.json"]["comparison"]
                self.assertIn("registered/1", comparison["matches"])
                if mode in ("unavailable", "unapproved-code"):
                    self.assertIsNone(comparison["media_evidence"]["registered/1"])
                else:
                    prompts = [data for role, data in ai.roles if role == "review"]
                    candidate = prompts[0]["candidate_rows"]["registered/1"]
                    self.assertEqual(candidate["comparison_version"]["version_no"], 2)
                    self.assertEqual(candidate["comparison_media"][0]["sha256"], sha)
                    self.assertIn(sha, comparison_media.attachments(prompts[0]))

    def test_visual_exact_needs_same_image_at_same_position(self):
        base = {"body": "最大値はどれか。 ![](media:chart)", "choices": [{"body": "8"}, {"body": "12"}],
                "comparison_media": [{"code": "chart", "sha256": "a" * 64}]}
        same = base | {"body": "最大値はどれか。 ![](media:copy)",
                       "comparison_media": [{"code": "copy", "sha256": "a" * 64}]}
        different = base | {"comparison_media": [{"code": "chart", "sha256": "b" * 64}]}
        population = Population({"1": base, "2": same, "3": different}, with_media=True, visual=True)
        self.assertEqual(population.candidates("1", population), {"2": "EXACT", "3": "SIMILAR"})

    def test_visual_recheck_requires_corrected_comparison_source(self):
        self.ai.mismatch = self.ai.mismatch_first_only = self.ai.correct_figure = True
        [outcome] = self.produce(media_specs(2))
        archives, result = inspect_archives(self.drive, outcome)
        self.assertEqual(result["counts"]["PASS"], 2, result)
        slot = archives["evidence"][1]["slots/2/1.json"]
        self.assertNotEqual(slot["initial_comparison"]["media_evidence"]["1"], slot["comparison"]["media_evidence"]["1"])
        [prompt] = [data for role, data in self.ai.roles if role == "recheck"]
        self.assertEqual(prompt["candidate_rows"]["1"]["comparison_version"]["revision"], 2)
        self.assertEqual(prompt["candidate_rows"]["1"]["comparison_media"][0]["data"]["points"][0][1], 9)

    def test_visual_unviewable_recheck_is_held(self):
        self.ai.mismatch = self.ai.mismatch_first_only = self.ai.correct_figure = self.ai.unreadable_recheck = True
        [outcome] = self.produce(media_specs(2))
        archives, result = inspect_archives(self.drive, outcome)
        self.assertEqual(result["counts"]["HELD"], 1, result)
        self.assertEqual(result["counts"]["PASS"], 1, result)
        self.assertEqual(archives["completion"][1]["manifest.json"]["passed_slots"], [1])

    def test_visual_uses_prior_and_same_day_structured_sources(self):
        [first] = media_specs(1)
        second = copy.deepcopy(first)
        second.update(order=2, request_uuid=str(uuid.UUID(int=2)), certification="other-2", exam="edition-2")
        second["settings"]["exam_version_code"] = second["exam"]
        knowledge = first["settings"]["allocations"][0]["knowledge_code"]
        source = figure(1)["data"]
        prior = {
            "environment": "staging", "state": "HELD", "request_id": "previous", "run_id": "previous",
            "attempt_id": "prior-attempt", "production_id": "P0001", "revision": 2, "sha256": "b" * 64,
            "original": {"sha256": "c" * 64, "object": "b" * 64}, "body": "観測件数を問う過去問題。 ![](media:old)",
            "knowledge": knowledge, "choices": [{"body": "A"}, {"body": "B"}], "media": ["old"],
            "comparison_media": [{"sha256": "d" * 64, "data": source}],
            "comparison_version": {"local_id": "P0001", "revision": 2, "sha256": "e" * 64},
        }
        results = self.produce([first, second], prior=[prior])
        self.assertEqual([result["counts"]["PASS"] for result in results], [1, 1], results)
        prompt = [data for role, data in self.ai.roles if role == "review"][-1]
        earlier = f"same-day/{first['request_uuid']}/1"
        self.assertEqual(prompt["candidate_rows"]["prior/1"]["comparison_media"][0]["data"], source)
        self.assertEqual(prompt["candidate_rows"][earlier]["comparison_media"][0]["data"], source)
        self.assertIsNotNone(prompt["items"]["1"]["media_evidence"]["prior/1"])
        self.assertIsNotNone(prompt["items"]["1"]["media_evidence"][earlier])

    def test_media_alignment_failure_cannot_enter_completion(self):
        self.ai.image_alignment_failure = 1
        [outcome] = self.produce(media_specs(strict=False))
        archives, result = inspect_archives(self.drive, outcome)
        self.assertEqual(result["counts"]["FAIL"], 1, result)
        self.assertEqual(result["counts"]["PASS"], 4)
        self.assertEqual(archives["completion"][1]["manifest.json"]["passed_slots"], [2, 3, 4, 5])

    def test_media_failures_and_text_mixed(self):
        self.ai.unviewable = True
        self.ai.figure_failure = 1
        [outcome] = self.produce(media_specs(mixed=True, strict=False))
        archives, result = inspect_archives(self.drive, outcome)
        self.assertEqual(result["counts"], {"PASS": 1, "FAIL": 1, "HELD": 3, "UNPRODUCED": 0}, result)
        self.assertEqual(archives["completion"][1]["content.json"]["questions"][0]["media"], [])
        unavailable = archives["evidence"][1]["slots/3/1.json"]
        self.assertNotIn("disclosure", unavailable)
        self.assertNotIn("answer", unavailable)
        self.assertIn("unavailable_answer", unavailable)

    def test_official_modes_and_incomplete_ranges(self):
        for mode in ("ALL", "RELATED_CANDIDATES", "skip-one", "move", "outstanding"):
            with self.subTest(mode=mode), tempfile.TemporaryDirectory() as root:
                self.root, self.drive = Path(root), DriveFixture()
                self.ai.official_mode = mode
                requests = specs([1])
                official = requests[0]["settings"]["official_references"][0]
                official.update(status="PUBLISHED", usage_terms="fixture",
                                verification_mode=mode if mode in ("ALL", "RELATED_CANDIDATES") else "ALL")
                archives, result = inspect_archives(self.drive, self.produce(requests)[0])
                self.assertEqual(result["counts"]["PASS" if mode in ("ALL", "RELATED_CANDIDATES") else "HELD"], 1)
                if mode == "RELATED_CANDIDATES":
                    self.assertFalse(archives["evidence"][1]["inputs.json"]["official"][0]["scope"]["items"])
        for status in ("UNVERIFIED", "UNAVAILABLE"):
            with self.subTest(status=status), tempfile.TemporaryDirectory() as root:
                self.root, self.drive = Path(root), DriveFixture()
                self.ai.official_mode = status
                outcome = self.produce(specs([1]))[0]
                archives, result = inspect_archives(self.drive, outcome)
                self.assertEqual(result["counts"]["UNPRODUCED"], 1)
                self.assertEqual(archives["evidence"][1]["inputs.json"]["official"][0]["observed"], status)

    def test_revision_and_quality_holds(self):
        self.ai.mismatch = True
        [outcome] = self.produce(specs([1]))
        archives, result = inspect_archives(self.drive, outcome)
        self.assertEqual(result["counts"]["PASS"], 1)
        self.assertEqual(result["quality_summary"]["detected_major_defects"], 1)
        self.assertEqual(result["quality_summary"]["residual_major_defects"]["passed"], 0)
        rows = archives["evidence"][1]
        self.assertFalse(rows["slots/1/1.json"]["answer_agrees"])
        self.assertTrue(rows["slots/1/2.json"]["answer_agrees"])
        self.assertNotEqual(rows["slots/1/1.json"]["answer"]["response"]["context_id"],
                            rows["slots/1/2.json"]["answer"]["response"]["context_id"])
        self.assertLessEqual(rows["slots/1/2.json"]["answer"]["fixed_at"],
                             rows["slots/1/2.json"]["disclosure"]["disclosed_at"])
        for mode, expected in (("item", (1, 1)), ("batch", (0, 2)), ("reuse", (0, 2)), ("unobserved", (0, 2))):
            with self.subTest(mode=mode), tempfile.TemporaryDirectory() as root:
                self.root, self.drive, self.ai = Path(root), DriveFixture(), AI()
                self.ai.reuse = mode == "reuse"
                self.ai.review_mode = mode
                archives, result = inspect_archives(self.drive, self.produce(specs([2]))[0])
                self.assertEqual((result["counts"]["PASS"], result["counts"]["HELD"]), expected)
                self.assertEqual(bool(result["batch_hold"]), mode in ("batch", "reuse"))

    def test_independent_evidence_across_cli_boundaries(self):
        class EvidenceFixture(AI):
            def __call__(self, role, delivery, group, revision):
                event = super().__call__(role, delivery, group, revision)
                if role == "solve":
                    self.answer_received_at = event["received_at"]
                if role == stage:
                    envelope = event["launch"] if field in ("launched_at", "inherited_context", "reviewer_context_id") else event
                    if value is None:
                        del envelope[field]
                    else:
                        envelope[field] = self.answer_received_at if value == "before-seal" else value
                return event

        before_request = "2000-01-01T00:00:00Z"
        cases = (
            ("valid", None, None, None),
            ("official", "context_id", None, "'context_id'"),
            ("official", "observations", [], "official scope unconfirmed"),
            ("review", "context_id", "other-reviewer", "reviewer context or sequence mismatch"),
            ("review", "sent_at", "before-seal", "group response identity or timeline"),
            ("review", "received_at", before_request, "group response identity or timeline"),
            ("review", "received_at", "2031-01-06T00:00:00.123456789Z", "UTC time required"),
            ("review", "sent_at", "2031-01-06T00:00:00+00:00", "UTC time required"),
            ("solve", "launched_at", "2031-02-30T00:00:00.000000Z", "day is out of range for month"),
            ("solve", "launched_at", before_request, "independent reviewer launched before the question was fixed"),
            ("solve", "inherited_context", "PARENT", "independent reviewer boundary"),
            ("solve", "launch", None, "'launch'"),
            ("solve", "reviewer_context_id", None, "'reviewer_context_id'"),
            ("review", "sent_at", None, "'sent_at'"),
        )
        roles = ["official", "author", "solve", "review"]
        for stage, field, value, reason in cases:
            with self.subTest(stage=stage, field=field), tempfile.TemporaryDirectory() as root:
                drive, ai = DriveFixture(), EvidenceFixture()
                [outcome] = run_work(Path(root), publication(specs([1])), drive, ai, cli=True)
                archives, result = inspect_archives(drive, outcome)
                evidence = archives["evidence"][1]
                self.assertEqual(result["batch_hold"], reason)
                self.assertEqual(result["counts"]["PASS"], int(reason is None))
                expected_roles = roles if reason is None else roles[:roles.index(stage) + 1]
                self.assertEqual([role for role, _ in ai.roles], expected_roles)
                if reason is None:
                    row = evidence["slots/1/1.json"]
                    answer, review = row["answer"]["response"], row["review"]
                    official = evidence["inputs.json"]["official_observation"]
                    self.assertNotIn("launch", official)
                    self.assertNotEqual(official["context_id"], answer["context_id"])
                    self.assertEqual(answer["context_id"], answer["launch"]["reviewer_context_id"])
                    self.assertEqual(answer["context_id"], review["context_id"])
                    timestamps = (official["sent_at"], *[item["opened_at"] for item in official["observations"]],
                                  official["received_at"], row["author"]["sent_at"], row["author"]["received_at"],
                                  row["fixed_at"], answer["launch"]["launched_at"], answer["sent_at"], answer["received_at"],
                                  row["answer"]["fixed_at"], row["disclosure"]["disclosed_at"],
                                  review["sent_at"], review["received_at"])
                    for timestamp in timestamps:
                        self.assertRegex(timestamp, r"\.\d{6}Z$")
                    instants = list(map(c.instant, timestamps))
                    self.assertEqual(instants, sorted(instants))
                else:
                    self.assertNotIn("completion", archives)
                    if reason == "official scope unconfirmed":
                        self.assertFalse(evidence["inputs.json"]["official"][0]["confirmed"])
                    else:
                        self.assertEqual(evidence["inputs.json"]["unconfirmed_event"]["phase"],
                                         "seal" if stage == "solve" else stage)
                    if stage == "official":
                        self.assertEqual(result["counts"]["UNPRODUCED"], 1)
                        self.assertNotIn("slots/1/1.json", evidence)
                    if stage == "solve":
                        self.assertNotIn("disclosure", evidence["slots/1/1.json"])

    def test_source_public_link_is_evaluated_separately_from_internal_access(self):
        terms = {"link_conditions": "公開リンク先のみ掲載可", "link_basis": "提供元の規約を確認"}
        for public, mode, expected in (
            (None, None, "PASS"),
            ("https://example.org/publisher", None, "PASS"),
            ("https://example.org/link", None, "PASS"),
            ("https://example.org/link", "unconfirmed-link", "HELD"),
            ("https://example.org/link", "unobserved-link", "HELD"),
            ("https://example.org/link", "wrong-link", "HELD"),
            (None, "unobserved", "HELD"),
        ):
            with self.subTest(public=public, mode=mode), tempfile.TemporaryDirectory() as root:
                self.root, self.drive, self.ai = Path(root), DriveFixture(), AI()
                self.ai.review_mode = mode
                policy = terms | {"public_url": public}
                [outcome] = self.produce(specs([1]), source_link=policy)
                archives, result = inspect_archives(self.drive, outcome)
                self.assertEqual(result["counts"][expected], 1)
                for role in ("author", "review"):
                    data = next(data for stage, data in self.ai.roles if stage == role)
                    sources = (next(iter(data.values()))["sources"] if role == "author"
                               else data["items"]["1"]["quality"]["source_catalog"])
                    self.assertEqual(sources[0]["public_url"], public)
                    self.assertEqual(sources[0]["link_basis"], terms["link_basis"])
                record = archives["evidence"][1]["slots/1/1.json"]
                claim = record["review"]["output"]["rights"]["sources"][0]
                self.assertEqual(claim["url"], "https://example.org/publisher")
                if expected == "PASS":
                    self.assertEqual(claim.get("public_link", {}).get("url"), public)
                else:
                    self.assertEqual(record["source_issues"],
                                     ["source_access_unobserved" if public is None else "source_public_link"])

    def test_revision_is_limited_to_failed_slot_and_rechecks_changed_candidates(self):
        self.ai.mismatch = True
        self.ai.mismatch_first_only = True
        archives, result = inspect_archives(self.drive, self.produce(specs([11]))[0])
        self.assertEqual(result["counts"]["PASS"], 11)
        evidence_rows = archives["evidence"][1]
        self.assertIn("slots/1/2.json", evidence_rows)
        self.assertNotIn("slots/2/2.json", evidence_rows)
        initial = evidence_rows["slots/2/1.json"]
        recheck = initial["comparison"]["event"]
        self.assertEqual(initial["review"]["context_id"], recheck["context_id"])
        self.assertLessEqual(c.instant(initial["review"]["received_at"]), c.instant(recheck["sent_at"]))
        self.assertIn("initial_comparison", initial)
        authors = [data for role, data in self.ai.roles if role == "author"]
        self.assertEqual([len(group) for group in authors], [10, 1, 1])

    def test_duplicate_revisions_and_registered_and_prior(self):
        self.ai.same_body = True
        _, result = inspect_archives(self.drive, self.produce(specs([6]))[0])
        self.assertEqual(result["counts"]["FAIL"], 4)
        self.assertTrue(any(role == "author" and any("revision" in row for row in payload.values()) for role, payload in self.ai.roles))
        for population in ("registered", "prior"):
            with self.subTest(population=population), tempfile.TemporaryDirectory() as root:
                self.root, self.drive = Path(root), DriveFixture()
                req = specs([1])[0]
                slot = {"format": req["settings"]["formats"][0], "allocation": req["settings"]["allocations"][0]}
                original = draft(slot, "共通の問題文") | {"version_no": 3, "code": "old-other-cert", "state": "HELD",
                    "environment": "staging", "production_id": "P001", "request_id": "original",
                    "sha256": "a"*64, "original": {"object": "a"*64, "sha256": "a"*64}}
                _, result = inspect_archives(self.drive, self.produce([req], **{population: [original]})[0])
                self.assertEqual(result["counts"]["FAIL"], 1)

    def test_upload_reconciliation_and_no_new_attempt_for_partial(self):
        self.drive.lose = {"completion", "evidence"}
        vector = publication(specs([1]))
        first = run_work(self.root, vector, self.drive, self.ai)
        self.assertEqual(first[0]["phase"], "submitted", first)
        role_count = len(self.ai.roles)
        self.assertIsNone(aut017.next_request(self.root))
        self.assertEqual(len(self.drive.calls), 2)
        with tempfile.TemporaryDirectory() as root:
            self.assertEqual(run_work(Path(root), vector, self.drive, self.ai)[0]["state"], "BLOCKED")
        self.assertEqual(len(self.ai.roles), role_count)
        with tempfile.TemporaryDirectory() as root:
            partial = DriveFixture()
            partial.not_created = {"evidence"}
            outcome = run_work(Path(root), vector, partial, AI())[0]
            self.assertIn("upload unconfirmed", outcome["reason"])
            work = outcome["work"]
            with self.assertRaisesRegex(ValueError, "prior upload"):
                work.send("evidence", partial.inventory(work.folder, work.prefix))
            self.assertEqual(len(partial.calls), 2)

    def test_command_line_connector_without_php_and_unobserved_drive_version(self):
        queue, raw, observations = publication(specs([1]))
        for pair in observations.values():
            for observed in pair:
                observed.pop("version", None)
                observed.pop("sha256Checksum", None)
        [outcome] = run_work(self.root, (queue, raw, observations), self.drive, self.ai, cli=True)
        archives, result = inspect_archives(self.drive, outcome)
        self.assertIsNone(result["binding"]["originals"]["queue"]["version"])
        self.assertEqual(result["counts"]["PASS"], 1)
        document = archives["completion"][1]["content.json"]
        php = os.environ.get("PHP_CLI", "php")
        helper = SKILL / "aut017_s050.php"
        subprocess.run([php, str(helper), "content"], input=c.json_bytes(document), check=True)

    def test_approved_partial_scope_is_preserved(self):
        request = specs([1])[0]
        slot = {"format": request["settings"]["formats"][0], "allocation": request["settings"]["allocations"][0]}
        pin = {"request_id": "prior-request", "run_id": "prior-run", "attempt_id": "prior-attempt"}
        prior = pin | draft(slot, "既存保留の問題") | {"state": "HELD", "environment": "staging", "production_id": "P001",
            "sha256": "a"*64, "original": {"object": "a"*64, "sha256": "a"*64}}
        partial = pin | {"missing": "evidence", "recovered": ["P001"], "unconfirmed": ["P002"], "originals": {}}
        [outcome] = self.produce([request], prior=[prior], incomplete=[partial])
        archives, result = inspect_archives(self.drive, outcome)
        self.assertEqual(result["counts"]["PASS"], 1)
        scope = archives["evidence"][1]["inputs.json"]
        self.assertEqual(scope["comparison_incomplete"], [partial])
        self.assertEqual(scope["population"]["prior"], 1)

    def test_single_zip_empty_stale_and_invalid(self):
        now = c.now()
        date = c.instant(now).astimezone(JST).date()
        [request] = specs([1])
        request["production_date"] = date.isoformat()
        trust = TRUST | {"request_id": TRUST["day_id"], "request_uuid": request["request_uuid"]}

        def read(raw, settings=trust, observed=None):
            return SingleRequest(raw, observed or observe_single(raw, trust), settings, now, now)

        raw = single_vector(request, now)
        self.assertEqual(read(raw).request["request_uuid"], request["request_uuid"])
        observations = observe_single(raw, trust)
        for row in observations["request_zip"]:
            row.pop("version")
            row.pop("sha256Checksum")
        self.assertNotIn("version", read(raw, observed=observations).originals["request_zip"])
        with self.assertRaises(NoCurrentRequest):
            read(b"")
        with self.assertRaises(NoCurrentRequest):
            read(single_vector(request | {"production_date": (date - timedelta(days=1)).isoformat()}, now))
        _, old_day, _ = publication([copy.deepcopy(request) | {
            "production_date": (date - timedelta(days=1)).isoformat(),
        }])
        with self.assertRaises(NoCurrentRequest):
            read(old_day)
        for invalid, detail in (
            (b"garbage", "ZIP signature"),
            (single_vector(request | {"environment": "production"}, now), "environment"),
            (single_vector(request | {"question_count": 2}, now), "plan quantity"),
        ):
            with self.assertRaisesRegex(ValueError, detail):
                read(invalid)
        with self.assertRaisesRegex(ValueError, "UUID"):
            read(raw, trust | {"request_uuid": str(uuid.uuid4())})
        with aut017.zipfile.ZipFile(aut017.io.BytesIO(raw)) as archive:
            files = {name: archive.read(name) for name in archive.namelist()}
        with self.assertRaisesRegex(ValueError, "member"):
            read(encode(files | {"requests/extra.zip": b"extra"}))
        with self.assertRaisesRegex(ValueError, "hash"):
            read(encode(files | {"request.json": b"{}"}))
        observations = observe_single(raw, trust)
        observations["request_zip"][1]["sha256Checksum"] = "f" * 64
        with self.assertRaisesRegex(ValueError, "sha256Checksum"):
            read(raw, observed=observations)

    def test_single_cli_fetches_one_input_and_reuses_it_for_begin(self):
        now = c.now()
        [request] = specs([1])
        request["production_date"] = c.instant(now).astimezone(JST).date().isoformat()
        request["quality_contract"] = {"format": aut017.operations.QUALITY_CONTRACT,
                                       "policy": aut017.operations.POLICY}
        trust = TRUST | {"request_id": TRUST["day_id"]}
        raw = single_vector(request, now)
        path = self.root / "input.zip"
        path.write_bytes(raw)
        data = self.root / "input.json"
        data.write_bytes(c.json_bytes({"publication_format": SINGLE, "trust": trust, "request_path": str(path),
                                       "started_at": now, "request_acquired_at": now,
                                       "observation": observe_single(raw, trust)}))
        work = self.root / "work"
        with (patch.object(sys, "argv", ["aut017.py", str(work), "start", str(data)]),
              patch.object(batch, "checked_commit", return_value=trust["skill_sha"]),
              patch.object(subprocess, "check_output", return_value=b""),
              patch.object(aut017, "read", wraps=aut017.read) as fetch,
              patch("builtins.print") as output):
            aut017.main()
        fetch.assert_called_once_with(path, allow_empty=True)
        self.assertEqual(c.parse(output.call_args.args[0].encode()),
                         {"phase": "begin", "request_uuid": request["request_uuid"]})
        path.unlink()
        step = aut017.next_request(work).start({"inventory": self.drive.inventory(trust["folder_id"], "")})
        self.assertEqual(step["phase"], "official")
        prepared = aut017.p.load(Path(step["confirmation_input"]))
        self.assertEqual(prepared["input_sha256"], c.digest(prepared["input"]))
        self.assertNotIn("response_contract", prepared)

    def test_single_zip_finishes_one_request_in_five_groups(self):
        now = c.now()
        [request] = specs([50])
        request["production_date"] = c.instant(now).astimezone(JST).date().isoformat()
        self.ai.distinct = True
        trust = TRUST | {"request_id": TRUST["day_id"]}
        raw = single_vector(request, now)
        [outcome] = run_work(self.root, (None, raw, observe_single(raw, trust)), self.drive, self.ai,
                             trust=trust, started=now, acquired=now)
        archives, result = inspect_archives(self.drive, outcome)
        self.assertEqual(result["counts"]["PASS"], 50, result.get("batch_hold"))
        self.assertEqual(set(archives), {"result"})
        self.assertEqual(self.drive.calls, [f"aut018-{request['request_uuid']}-result.zip"])
        self.assertEqual(self.drive.reads, ["fixture-1"])
        self.assertEqual(set(result["binding"]["originals"]), {"request_zip"})
        self.assertEqual(aut017.collections.Counter(role for role, _ in self.ai.roles),
                         {"official": 1, "author": 5, "solve": 5, "review": 5})
        self.assertFalse((self.root / "queue.json").exists())
        self.assertFalse((self.root / "requests").exists())
        self.assertIsNone(aut017.next_request(self.root))

    def err02_single(self, ai, request, *, legacy=False):
        now = c.now()
        request["production_date"] = c.instant(now).astimezone(JST).date().isoformat()
        trust = TRUST | {"request_id": TRUST["day_id"]}
        raw = single_vector(request, now, legacy=legacy)
        with tempfile.TemporaryDirectory() as isolated:
            drive = DriveFixture()
            [outcome] = run_work(Path(isolated), (None, raw, observe_single(raw, trust)), drive, ai,
                                 trust=trust, started=now, acquired=now, checked=True)
            archives, report = inspect_archives(drive, outcome)
        return archives["result"][1], report

    def err02_reference(self, request, mode, count=2):
        fixed = request["settings"]["official_references"][0]
        source = "https://example.org/publisher"  # Matches the isolated support catalog.
        plan = {"entry_location": "公式索引"}
        if mode == "ALL":
            plan["item_count"] = count
            plan["items"] = {f"source-Q{i}": {"url": source, "location": str(i),
                                            "view": "TEXT_AND_IMAGE" if i == count else "TEXT"}
                             for i in range(1, count + 1)}
        else:
            plan["searches"] = [{"url": source, "location": "検索対象の固定範囲", "query": "科目と分野の一致",
                                 "view": "TEXT"}]
        fixed.update(status="PUBLISHED", usage_terms="閲覧のみ。公式本文の保存・転記不可。",
                     verification_mode=mode, viewing_plan=plan)
        return fixed

    def test_err03_cli_confirms_three_candidate_plans_and_continues_after_item_failure(self):
        def wrong_complete_type(confirmation):
            confirmation["results"]["1"]["complete"] = "true"
            return confirmation

        def extra_observation_field(confirmation):
            confirmation["observations"][0]["opened"] = confirmation["observations"][0]["opened_at"]
            return confirmation

        format_errors = (
            (lambda data: c.json_bytes(data)[:-1], []),
            (lambda data: data | {"context_id": "unexpected"}, ["context_id"]),
            (wrong_complete_type, ["results", "1", "complete"]),
            (extra_observation_field, ["observations", 0, "opened"]),
        )
        for failure, retries, passed in ((None, (), 10), (None, format_errors, 10), ("item", (), 9),
                                         ("no-probe-view", (), 0), ("no-probe-view", format_errors, 0),
                                         ("wrong-digest", (), 0), ("future-observation", (), 0)):
            with self.subTest(failure=failure, format_retry=bool(retries)), tempfile.TemporaryDirectory() as isolated:
                class CoordinatorFixture(AI):
                    def official_confirmation(self, delivery):
                        data = super().official_confirmation(delivery)
                        if failure == "wrong-digest":
                            data["input_sha256"] = "a" * 64
                        elif failure == "future-observation":
                            data["observations"][0]["opened_at"] = "2099-01-01T00:00:00Z"
                        return data

                ai = CoordinatorFixture()
                ai.distinct = True
                ai.review_mode = "item" if failure == "item" else None
                ai.official_mode = failure
                [request] = specs([10])
                now = c.now()
                request.update(certification="fp3-fixture", production_date=c.instant(now).astimezone(JST).date().isoformat(),
                               quality_contract={"format": aut017.operations.QUALITY_CONTRACT,
                                                 "policy": aut017.operations.POLICY})
                fixed = self.err02_reference(request, "RELATED_CANDIDATES")
                for index in (2, 3):
                    additional = copy.deepcopy(fixed)
                    additional["viewing_plan"]["searches"][0].update(location=f"p.{index}", query=f"FP3級 分野{index}")
                    request["settings"]["official_references"].append(additional)
                trust = TRUST | {"request_id": TRUST["day_id"]}
                raw = single_vector(request, now)
                drive = DriveFixture()
                [outcome] = run_work(Path(isolated), (None, raw, observe_single(raw, trust)), drive, ai, cli=True,
                                     trust=trust, started=now, acquired=now, official_retries=retries)
                archives, report = inspect_archives(drive, outcome)
                self.assertEqual(report["counts"]["PASS"], passed, report)
                self.assertNotIn("official", [role for role, _ in ai.roles])
                rows = archives["result"][1]
                evidence = rows["inputs.json"]["official_observation"]
                if passed:
                    self.assertFalse(report["batch_hold"])
                    self.assertEqual(set(evidence), {"checked_at", "input_sha256", "observations"})
                    self.assertEqual(len(rows["inputs.json"]["official"]), 3)
                    self.assertTrue(all(c.instant(row["opened_at"]) <= c.instant(evidence["checked_at"])
                                        for row in evidence["observations"]))
                    self.assertLessEqual(c.instant(evidence["checked_at"]),
                                         c.instant(rows["slots/1/1.json"]["author"]["sent_at"]))
                else:
                    self.assertFalse(ai.roles)
                    self.assertEqual(report["counts"]["UNPRODUCED"], 10)
                    self.assertEqual(rows["inputs.json"]["response_corrections"]["stopped_stage"], "official")
                    if failure == "no-probe-view":
                        self.assertTrue(all("OFFICIAL_SCOPE_INSUFFICIENT" in ref["issues"]
                                            for ref in rows["inputs.json"]["official"]))

    def test_err02_all_preflight_requires_all_100_and_image(self):
        for count, mode, passed in ((91, None, 0), (91, "short-index", 0),
                                    (100, "no-images", 0), (100, None, 1)):
            with self.subTest(count=count, mode=mode):
                ai = AI()
                ai.official_visible, ai.official_mode = count, mode
                [request] = specs([1])
                fixed = self.err02_reference(request, "ALL", 100)
                if mode == "short-index":
                    fixed["viewing_plan"]["items"] = dict(list(fixed["viewing_plan"]["items"].items())[:91])
                archive, report = self.err02_single(ai, request)
                self.assertEqual(report["counts"]["PASS"], passed, report)
                self.assertEqual("author" in [role for role, _ in ai.roles], bool(passed))
                official = archive["inputs.json"]["official"][0]
                self.assertIs(official["scope"]["complete"], True)   # Deliberately overclaims incomplete observations.
                self.assertIs(official["confirmed"], bool(passed))
                if not passed:
                    self.assertIn("OFFICIAL_SCOPE_INSUFFICIENT", official["issues"])
                    self.assertEqual(len(official["scope"]["items"]), count)

    def test_err02_candidate_requires_fixed_search_and_exact_observed_position(self):
        for mode, passed in ((None, 1), ("no-search", 0), ("no-probe-view", 0), ("unobserved-position", 0), ("move", 0)):
            with self.subTest(mode=mode):
                ai = AI()
                ai.official_mode = mode
                [request] = specs([1])
                self.err02_reference(request, "RELATED_CANDIDATES")
                archive, report = self.err02_single(ai, request)
                self.assertEqual(report["counts"]["PASS"], passed, report)
                inputs = archive["inputs.json"]
                self.assertEqual(inputs["official"][0]["scope"]["items"], {})
                self.assertEqual(inputs["quality_progress"]["reviewed_revisions"], int(mode not in ("no-search", "no-probe-view")))
                if mode == "unobserved-position":
                    self.assertIn("REFERENCE_POSITION_MISMATCH", archive["slots/1/1.json"]["reason"])

    def test_err02_rights_checks_do_not_treat_permission_as_unconditional(self):
        for mode, issue in (
            (None, None),
            ("unapproved", "AI_SERVICE_RIGHTS_UNCONFIRMED"),
            ("no-policy", "AI_SERVICE_RIGHTS_UNCONFIRMED"),
            ("no-channel", "AI_SERVICE_RIGHTS_UNCONFIRMED"),
            ("no-provenance", "ITEM_PRODUCTION_RIGHTS_UNCONFIRMED"),
            ("unverified", "ITEM_PRODUCTION_RIGHTS_UNCONFIRMED"),
            ("copy", "RIGHTS_ASSESSMENT_THIRD_PARTY_FAIL"),
            ("prohibited-material", "RIGHTS_ASSESSMENT_MATERIALS_FAIL"),
            ("no-clock", "MEASURED_TIME_MISSING_OR_MISMATCH"),
        ):
            with self.subTest(mode=mode):
                ai = AI()
                ai.production_mode = mode
                archive, report = self.err02_single(ai, specs([1])[0])
                self.assertEqual(report["counts"]["PASS"], int(issue is None), report)
                progress = archive["inputs.json"]["quality_progress"]
                self.assertGreaterEqual(progress["reviewed_revisions"], 1)
                self.assertEqual(progress["comparison_passed_revisions"], int(issue is None))
                if issue:
                    self.assertGreaterEqual(progress["comparison_not_run_revisions"], 1)
                    self.assertIn(issue, archive["slots/1/1.json"]["source_issues"])

    def test_err02_revision_and_recheck_require_fresh_observations(self):
        class RevisionAI(AI):
            def __call__(self, role, delivery, group, revision):
                event = super().__call__(role, delivery, group, revision)
                if role == "review" and revision == 2:
                    entry = event["output"]["1"]["quality"]["rights"]
                    event["observations"] = [row for row in event["observations"]
                                             if row["opened_at"] != entry["rights_checked_at"]]
                return event

        ai = RevisionAI()
        ai.distinct = True
        ai.official_mode = "move-recheck"
        [request] = specs([2])
        ai.correction_certification = request["certification"]
        self.err02_reference(request, "RELATED_CANDIDATES")
        archive, report = self.err02_single(ai, request)
        self.assertEqual(report["counts"]["PASS"], 0, report)
        self.assertIn("MEASURED_TIME_MISSING_OR_MISMATCH", archive["slots/1/2.json"]["source_issues"])
        second = archive["slots/2/1.json"]
        self.assertIn("initial_comparison", second)
        self.assertIn("REFERENCE_POSITION_MISMATCH", second["reason"])

    def test_err02_fix01_candidate_search_needs_readability_with_or_without_candidates(self):
        for zero, missing, other_query, passed in (
            (True, False, False, 1), (True, True, False, 0),
            (False, True, False, 0), (True, False, True, 0),
        ):
            with self.subTest(zero=zero, missing=missing, other_query=other_query):
                ai = AI()
                ai.zero_candidates = zero
                ai.probe_other_query = other_query
                if missing:
                    ai.probe_missing.add("review")
                [request] = specs([1])
                self.err02_reference(request, "RELATED_CANDIDATES")
                archive, report = self.err02_single(ai, request)
                self.assertEqual(report["counts"]["PASS"], passed, report)
                if not passed:
                    self.assertEqual(archive["slots/1/1.json"]["state"], "HELD")
                    self.assertIn("OFFICIAL_SCOPE_INSUFFICIENT", archive["slots/1/1.json"]["reason"])

    def test_err02_fix01_revision_and_recheck_need_probe_readability(self):
        class MissingProbe(AI):
            def __call__(self, role, delivery, group, revision):
                if role == "review":
                    self.probe_missing = {"review"} if revision == 2 else set()
                return super().__call__(role, delivery, group, revision)

        for recheck_missing in (False, True):
            with self.subTest(recheck_missing=recheck_missing):
                ai = MissingProbe() if not recheck_missing else AI()
                ai.zero_candidates = ai.distinct = True
                if recheck_missing:
                    ai.probe_missing.add("recheck")
                [request] = specs([2])
                ai.correction_certification = request["certification"]
                self.err02_reference(request, "RELATED_CANDIDATES")
                archive, report = self.err02_single(ai, request)
                self.assertEqual(report["counts"]["PASS"], 1, report)
                held = "slots/2/1.json" if recheck_missing else "slots/1/2.json"
                self.assertEqual(archive[held]["state"], "HELD")
                self.assertIn("OFFICIAL_SCOPE_INSUFFICIENT", archive[held]["reason"])

    def test_err02_fix01_published_plan_and_issued_policy(self):
        [request] = specs([1])
        fixed = self.err02_reference(request, "ALL")
        del fixed["viewing_plan"]
        archive, report = self.err02_single(AI(), request)
        self.assertEqual(report["counts"]["UNPRODUCED"], 1)
        self.assertIn("OFFICIAL_SCOPE_INSUFFICIENT", archive["inputs.json"]["official"][0]["issues"])
        archive, report = self.err02_single(AI(), request, legacy=True)
        self.assertEqual(report["counts"]["PASS"], 1)
        self.assertNotIn("production_rights", archive["slots/1/1.json"])

        [request] = specs([1])
        ai = AI()
        ai.production_policy = ai.production_policy | {"id": "historical-approved-fixture"}
        request["quality_contract"] = {"format": aut017.operations.QUALITY_CONTRACT, "policy": ai.production_policy}
        archive, report = self.err02_single(ai, request)
        self.assertEqual(report["counts"]["PASS"], 1)
        self.assertEqual(archive["slots/1/1.json"]["production_rights"]["policy"], ai.production_policy)

    def test_err02_capture_uses_fixed_position_and_measured_time(self):
        operation = {"kind": "SEARCH", "url": "https://example.test/official", "location": "p.1", "query": "scope A"}
        before = c.now()
        captured = aut017.operations.observe(operation)["observation"]
        self.assertLessEqual(before, captured["opened_at"])
        self.assertLessEqual(captured["opened_at"], c.now())
        self.assertTrue(aut017.operations.viewed(operation, "SEARCH", [captured]))
        self.assertFalse(aut017.operations.viewed(operation | {"query": "scope B"}, "SEARCH", [captured]))
        with self.assertRaisesRegex(ValueError, "unexpected viewing evidence field"):
            aut017.operations.observe(operation | {"opened_at": before})

    def test_single_result_reconciles_upload_with_no_repeat(self):
        now = c.now()
        [request] = specs([1])
        request["production_date"] = c.instant(now).astimezone(JST).date().isoformat()
        trust = TRUST | {"request_id": TRUST["day_id"]}
        raw = single_vector(request, now)
        vector = (None, raw, observe_single(raw, trust))
        options = {"trust": trust, "started": now, "acquired": now}
        filename = f"aut018-{request['request_uuid']}-result.zip"
        self.drive.lose = {"result"}
        [outcome] = run_work(self.root, vector, self.drive, self.ai, cli=True, **options)
        self.assertEqual(outcome["phase"], "submitted")
        self.assertEqual(self.drive.calls, [filename])
        self.assertEqual(self.drive.reads, ["fixture-1"])
        with tempfile.TemporaryDirectory() as root:
            self.assertEqual(run_work(Path(root), vector, self.drive, AI(), **options)[0]["state"], "BLOCKED")
        with tempfile.TemporaryDirectory() as root:
            missing = DriveFixture()
            missing.not_created = {"result"}
            [pending] = run_work(Path(root), vector, missing, AI(), **options)
            work = pending["work"]
            found = missing.inventory(work.folder, work.prefix)
            with self.assertRaisesRegex(ValueError, "prior upload"):
                work.send("result", found)
            result_path = work.home / filename
            raw = result_path.read_bytes()
            with self.assertRaisesRegex(ValueError, "prior upload"):
                work.finish()
            self.assertEqual(result_path.read_bytes(), raw)
            for ident in ("conflict-a", "conflict-b"):
                missing.files[ident] = (metadata(work.folder, ident, filename, "application/zip", raw), raw)
            with self.assertRaisesRegex(ValueError, "ambiguous"):
                work.confirm("result", {"inventory": missing.inventory(work.folder, work.prefix)})
            self.assertEqual(missing.calls, [filename])
            self.assertEqual(missing.reads, [])

    def test_full_50_and_500_with_simulated_workers(self):
        for count in (50, 500):
            with self.subTest(count=count), tempfile.TemporaryDirectory() as root:
                self.root, self.drive, self.ai = Path(root), DriveFixture(), AI()
                self.ai.distinct = True
                [request] = specs([count])
                settings = request["settings"]
                original = settings["allocations"][0]
                settings["allocations"] = [
                    original | {"knowledge_code": f"fixture-{number}", "learning_goal": f"Fixture goal {number}"}
                    for number in range(1, count + 1)
                ]
                for row in request["plan"]:
                    row["allocation"] = row["number"]
                archives, result = inspect_archives(self.drive, self.produce([request])[0])
                self.assertEqual(result["counts"]["PASS"], count, result.get("batch_hold"))
                self.assertEqual(len(archives["completion"][1]["content.json"]["exam_questions"]), count)
                groups = count // 10
                self.assertEqual(aut017.collections.Counter(role for role, _ in self.ai.roles),
                                 {"official": 1, "author": groups, "solve": groups, "review": groups})

    def test_format_correction_mixed_30_and_recovered_50(self):
        for count, pass_count, recovered in ((30, 20, False), (50, 50, True), (10, 0, False)):
            with self.subTest(count=count), tempfile.TemporaryDirectory() as isolated:
                now = c.now()
                [request] = specs([count])
                request["production_date"] = c.instant(now).astimezone(JST).date().isoformat()
                trust = TRUST | {"request_id": TRUST["day_id"]}
                raw = single_vector(request, now)
                drive = DriveFixture()
                group = "2" if count > 10 else "1"
                ai = FormatAI({("solve", 1, group): bad_concerns(None if count == 50 else "要確認")},
                              recovered=recovered)
                # For a real concern the corrected format must preserve the concern. The 50-question case uses null.
                [outcome] = run_work(Path(isolated), (None, raw, observe_single(raw, trust)), drive, ai,
                                     trust=trust, started=now, acquired=now, cli=count == 30, checked=True)
                archives, result = inspect_archives(drive, outcome)
                self.assertEqual(result["counts"]["PASS"], pass_count, result)
                self.assertEqual(result["counts"]["HELD"], count - pass_count)
                self.assertIsNone(result["batch_hold"])
                self.assertEqual(ai.corrections, [("solve", 1, group)])
                response = archives["result"][1]["inputs.json"]["response_corrections"]
                self.assertEqual((response["requested"], response["recovered"], response["unrecovered"]),
                                 (1, int(recovered), int(not recovered)))
                issues = [error for run in ai.validation for error in run["errors"]]
                self.assertEqual(issues[0]["field"], ["concerns"])
                self.assertEqual(issues[0]["expected"], {"type": "array"})
                self.assertTrue(issues[0]["problem_id"].startswith("Q-"))
                home = Path(isolated) / request["request_uuid"]
                record = home / "1" / "corrections" / "solve" / group
                before, after = (aut017.p.load(record / name) for name in ("original.json", "response.json"))
                self.assertEqual(before["context_id"], after["context_id"])
                self.assertLessEqual(before["received_at"], after["sent_at"])
                self.assertEqual(after["sent_prompt"].encode(), (record / "prompt.txt").read_bytes())
                self.assertEqual(c.file_record((record / "response.json").read_bytes()), response["groups"][0]["response"])
                slots = archives["result"][1]
                first = (int(group) - 1) * 10 + 1
                slot = slots[f"slots/{first}/1.json"]
                self.assertEqual("disclosure" in slot, recovered)
                if recovered:
                    self.assertLessEqual(after["received_at"], slot["answer"]["fixed_at"])
                    self.assertEqual(slot["answer"]["response"]["output"]["concerns"], [])

    def test_contracts_at_every_stage_and_revision(self):
        def omit_complete(output):
            del output["1"]["complete"]

        def wrong_difficulty(output):
            output["1"]["difficulty"] = "invalid"

        def wrong_check(output):
            output["2"]["quality"]["checks"][0]["result"] = "invalid"

        def wrong_comparison(output):
            output["2"]["comparison"]["semantic"] = []

        def wrong_author_revision(output):
            output["1"]["required_selection_count"] = "1"

        faults = {("official", 0, "1"): omit_complete, ("author", 1, "1"): wrong_difficulty,
                  ("review", 1, "1"): wrong_check, ("recheck", 2, "1"): wrong_comparison,
                  ("author", 2, "1"): wrong_author_revision}
        ai = FormatAI(faults)
        ai.correction_certification = specs([3])[0]["certification"]
        [result] = run_work(self.root, publication(specs([3])), self.drive, ai, checked=True)
        _, report = inspect_archives(self.drive, result)
        self.assertEqual(report["counts"]["PASS"], 3, report)
        self.assertCountEqual(ai.corrections, faults)
        self.assertEqual(result["response_corrections"]["recovered"], 5)
        self.assertTrue(all(
            error["recoverable"] and error["expected"] and error["problem_id"]
            for check in ai.validation for error in check["errors"]
        ))

    def test_unrecovered_author_review_and_recheck_are_local(self):
        def bad_author(output):
            output["1"]["difficulty"] = "invalid"

        def bad_review(output):
            output["1"]["quality"]["checks"][0]["result"] = "invalid"

        def bad_recheck(output):
            output["2"]["comparison"]["semantic"] = []

        for stage, revision, mutate, passes in (
            ("author", 1, bad_author, 2), ("review", 1, bad_review, 2), ("recheck", 2, bad_recheck, 3),
        ):
            with self.subTest(stage=stage), tempfile.TemporaryDirectory() as isolated:
                drive = DriveFixture()
                ai = FormatAI({(stage, revision, "1"): mutate}, recovered=False)
                if stage == "recheck":
                    ai.correction_certification = specs([12])[0]["certification"]
                [outcome] = run_work(Path(isolated), publication(specs([12])), drive, ai, checked=True)
                archives, report = inspect_archives(drive, outcome)
                self.assertIsNone(report["batch_hold"], report)
                self.assertEqual(report["counts"]["PASS"], passes, report)
                self.assertEqual(outcome["response_corrections"]["unrecovered"], 1)
                evidence = archives["evidence"][1]
                self.assertEqual(len(evidence["inputs.json"]["local_rows"]), 12)
                if stage == "author":
                    self.assertNotIn("disclosure", evidence["slots/1/1.json"])

    def test_malformed_review_does_not_hide_batch_defect(self):
        batch_defect = {"id": "common", "scope": "BATCH", "reason": "共通根拠が不正確"}
        for defects, recovered in (([batch_defect], True), (batch_defect, False), (batch_defect, True)):
            with self.subTest(defects=defects, correction_would_remove_defect=recovered), \
                    tempfile.TemporaryDirectory() as isolated:
                def damage_review(output):
                    quality = output["1"]["quality"]
                    quality["major_defects"] = defects
                    quality["checks"][0]["result"] = "invalid"

                # A clean retry would omit the batch defect if the initial review were allowed to retry.
                ai = FormatAI({("review", 1, "1"): damage_review}, recovered=recovered)
                drive = DriveFixture()
                [outcome] = run_work(Path(isolated), publication(specs([12])), drive, ai, checked=True)
                _, report = inspect_archives(drive, outcome)
                self.assertEqual(report["counts"]["PASS"], 0)
                self.assertEqual(report["counts"]["HELD"], 12)
                self.assertIn("batch-wide major defect in review", report["batch_hold"])
                self.assertEqual(ai.corrections, [])
                self.assertEqual(outcome["response_corrections"]["stopped_stage"], "review")

    def test_object_batch_defect_in_corrected_review_stops_batch(self):
        def damage_review(output):
            output["1"]["quality"]["checks"][0]["result"] = "invalid"

        class BatchDefectOnCorrection(FormatAI):
            def correct(self, *args):
                event = super().correct(*args)
                output = c.parse(event["raw_output"].encode())
                output["1"]["quality"]["major_defects"] = {
                    "id": "common", "scope": "BATCH", "reason": "共通根拠が不正確",
                }
                return event | {"raw_output": c.json_bytes(output).decode()}

        ai = BatchDefectOnCorrection({("review", 1, "1"): damage_review})
        [outcome] = run_work(self.root, publication(specs([12])), self.drive, ai, checked=True)
        _, report = inspect_archives(self.drive, outcome)
        self.assertEqual(report["counts"]["PASS"], 0)
        self.assertEqual(report["counts"]["HELD"], 12)
        self.assertIn("batch-wide major defect in corrected review", report["batch_hold"])
        self.assertEqual(ai.corrections, [("review", 1, "1")])
        self.assertEqual(outcome["response_corrections"]["unrecovered"], 1)

    def test_correction_cannot_replace_selected_ids(self):
        class ChangedAnswer(FormatAI):
            def correct(self, role, delivery, group, revision, correction):
                event = super().correct(role, delivery, group, revision, correction)
                output = c.parse(event["raw_output"].encode())
                item = next(iter(delivery["input"].values()))
                output[item["question_id"]]["ids"] = [item["choices"][-1]["id"]]
                event["raw_output"] = c.json_bytes(output).decode()
                return event

        ai = ChangedAnswer({("solve", 1, "1"): bad_concerns(None)})
        [outcome] = run_work(self.root, publication(specs([1])), self.drive, ai, checked=True)
        archives, report = inspect_archives(self.drive, outcome)
        self.assertEqual(report["counts"]["HELD"], 1)
        self.assertNotIn("answer", archives["evidence"][1]["slots/1/1.json"])
        home = self.root / outcome["request_uuid"]
        record = next(home.glob("1/corrections/solve/*/result.json"))
        result = aut017.p.load(record)
        self.assertIn("changed the independent answer", result["errors"][0]["reason"])
        directory = home / "1" / "corrections" / "solve" / "1"
        self.assertNotEqual((directory / "original.json").read_bytes(), (directory / "response.json").read_bytes())

    def test_malformed_concern_array_cannot_lose_valid_members(self):
        concern = "条件が不足している"

        class CorrectedConcerns(FormatAI):
            def correct(self, *args):
                event = super().correct(*args)
                if retain:
                    output = c.parse(event["raw_output"].encode())
                    bad_concerns([concern])(output)
                    event["raw_output"] = c.json_bytes(output).decode()
                return event

        for original, retain in (([concern, None], False), ([concern, None], True),
                                 (concern, False), (concern, True), ([concern], False)):
            with self.subTest(original=original, retain=retain), tempfile.TemporaryDirectory() as isolated:
                def malformed(output):
                    bad_concerns(original)(output)
                    next(iter(output.values()))["question_id"] = "invalid"

                drive = DriveFixture()
                ai = CorrectedConcerns({("solve", 1, "1"): malformed})
                [outcome] = run_work(Path(isolated), publication(specs([12])), drive, ai, checked=True)
                archives, report = inspect_archives(drive, outcome)
                self.assertEqual(outcome["response_corrections"]["recovered"], int(retain))
                self.assertEqual(outcome["response_corrections"]["unrecovered"], int(not retain))
                self.assertEqual(report["counts"]["PASS"], 11 if retain else 2)
                self.assertIsNone(report["batch_hold"])
                first = archives["evidence"][1]["slots/1/1.json"]
                if retain:
                    self.assertEqual(first["answer"]["response"]["output"]["concerns"], [concern])
                    self.assertIn("independent concerns", first["reason"])
                else:
                    self.assertNotIn("answer", first)
                    self.assertEqual(first["state"], "HELD")

    def test_format_correction_preserves_adverse_quality_findings(self):
        def check_status(output, status):
            output["1"]["quality"]["checks"][0]["result"] = status

        def lost_finding(output):
            check_status(output, "FAIL")
            output["1"]["quality"]["checks"][0]["findings"] = "Different finding"

        def defect(output):
            output["1"]["quality"]["major_defects"] = [
                {"id": "item-1", "scope": "ITEM", "reason": "根拠と解説が不一致"},
            ]

        def semantic(output):
            next(iter(output["2"]["comparison"]["semantic"].values()))["result"] = "FOUND"

        def official(output, field, value):
            output["2"]["comparison"]["official"]["1"][field] = value

        def official_found(output):
            output["2"]["comparison"]["official"]["1"]["selected"]["source-Q1"]["result"] = "FOUND"

        def unverified_rights(output):
            output["1"]["quality"]["rights"]["authorship_rights"]["status"] = "UNVERIFIED"

        cases = (
            ("review", lambda o: check_status(o, "FAIL"), None, ["quality", "checks"]),
            ("review", lambda o: check_status(o, "NOT_CHECKED"), None, ["quality", "checks"]),
            ("review", lambda o: check_status(o, "FAIL"), lost_finding, ["quality", "checks"]),
            ("review", defect, None, ["quality", "major_defects"]),
            ("review", unverified_rights, None, ["quality", "rights", "authorship_rights"]),
            ("recheck", semantic, None, ["comparison", "semantic"]),
            ("recheck", official_found, None, ["comparison", "official", "1", "selected"]),
            ("recheck", lambda o: official(o, "outstanding", ["未調査範囲", None]), None,
             ["comparison", "official", "1", "outstanding"]),
            ("recheck", lambda o: official(o, "complete", False), None,
             ["comparison", "official", "1", "complete"]),
            ("review", lambda o: check_status(o, "FAIL"), lambda o: check_status(o, "FAIL"), None),
        )

        class CorrectedReview(FormatAI):
            def correct(self, *args):
                event = super().correct(*args)
                if corrected_edit is not None:
                    output = c.parse(event["raw_output"].encode())
                    corrected_edit(output)
                    event["raw_output"] = c.json_bytes(output).decode()
                return event

        for stage, initial_edit, corrected_edit, expected in cases:
            revision = 2 if stage == "recheck" else 1
            with self.subTest(stage=stage, field=expected), tempfile.TemporaryDirectory() as isolated:
                [request] = specs([12])
                if stage == "recheck":
                    request["settings"]["official_references"][0].update(
                        status="PUBLISHED", verification_mode="ALL", usage_terms="fixture",
                    )

                def bad_format(output):
                    initial_edit(output)
                    if stage == "recheck":
                        del output["2"]["comparison"]["official"]["1"]["method"]
                    else:
                        output["2"]["quality"]["suitability_evidence"] = []

                drive = DriveFixture()
                ai = CorrectedReview({(stage, revision, "1"): bad_format})
                if stage == "recheck":
                    ai.correction_certification = request["certification"]
                if expected is None:
                    ai.distinct = False  # The standard fixture changes the question text in a quality revision.
                [outcome] = run_work(Path(isolated), publication([request]), drive, ai, checked=True)
                archives, report = inspect_archives(drive, outcome)
                self.assertIsNone(report["batch_hold"])
                self.assertEqual(ai.corrections, [(stage, revision, "1")])
                summary = outcome["response_corrections"]
                evidence = archives["evidence"][1]
                if expected is None:
                    self.assertEqual(summary["recovered"], 1)
                    self.assertEqual(evidence["slots/1/1.json"]["reason"], "mandatory defect")
                    self.assertEqual(evidence["slots/1/2.json"]["state"], "PASS")
                    self.assertEqual(report["counts"]["PASS"], 12)
                else:
                    self.assertEqual(summary["unrecovered"], 1)
                    key = 1 if stage == "review" else 2
                    self.assertEqual(evidence[f"slots/{key}/1.json"]["state"], "HELD")
                    self.assertEqual(evidence["slots/11/1.json"]["state"], "PASS")
                    path = Path(isolated) / outcome["request_uuid"] / str(revision) / "corrections" / stage / "1"
                    errors = aut017.p.load(path / "result.json")["errors"]
                    self.assertTrue(any(error["field"][:len(expected)] == expected and not error["recoverable"]
                                        for error in errors), errors)

    def test_issuing_a_correction_fixes_other_original_group_responses(self):
        queue, raw, observed = publication(specs([12]))
        aut017.publication(self.root, Day(queue, raw, observed, TRUST, STARTED), simulated=True)
        queue_path = self.root / "original-queue.json"
        queue_path.write_bytes(queue)
        work = aut017.next_request(self.root)
        context = {"inventory": self.drive.inventory(work.folder, work.prefix), "queue_readback": str(queue_path),
                   "queue_observation": observed["queue"][1]}
        ai = FormatAI({("solve", 1, "1"): bad_concerns(None)})
        ai.contexts = {}

        def invoke(step):
            return {group: ai(step["phase"], aut017.p.load(Path(path)), group, step["revision"])
                    for group, path in step["groups"].items()}

        official = work.start(context)
        author = work.process_responses("official", "official", 0, invoke(official), None)
        solve = work.process_responses("freeze", "author", 1, invoke(author), None)
        events = invoke(solve)
        correction = work.process_responses("seal", "solve", 1, events, None)
        self.assertEqual(correction["phase"], "correct")
        clean = aut017.p.load(Path(solve["groups"]["1"]))
        fixed = ai.correct("solve", clean, "1", 1, correction["groups"]["1"])
        other = c.parse(events["2"]["raw_output"].encode())
        next(iter(other.values()))["concerns"] = ["書き換えを検出"]
        events["2"]["raw_output"] = c.json_bytes(other).decode()
        validation = work.process_responses("seal", "solve", 1, events, {"1": fixed}, validate=True)
        self.assertTrue(validation["batch_stop"])
        self.assertIn("original round changed", validation["errors"][0]["reason"])
        self.assertFalse(work.state_file("1-sealed-index").exists())
        self.assertFalse(work.state_file("1-disclosed-index").exists())

    def test_correction_evidence_failure_stops_the_batch(self):
        class WrongConversation(FormatAI):
            def correct(self, *args):
                return super().correct(*args) | {"context_id": "not-the-original"}

        ai = WrongConversation({("solve", 1, "1"): bad_concerns(None)})
        [outcome] = run_work(self.root, publication(specs([12])), self.drive, ai, checked=True)
        archives, result = inspect_archives(self.drive, outcome)
        self.assertEqual(result["counts"]["PASS"], 0)
        self.assertTrue(result["batch_hold"])
        self.assertEqual(outcome["response_corrections"]["stopped_stage"], "solve")
        self.assertEqual(outcome["response_corrections"]["unrecovered"], 1)
        self.assertNotIn("disclosure", archives["evidence"][1]["slots/11/1.json"])

    def test_output_capacity_and_500_slot_dispositions(self):
        for count in (50, 500):
            with self.subTest(count=count), tempfile.TemporaryDirectory() as root:
                self.root, self.drive, self.ai = Path(root), DriveFixture(), AI()
                self.ai.official_mode = "UNAVAILABLE"
                _, result = inspect_archives(self.drive, self.produce(specs([count]))[0])
                self.assertEqual(result["counts"]["UNPRODUCED"], count)
        self.root, self.drive, self.ai = self.root / "capacity", DriveFixture(), AI()
        requests = specs([50])
        [outcome] = self.produce(requests)
        binding = aut017.p.load(self.root / outcome["request_uuid"] / "attempt.json")
        slots = [{"number": number, "state": "PASS", "reason": None} for number in range(1, 51)]
        revisions = {}
        for number in range(1, 51):
            request = requests[0]
            settings = request["settings"]
            slot = {"number": number, "format": settings["formats"][0], "allocation": settings["allocations"][0]}
            question, inclusion = project(request, slot, draft(slot, f"capacity-{number}"))
            question["explanation"] = "根" * 9000
            question["body"] = "問" * 7000
            revisions[number] = [{"question": question, "inclusion": inclusion}]
        with self.assertRaisesRegex(Capacity, "S050 JSON exceeds 2 MiB"):
            aut017.completion(binding, slots, revisions)


def write_fixtures(directory):
    directory.mkdir(parents=True)
    for name, count, official in (("passed", 5, None), ("held", 1, "UNAVAILABLE")):
        requests = specs([count])
        queue, day_raw, observation = publication(requests)
        ai = AI()
        ai.official_mode = official
        drive = DriveFixture()
        with tempfile.TemporaryDirectory() as tmp:
            [outcome] = run_work(Path(tmp), (queue, day_raw, observation), drive, ai)
        archives, result = inspect_archives(drive, outcome)
        target = directory / name
        target.mkdir()
        (target / "queue.json").write_bytes(queue)
        (target / "day.zip").write_bytes(day_raw)
        (target / "observation.json").write_bytes(c.json_bytes(observation))
        for kind, (raw, _) in archives.items():
            (target / (kind + ".zip")).write_bytes(raw)
        (target / "result.json").write_bytes(c.json_bytes(result))
        if "completion" in archives:
            raw = archives["completion"][0]
            damaged = raw[:-1] + bytes([raw[-1] ^ 1])
            (target / "altered-completion.zip").write_bytes(damaged)


def intake_fixtures(queue_path, day_path, output, mode, queue_version):
    """Exercise 08E with server-issued bytes and in-process doubles for AI and Drive."""
    queue, raw = queue_path.read_bytes(), day_path.read_bytes()
    header = c.parse(queue)
    target = header["requests"][0]
    observe = {"queue": [metadata("support-folder", "aut017-queue-file", "aut017-queue.json",
                                   "application/json", queue, queue_version)] * 2,
               "day": [metadata("support-folder", header["day_zip"]["file_id"], "aut017-requests.zip",
                                 "application/zip", raw, header["day_zip"]["version"])] * 2}
    observe["day"][1] = observe["day"][1] | {"version": str(int(header["day_zip"]["version"]) + 1)}
    trust = TRUST | {"queue_id": "aut017-queue-file", "day_id": header["day_zip"]["file_id"],
                     "parent_id": "support-folder", "skill_sha": target["skill_sha"],
                     "folder_id": target["submission"]["folder_id"]}
    ai = AI()
    ai.nominal = mode != "simulated"
    ai.distinct = True
    if mode == "grouped":
        ai.group_media = True
        ai.correction_certification = target["certification"]
    if mode == "mixed":
        ai.correction_certification = target["certification"]
        ai.work_modes = {header["requests"][1]["certification"]: "item",
                         header["requests"][2]["certification"]: "all-held"}
    if mode == "same-day":
        ai.work_modes = {target["certification"]: "item", header["requests"][1]["certification"]: "batch"}
    if mode == "all-held":
        ai.review_mode = "all-held"
    drive = DriveFixture(id_prefix=target["request_uuid"] if mode in ("same-day", "all-held", "compare") else "fixture")
    with tempfile.TemporaryDirectory() as work:
        result = run_work(Path(work), (queue, raw, observe), drive, ai, trust=trust, started=c.now())
        assert all(row["phase"] == "submitted" for row in result), result
    output.mkdir()
    for meta, artifact in drive.files.values():
        (output / meta["name"]).write_bytes(artifact)
    (output / "metadata.json").write_bytes(c.json_bytes([meta for meta, _ in drive.files.values()]))


def single_intake_fixture(day_path, output, version, mode):
    raw = day_path.read_bytes()
    with aut017.zipfile.ZipFile(aut017.io.BytesIO(raw)) as archive:
        target = c.parse(archive.read("manifest.json"))
    trust = {"environment": "staging", "request_id": "aut017-requests-file", "parent_id": "support-folder",
             "skill_sha": target["skill_sha"], "folder_id": target["submission"]["folder_id"],
             "request_uuid": target["request_uuid"]}
    faults = {}
    if mode in ("partial", "full", "all-held"):
        faults["solve", 1, "1"] = bad_concerns(None)
    ai = FormatAI(faults, recovered=mode == "full")
    ai.nominal = ai.distinct = True
    ai.question_seed = target["request_uuid"]
    ai.group_media = mode in ("grouped", "partial")
    if mode == "grouped":
        ai.correction_certification = target["certification"]
    elif mode == "all-held":
        ai.review_mode = "all-held"
    elif mode == "hold":
        ai.group_media = ai.hold_at_solve = True
    elif mode == "full":
        # Keep this all-pass fixture distinct from earlier tests' image comparison pool.
        ai.question_alphabet = str.maketrans("0123456789abcdef", "".join(chr(0x3400 + i) for i in range(16)))
    drive = DriveFixture(id_prefix=target["request_uuid"])
    with tempfile.TemporaryDirectory() as work:
        observed = observe_single(raw, trust, version)
        now = c.now()
        [result] = run_work(Path(work), (None, raw, observed), drive, ai, trust=trust, started=now, acquired=c.now(), checked=True)
        assert result["phase"] == "submitted", result
        if mode == "grouped":
            home = Path(work) / target["request_uuid"]
            deliveries = {
                f"slots/{path.stem}/{revision}.json": aut017.p.load(path)
                for revision in (1, 2) for path in (home / str(revision) / "review").glob("*.json")
            }
    output.mkdir()
    if mode == "grouped":
        (output / "review-inputs.json").write_bytes(c.json_bytes(deliveries))
    for meta, artifact in drive.files.values():
        (output / meta["name"]).write_bytes(artifact)
    (output / "metadata.json").write_bytes(c.json_bytes([meta for meta, _ in drive.files.values()]))



if __name__ == "__main__":
    if len(sys.argv) == 3 and sys.argv[1] == "fixtures":
        write_fixtures(Path(sys.argv[2]))
    elif len(sys.argv) == 6 and sys.argv[1] == "single-intake":
        single_intake_fixture(Path(sys.argv[2]), Path(sys.argv[3]), *sys.argv[4:6])
    elif len(sys.argv) == 7 and sys.argv[1] == "intake":
        intake_fixtures(*(Path(arg) for arg in sys.argv[2:5]), *sys.argv[5:7])
    elif len(sys.argv) == 5 and sys.argv[1] == "publication":
        queue, raw = [Path(arg).read_bytes() for arg in sys.argv[2:4]]
        header = c.parse(queue)
        observe = {"queue": [metadata("support-folder", "aut017-queue-file", "aut017-queue.json",
                                      "application/json", queue)] * 2,
                   "day": [metadata("support-folder", header["day_zip"]["file_id"], "aut017-requests.zip",
                                    "application/zip", raw, header["day_zip"]["version"])] * 2}
        trust = TRUST | {"queue_id": "aut017-queue-file", "day_id": header["day_zip"]["file_id"],
                         "parent_id": "support-folder", "skill_sha": "a"*40,
                         "folder_id": header["requests"][0]["submission"]["folder_id"]}
        verified = Day(queue, raw, observe, trust, sys.argv[4])
        assert [r["question_count"] for r, _, _ in verified.requests] == [11, 6]
    else:
        unittest.main()
