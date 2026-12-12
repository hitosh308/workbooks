"""Offline AUT-008 regression for the connector exchange and official example projection."""

import io
import os
import subprocess
import sys
import tempfile
import unittest
import zipfile
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "skills" / "shikakumo-preregistration"))

import batch
import contract as c
import official_examples as official
import produce as p
import work_queue as exchange

RUN = "run-" + "f" * 32
EXECUTION = "work-" + "e" * 32
GENERATION = "fixture-generation"


def snapshot(number, granted):
    request = c.RULE | {"run_id": RUN, "package_id": "fake-package", "request_id": "request-one",
                        "plan": {"P0001": {}}, "requested": 1, "support": {"file_id": "support-file"}}
    row = {"state": "PRODUCING", "sequence": 0, "request": request, "session": EXECUTION if granted else "server"}
    if granted:
        row["grant"] = {"number": 1, "file": {"id": "claim-id", "sha256Checksum": "a" * 64}}
    return {"format": "aut-drive-queue-1", "environment": "staging", "generation": GENERATION, "number": number,
            "active": "request-one", "entries": {"request-one": row}}


class WorkFaults(unittest.TestCase):
    def test_batch_support_observations(self):
        raw = b"actual zip bytes"
        request = {"created_by": "work", "support": {"drive_version": "8", "drive_file_id": "zip",
                   "drive_parent_id": "parent", "zip_size": len(raw), "zip_sha256": c.sha(raw)}}
        obs = {"worker": "work", "file_id": "zip", "parent_id": "parent"}
        for before, after in ((None, None), ("9", None), (None, "10"), ("9", "10")):
            result = batch.support_observation(request, raw, obs | {"version": before, "after_version": after})
            self.assertEqual((before, after), (result["version"], result["after_version"]))
        for change in ({"version": "7"}, {"after_version": "7"}, {"version": "10", "after_version": "9"},
                       {"version": 8}, {"version": "08"}, {"worker": None}, {"file_id": "other"},
                       {"parent_id": "other"}):
            with self.assertRaises(ValueError):
                batch.support_observation(request, raw, obs | change)
        with self.assertRaises(ValueError):
            batch.support_observation(request, raw.upper(), obs)


    def test_batch_candidates_without_top_n_truncation(self):
        def row(text, choices, knowledge):
            return {"body": text, "choices": [{"body": x} for x in choices],
                    "knowledge": knowledge, "learning_goal": knowledge}

        sample = row("ＡＢＣ の適用条件を説明する", ["壱", "弐"], "first")
        rows = {"target": sample, "exact": row("abc の適用条件を説明する", ["弐", "壱"], "x"),
                "near": row("ABC の適用条件を説明せよ", ["朝", "夕"], "other"),
                "unrelated": row("全く別の設問", ["赤", "緑"], "color")}
        rows.update({str(i): row("同じ論点を言い換える", ["海", "空"], "first") for i in range(60)})
        result = batch.compare_rows(rows, {"target": {"target": {"production_revision": 2}}})
        pairs = result["pairs"]["target"]
        self.assertEqual(len(pairs), 62)
        self.assertEqual(pairs["exact"], "EXACT")
        self.assertEqual(pairs["near"], "SIMILAR")
        self.assertNotIn("unrelated", pairs)
        self.assertEqual({}, batch.compare_rows({"target": sample}, {"target": {"target": {}}})["pairs"])

    def test_batch_requires_local_fixed_answers_and_at_most_one_correction(self):
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder)
            p.save(root / "run.json", {"request": {"plan": {"P0001": {}}}})
            with self.assertRaises(ValueError):
                batch.freeze(root, 3, {"P0001": {}})
            with self.assertRaises((FileNotFoundError, ValueError)):
                batch.review(root, 1, {"P0001": {}})
            p.save(root / "blind-1-0.json", [{"question_id": "Q-one"}])
            with self.assertRaises(ValueError):
                batch.seal(root, 1, 0, {"distribution": [], "responses": []})

    def test_claim_and_grant_use_fresh_matching_queue_bytes(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            first, second = root / "first.json", root / "second.json"
            p.save(first, snapshot(1, False))
            p.save(second, snapshot(2, True))
            with self.assertRaisesRegex(ValueError, "queue changed"):
                exchange.queue_read(first, second, GENERATION)
            with self.assertRaisesRegex(ValueError, "unexpected queue generation"):
                exchange.queue_read(second, second, "old-generation")
            offered, digest = exchange.queue_read(first, first, GENERATION)
            claim = exchange.claim(offered, digest, EXECUTION)
            self.assertEqual((1, digest, EXECUTION), (claim["number"], claim["queue_sha256"], claim["execution"]))
            with self.assertRaisesRegex(ValueError, "not been granted"):
                exchange.grant(offered, exchange.entry(offered))
            granted, digest = exchange.queue_read(second, second, GENERATION)
            self.assertEqual(EXECUTION, exchange.grant(granted, exchange.entry(granted))["execution"])
            with self.assertRaisesRegex(ValueError, "no unclaimed"):
                exchange.claim(granted, digest, EXECUTION)

    def test_checkpoint_recovers_fixed_originals_and_rejects_missing_versions_and_forks(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            queue = snapshot(2, True)
            selected = exchange.entry(queue)
            home = root / "work" / RUN
            revision = home / "questions" / "P0001" / "1"
            revision.mkdir(parents=True)
            p.save(home / "run.json", {"request": selected["request"]})
            p.save(revision / "fixed.json", {"body": "frozen question"})
            name, raw = exchange.checkpoint(queue, selected, home.parent, None)
            first = root / name
            p.atomic(first, raw)
            p.save(revision / "answer.json", {"answer": "captured once"})
            name, raw = exchange.checkpoint(queue, selected, home.parent, first)
            second = root / name
            p.atomic(second, raw)
            new_work = root / "recovered"
            with self.assertRaisesRegex(ValueError, "chain is missing"):
                exchange.restore(queue, selected, new_work, [second])
            returned = exchange.restore(queue, selected, new_work, [second, first, first])
            self.assertEqual(2, returned["sequence"])
            self.assertEqual((revision / "answer.json").read_bytes(),
                             (new_work / RUN / "questions/P0001/1/answer.json").read_bytes())
            tampered = exchange.archive_members(raw)
            tampered["questions/P0001/1/answer.json"] = b"fake"
            corrupt = root / "corrupt.zip"
            p.atomic(corrupt, exchange.archive_bytes(tampered))
            with self.assertRaisesRegex(ValueError, "checkpoint digest"):
                exchange.restore(queue, selected, new_work, [first, corrupt])
            p.save(revision / "disclosure.json", {"shown": True})
            _, forked = exchange.checkpoint(queue, selected, home.parent, first)
            fork = root / "fork.zip"
            p.atomic(fork, forked)
            with self.assertRaisesRegex(ValueError, "checkpoint fork"):
                exchange.restore(queue, selected, new_work, [first, second, fork])

    def test_missing_capture_can_be_held_without_inventing_a_completion(self):
        with tempfile.TemporaryDirectory() as directory:
            queue = snapshot(2, True)
            selected = exchange.entry(queue)
            raw = exchange.hold(queue, selected, Path(directory), "CAPTURE_UNAVAILABLE")
            with zipfile.ZipFile(io.BytesIO(raw)) as archive:
                self.assertEqual({"queue-hold.json", "result.json", "submission.json"}, set(archive.namelist()))
                self.assertEqual("CAPTURE_UNAVAILABLE", c.parse(archive.read("queue-hold.json"))["reason"])
                self.assertIsNone(c.parse(archive.read("submission.json"))["completion_id"])
                self.assertIsNone(c.parse(archive.read("result.json"))["zip_sha256"])

    def test_official_acquisition_failure_is_not_an_empty_population(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            output = root / "retained"
            output.mkdir(mode=0o700)
            raw, manifest = self.official_fixture([])
            with self.assertRaisesRegex(ValueError, "original is missing"):
                official.capture(manifest, root, output)
            self.assertFalse((output / "index.json").exists())
            (root / "inventory").write_bytes(raw)
            source = manifest["sources"][0]
            with self.assertRaisesRegex(ValueError, "acquisition is incomplete"):
                official.capture(manifest | {"sources": [source | {"status": "FAILED"}]}, root, output)
            self.assertEqual(0, official.capture(manifest, root, output)["count"])

    def test_non_empty_official_examples_match_php_comparison(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            output = root / "aut-official"
            output.mkdir(mode=0o700)
            row = {"id": "SAMPLE-1", "example_number": "1", "location": "p1", "revision": 1,
                   "body": "ＡＢＣ\u3000 Sample", "choices": ["ＯＮＥ", "Ｔｗｏ"]}
            raw, manifest = self.official_fixture([row])
            p.atomic(root / "inventory", raw)
            policy = {"format": "aut-queue-profile-1", "environment": "staging", "generation": GENERATION,
                      "worker": "fixture-worker", "observer": "fixture-observer",
                      "observer_email": "native-export@example.invalid", "method": "PLATFORM",
                      "skill_commit": "a" * 40, "max_requested": 3,
                      "allocation": [{"knowledge": "K1", "domains": ["D1"], "difficulty": "BASIC", "choice_count": 2,
                                      "learning_goal": "fixture", "syllabus_ids": ["S1"], "weight": 1}]}
            policy |= {"official_index_sha256": official.capture(manifest, root, output)["official_index_sha256"]}
            p.save(root / "aut-queue-profile.json", policy)
            choices = [{"body": "ＯＮＥ"}, {"body": "Ｔｗｏ"}]
            normalized = [{"body": "one"}, {"body": "two"}]
            targets = [{"body": row["body"], "choices": choices},
                       {"body": "abc sample", "choices": normalized},
                       {"body": "abc sample", "choices": normalized[::-1]},
                       {"body": "different stem", "choices": normalized}]
            result = self.php(root, targets)
            self.assertEqual(choices, result["population"]["rows"][0]["choices"])
            self.assertEqual(c.digest({"id": row["id"], "revision": 1, "body": row["body"], "choices": choices}),
                             result["population"]["rows"][0]["sha256"])
            key = c.normalized(row["body"], choices)
            self.assertEqual([*key], result["keys"][0])
            self.assertEqual([True, True, True, False], result["matches"])
            self.assertEqual(result["matches"], [target["body"] == row["body"] or
                            c.normalized(target["body"], target["choices"]) == key for target in targets])
            with self.assertRaisesRegex(ValueError, "comparison choices"):
                c.normalized(row["body"], ["one", "two"])
            self.php(root, [{"body": row["body"], "choices": ["one", "two"]}], success=False)
            broken = output / ("sha-" + c.sha(raw))
            broken.write_bytes(b"changed")
            self.php(root, targets, success=False)
            broken.unlink()
            self.php(root, targets, success=False)
            source = manifest["sources"][0]
            with self.assertRaisesRegex(ValueError, "invalid example projection"):
                official.capture(manifest | {"sources": [source | {
                    "examples": [row | {"choices": [{"body": "wrong source format"}]}]}]}, root, output)

    @staticmethod
    def php(root, targets, success=True):
        helper = Path(__file__).with_name("aut007_php.php")
        response = subprocess.run([os.getenv("PHP_CLI", "php"), str(helper), "official", str(root)],
                                  input=c.json_bytes({"targets": targets}), capture_output=True, check=False)
        if success:
            if response.returncode:
                raise AssertionError(response.stderr.decode())
            return c.parse(response.stdout)
        if not response.returncode:
            raise AssertionError("PHP accepted invalid official example evidence")

    @staticmethod
    def official_fixture(examples):
        raw = b"fictional official inventory"
        stamp = c.now()
        source = {"url": "https://fictional.invalid/list", "status": "ACQUIRED", "capture_id": "inventory",
                  "edition": "2027-02", "terms": "test only", "acquired_at": stamp,
                  "examples": examples, "count": len(examples), "sha256": c.sha(raw)}
        return raw, {"format": "aut-official-capture-1", "status": "VERIFIED", "basis": "fixture scope",
                     "certification": c.RULE["certification"], "exam": c.RULE["exam"], "acquired_at": stamp,
                     "count": len(examples), "sources": [source]}


if __name__ == "__main__":
    os.umask(0o077)
    unittest.main(verbosity=2)
