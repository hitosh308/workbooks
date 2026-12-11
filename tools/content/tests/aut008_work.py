"""Offline AUT-008 fault cases using the normal Work-side commands."""

import os
import sys
import tempfile
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "skills" / "shikakumo-preregistration"))

import contract as c
import official_examples as official
import produce as p
import work_queue as transport

PROFILE = {"format": "aut-work-profile-1", "environment": "staging", "ssh_host": "fixture",
           **{key + "_id": key for key in ("exchange_folder", "request_folder", "queue_sheet", "status_sheet",
                                         "support_folder", "support_file", "pending_folder", "results_folder",
                                         "results_file", "processed_folder", "evidence_folder")}}


class FakeWork(transport.Work):
    def __init__(self, root):
        super().__init__(root, PROFILE)
        self.record = None
        self.raw = b"fictitious ZIP"
        self.creates = 0
        self.moves = 0
        self.receipts = 0

    def folder(self, role):
        return PROFILE[role + "_folder_id"]

    def metadata(self, ident, missing=False):
        if self.record is None and not missing:
            raise AssertionError("metadata missing")
        return self.record

    def google(self, method, url, query=None, raw=None, mime=None, limit=262144, missing=False):
        if method == "POST":
            self.creates += 1
            self.record = {"id": "reserved-id", "name": "run-fixture-completion.zip",
                           "parents": ["pending_folder"], "trashed": False, "mimeType": transport.MIME,
                           "size": str(len(self.raw)), "sha256Checksum": c.sha(self.raw), "version": "1"}
            raise TimeoutError("response lost after Drive stored bytes")
        if method == "PATCH":
            self.moves += 1
            self.record = self.record | {"parents": ["processed_folder"], "version": "2"}
            raise TimeoutError("response lost after Drive moved bytes")
        return self.raw

    def read_result(self, entry):
        self.receipts += 1

    def receiver(self, operation, data=None):
        if operation != "archived" or data["version"] != "2":
            raise AssertionError("unexpected receiver operation")
        return {"archive_pending": False}


class WorkFaults(unittest.TestCase):
    def test_creation_and_move_reconcile_the_original_id_after_a_lost_response(self):
        with tempfile.TemporaryDirectory() as directory:
            work = FakeWork(Path(directory))
            artifact = work.artifact("reserved-id", work.raw)
            with self.assertRaises(TimeoutError):
                work.upload("pending", artifact, "run-fixture-completion.zip", work.raw)
            self.assertEqual("1", work.upload("pending", artifact, "run-fixture-completion.zip", work.raw))
            self.assertEqual(1, work.creates)
            with self.assertRaisesRegex(ValueError, "reserved bytes changed"):
                work.upload("pending", artifact, "run-fixture-completion.zip", b"changed")
            entry = {"archive_pending": True, "completion": artifact | {"version": "1"},
                     "request": {"run_id": "run-fixture"}, "input": {"request_id": "fixture"}, "session": "work-one"}
            with self.assertRaises(TimeoutError):
                work.archive(entry)
            self.assertEqual({"archive_pending": False}, work.archive(entry))
            self.assertEqual((1, 1, 2), (work.creates, work.moves, work.receipts))

    def test_launch_checkpoint_can_advance_while_artifacts_remain_immutable(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "launch.json"
            transport.save_launch(path, {"session": "work-one"})
            transport.save_launch(path, {"session": "work-one", "request_id": "fixture"})
            self.assertEqual("fixture", p.load(path)["request_id"])
            self.assertEqual(0o600, path.stat().st_mode & 0o777)

    def test_official_acquisition_failure_is_not_an_empty_population(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            output = root / "retained"
            output.mkdir(mode=0o700)
            body = b"fictional official list reviewed as empty"
            stamp = c.now()
            source = {"url": "https://fictional.invalid/list", "status": "ACQUIRED", "capture_id": "inventory",
                      "edition": "2027-02", "terms": "test only", "acquired_at": stamp,
                      "examples": [], "count": 0, "sha256": c.sha(body)}
            manifest = {"format": "aut-official-capture-1", "status": "VERIFIED", "basis": "fixture scope",
                        "certification": c.RULE["certification"], "exam": c.RULE["exam"], "acquired_at": stamp,
                        "count": 0, "sources": [source]}
            with self.assertRaisesRegex(ValueError, "original is missing"):
                official.capture(manifest, root, output)
            self.assertFalse((output / "index.json").exists())
            (root / "inventory").write_bytes(body)
            with self.assertRaisesRegex(ValueError, "acquisition is incomplete"):
                official.capture(manifest | {"sources": [source | {"status": "FAILED"}]}, root, output)
            self.assertEqual(0, official.capture(manifest, root, output)["count"])
            self.assertEqual(body, (output / ("sha-" + c.sha(body))).read_bytes())


if __name__ == "__main__":
    os.umask(0o077)
    unittest.main(verbosity=2)
