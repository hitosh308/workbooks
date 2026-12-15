import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

from classify import classify


class ClassifyTest(unittest.TestCase):
    def test_selects_profile_for_the_whole_diff(self):
        cases = [
            ("docs", ["README.md", "docs/運用 手順.md"]),
            ("ui", ["webroot/css/ui.css", "templates/Dev/UiPreview/standard.php"]),
            ("catalog", ["src/Controller/CatalogController.php", "docs/catalog.md"]),
            ("statistics", ["src/Service/Practice/LearningStatistics.php"]),
            ("admin-ui", ["templates/AdminPresentation/manage.php", "templates/AdminPresentation/draft.php"]),
            ("admin-ui", ["templates/AdminPresentation/imports.php", "templates/AdminPresentation/drafts.php"]),
            ("full", ["templates/AdminPresentation/new.php"]),
            ("full", ["templates/AdminAuth/login.php"]),
            ("full", ["templates/AdminPresentation/manage.php", "webroot/css/ui.css"]),
            ("full", ["templates/AdminPresentation/manage.php", "src/Controller/AdminPresentationController.php"]),
            ("full", ["src/Service/Account/MemberAuthentication.php"]),
            ("full", ["config/Migrations/example.php"]),
            ("full", ["templates/layout/default.php"]),
            ("full", ["composer.lock"]),
            ("full", ["tests/Support/Dev008/run.sh"]),
            ("full", [".github/workflows/ci.yml"]),
            ("full", ["docs/rev-02-inventory.sql"]),
            ("full", ["docs/openapi.yaml"]),
            ("full", ["webroot/css/ui.css", "templates/Practice/statistics.php"]),
            ("full", ["docs/readme.md", "unmapped/file.txt"]),
        ]
        for expected, paths in cases:
            with self.subTest(paths=paths):
                self.assertEqual(expected, classify(
                    (":100644 100644 123 456 M", path) for path in paths
                ))

    def test_nonregular_paths_and_added_application_files_use_full_regression(self):
        cases = [
            (":000000 120000 000 123 A", "docs/link.md"),
            (":100644 100755 123 123 M", "webroot/css/ui.css"),
            (":000000 100644 000 123 A", "templates/Practice/statistics.php"),
            (":000000 100644 000 123 A", "templates/AdminPresentation/manage.php"),
            (":100644 000000 123 000 D", "templates/AdminPresentation/draft.php"),
        ]
        for change in cases:
            with self.subTest(change=change):
                self.assertEqual("full", classify([change]))

    def test_git_diff_handles_divergent_base_earlier_commits_and_renames(self):
        script = Path(__file__).with_name("classify.py").resolve()
        with tempfile.TemporaryDirectory() as directory:
            repo = Path(directory)

            def git(*args):
                return subprocess.check_output(["git", *args], cwd=repo, text=True).strip()

            def commit():
                git("add", "-A")
                git("-c", "user.name=Test", "-c", "user.email=test@example.com",
                    "commit", "-qm", "Test change")
                return git("rev-parse", "HEAD")

            def profile(base, head):
                return subprocess.check_output(
                    [sys.executable, str(script), base, head],
                    cwd=repo, stderr=subprocess.PIPE, text=True,
                ).strip()

            git("init", "-q")
            source = repo / "new-route.php"
            source.write_text("Initial\n")
            fork = commit()
            source.write_text("Changed on base\n")
            base = commit()

            git("checkout", "-q", "--detach", fork)
            (repo / "docs").mkdir()
            (repo / "docs" / "name\n日本語.md").write_text("Document\n")
            docs = commit()
            self.assertEqual("docs", profile(base, docs))
            self.assertEqual("full", profile(base, base))
            self.assertEqual("full", profile("missing-base", docs))
            source.rename(repo / "docs" / "moved.md")
            commit()
            (repo / "README.md").write_text("Last commit changes only Markdown\n")
            self.assertEqual("full", profile(base, commit()))

            git("checkout", "-q", "--detach", docs)
            (repo / "README.md").write_text("Trailing whitespace  \n")
            bad_docs = commit()
            result = subprocess.run(
                [sys.executable, str(script), base, bad_docs],
                cwd=repo, capture_output=True,
            )
            self.assertNotEqual(0, result.returncode)
            self.assertIn(b"trailing whitespace", result.stdout)


if __name__ == "__main__":
    unittest.main()
