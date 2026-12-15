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
            "admin-ui": common + ["guest_release", "account_settings"],
            "full": common + [
                "phpunit", "foundation", "guest_restore", "staging_archive", "guest_practice",
                "guest_release", "aut_support", "aut_registration",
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
                        if step not in {"validate", "dependencies", "python_setup", "browser_setup"}:
                            actual.append(f"admission:{row['partition']}" if step == "admission" else step)
                self.assertCountEqual(suites, actual)

    def test_full_regression_is_balanced_without_losing_prerequisites(self):
        rows = matrix("full")["include"]
        by_group = {row["group"]: row["required"] for row in rows}
        self.assertEqual(14, len(rows))
        self.assertEqual(len(rows), len(by_group))
        for group, tests in {
            "database": ["foundation"],
            "backup": ["guest_restore", "staging_archive"],
            "guest-release": ["guest_release"],
            "practice": ["guest_practice"],
            "auth": ["account_settings", "operations"],
            "aut-mysql": ["aut_support", "aut_registration"],
        }.items():
            with self.subTest(group=group):
                required = by_group[group]
                self.assertEqual(tests, [step for step in required if step not in {
                    "validate", "dependencies", "python_setup", "browser_setup",
                }])
        for row in rows:
            group = row["group"]
            with self.subTest(group=group):
                needs_python = group not in {"static", "database", "backup", "poc"}
                self.assertEqual(needs_python, "python_setup" in row["required"])
                self.assertEqual(needs_python and group != "aut-mysql", "browser_setup" in row["required"])

    def test_unknown_profile_fails(self):
        with self.assertRaises(ValueError):
            matrix("")
