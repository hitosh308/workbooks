"""Synthetic AUT-007 production, PHP parity and intake regression tests."""

import copy
import io
import os
import subprocess
import sys
import tempfile
import unittest
import uuid
import zipfile
from datetime import timedelta
from pathlib import Path
from unittest import mock

HERE = Path(__file__).resolve().parent
SKILL = HERE.parent / "skills" / "shikakumo-preregistration"
sys.path.insert(0, str(SKILL))

import batch
import contract as c
import produce as p
import work_queue as exchange


def php(operation, data, *paths):
    return subprocess.run([os.environ.get("PHP_CLI", "php"), str(HERE / "aut007_php.php"), operation, *map(str, paths)],
                          input=c.json_bytes(data), stdout=subprocess.PIPE, stderr=subprocess.PIPE, check=False)



def toolkit(*args):
    return subprocess.run([os.environ.get("PHP_CLI", "php"), str(HERE.parents[2] / "bin" / "content-toolkit"),
                           *map(str, args)], stdout=subprocess.PIPE, stderr=subprocess.PIPE, check=False)

def ratings(**changes):
    return {name: {"coefficient": changes.get(name, 1), "reason": "synthetic review"} for name in c.WEIGHTS}


def review_checks():
    return [{"check_code": code, "result": "N/A" if code == "MEDIA_VALIDITY" else "PASS",
             "findings": "synthetic finding", "evidence": ["synthetic evidence"]}
            | ({"reason": "no media"} if code == "MEDIA_VALIDITY" else {}) for code in c.CHECKS]


def moment(hours=-1):
    return (c.instant(c.now()) + timedelta(hours=hours)).isoformat().replace("+00:00", "Z")


class Parity(unittest.TestCase):
    def test_work_blocks_existing_or_unconfirmed_submissions(self):
        request = {"request_sha256": "a" * 64, "run_id": "run-" + "b" * 32,
                   "completion_folder_id": "pending", "evidence_folder_id": "evidence"}
        queue = {"number": 2, "request": request}
        inventory = {"queue_number": 2, "request_sha256": request["request_sha256"], "run_id": request["run_id"],
                     "completion": {"folder_id": "pending", "complete": True, "names": []},
                     "evidence": {"folder_id": "evidence", "complete": True, "names": []}}
        batch.require_empty_submissions(queue, inventory)
        for role in ("completion", "evidence"):
            with self.assertRaisesRegex(ValueError, "existing submission"):
                batch.require_empty_submissions(queue, inventory | {role: inventory[role] | {"names": ["submitted"]}})
            with self.assertRaisesRegex(ValueError, "inventory incomplete"):
                batch.require_empty_submissions(queue, inventory | {role: inventory[role] | {"complete": False}})
        with self.assertRaisesRegex(ValueError, "inventory binding"):
            batch.require_empty_submissions(queue | {"number": 3}, inventory)
        with self.assertRaisesRegex(ValueError, "inventory binding"):
            batch.require_empty_submissions(queue, None)

    def test_batch_source_vectors(self):
        fixed, reviewed = "2026-12-13T00:00:00Z", "2026-12-13T01:00:00Z"
        url = "https://example.org/fictional"
        ref = {"code": "REF", "reference_location": "§ 1", "purpose": "ANSWER"}
        second = ref | {"reference_location": "§ 2", "purpose": "EXPLANATION"}
        permission = {"status": "PERMITTED", "terms": "fixture", "basis": "fixture"}

        def evidence(ref, **changes):
            return ref | {"url": url, "basis": "fixture", "checked_at": reviewed, "rights": permission} | changes

        def vector(refs, sources, expected, *, catalog=None, **rights):
            return ({"question": {"sources": refs}, "rights": {"sources": sources,
                     "authorship_rights": permission, "rights_checked_at": fixed} | rights,
                     "fixed": fixed, "reviewed": reviewed, "catalog": {"REF": url} if catalog is None else catalog}, expected)

        vectors = [
            vector([ref, second], [evidence(second), evidence(ref)], True),
            vector([ref], [evidence(ref, code="OTHER")], False),
            vector([ref], [evidence(ref, reference_location="§ 1 ")], False),
            vector([ref], [evidence(ref, purpose="EXPLANATION")], False),
            vector([ref, second], [evidence(ref)], False),
            vector([ref, second], [evidence(ref), evidence(ref)], False),
            vector([ref, ref], [evidence(ref), evidence(ref)], False),
            vector([ref], [evidence(ref), evidence(second)], False),
            vector([ref], [evidence(ref)], False, catalog={}),
            vector([ref], [evidence(ref, url=url + "/other")], False),
            vector([ref], [evidence(ref, checked_at="2026-12-13T01:00:00.000001Z")], False),
            vector([ref], [evidence(ref, checked_at="2026-02-30T01:00:00Z")], False),
            vector([ref], [evidence(ref, rights=permission | {"status": "RESTRICTED"})], False),
            vector([ref], [evidence(ref)], False, rights_checked_at="2026-12-12T23:59:59Z"),
            vector([ref], [evidence(ref)], False, authorship_rights=permission | {"status": "NOT_CHECKED"}),
        ]
        for link, expected in [
            ("https://example.org/%E6%97%A5", True), ("https://[::1]:443/path", True),
            ("http://example.org", False), ("https://user@example.org", False),
            ("https://example.org/a%20b", False), ("https://example.org/%7f", False),
            ("https://example.org/a\\b", False), ("https://example.org:65536", False),
            ("https://-example.org", False), ("https://[::1]extra", False),
            ("https://example.org/%5Cpath", True),
        ]:
            vectors.append(vector([ref], [evidence(ref, url=link)], expected, catalog={"REF": link}))
        payload = [case for case, _ in vectors]
        expected = [verdict for _, verdict in vectors]
        checked = php("batch-sources", payload)
        self.assertEqual(checked.returncode, 0, checked.stderr)
        self.assertEqual(c.parse(checked.stdout), expected)
        self.assertEqual([not batch.source_issues(row["question"], row["rights"], row["fixed"],
                                                  row["reviewed"], row["catalog"]) for row in payload], expected)

    def test_common_vectors(self):
        clocks = [["2024-02-29T01:00:00.000000Z", "2024-02-29T01:00:01Z",
                   "2024-02-29T01:00:02Z", value] for value in (
                      "2024-03-01T13:00:00.000000Z", "2024-03-01T13:00:00.000001Z", "2024-02-30T01:00:00Z",
                      "2024-02-29T01:00:01Z", "2024-02-29T01:00:02.000000Z")]
        samples = {"/": ["漢字／仮", "/a/b", "a\u2028b\u2029", True, None, 0, -0.0,
                           0.8, 0.5, 5.0, 1e16, 1e17, 1e-5, 1e-4, 9223372036854775808],
                   "nested": {"empty": {}, "list": [], "ordered": {"0": "a", "1": "b"},
                              "reversed": {"1": "b", "0": "a"}, "unicode": {"é": 1, "🧪": 2}}}
        values = [ratings(accuracy=0.8, sources=0.9 - 0.1), ratings(clarity=0, difficulty=0.8),
                  ratings(sources=0.5), ratings(scope=0.5, difficulty=0.4 + 0.1)]
        values.extend([ratings(accuracy=0.8, difficulty=0.5, clarity=0.8),
                       ratings(difficulty=0.5, scope=0.8, choices=0.8, learning=0.8)])
        normalized = {"body": "  Ａ　Straße\u001d語", "choices": [{"body": "Ω"}, {"body": "１"}]}
        success = php("parity", {"canonical": samples, "support_clocks": clocks, "scores": values, "normalized": normalized})
        self.assertEqual(success.returncode, 0, success.stderr)
        expected = []
        for clock in clocks:
            try:
                expected.append(c.freshness(*clock))
            except ValueError:
                expected.append(False)
        self.assertEqual(c.parse(success.stdout), {"associative": c.digest(samples),
                         "objects": c.digest(samples, associative=False), "scores": list(map(c.score, values)),
                         "checks": list(c.CHECKS),
                         "section_hash": c.digest(dict.fromkeys(c.MASTER_SECTIONS, [])), "freshness": expected,
                         "normalized": list(c.normalized(normalized["body"], normalized["choices"]))})
        self.assertEqual(expected, [True, False, False, False, True])

    def test_candidate_and_formal_cli_do_not_accept_a_relabelled_candidate(self):
        original = HERE.parent / "examples" / "aut-004"
        with tempfile.TemporaryDirectory() as directory:
            private = Path(directory).resolve()
            support = private / "support.zip"
            fd = os.open(support, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
            with os.fdopen(fd, "wb") as stream:
                stream.write((original / "support.zip").read_bytes())
            support.chmod(0o600)
            valid = toolkit("verify-completion", original / "completion.zip", "staging", "FIXTURE-CERT",
                            "FIXTURE-EXAM", support)
            self.assertEqual(valid.returncode, 0, valid.stderr)
            self.assertEqual(c.parse(valid.stdout)["status"], "CANDIDATE_VALIDATED")
            self.assertFalse(c.parse(valid.stdout)["registration_eligible"])
            modified = Path(directory) / "relabelled.zip"
            with zipfile.ZipFile(original / "completion.zip") as archive:
                docs = {name: c.parse(archive.read(name)) for name in archive.namelist()}
            for name in ("manifest.json", "reviews.json", "evidence.json"):
                docs[name]["rule_version"] = c.RULE["rule_version"]
            for name in ("reviews.json", "evidence.json"):
                docs["manifest.json"]["files"][name] = c.file_record(c.json_bytes(docs[name]))
            modified.write_bytes(p.completion_zip(docs))
            invalid = toolkit("verify-formal-completion", modified, "staging", c.RULE["certification"],
                              c.RULE["exam"], support)
            self.assertNotEqual(invalid.returncode, 0)
            self.assertIn("Schema", invalid.stderr.decode())

    def test_formal_approval_from_trusted_configuration(self):
        configured = {"version": c.RULE["rule_version"], "approval_ref": c.RULE["approval_ref"],
                      "environment": "staging", "certification": c.RULE["certification"], "exam": c.RULE["exam"],
                      "media": "NONE", "masters": "EXISTING_ONLY", "enabled": True,
                      "starts_at": moment(-2), "stops_at": moment(2), "required_checks": list(c.CHECKS)}
        command = {"identity": c.RULE, "created_at": moment(), "app_env": "staging", "config": configured}
        self.assertEqual(php("active", command).returncode, 0)
        for changes in ({"approval_ref": None}, {"enabled": False}, {"required_checks": list(c.CHECKS[:-1])},
                        {"starts_at": moment(1)}, {"stops_at": moment(-2)}, {"environment": "production"},
                        {"exam": "OLDER"}, {"version": "CNT122-PRE-1-CANDIDATE"}):
            self.assertEqual(php("active", command | {"config": configured | changes}).returncode, 1, changes)
        self.assertEqual(php("active", command | {"app_env": "production"}).returncode, 1)
        self.assertEqual(php("active", command | {"config": None}).returncode, 1)

    def test_quality_boundary(self):
        base = {"ratings": ratings(sources=0.5), "score": 90, "unrounded": "90.0", "decision": "PASS",
                "major_defects": [], "critical_findings": {
                    key: {"result": "CLEAR", "reason": "synthetic"} for key in c.NG}, "checks": review_checks()}
        self.assertEqual(php("quality", base).returncode, 0)
        low = ratings(accuracy=0.8, difficulty=0.5, clarity=0.8)
        self.assertEqual(c.score(low), {"unrounded": "89.5", "score": 89})
        self.assertEqual(php("quality", base | {"ratings": low} | c.score(low)).returncode, 1)
        high = ratings(difficulty=0.5, scope=0.8, choices=0.8, learning=0.8)
        self.assertEqual(c.score(high), {"unrounded": "90.5", "score": 90})
        self.assertEqual(php("quality", base | {"ratings": high} | c.score(high)).returncode, 0)
        for result in ("FAIL", "NOT_CHECKED", "WARN", "N/A"):
            case = copy.deepcopy(base)
            case["checks"][0]["result"] = result
            self.assertEqual(php("quality", case).returncode, 1, result)
        for mutation in ({"checks": base["checks"][:-1]}, {"checks": base["checks"] + base["checks"][:1]},
                         {"score": 91}, {"unrounded": "89.0"}):
            self.assertEqual(php("quality", base | mutation).returncode, 1)
        case = copy.deepcopy(base)
        del case["checks"][-1]["reason"]
        self.assertEqual(php("quality", case).returncode, 1)
        for result in ("FOUND", "NOT_CHECKED"):
            case = copy.deepcopy(base)
            case["critical_findings"]["NG-01"]["result"] = result
            self.assertEqual(php("quality", case).returncode, 1)


class Work(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.prepare(Path(self.temp.name))

    def prepare(self, directory, db_support=None, policy=None):
        self.directory = directory
        self.store = self.directory / "ledger"
        self.root = self.store / "run-one"
        (self.root / "objects").mkdir(parents=True)
        (self.root / "questions").mkdir()
        self.support = self.directory / "support.zip"
        cert, exam = c.RULE["certification"], c.RULE["exam"]
        scope = {"certification": cert, "exam": exam}
        self.question = {"local_id": "S050-one", "version_no": 1, "knowledge": "FIXTURE-K",
                         "question_type": "SINGLE", "difficulty": "BASIC", "required_selection_count": None,
                         "shuffle_enabled": False, "body": "架空の比較で α と一致する記号はどれか。",
                         "explanation": "この架空の資料では同じ記号だけが一致する。",
                         "choices": [{"code": code, "body": symbol, "explanation": explanation, "is_correct": truth}
                                     for code, symbol, explanation, truth in (
                                         ("ORIGIN-A", "α", "架空の正解", True),
                                         ("ORIGIN-B", "β", "架空の誤答", False))],
                         "sources": [{"code": "FIXTURE-REF", "reference_location": "架空 §1 / p.1", "purpose": "ANSWER"}],
                         "media": []}
        master = {"domain": "FIXTURE-D", "knowledge": "FIXTURE-K"}
        self.url = "https://example.org/fixture"
        self.authoring = {"format": "authoring-1", "sources": [{"code": "FIXTURE-REF", "url": self.url}],
                          "domain_knowledge": [scope | master], "questions": []}
        self.coverage = {"format": "coverage-1", "totals": {"versions": 0, "logical_questions": 0,
                         "inclusions": 0, "published_active_inclusions": 0}, "question_states": [],
                         "certifications": [{"certification": cert, "status": "PUBLISHED"}],
                         "exam_versions": [scope | {"status": "PUBLISHED"}],
                         "exam_domains": [scope | {"domain": "FIXTURE-D", "status": "PUBLISHED"}],
                         "knowledge_items": [{"knowledge": "FIXTURE-K", "status": "PUBLISHED"}]}
        if db_support is None:
            raw = self.support_archive()
        else:
            raw = db_support.read_bytes()
            self.support_manifest, self.authoring, self.coverage = c.read_support(raw, "staging")
            matching = next(row for row in self.authoring["domain_knowledge"]
                            if row["certification"] == cert and row["exam"] == exam)
            master = c.fields(matching, ("domain", "knowledge"))
            self.question["knowledge"] = master["knowledge"]
            source = next(row for row in self.authoring["sources"] if row["code"] == "FIXTURE-SOURCE")
            self.question["sources"][0]["code"] = source["code"]
            self.url = source["url"]
        self.support.write_bytes(raw)
        self.support.chmod(0o600)
        self.request = c.RULE | {"package_id": str(uuid.uuid4()), "run_id": "run-one", "request_id": "request-one",
                                 "skill_commit": "a" * 40, "requested": 2, "created_by": "work",
                                 "plan": {name: {"practice_only": False, "knowledge": master["knowledge"],
                                                 "domains": [master["domain"]], "sort_order": order,
                                                 "difficulty": "BASIC", "choice_count": 2,
                                                 "learning_goal": "synthetic goal", "syllabus_ids": ["fixture-syllabus"]}
                                          for order, name in enumerate(("production-one", "production-two"), 1)},
                                 "support": {"file_id": "support-id", "parent_id": "support-folder",
                                             "mime_type": "application/zip", "version": "17", "before_version": "17",
                                             "after_version": "17", "downloaded_at": c.now(),
                                             **c.file_record(raw),
                                             **c.fields(self.support_manifest, ("snapshot_id", "comparison_digest"))}}
        if policy:
            self.request.update(run_id="run-" + "a" * 32, evidence_policy=policy)
            work = self.store / self.request["run_id"]
            self.root.rename(work)
            self.root = work
        p.begin(self.root, self.request, self.support)

    def support_archive(self):
        parts = {c.AUTHORING: c.json_bytes(self.authoring), c.COVERAGE: c.json_bytes(self.coverage)}
        self.support_manifest = {"format": "support-1", "snapshot_id": "3" * 32, "environment": "staging",
                                 "acquired_at": moment(-3), "generated_at": moment(-2), "counts": {
                                     key: len(rows) for key, rows in self.authoring.items() if key != "format"} | {
                                         "logical_questions": 0, "inclusions": 0, "published_active_inclusions": 0},
                                 "files": {name: c.file_record(body) for name, body in parts.items()},
                                 "comparison_digest": c.comparison_digest(*(c.sha(part) for part in parts.values()))}
        with io.BytesIO() as target:
            with zipfile.ZipFile(target, "w") as archive:
                for name, body in parts.items():
                    archive.writestr(name, body)
                archive.writestr("manifest.json", c.json_bytes(self.support_manifest))
            return target.getvalue()

    def freeze(self, ident="production-one", revision=1, body=None):
        draft = copy.deepcopy(self.question)
        draft["explanation"] += f" 架空の改訂 {revision}。"
        if ident == "production-two":
            draft.update(local_id="S050-two", body="架空問題の別の練習。")
        if body is not None:
            draft["body"] = body
        return p.freeze(self.root, ident, revision, {"question": draft, "reason": "synthetic correction",
                        "author": {"id": "writer", "context_id": "writer-context", "model_name": None}})

    def seal(self, blind, revision=1, context=None, correct=True, ident="production-one"):
        times = c.now()
        data = {"question_id": blind["question_id"], "ids": [blind["choices"][0 if correct else 1]["id"]],
                "distributed_at": times, "received_at": times, "distributed_sha256": c.digest(blind),
                "reviewer": {"id": "reviewer", "context_id": context or f"review-context-{revision}", "model_name": None}}
        origin = "work" if self.request.get("evidence_policy", {}).get("method") == c.WORK_PROCESS else "platform"
        if origin == "work":
            data["work_launch"] = {"launched_at": times, "inherited_context": "NONE",
                                   "reviewer_context_id": data["reviewer"]["context_id"]}
        data["distribution"] = p.preserve(self.root, c.json_bytes(blind) + b"\n", origin)
        data["response"] = p.preserve(self.root, c.json_bytes(c.fields(data, ("question_id", "ids"))), origin)
        return p.seal(self.root, ident, revision, data)

    def evaluation(self, released, populated=True, revision=3):
        sent = c.now()
        rights = {"status": "PERMITTED", "terms": "synthetic terms", "basis": "synthetic basis"}
        evaluation = {"suitability_evidence": "synthetic reason", "ratings": ratings(sources=0.5), "major_defects": [],
                      "critical_findings": {key: {"result": "CLEAR", "reason": "synthetic"} for key in c.NG},
                      "checks": review_checks(), "rights_checked_at": c.now(), "authorship_rights": rights,
                      "sources": [ref | {"url": self.url, "checked_at": c.now(), "basis": "synthetic check", "rights": rights}
                                  for ref in self.question["sources"]], "execution": {
                          name: {"status": "NOT_CHECKED", "reason": "unit test uses independent observation fixture"}
                          for name in ("agent_launch", "conversation_separation", "run")},
                      "independent_observation": {"inherited_context": "NONE", "reviewer_context_id": f"review-context-{revision}",
                                                  "answer_sha256": released["answer_sha256"],
                                                  "disclosure_sha256": c.digest(released), "disclosure_sent_at": sent}}
        origin = "work" if self.request.get("evidence_policy", {}).get("method") == c.WORK_PROCESS else "platform"
        evaluation["disclosure_original"] = p.preserve(self.root, c.json_bytes(released), origin)
        evaluation["authority_artifacts"] = {
            "official_scope": p.preserve(self.root, b"Independent record of fictional official scope", "sources"),
            "sources": {ref["code"]: p.preserve(self.root, b"Fictional source excerpt and terms", "sources")
                        for ref in self.question["sources"]},
        }
        if populated:
            original = self.support_manifest["files"][c.AUTHORING]["sha256"]
            populations = {"registered": {"source_sha256": original, "semantic_result": "CLEAR",
                                           "semantic_basis": "all fixture questions checked"}}
            for name in ("work_in_progress", "official_examples"):
                document = p.ledger(self.store, self.request)
                if name == "official_examples":
                    document.update(population=name, basis="fictional official index verified empty", rows=[])
                path = self.directory / (name + ".json")
                path.write_bytes(c.json_bytes(document))
                populations[name] = {"file": str(path), "source_sha256": c.sha(path.read_bytes()),
                                     "semantic_result": "CLEAR", "semantic_basis": "synthetic semantic comparison"}
            evaluation["populations"] = populations
        return evaluation

    def intake(self, index):
        run = p.load(self.root / "run.json")
        intake = {"binding": index["binding"] | {"drive_file_id": "drive-completion", "drive_version": "9"},
                  "mime_type": "application/zip", "parent_id": "pending-folder", "method": "INDEPENDENT_WITNESS",
                  "observer": "independent-observer", "zip_fixed_at": c.now(), "items": {},
                  "support": {"original": index["support"], "file_id": "support-id", "parent_id": "support-folder",
                              "before_version": "17", "after_version": "17", "mime_type": "application/zip",
                              "downloaded_at": run["downloaded_at"],
                              **c.fields(run["support"], ("verified_at", "use_started_at")),
                              "issuance": {"drive_file_id": "support-id", "drive_parent_id": "support-folder",
                                           "drive_version": "17", "mime_type": "application/zip",
                                           "zip_sha256": index["support"]["sha256"], "zip_size": index["support"]["size"],
                                           "manifest": self.support_manifest}}, "populations": index["populations"], "plan": self.request["plan"],
                  "produced_ids": index["produced_ids"], "final_records": index["final_records"]}
        for ident, revisions in index["items"].items():
            intake["items"][ident] = {}
            for revision, entry in revisions.items():
                record = p.load(self.root / "questions" / ident / revision / "review.json")
                history = record["history"]
                sent = record["input"]["independent_observation"]["disclosure_sent_at"]
                observation = c.fields(history, ("author_id", "author_context_id", "reviewer_id", "reviewer_context_id"))
                observation.update(inherited_context="NONE", launched_at=history["fixed_at"], disclosure_sent_at=sent,
                                   rights_sha256=c.digest(record["rights"]), comparisons=entry["comparisons"],
                                   originals=entry["originals"], authority_artifacts=entry["authority_artifacts"],
                                   events=[
                    {"event": name, "at": sent if name == "disclosed" else history[at],
                     "sha256": history[hash_key] if hash_key else c.digest(record["fixed_answer"]["ids"])}
                    for name, at, hash_key in (
                        ("target_fixed", "fixed_at", "scope_hash"), ("distributed", "distributed_at", "blind_sha256"),
                        ("answer_received", "received_at", None), ("answer_fixed", "answered_at", "answer_sha256"),
                        ("disclosed", "disclosed_at", "disclosure_sha256"), ("reviewed", "reviewed_at", "review_sha256"))])
                if "wip_recheck" in entry:
                    observation["wip_recheck"] = entry["wip_recheck"]
                intake["items"][ident][revision] = observation
        return intake

    def packet(self, index, intake):
        origins = {index["support"]["reference"]: "support"} | {
            record["reference"]: record["origin"]
            for records in index["populations"].values() for record in records.values()}
        for record in index["final_records"].values():
            origins[record["reference"]] = record["origin"]
        for per_rev in index["items"].values():
            for entry in per_rev.values():
                authority = entry["authority_artifacts"]
                records = [entry["record"], *entry["comparisons"].values(), *entry["originals"].values(),
                           authority["official_scope"], *authority["sources"].values()]
                if "wip_recheck" in entry:
                    ref = entry["wip_recheck"]
                    recheck = c.parse(p.preserved(self.root, ref))
                    records.extend([ref, recheck["comparison"]])
                for record in records:
                    origins[record["reference"]] = record["origin"]
        return {"index": index, "intake": intake, "fixture_origins": origins}

    def receive(self, data):
        return php("receive", data, self.root / "complete" / "completion.zip", self.support, self.root / "objects")

    def review_target(self, ident, blind, revision=1, correct=True, populated=True):
        self.seal(blind, revision=revision, correct=correct, ident=ident)
        released = p.disclose(self.root, ident, revision)
        return p.review(self.root, ident, revision, self.evaluation(released, populated=populated, revision=revision))

    def assessment(self, *, assessment_rows=None):
        snapshot = p.ledger(self.store, self.request)
        if assessment_rows is not None:
            snapshot["rows"] = assessment_rows(snapshot["rows"])
        path = self.directory / "recheck-wip.json"
        path.write_bytes(c.json_bytes(snapshot))
        return {"file": str(path), "source_sha256": c.sha(path.read_bytes()),
                "semantic_result": "CLEAR", "semantic_basis": "synthetic review of the latest WIP revisions"}

    def test_batch_recheck_keeps_fixed_review_and_requires_current_revisions(self):
        first = self.freeze()
        second = self.freeze("production-two")
        self.assertEqual(self.review_target("production-one", first), "PASS")
        initial_assessment = self.directory / "initial-wip.json"
        initial_assessment.write_bytes((self.directory / "work_in_progress.json").read_bytes())
        self.assertEqual(self.review_target("production-two", second, correct=False, populated=False), "FAIL")
        fixed = self.root / "questions" / "production-one" / "1"
        frozen = {name: (fixed / name).read_bytes()
                  for name in ("fixed.json", "answer.json", "disclosure.json", "review.json")}

        revised = self.freeze("production-two", revision=2, body="架空の別条件で比較する練習。")
        self.assertEqual(self.review_target("production-two", revised, revision=2), "PASS")
        with self.assertRaisesRegex(ValueError, "WIP recheck required for production-one"):
            p.finish(self.root)
        self.assertFalse((self.root / "complete").exists())
        with self.assertRaisesRegex(ValueError, "snapshot of every final batch revision"):
            p.recheck_wip(self.root, "production-one", 1, {
                "file": str(initial_assessment), "source_sha256": c.sha(initial_assessment.read_bytes()),
                "semantic_result": "CLEAR", "semantic_basis": "synthetic comparison of an old revision"})
        assessment = self.assessment()
        self.assertEqual(p.recheck_wip(self.root, "production-one", 1, assessment)["result"], "CLEAR")
        unresolved = assessment | {"semantic_result": "WARN"}
        warning = p.recheck_wip(self.root, "production-one", 1, unresolved)
        with self.assertRaisesRegex(ValueError, "WIP recheck unresolved"):
            p.finish(self.root)
        self.assertEqual(p.recheck_wip(self.root, "production-one", 1, assessment)["result"], "CLEAR")
        self.assertEqual(c.parse(p.preserved(self.root, warning["artifact"]))["check"]["result"], "WARN")
        self.assertEqual(len(p.wip_rechecks(fixed)), 3)
        self.assertEqual(p.finish(self.root)["counts"]["passed"], 2)
        for name, raw in frozen.items():
            self.assertEqual((fixed / name).read_bytes(), raw)
        index = p.load(self.root / "complete" / "external-evidence.json")
        packet = self.packet(index, self.intake(index))
        received = self.receive(packet)
        self.assertEqual(received.returncode, 0, received.stderr)
        self.assertTrue(c.parse(received.stdout)["bound"])

        stale = copy.deepcopy(packet)
        del stale["index"]["items"]["production-one"]["1"]["wip_recheck"]
        del stale["intake"]["items"]["production-one"]["1"]["wip_recheck"]
        denied = self.receive(stale)
        self.assertEqual(denied.returncode, 1)
        self.assertIn("最終改訂", denied.stderr.decode())
        omitted = copy.deepcopy(packet)
        del omitted["index"]["items"]["production-one"]["1"]["wip_recheck"]
        self.assertEqual(self.receive(omitted).returncode, 1)
        unobserved = copy.deepcopy(packet)
        del unobserved["intake"]["items"]["production-one"]["1"]["wip_recheck"]
        self.assertEqual(self.receive(unobserved).returncode, 1)

        # Even with an independently supplied CLEAR record, the receiver recalculates exact matches.
        duplicate_index = copy.deepcopy(index)
        entry = duplicate_index["items"]["production-one"]["1"]
        record = c.parse(p.preserved(self.root, entry["wip_recheck"]))
        snapshot = c.parse(p.preserved(self.root, record["population"]))
        snapshot["rows"][1]["body"] = snapshot["rows"][0]["body"]
        source = p.preserve(self.root, c.json_bytes(snapshot), "work_in_progress")
        duplicate_index["populations"]["work_in_progress"][source["reference"]] = source
        log = c.parse(p.preserved(self.root, record["comparison"]))
        log["source_sha256"] = source["sha256"]
        comparison = p.preserve(self.root, c.json_bytes(log), "work")
        record.update(population=source, comparison=comparison)
        record["check"].update(sha256=source["sha256"], source_reference=source["reference"],
                               comparison_log=p.reference(comparison))
        entry["wip_recheck"] = p.preserve(self.root, c.json_bytes(record), "work")
        denied = self.receive(self.packet(duplicate_index, self.intake(duplicate_index)))
        self.assertEqual(denied.returncode, 1)
        self.assertIn("一致する問題", denied.stderr.decode())

    def test_batch_recheck_rejects_normalized_duplicate_and_keeps_failed_target(self):
        first = self.freeze(body="Ａ　架空問題の比較。")
        second = self.freeze("production-two")
        self.assertEqual(self.review_target("production-one", first), "PASS")
        self.assertEqual(self.review_target("production-two", second, correct=False, populated=False), "FAIL")
        duplicate = self.freeze("production-two", revision=2, body="a 架空問題の比較。")
        self.assertEqual(self.review_target("production-two", duplicate, revision=2), "FAIL")

        missing = self.assessment(assessment_rows=lambda rows: [row for row in rows if row["id"] == "production-one"])
        with self.assertRaisesRegex(ValueError, "snapshot of every final batch revision"):
            p.recheck_wip(self.root, "production-one", 1, missing)
        assessment = self.assessment()
        recheck = p.recheck_wip(self.root, "production-one", 1, assessment)
        self.assertEqual(recheck["result"], "FOUND")
        with self.assertRaisesRegex(ValueError, "WIP recheck unresolved for production-one"):
            p.finish(self.root)
        self.assertFalse((self.root / "complete").exists())
        held = p.hold_wip(self.root)
        self.assertIsNone(held["zip_sha256"])
        self.assertEqual(held["counts"]["held"], 1)
        self.assertEqual(held["counts"]["failed"], 1)
        self.assertFalse((self.root / "complete" / "completion.zip").exists())
        dispositions = p.load(self.root / "complete" / "queue-hold.json")
        self.assertEqual(set(dispositions["final_records"]), {"production-one", "production-two"})
        self.assertEqual(held, p.hold_wip(self.root))

    def test_work_and_receive(self):
        blind = self.freeze()
        self.assertEqual(set(blind), {"question_id", "body", "question_type", "required_selection_count", "choices"})
        self.assertTrue(all(set(choice) == {"id", "body"} for choice in blind["choices"]))
        self.assertNotIn(b"ORIGIN-A", c.json_bytes(blind))
        with self.assertRaises(FileNotFoundError):
            p.disclose(self.root, "production-one", 1)
        self.seal(blind, correct=False)
        with self.assertRaises(ValueError):
            self.seal(blind)
        for number in (1, 2):
            if number == 2:
                blind = self.freeze(revision=2)
                with self.assertRaises(ValueError):
                    self.seal(blind, revision=2, context="REVIEW-CONTEXT-1")
                self.seal(blind, revision=2, correct=False)
            released = p.disclose(self.root, "production-one", number)
            self.assertEqual(p.review(self.root, "production-one", number, self.evaluation(released, False)), "FAIL")
        blind = self.freeze(revision=3)
        self.seal(blind, revision=3)
        released = p.disclose(self.root, "production-one", 3)
        self.freeze("production-two")
        self.assertEqual(p.review(self.root, "production-one", 3, self.evaluation(released)), "PASS")
        self.assertEqual(p.disclose(self.root, "production-one", 3), released)
        with self.assertRaises(ValueError):
            self.freeze(revision=4)
        result = p.finish(self.root)
        self.assertEqual(result["counts"], {"requested": 2, "produced": 2, "passed": 1, "failed": 0, "held": 1})
        self.assertFalse(result["registration_eligible"])
        self.assertEqual(result, p.finish(self.root))
        final = self.root / "complete"
        index = p.load(final / "external-evidence.json")
        self.assertEqual(index["binding"]["zip_sha256"], result["zip_sha256"])
        intake = self.intake(index)
        packet = self.packet(index, intake)
        supported = self.receive(packet)
        self.assertEqual(supported.returncode, 0, supported.stderr)
        missing_final = copy.deepcopy(packet)
        del missing_final["index"]["final_records"]["production-two"]
        self.assertEqual(self.receive(missing_final).returncode, 1)
        decoded = c.parse(supported.stdout)
        self.assertTrue(decoded["bound"])
        self.assertEqual(decoded["score"], 90)
        formal = toolkit("verify-formal-completion", final / "completion.zip", "staging",
                         c.RULE["certification"], c.RULE["exam"], self.support)
        self.assertEqual(formal.returncode, 0, formal.stderr)
        self.assertEqual(c.parse(formal.stdout)["status"], "FORMAL_OFFLINE_VALIDATED")
        self.assertFalse(c.parse(formal.stdout)["registration_eligible"])
        with zipfile.ZipFile(final / "completion.zip") as archive:
            s050 = c.parse(archive.read("content.json"))
        self.assertEqual(decoded["content_sha256"], c.digest([s050, []], associative=False))
        self.assertEqual(decoded["projection_sha256"], c.content_digest(s050["questions"][0]))
        self.assertFalse(c.parse(self.receive(packet | {"request_version": "10"}).stdout)["bound"])
        for field, replacement in (("request_id", "other"), ("run_id", "run-two"), ("environment", "production"),
                                   ("zip_sha256", "a" * 64), ("snapshot_id", "5" * 32), ("zip_size", 2)):
            variant = copy.deepcopy(packet)
            variant["intake"]["binding"][field] = replacement
            self.assertEqual(self.receive(variant).returncode, 1, field)
        for mutate in ("missing", "changed", "premature", "self-report", "wrong-provenance", "wrong-support-version"):
            variant = copy.deepcopy(packet)
            observation = variant["intake"]["items"]["production-one"]["3"]
            record = index["items"]["production-one"]["3"]["record"]
            original = self.root / "objects" / record["reference"]
            original_contents = original.read_bytes()
            if mutate == "missing":
                del variant["fixture_origins"][record["reference"]]
            elif mutate == "changed":
                original.write_bytes(original_contents + b" ")
            elif mutate == "premature":
                observation["disclosure_sent_at"] = observation["events"][2]["at"]
            elif mutate == "self-report":
                del variant["intake"]["items"]["production-one"]
            elif mutate == "wrong-provenance":
                variant["fixture_origins"][record["reference"]] = "another"
            elif mutate == "wrong-support-version":
                variant["intake"]["support"]["after_version"] = "9"
            try:
                self.assertEqual(self.receive(variant).returncode, 1, mutate)
            finally:
                if mutate == "changed":
                    original.write_bytes(original_contents)

    def test_missing_or_invalid_material_stays_out(self):
        with self.assertRaises(ValueError):
            p.project(self.request, "production-one", self.question | {"media": ["image"]}, self.authoring, self.coverage)
        with self.assertRaises(ValueError):
            p.project(self.request, "production-one", self.question | {"version_no": 2}, self.authoring, self.coverage)
        with self.assertRaises(ValueError):
            p.project(self.request, "production-one", self.question | {"knowledge": "invented"}, self.authoring, self.coverage)
        self.freeze()
        result = p.finish(self.root)
        self.assertIsNone(result["zip_sha256"])
        self.assertFalse((self.root / "complete" / "completion.zip").exists())
        self.assertEqual(p.load(self.root / "complete" / "dispositions.json")["items"][0]["decision"], "HELD")

    def public_fixture(self, *, examples=True):
        # Use only a synthetic inventory and reviewer output, with no example text.
        inventory = c.fields(c.RULE, ("certification", "exam")) | {
            "format": "aut-official-public-reference-1", "status": "VERIFIED", "basis": "synthetic scope",
            "count": int(examples), "acquired_at": c.now(), "sources": [{
                "id": "fixture-source", "url": "https://example.invalid/public", "scope": "all synthetic examples",
                "edition": "fixture-edition", "terms": "reference only", "checked_at": moment(-1),
                "checked_by": "fixture-checker", "result": "REFERENCE_PERMITTED", "count": int(examples),
                "examples": [{"id": "example-one", "example_number": "1", "location": "fictional p.1"}]
                if examples else [],
            }],
        }
        policy = {"rule": c.EVIDENCE_RULE, "method": c.WORK_PROCESS, "official_mode": c.PUBLIC_REFERENCE,
                  "official_index_sha256": c.digest(inventory)}
        home = self.directory / "work-process"
        home.mkdir(mode=0o700)
        self.prepare(home, policy=policy)
        (home / "aut-official").mkdir(mode=0o700)
        inventory_path = home / "aut-official" / "index.json"
        p.save(inventory_path, inventory)
        slot = self.request["plan"]["production-one"]
        p.save(home / "aut-queue-profile.json", {"format": "aut-queue-profile-2", "environment": "staging",
               "generation": "fixture-generation", "worker": self.request["created_by"], "method": c.WORK_PROCESS,
               "evidence_rule": c.EVIDENCE_RULE, "official_mode": c.PUBLIC_REFERENCE,
               "skill_commit": self.request["skill_commit"], "official_index_sha256": c.digest(inventory),
               "max_requested": 2, "allocation": [c.fields(slot, (
                   "knowledge", "domains", "difficulty", "choice_count", "learning_goal", "syllabus_ids")) | {"weight": 1}]})
        return inventory_path

    def public_evaluation(self, inventory, revision=1, *, verdict="CLEAR", missing=False):
        blind = self.freeze(revision=revision)
        self.seal(blind, revision=revision)
        released = p.disclose(self.root, "production-one", revision)
        evaluation = self.evaluation(released, revision=revision)
        target = p.fixed_target(self.root, "production-one", revision)["target"]
        review_file = self.directory / f"public-review-{revision}.json"
        approved = p.load(inventory)
        p.save(review_file, {"format": "aut-official-public-review-1", "target_sha256": target["scope_hash"],
              "source_sha256": c.sha(inventory.read_bytes()), "checked_at": c.now(), "basis": "synthetic review",
              "reviewer_id": "reviewer", "reviewer_context_id": f"review-context-{revision}", "sources": [{
                  "id": "fixture-source", "result": verdict, "basis": "synthetic coverage check",
                  "examples": [{"id": "example-one", "result": verdict, "basis": "synthetic finding"}]
                  if approved["count"] and not missing else [],
              }]})
        evaluation["populations"]["official_examples"] = {"file": str(inventory), "review_file": str(review_file)}
        b_output = c.fields(evaluation, ("suitability_evidence", "ratings", "major_defects", "critical_findings", "checks"))
        evaluation["review_output"] = p.preserve(self.root, c.json_bytes(b_output | {
            "format": "aut-independent-review-output-1", "reviewer_id": "reviewer",
            "reviewer_context_id": f"review-context-{revision}", "question_id": blind["question_id"],
            "disclosure_sha256": c.digest(released),
        }), "work")
        evaluation["review_received_at"] = c.now()
        return evaluation

    def test_work_process_and_public_review_reach_receiver_without_observer(self):
        original = self.public_fixture()
        denied = self.public_evaluation(original, verdict="FOUND")
        self.assertEqual(p.review(self.root, "production-one", 1, denied), "FAIL")
        corrected = self.public_evaluation(original, revision=2)
        self.assertEqual(p.review(self.root, "production-one", 2, corrected), "PASS")
        result = p.finish(self.root)
        counts = result["counts"]
        self.assertEqual(counts["passed"], 1)
        request = copy.deepcopy(self.request)
        del request["support"]["downloaded_at"]
        selected = exchange.entry(exchange_queue := {"environment": "staging", "generation": "fixture-generation",
            "number": 4, "active": request["request_id"], "entries": {request["request_id"]: {
                "state": "PRODUCING", "request": request, "session": "work-" + "b" * 32,
                "grant": {"number": 3, "file": {"sha256Checksum": "c" * 64}},
            }}})
        complete = self.root / "complete" / "completion.zip"
        raw = exchange.evidence(exchange_queue, selected, self.store, "fixture-completion", complete)
        evidence = self.directory / "evidence.zip"
        rule = {"version": c.RULE["rule_version"], "approval_ref": c.RULE["approval_ref"],
                "environment": "staging", "certification": c.RULE["certification"], "exam": c.RULE["exam"],
                "media": "NONE", "masters": "EXISTING_ONLY", "enabled": True,
                "starts_at": moment(-2), "required_checks": list(c.CHECKS)}

        def receive(bundle):
            evidence.write_bytes(bundle)
            return php("work-receive", {"rule": rule, "entry": selected | {
                "counts": counts, "completion": {"id": "fixture-completion", "version": "2",
                    "mimeType": "application/zip", "sha256Checksum": result["zip_sha256"], "size": complete.stat().st_size},
                "evidence": {"id": "fixture-evidence", "sha256Checksum": c.sha(bundle), "size": len(bundle)},
                "observation": None,
            }}, self.directory, complete, self.support, evidence)

        accepted = receive(raw)
        self.assertEqual(accepted.returncode, 0, accepted.stderr)
        receipt = c.parse(accepted.stdout)
        self.assertEqual(receipt["method"], c.WORK_PROCESS)
        self.assertEqual(receipt["evidence_policy"], request["evidence_policy"])
        self.assertNotIn("observer_principal", receipt)
        self.assertEqual(c.parse(receive(raw).stdout), receipt)
        with zipfile.ZipFile(io.BytesIO(raw)) as archive:
            files = {name: archive.read(name) for name in archive.namelist()}
        index = c.parse(files["external-evidence.json"])
        stage = index["items"]["production-one"]["2"]
        process = c.parse(files["objects/" + stage["work_process"]["reference"]])
        for original_ref in (stage["work_process"], process["review_output"], stage["originals"]["response"],
                             stage["comparisons"]["official_examples"]):
            broken = dict(files)
            del broken["objects/" + original_ref["reference"]]
            self.assertEqual(receive(exchange.archive_bytes(broken)).returncode, 1, original_ref)
        for mutation in ({"disclosure_sent_at": moment(-1)}, {"inherited_context": "INHERITED"},
                         {"format": "aut-execution-capture-1"}):
            broken = dict(files)
            altered = c.json_bytes(process | mutation)
            ref = "sha-" + c.sha(altered)
            updated = copy.deepcopy(index)
            updated["items"]["production-one"]["2"]["work_process"] |= {"reference": ref, **c.file_record(altered)}
            broken["objects/" + ref] = altered
            broken["external-evidence.json"] = c.json_bytes(updated)
            self.assertEqual(receive(exchange.archive_bytes(broken)).returncode, 1, mutation)

    def test_public_review_without_example_coverage_cannot_pass(self):
        inventory = self.public_fixture()
        evaluation = self.public_evaluation(inventory, missing=True)
        with self.assertRaisesRegex(ValueError, "public source coverage"):
            p.review(self.root, "production-one", 1, evaluation)
        self.assertEqual(p.finish(self.root)["counts"]["held"], 1)

    def test_public_empty_set_requires_an_explicit_source_review(self):
        inventory = self.public_fixture(examples=False)
        evaluation = self.public_evaluation(inventory)
        self.assertEqual(p.review(self.root, "production-one", 1, evaluation), "PASS")
        check = p.load(self.root / "questions/production-one/1/review.json")["duplicate_checks"]["official_examples"]
        self.assertEqual((c.PUBLIC_REFERENCE, 0, "CLEAR"), (check["method"], check["count"], check["result"]))

    def test_work_review_requires_B_output_even_for_verified_zero_examples(self):
        inventory = self.public_fixture(examples=False)
        evaluation = self.public_evaluation(inventory)
        del evaluation["review_output"]
        self.assertEqual(p.review(self.root, "production-one", 1, evaluation), "HELD")
        self.assertIsNone(p.finish(self.root)["zip_sha256"])

    def test_public_source_not_checked_is_held(self):
        inventory = self.public_fixture()
        evaluation = self.public_evaluation(inventory, verdict="NOT_CHECKED")
        self.assertEqual(p.review(self.root, "production-one", 1, evaluation), "HELD")
        self.assertIsNone(p.finish(self.root)["zip_sha256"])

    def test_support_exact_bytes_and_duplicate_keys(self):
        with self.assertRaises(ValueError):
            p.begin(self.root, self.request | {"run_id": "other"}, self.support)
        with self.assertRaises(ValueError):
            c.parse(b'{"abc":1,"a\\u0062c":2}')
        raw = io.BytesIO()
        with zipfile.ZipFile(raw, "w") as archive:
            archive.writestr("../manifest.json", b"{}")
        with self.assertRaises(ValueError):
            c.read_support(raw.getvalue(), "staging")
        with self.assertRaises(ValueError):
            c.read_support(self.support.read_bytes(), "production")
        with self.assertRaises(ValueError):
            c.read_support(self.support.read_bytes(), "staging", 100)


def batch_fixture(directory, raw, common=False, original=None, scenario="default", approved_input=None):
    source_mismatch = scenario in {"legacy_mismatch", "review_guard", "finish_guard"}
    manifest, authoring, _, _ = c.read_support(raw, "staging", batch=True)
    if approved_input:
        queue = approved_input["queue"]
        request = queue["request"]
        plan = request["plan"]
        official = queue["official_examples"]
        source_code = next(row["source"] for row in authoring["exam_sources"]
                           if (row["certification"], row["exam"]) == (request["certification"], request["exam"])
                           and row["domain"] in plan["P0001"]["domains"])
    else:
        master = next(row for row in authoring["domain_knowledge"] if row["certification"] == batch.RULE["certification"])
        source_code = "FIXTURE-SOURCE"
    source = next(row for row in authoring["sources"] if row["code"] == source_code)
    if not approved_input:
        official = {"format": "aut-comparison-population-1", "rows": []}
        request = batch.RULE | {"format": "aut-production-request-2", "generation": "fixture", "requested": 50,
            "request_id": "batch-one", "run_id": "run-"+"a"*32, "created_by": "work", "skill_commit": "f"*40,
            "completion_folder_id": "pending", "evidence_folder_id": "evidence",
            "plan": {f"P{i:04}": {"sort_order": i, "choice_count": 4, "practice_only": False, "difficulty": "BASIC",
                     "knowledge": master["knowledge"], "domains": [master["domain"]], "learning_goal": f"goal-{i}",
                     "syllabus_ids": ["synthetic"]} for i in range(1, 51)},
            "support": {"drive_file_id": "support", "drive_parent_id": "parent", "drive_version": "1",
                        "manifest": manifest, "zip_sha256": c.sha(raw), "zip_size": len(raw)},
            "official_sha256": c.digest(official), "prepared_at": c.now(), "evidence_policy": {"method": c.WORK_PROCESS,
                        "rule": c.EVIDENCE_RULE, "official_mode": "RETAINED_ORIGINAL"}}
        request["request_sha256"] = c.digest(request)
        if original:
            request = original["request"]
        queue = {"environment": "staging", "request": request, "generation": "fixture", "format": "aut-drive-queue-2",
                 "state": "READY", "number": 1, "official_examples": official}
        p.save(directory / "queue.json", queue)
    pinned = request["support"]
    observed = {"generation": request["generation"], "file_id": pinned["drive_file_id"],
                "parent_id": pinned["drive_parent_id"], "worker": request["created_by"], "started_at": c.now(), "downloaded_at": c.now()}
    if original:
        observed.update(version="2", after_version="3")
    inventory = {"queue_number": queue["number"], "request_sha256": request["request_sha256"], "run_id": request["run_id"],
                 "completion": {"folder_id": request["completion_folder_id"], "complete": True, "names": []},
                 "evidence": {"folder_id": request["evidence_folder_id"], "complete": True, "names": []}}
    if approved_input:
        observed.update(version=pinned["drive_version"], after_version=pinned["drive_version"])
        verify_approved_rejections(directory, raw, queue, observed, inventory, approved_input["originals"])
    started = batch.start(directory, queue, raw, observed, request["skill_commit"], inventory,
                          **({key: approved_input[key] for key in ("launch", "production", "originals")}
                             if approved_input else {}))
    assert [len(group) for group in started["groups"]] == [10] * 5
    saved = p.load(directory / "run.json")["observation"]
    assert saved["version"] == observed.get("version") and saved["after_version"] == observed.get("after_version")
    assert saved["zip_sha256"] == c.sha(raw) and saved["zip_size"] == len(raw)
    agent = {"id": "author", "context_id": "author-context", "model_name": None}
    ref = {"code": source["code"], "reference_location": "fictional section", "purpose": "ANSWER"}
    drafts = {key: {"author": agent, "question": {"local_id": key, "version_no": 1, "question_type": "SINGLE",
              "required_selection_count": None, "knowledge": slot["knowledge"], "difficulty": slot["difficulty"],
              "shuffle_enabled": False, "body": "架空標本" + c.sha(
                  (request["request_id"] + key if approved_input else key).encode())[:18], "explanation": "架空解説" + key,
              "media": [], "sources": [ref], "choices": [{"code": f"CH-{i}", "is_correct": i == 1,
              "body": key + str(i), "explanation": "理由" + str(i)} for i in range(4)]}} for key, slot in request["plan"].items()}
    if common:
        drafts = dict(list(drafts.items())[:3])
    if scenario == "one_pass":
        drafts = {"P0001": drafts["P0001"]}
    if source_mismatch:
        drafts["P0025"]["question"]["sources"] = [ref, ref | {"reference_location": "second fictional section"}]
    if approved_input:
        other_source = next(row["source"] for row in authoring["exam_sources"]
                            if row["certification"] != request["certification"] and row["source"] != source_code)
        foreign_draft = copy.deepcopy(drafts["P0001"])
        foreign_draft["question"]["sources"][0]["code"] = other_source
        with unittest.TestCase().assertRaisesRegex(ValueError, "source outside issued exam or domains"):
            batch.freeze(directory, 1, {"P0001": foreign_draft})
    groups = batch.freeze(directory, 1, drafts)
    rights = {"status": "PERMITTED", "terms": "fixture terms", "basis": "synthetic"}
    contexts = {}
    revised_id = None if scenario in {"full", "all_fail", "one_pass"} else "P0025" if source_mismatch else "P0004"
    for group, bundle in groups.items():
        context = f"context-{group}"
        event = {"reviewer": agent | {"id": "reviewer", "context_id": context},
                 "work_launch": {"inherited_context": "NONE", "reviewer_context_id": context, "launched_at": c.now()},
                 "distributed_at": c.now(), "received_at": c.now(), "distribution": bundle,
                 "responses": [{"question_id": q["question_id"], "ids": [q["choices"][1]["id"]]} for q in bundle]}
        if common:
            event["responses"].pop()
        sent = batch.seal(directory, 1, group, event)
        reports = {}
        for key, value in sent.items():
            contexts[key] = context
            out = {"suitability_evidence": "fixture scope", "recommendations": ["more detail"],
                   "checks": [{"check_code": k, "result": "PASS", "findings": "fixture", "evidence": ["fixture §1"]}
                              for k in sorted(batch.CHECKS)],
                   "major_defects": [], "rights": {"rights_checked_at": c.now(), "authorship_rights": rights,
                   "sources": [reference | {"url": source["url"], "rights": rights, "basis": "fixture",
                                "checked_at": c.now()} for reference in drafts[key]["question"]["sources"]]}}
            if key == revised_id or (scenario == "recovery" and key == "P0003"):
                out["checks"][0]["result"] = "NOT_CHECKED"
            if scenario == "all_fail" or (scenario not in {"full", "one_pass"} and (
                    key == "P0001" or (not common and key == "P0002") or (source_mismatch and key == "P0003"))):
                out["checks"][0]["result"] = "FAIL"
                out["major_defects"].append({"scope": "BATCH" if common else "ITEM", "id": "defect-" + key, "reason": "fictional error",
                                             "stage": "B", "at": c.now()})
            reports[key] = {"reviewer_context_id": context, "output": out, "sent": value["release"],
                            "sent_at": c.now(), "received_at": c.now()}
        batch.review(directory, 1, reports)
        if revised_id in reports:
            ident = revised_id
            draft = drafts[ident]
            fixed = draft | {"reason": "synthetic clarification",
                             "question": draft["question"] | {"explanation": "clarification"}}
            revised = batch.freeze(directory, 2, {ident: fixed})[group]
            event.update(distribution=revised, distributed_at=c.now(), received_at=c.now(),
                         responses=[{"question_id": revised[0]["question_id"], "ids": [revised[0]["choices"][1]["id"]]}])
            try:
                batch.seal(directory, 2, group, event)
                raise AssertionError("already disclosed context")
            except ValueError as error:
                assert "reused" in str(error)
            contexts[ident] = context = "second-context"
            event.update(reviewer=event["reviewer"] | {"context_id": context},
                         work_launch={"inherited_context": "NONE", "reviewer_context_id": context, "launched_at": c.now()},
                         distributed_at=c.now(), received_at=c.now())
            sent = batch.seal(directory, 2, group, event)
            output = reports[ident]["output"]
            output["checks"][0]["result"] = "PASS"
            if source_mismatch:
                for index, row in enumerate(output["rights"]["sources"], 1):
                    row["reference_location"] = f"different fictional section {index}"
            output["rights"]["rights_checked_at"] = c.now()
            for row in output["rights"]["sources"]:
                row["checked_at"] = c.now()
            report = {"reviewer_context_id": context, "output": output, "sent": sent[ident]["release"],
                      "sent_at": c.now(), "received_at": c.now()}
            if scenario in {"legacy_mismatch", "finish_guard"}:
                # Test-only legacy acceptance of the raw mismatch before the final gate.
                with mock.patch.object(batch, "source_issues", return_value=[]):
                    assert batch.review(directory, 2, {ident: report}) == {ident: "PASS"}
            else:
                expected = "HELD" if scenario == "review_guard" else "PASS"
                assert batch.review(directory, 2, {ident: report}) == {ident: expected}
            retained = p.load(p.revision_path(directory, ident, 2) / "review.json")
            assert retained["b"] == report
            if scenario == "review_guard":
                path = p.revision_path(directory, ident, 2) / "review.json"
                original_bytes = path.read_bytes()
                retry = dict(reversed(list(report.items())))
                assert batch.review(directory, 2, {ident: retry}) == {ident: "HELD"}
                assert path.read_bytes() == original_bytes
    machine, _ = batch.candidates(directory)
    checks = {ident: {key: {"result": "CLEAR", "context_id": contexts[ident], "goal": "synthetic",
              "conditions": "fixture", "basis": "fixture", "distractors": "fixture"} for key in pairs}
              for ident, pairs in machine["pairs"].items() if ident in contexts}
    reasons = {key: "fixture exception" for key in request["plan"] if scenario == "all_fail" or key not in contexts or
               (scenario != "full" and (key == "P0001" or (key == "P0002" and not common)
                                        or (scenario == "recovery" and key == "P0003")
                                        or (source_mismatch and key == "P0003")))}
    comparison = {"machine": machine, "checked_at": c.now(), "semantic": checks, "reasons": reasons}
    if official["format"] == "aut-official-public-reference-1":
        comparison["public"] = {key: [
            {"id": src["id"], "result": "CLEAR", "basis": "fixture source checked",
             "examples": [{"id": ex["id"], "result": "CLEAR", "basis": "fixture example checked"}
                          for ex in src["examples"]]} for src in official["sources"]] for key in contexts}
    if scenario == "finish_guard":
        try:
            batch.finish(directory, comparison | {"machine": machine | {"count": -1}})
            raise AssertionError("changed comparison scope passed")
        except ValueError as error:
            assert "stale comparison" in str(error)
        load = p.load

        def changed_delivery(path):
            value = load(path)
            if Path(path).name == "delivery-1-0.json":
                return value | {"work_launch": value["work_launch"] | {"inherited_context": "AUTHOR"}}
            return value

        with mock.patch.object(p, "load", side_effect=changed_delivery):
            try:
                batch.finish(directory, comparison)
                raise AssertionError("inherited reviewer context passed")
            except ValueError as error:
                assert "independent delivery" in str(error)
        assert not (directory / "completion.zip").exists()
    if scenario == "legacy_mismatch":
        # Preserve the STEP3 recovery fixture with the invalid pair produced by the old skill.
        with mock.patch.object(batch, "source_issues", return_value=[]):
            result = batch.finish(directory, comparison)
    else:
        result = batch.finish(directory, comparison)
    if common:
        assert result["counts"] == {"requested": 50, "passed": 0, "produced": 3, "held": 2, "failed": 1}
        assert result["unproduced"] == 47 and result["batch_hold"]
        assert not (directory / "completion.zip").exists()
        batch.evidence(directory)
        return
    if scenario == "all_fail":
        assert result["counts"] == {"requested": 50, "passed": 0, "produced": 50, "held": 0, "failed": 50}
        assert not (directory / "completion.zip").exists()
        batch.evidence(directory)
        return
    expected_passed = {"full": 50, "one_pass": 1, "legacy_mismatch": 47, "recovery": 47, "review_guard": 46,
                       "finish_guard": 46}.get(scenario, 48)
    assert result["counts"]["passed"] == expected_passed
    if scenario in {"review_guard", "finish_guard"}:
        dispositions = p.load(directory / "dispositions.json")
        assert result["counts"] == {"requested": 50, "produced": 50, "passed": 46, "held": 1, "failed": 3}
        assert dispositions["slots"]["P0025"] == "HELD"
        assert "source_reference_mismatch" in dispositions["reasons"]["P0025"]
        with zipfile.ZipFile(directory / "completion.zip") as package:
            assert "P0025" not in {row["target"]["production_id"] for row in
                                   c.parse(package.read("reviews.json"))["reviews"]}
    completion_id = "completion-" + request["request_id"] if approved_input else "alternate" if original else "completion"
    batch.evidence(directory, completion_id, (directory / "completion.zip").read_bytes())



def verify_approved_rejections(directory, raw, queue, observed, inventory, originals):
    request = queue["request"]
    production = (originals / ("aut-production-" + request["production_ref"]["sha256"] + ".json")).read_bytes()
    launch = c.fields(request, batch.approved.LAUNCH)
    commit = request["skill_commit"]
    case = unittest.TestCase()

    def reject(message, *, candidate=queue, pins=launch, support=raw, observation=observed,
               fixed=production, checkout=commit):
        listing = inventory | {"request_sha256": candidate["request"]["request_sha256"]}
        with case.assertRaisesRegex(ValueError, message):
            batch.start(directory, candidate, support, observation, checkout, listing,
                        launch=pins, production=fixed, originals=originals)
        case.assertFalse((directory / "run.json").exists())

    def reissue(**changes):
        candidate = request | changes
        candidate["request_sha256"] = c.digest({k: v for k, v in candidate.items() if k != "request_sha256"})
        return queue | {"request": candidate}, c.fields(candidate, batch.approved.LAUNCH)

    reject("binding", pins=launch | {"request_sha256": "0" * 64})
    reject("binding", pins=launch | {"created_by": "foreign-work"})
    reject("binding", pins=launch | {"environment": "production"})
    reject("binding", pins=launch | {"generation": "foreign-generation"})
    reject("generation", observation=observed | {"generation": "foreign-generation"})
    reject("skill mismatch", checkout="e" * 40)
    reject("approved input format", candidate=queue | {"format": "aut-drive-queue-2"})
    reject("legacy input format", candidate=reissue(format="aut-production-request-4")[0])
    reject("mismatch", candidate=queue | {"request": request | {"conditions": "changed"}})
    reject("fixed production original", fixed=production + b" ")
    reject("support observation", support=raw + b" ")
    reject("support observation", observation=observed | {"worker": "foreign-work"})
    reject("support version", observation=observed | {"after_version": "0"})
    with mock.patch.object(c, "now", return_value=moment(hours=37)):
        reject("support stale")
    for change in ({"certification": "other-cert"}, {"exam": "other-exam"},
                   {"approval_ref": "other-approval"}, {"approval_sha256": "1" * 64}):
        candidate, pins = reissue(**change)
        reject("fixed approval identity", candidate=candidate, pins=pins)
    candidate, pins = reissue(skill_commit="e" * 40)
    reject("fixed approval identity", candidate=candidate, pins=pins, checkout="e" * 40)
    for change, reason in (({"knowledge": "foreign-knowledge"}, "invalid plan assignment"),
                           ({"domains": ["foreign-domain"]}, "invalid plan assignment"),
                           ({"syllabus_ids": ["changed-syllabus"]}, "fixed plan")):
        candidate, pins = reissue(plan=request["plan"] | {"P0001": request["plan"]["P0001"] | change})
        reject(reason, candidate=candidate, pins=pins)
    official = queue["official_examples"] | {"basis": "altered official examples"}
    candidate, pins = reissue(official_sha256=c.digest(official))
    reject("official", candidate=candidate | {"official_examples": official}, pins=pins)
    snapshot = c.parse(production)
    index = snapshot["official_index"]
    changed = c.json_bytes(snapshot | {"official_index": index | {"basis": "tampered index"}})
    candidate, pins = reissue(production_ref=request["production_ref"] | {"sha256": c.sha(changed)})
    reject("approved official index", candidate=candidate, pins=pins, fixed=changed)
    if index["format"] == "aut-official-example-index-1":
        with tempfile.TemporaryDirectory() as temporary:
            bad = Path(temporary)
            source = index["sources"][0]
            (bad / ("aut-official-original-" + source["sha256"])).write_bytes(b"tampered")
            with case.assertRaisesRegex(ValueError, "retained original bytes"):
                batch.start(directory, queue, raw, observed, commit, inventory,
                            launch=launch, production=production, originals=bad)


def approved_batch_fixture(directory, raw):
    import jsonschema

    queue = p.load(directory / "queue.json")
    request = queue["request"]
    originals = directory.parent
    name = "aut-production-" + request["production_ref"]["sha256"] + ".json"
    handoff = directory / "production-input.zip"
    launch = c.fields(request, batch.approved.LAUNCH)
    if handoff.exists():
        originals = directory / "server-originals"
        originals.mkdir(mode=0o700)
        with zipfile.ZipFile(handoff) as archive:
            launch = c.parse(archive.read("launch.json"))
            assert c.parse(archive.read("request.json")) == request
            production = archive.read("production-original.json")
            official = c.parse(archive.read("official-index.json"))
            assert c.parse(production)["official_index"] == official
            for source in official["sources"]:
                if "sha256" in source:
                    member = "aut-official-original-" + source["sha256"]
                    (originals / member).write_bytes(archive.read(member))
        (originals / name).write_bytes(production)
    else:
        production = (originals / name).read_bytes()
    inputs = {"queue": queue, "launch": launch, "production": production, "originals": originals}
    scenario = (directory / "scenario").read_text() if (directory / "scenario").exists() else "full"
    batch_fixture(directory, raw, scenario=scenario, approved_input=inputs)
    schema = p.load(HERE.parents[2] / "resources" / "content" / "aut-content.schema.json")
    validator = jsonschema.Draft202012Validator(schema, format_checker=jsonschema.Draft202012Validator.FORMAT_CHECKER)
    run = p.load(directory / "run.json")
    identity = c.fields(run["request"], c.APPROVED_IDENTITY)
    assert identity == c.fields(request, c.BATCH_IDENTITY + ("approval_sha256", "created_by")) | {
        "attempt_id": identity["attempt_id"], "package_id": identity["package_id"]}
    completion = directory / "completion.zip"
    if completion.exists():
        verify_approved_completion(directory, completion, request, identity, validator, scenario)
    with zipfile.ZipFile(directory / "evidence.zip") as archive:
        submission = c.parse(archive.read("submission.json"))
        validator.validate(submission)
        assert submission["format"] == "aut-drive-submission-3"
        assert c.fields(submission, identity) == identity
        expected = {"id": "completion-" + request["request_id"], **c.file_record(completion.read_bytes())} if completion.exists() else None
        assert submission["completion"] == expected
        for name, info in submission["files"].items():
            assert c.file_record(archive.read(name)) == info
        external = c.parse(archive.read("external-evidence.json"))
        dispositions = c.parse(archive.read("dispositions.json"))
        for document in (external, dispositions):
            validator.validate(document)
        assert external["binding"] == identity and external["production_ref"] == request["production_ref"]
        assert len(submission["slots"]) == 50 and dispositions["slots"] == submission["slots"]
        for name in archive.namelist():
            if name.startswith("objects/"):
                assert name == "objects/sha-" + c.sha(archive.read(name))
    machine, rows = batch.candidates(directory)
    _, authoring, _, projection = c.read_support(raw, "staging", batch=True)
    assert [row for key, row in rows.items() if key.startswith("registered/")] == authoring["questions"]
    assert [row for key, row in rows.items() if key.startswith("prior/")] == projection["rows"]
    assert machine["count"] == (1 if scenario == "one_pass" else 50) + len(authoring["questions"]) + len(projection["rows"]) + len(
        queue["official_examples"].get("rows", []))
    path = directory / "run.json"
    saved = path.read_bytes()
    try:
        path.write_bytes(c.json_bytes(run | {"official": run["official"] | {"basis": "modified"}}))
        with unittest.TestCase().assertRaisesRegex(ValueError, "fixed official comparison changed"):
            batch.candidates(directory)
    finally:
        path.write_bytes(saved)


def verify_approved_completion(directory, completion, request, identity, validator, scenario):
    with zipfile.ZipFile(completion) as archive:
        documents = {name: c.parse(archive.read(name)) for name in archive.namelist()}
        manifest = documents["manifest.json"]
        for name, tag in (("manifest.json", "aut-content-3"), ("reviews.json", "aut-reviews-3"),
                          ("evidence.json", "aut-evidence-3")):
            assert documents[name]["format"] == tag
            assert c.fields(documents[name], identity) == identity
            validator.validate(documents[name])
            assert not validator.is_valid(documents[name] | {"format": tag[:-1] + "2"})
        for name, info in manifest["files"].items():
            assert info == c.file_record(archive.read(name))
        produced = 1 if scenario == "one_pass" else 50
        failed = 2 if scenario in {"default", "recovery"} else 0
        held = 1 if scenario == "recovery" else 0
        assert manifest["counts"] == {"requested": 50, "produced": produced, "passed": produced - failed - held,
                                      "held": held, "failed": failed}
        content = documents["content.json"]
        for question, inclusion, review in zip(content["questions"], content["exam_questions"],
                                               documents["reviews.json"]["reviews"], strict=True):
            slot = request["plan"][inclusion["question"]]
            assert review["target"]["scope_hash"] == c.scope_digest(question, inclusion, manifest)
            assert c.fields(inclusion, ("certification", "exam")) == c.fields(identity, ("certification", "exam"))
            assert inclusion["sort_order"] == slot["sort_order"] and inclusion["domains"] == slot["domains"]
        # The old formal verifier must keep rejecting v3 even for a known batch rule.
        legacy = php("batch-receive", {}, directory, directory / "support.zip")
        assert legacy.returncode != 0 and b"aut-content-2" in legacy.stderr, legacy.stderr
    with unittest.TestCase().assertRaisesRegex(ValueError, "completion read-back"):
        batch.evidence(directory, "completion", completion.read_bytes() + b" ")

if __name__ == "__main__":
    if len(sys.argv) == 4 and sys.argv[1] == "--batch-fixture":
        raw = Path(sys.argv[2]).read_bytes()
        directory = Path(sys.argv[3])
        batch_fixture(directory, raw)
        (directory / "alternate").mkdir()
        batch_fixture(directory / "alternate", raw, original=p.load(directory / "queue.json"))
        (directory / "common").mkdir()
        batch_fixture(directory / "common", raw, common=True)
        (directory / "paired").mkdir()
        batch_fixture(directory / "paired", raw, scenario="legacy_mismatch")
        for scenario in ("review_guard", "finish_guard"):
            target = directory / scenario
            target.mkdir()
            batch_fixture(target, raw, scenario=scenario)
            received = php("batch-receive", {}, target, sys.argv[2])
            assert received.returncode == 0, received.stderr.decode()
            assert c.parse(received.stdout)["counts"]["passed"] == 46
    elif len(sys.argv) == 4 and sys.argv[1] == "--approved-batch-fixture":
        approved_batch_fixture(Path(sys.argv[3]), Path(sys.argv[2]).read_bytes())
    elif len(sys.argv) == 4 and sys.argv[1] == "--batch-full-fixture":
        batch_fixture(Path(sys.argv[3]), Path(sys.argv[2]).read_bytes(), scenario="full")
    elif len(sys.argv) == 4 and sys.argv[1] == "--mysql-fixture":
        work = Work()
        work.prepare(Path(sys.argv[3]), Path(sys.argv[2]))
        blind = work.freeze()
        work.seal(blind)
        released = p.disclose(work.root, "production-one", 1)
        assert p.review(work.root, "production-one", 1, work.evaluation(released, revision=1)) == "PASS"
        p.finish(work.root)
        index = p.load(work.root / "complete" / "external-evidence.json")
        p.save(work.directory / "receiver.json", work.packet(index, work.intake(index)))
    else:
        unittest.main(verbosity=2)
