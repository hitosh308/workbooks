"""AUT-017 mechanical acceptance. All model calls here are simulated."""

import copy
import sys
import tempfile
import unittest
import uuid
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE.parent / "skills" / "shikakumo-preregistration"))

import aut017
import batch
import contract as c
from aut017_input import Capacity, Day, LIMIT, RESOURCES, members, schema
from aut017_quality import Worker, project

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


def support(requests, registered=(), prior=()):
    fmt = "support-2"
    counts = {key: 0 for key in ("logical_questions", "inclusions", "published_active_inclusions")}
    totals = counts | {"versions": len(registered)}
    coverage = {"format": "coverage-1", "totals": totals, "certifications": [], "exam_versions": [], "exam_domains": [],
                "knowledge_items": [], "exam_knowledge": [], "domain_knowledge": []}
    authoring = {"format": "authoring-1", "questions": list(registered), "sources": [], "exam_sources": []}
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
                                                 "url": "https://example.org/publisher", "publisher": "架空機関"})
                authoring["exam_sources"].append(pair | {"source": code, "domain": row["domain_code"],
                                                         "reference_location": row["reference_location"]})
    author, coverage_raw = map(c.json_bytes, (authoring, coverage))
    projection = {"format": "aut-comparison-2", "cutoff": "2031-01-05T23:30:00.000000Z",
                  "counts": dict(aut017.collections.Counter(row["state"] for row in prior)), "mapped_count": 0}
    comparison = projection | {"rows": list(prior), "registered_originals": [],
                               "registered": {"count": len(registered), "sha256": c.sha(author)}}
    docs = {c.AUTHORING: author, c.COVERAGE: coverage_raw, "comparison-content.json": c.json_bytes(comparison)}
    manifest = {"format": fmt, "environment": "staging", "snapshot_id": "0" * 32,
                "acquired_at": projection["cutoff"], "generated_at": "2031-01-05T23:40:00.000000Z",
                "counts": counts | {k: len(v) for k, v in authoring.items() if k != "format"},
                "files": {k: c.file_record(v) for k, v in docs.items()},
                "comparison_digest": c.comparison_digest(c.sha(author), c.sha(coverage_raw)), "projection": projection}
    return encode({"manifest.json": manifest} | docs)


def metadata(folder, ident, name, mime, raw, version="1"):
    return {"id": ident, "name": name, "mimeType": mime, "parents": [folder], "trashed": False, "version": version,
            "size": len(raw), "sha256Checksum": c.sha(raw), "properties": {"workbooks_environment": "staging"}}


def publication(requests, *, override=None, registered=(), prior=()):
    files = {"support.zip": support(requests, registered, prior)}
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


class DriveFixture:
    def __init__(self, lose=()):
        self.files = {}
        self.calls = []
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
            ident = f"fixture-{len(self.calls)}"
            self.files[ident] = (metadata(folder, ident, filename, "application/zip", raw), raw)
        if kind in self.lose or kind in self.not_created:
            raise OSError("fixture response lost")

    def read(self, ident, limit):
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


class AI:
    def __init__(self):
        self.roles = []
        self.reuse = False
        self.mismatch = False
        self.review_mode = None
        self.official_mode = None
        self.distinct = False
        self.same_body = False

    def __call__(self, role, data):
        self.roles.append((role, data))
        if role == "official_inventory":
            status = self.official_mode or data["fixed"]["status"]
            output = {"status": status, "range": data["fixed"]["scope"], "complete": True,
                      "method": "fixture", "basis": "fixture",
                      "documents": [{"url": data["source"]["url"], "location": "fixture"}],
                      "item_ids": ["source-Q1", "source-Q2"] if status == "PUBLISHED" else []}
        elif role == "author":
            assert "official_references" not in data and "official" not in data
            number = data["slot"]["number"]
            title = "共通の問題文" if self.same_body else f"{data['certification']}の問題文{number}"
            if data.get("revision") and not self.same_body:
                title += "。条件を限定した改訂"
            output = draft(data["slot"], title)
            if self.distinct:
                output["body"] = c.sha(f"fixture-title-{number}".encode())
                for index, choice in enumerate(output["choices"]):
                    choice["body"] = c.sha(f"fixture-choice-{number}-{index}".encode())
        elif role == "solve":
            assert set(data) == {"question_id", "body", "question_type", "required_selection_count", "choices"}
            assert all(row.keys() == {"id", "body"} for row in data["choices"])
            count = data["required_selection_count"] or 1
            start = int(self.mismatch and "改訂" not in data["body"])
            output = {"question_id": data["question_id"], "ids": [row["id"] for row in data["choices"][start:start+count]],
                      "concerns": []}
        elif role == "review":
            assert data["disclosure"]["answer_sha256"]
            rights = {"status": "PERMITTED", "terms": "fixture", "basis": "fixture"}
            checked = c.now()
            checks = [{"check_code": code, "result": "PASS", "findings": "fixture", "evidence": ["fixture"]}
                      for code in sorted(batch.CHECKS)]
            defects = []
            if self.review_mode == "item" and data["slot"]["number"] == 1:
                checks[0]["result"] = "NOT_CHECKED"
            if self.review_mode == "batch":
                defects.append({"id": "common", "scope": "BATCH", "reason": "共通根拠が不正確"})
            catalog = {row["code"]: row["url"] for row in data["source_catalog"]}
            output = {"checks": checks, "recommendations": ["参考改善"], "suitability_evidence": "fixture",
                      "major_defects": defects, "rights": {"authorship_rights": rights, "rights_checked_at": checked,
                      "sources": [row | {"url": catalog[row["code"]], "basis": "fixture", "checked_at": checked, "rights": rights}
                                  for row in data["sources"]]}}
        else:
            semantic = {key: {"result": "CLEAR", "goal": "fixture", "conditions": "fixture",
                              "basis": "fixture", "distractors": "fixture"} for key in data["candidates"]}
            official = {}
            for ref in data["official"]:
                url = ref["source"]["url"]
                selected = {"source-Q1": {"url": url, "location": "1", "result": "CLEAR", "basis": "fixture"}}
                excluded = {}
                if ref["fixed"]["verification_mode"] == "RELATED_CANDIDATES":
                    excluded["source-Q2"] = "fixture: different topic"
                elif self.official_mode != "skip-one":
                    selected["source-Q2"] = selected["source-Q1"] | {"location": "2"}
                official[str(ref["reference"])] = {"method": "fixture", "range": "2 fixtures",
                                                   "selected": selected, "excluded": excluded}
            output = {"semantic": semantic, "official": official}
        ident = "constant" if self.reuse and role in ("author", "solve") else f"context-{len(self.roles)}"
        envelope = {"context_id": ident, "model": "mechanical-fixture", "fresh_context": True, "simulated": True,
                    "output": output}
        if role == "official_inventory":
            envelope["publisher_urls"] = [data["source"]["url"]]
        if role == "compare":
            envelope["publisher_urls"] = [ref["source"]["url"] for ref in data["official"]]
        return envelope


def inspect_archives(drive, outcome):
    files = list(drive.files.values())
    archives = {}
    for meta, raw in files:
        if not meta["name"].startswith(f"aut017-{outcome['request_uuid']}-"):
            continue
        kind = meta["name"].rsplit("-", 1)[1][:-4]
        with aut017.zipfile.ZipFile(aut017.io.BytesIO(raw)) as archive:
            archives[kind] = (raw, {name: c.parse(archive.read(name)) for name in archive.namelist()})
    ev = archives["evidence"][1]
    header = ev["manifest.json"]
    result = ev["result.json"]
    schema("content/aut017-evidence-1.schema.json", header)
    schema("content/aut017-evidence-1.schema.json#/$defs/result", result)
    assert header["binding"] == result["binding"]
    assert result["binding"]["verification"] == "SIMULATED"
    assert {r["number"] for r in result["slots"]} == set(range(1, result["binding"]["question_count"] + 1))
    for key, value in header["files"].items():
        # These JSON members retain the exact serialized bytes.
        assert c.file_record(c.json_bytes(ev[key])) == value
    if "completion" in archives:
        raw, completed = archives["completion"]
        complete_header = completed["manifest.json"]
        schema("content/aut017-completion-1.schema.json", complete_header)
        assert complete_header["binding"] == header["binding"]
        assert c.fields(header["completion"], ("size", "sha256")) == c.file_record(raw)
        assert header["completion"]["readback"] == outcome["completion"]
        questions = completed["content.json"]["questions"]
        assert len(questions) == result["counts"]["PASS"]
        assert [int(row["local_id"][1:]) for row in questions] == complete_header["passed_slots"]
        assert c.file_record(c.json_bytes(completed["content.json"])) == complete_header["files"]["content.json"]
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
        day = Day(*publication(requests, **kwargs), TRUST, STARTED)
        return aut017.Production(day, self.root, Worker(self.ai, True), self.drive).run()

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
        wrong = observation | {"day": [row | {"version": "2"} for row in observation["day"]]}
        with self.assertRaisesRegex(ValueError, "day ZIP reference"):
            Day(queue, day, wrong, TRUST, STARTED)
        with self.assertRaisesRegex(ValueError, "ZIP member"):
            members(encode({"../x": b"x"}), {"content.json"}, LIMIT)

    def test_five_formats_order_and_earlier_request(self):
        results = self.produce(specs([5, 2]))
        self.assertEqual([result["counts"]["PASS"] for result in results], [5, 2], results)
        self.assertEqual([role for role, _ in self.ai.roles].count("official_inventory"), 2)
        first, _ = inspect_archives(self.drive, results[0])
        questions = first["completion"][1]["content.json"]["questions"]
        self.assertEqual([len(row["choices"]) for row in questions], [2, 3, 4, 5, 5])
        self.assertEqual([sum(choice["is_correct"] for choice in row["choices"]) for row in questions], [1, 1, 1, 1, 2])
        second, _ = inspect_archives(self.drive, results[1])
        self.assertEqual(second["evidence"][1]["inputs.json"]["population"]["earlier_same_day"], 5)
        self.assertTrue(any(key.startswith("same-day/") for role, data in self.ai.roles if role == "compare"
                            for key in data["candidates"]))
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

    def test_official_modes_and_incomplete_ranges(self):
        for mode in ("ALL", "RELATED_CANDIDATES", "missing-item"):
            with self.subTest(mode=mode), tempfile.TemporaryDirectory() as root:
                self.root, self.drive = Path(root), DriveFixture()
                self.ai.official_mode = None
                requests = specs([1])
                official = requests[0]["settings"]["official_references"][0]
                official.update(status="PUBLISHED", usage_terms="fixture",
                                verification_mode=mode if mode != "missing-item" else "ALL")
                if mode == "missing-item":
                    # The publisher inventory has two IDs; the later comparison leaves one out.
                    def omit(role, data):
                        output = self.ai(role, data)
                        if role == "compare":
                            del output["output"]["official"]["1"]["selected"]["source-Q2"]
                        return output
                    day = Day(*publication(requests), TRUST, STARTED)
                    outcome = aut017.Production(day, self.root, Worker(omit, True), self.drive).run()[0]
                else:
                    outcome = self.produce(requests)[0]
                _, result = inspect_archives(self.drive, outcome)
                self.assertEqual(result["counts"]["HELD" if mode == "missing-item" else "PASS"], 1)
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
        for mode, expected in (("item", (1, 1)), ("batch", (0, 1)), ("reuse", (0, 1))):
            with self.subTest(mode=mode), tempfile.TemporaryDirectory() as root:
                self.root, self.drive, self.ai = Path(root), DriveFixture(), AI()
                self.ai.reuse = mode == "reuse"
                self.ai.review_mode = mode
                archives, result = inspect_archives(self.drive, self.produce(specs([2]))[0])
                self.assertEqual((result["counts"]["PASS"], result["counts"]["HELD"]), expected)
                self.assertEqual(bool(result["batch_hold"]), mode != "item")

    def test_duplicate_revisions_and_registered_and_prior(self):
        self.ai.same_body = True
        _, result = inspect_archives(self.drive, self.produce(specs([6]))[0])
        self.assertEqual(result["counts"]["FAIL"], 4)
        self.assertTrue(any(role == "author" and "revision" in payload for role, payload in self.ai.roles))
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
        day = Day(*publication(specs([1])), TRUST, STARTED)
        runner = aut017.Production(day, self.root, Worker(self.ai, True), self.drive)
        first = runner.run()
        self.assertEqual(first[0]["state"], "SUBMITTED", first)
        role_count = len(self.ai.roles)
        self.assertEqual(runner.run(), first)
        self.assertEqual(len(self.drive.calls), 2)
        self.assertEqual(len(self.ai.roles), role_count)
        with tempfile.TemporaryDirectory() as root:
            self.assertEqual(aut017.Production(day, Path(root), Worker(self.ai, True), self.drive).run()[0]["state"], "BLOCKED")
        with tempfile.TemporaryDirectory() as root:
            partial = DriveFixture()
            partial.not_created = {"evidence"}
            runner = aut017.Production(day, Path(root), Worker(AI(), True), partial)
            self.assertIn("outcome unconfirmed", runner.run()[0]["reason"])
            self.assertIn("prior upload", runner.run()[0]["reason"])
            self.assertEqual(len(partial.calls), 2)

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

    def test_output_capacity_and_500_slot_dispositions(self):
        for count in (50, 500):
            with self.subTest(count=count), tempfile.TemporaryDirectory() as root:
                self.root, self.drive, self.ai = Path(root), DriveFixture(), AI()
                self.ai.official_mode = "UNAVAILABLE"
                _, result = inspect_archives(self.drive, self.produce(specs([count]))[0])
                self.assertEqual(result["counts"]["UNPRODUCED"], count)
        self.root, self.drive, self.ai = self.root / "capacity", DriveFixture(), AI()
        requests = specs([50])
        day = Day(*publication(requests), TRUST, STARTED)
        runner = aut017.Production(day, self.root, Worker(self.ai, True), self.drive)
        [outcome] = runner.run()
        binding = aut017.p.load(self.root / outcome["request_uuid"] / "prepared.json")["binding"]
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
        day = Day(queue, day_raw, observation, TRUST, STARTED)
        ai = AI()
        ai.official_mode = official
        drive = DriveFixture()
        with tempfile.TemporaryDirectory() as tmp:
            [outcome] = aut017.Production(day, Path(tmp), Worker(ai, True), drive).run()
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



if __name__ == "__main__":
    if len(sys.argv) == 3 and sys.argv[1] == "fixtures":
        write_fixtures(Path(sys.argv[2]))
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
