"""Select draft PR checks from the cumulative Git diff."""

import argparse
import subprocess
import sys

UI_PATHS = {
    "webroot/css/ui.css",
    "webroot/js/ui.js",
    "templates/Pages/home.php",
    "templates/Dev/QuestionPreview/index.php",
    "templates/Dev/UiPreview/admin.php",
    "templates/Dev/UiPreview/components.php",
    "templates/Dev/UiPreview/exercise.php",
    "templates/Dev/UiPreview/standard.php",
}
CATALOG_PATHS = {
    "src/Controller/CatalogController.php",
    "src/Service/CertificationCatalog.php",
    "templates/Catalog/detail.php",
    "templates/Catalog/listing.php",
    "templates/Catalog/seo.php",
}
ADMIN_UI_PATHS = {
    "templates/AdminPresentation/draft.php",
    "templates/AdminPresentation/drafts.php",
    "templates/AdminPresentation/imports.php",
    "templates/AdminPresentation/manage.php",
}
STATISTICS_PATHS = {
    "src/Service/Practice/LearningStatistics.php",
    "templates/Practice/statistics.php",
}


def classify(changes):
    profiles = set()
    for header, path in changes:
        old_mode, new_mode, _, _, status = header.removeprefix(":").split()
        if (status, old_mode, new_mode) not in {
            ("M", "100644", "100644"),
            ("A", "000000", "100644"),
            ("D", "100644", "000000"),
        }:
            return "full"
        if path in {"README.md", "AGENTS.md"} or (
            path.startswith("docs/") and path.endswith(".md")
        ):
            continue
        if status != "M":
            return "full"
        if path in UI_PATHS:
            profiles.add("ui")
        elif path in CATALOG_PATHS:
            profiles.add("catalog")
        elif path in ADMIN_UI_PATHS:
            profiles.add("admin-ui")
        elif path in STATISTICS_PATHS:
            profiles.add("statistics")
        else:
            return "full"
    if len(profiles) > 1:
        return "full"
    return next(iter(profiles), "docs")


def draft_profile(base, head):
    revision = f"{base}...{head}"
    try:
        diff = subprocess.check_output(
            ["git", "diff", "--raw", "-z", "--no-renames", revision, "--"],
        )
    except subprocess.CalledProcessError:
        print("Cannot read the cumulative PR diff. Running full regression.", file=sys.stderr)
        return "full"
    entries = diff.decode(errors="surrogateescape").split("\0")[:-1]
    if not entries:
        return "full"
    try:
        return classify(zip(entries[::2], entries[1::2], strict=True))
    except ValueError:
        print("Cannot interpret the cumulative PR diff. Running full regression.", file=sys.stderr)
        return "full"


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("base")
    parser.add_argument("head")
    args = parser.parse_args()
    profile = draft_profile(args.base, args.head)
    if profile == "docs":
        subprocess.run(["git", "diff", "--check", f"{args.base}...{args.head}", "--"], check=True)
    print(profile)


if __name__ == "__main__":
    main()
