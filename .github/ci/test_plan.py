import unittest

from plan import matrix


class PlanTest(unittest.TestCase):
    def test_required_suites_and_partitions(self):
        common = ["coding_standards", "phpstan"]
        expected = {
            "docs": [],
            "ui": common + ["guest_practice", "related_phpunit"],
            "catalog": common + ["foundation", "guest_practice"],
            "statistics": common + ["learning_statistics", "related_phpunit"],
            "full": common + [
                "phpunit", "foundation", "guest_restore", "staging_archive", "guest_practice",
                "bookmark_review", "mypage", "account_settings", "operations",
                "mock_tests", "effective_review", "learning_statistics",
                "admission:1", "admission:2", "admission:3", "admission:4",
                "member_deletion", "formal_withdrawal", "poc03", "poc04", "poc07",
                "external_status",
            ],
        }
        for profile, suites in expected.items():
            with self.subTest(profile=profile):
                actual = []
                for row in matrix(profile)["include"]:
                    self.assertIn("validate", row["required"])
                    self.assertIn("dependencies", row["required"])
                    for step in row["required"]:
                        if step not in {"validate", "dependencies", "browser_setup"}:
                            actual.append(f"admission:{row['partition']}" if step == "admission" else step)
                self.assertCountEqual(suites, actual)

    def test_unknown_profile_fails(self):
        with self.assertRaises(ValueError):
            matrix("")
