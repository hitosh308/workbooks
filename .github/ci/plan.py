"""Build the runner matrix and the list of required step IDs on each runner."""

import json
import sys


def groups(profile):
    static = ["coding_standards", "phpstan"]
    if profile == "docs":
        return {}
    if profile == "ui":
        return {"static": [*static, "related_phpunit"], "practice": ["guest_practice"]}
    if profile == "catalog":
        return {"static": static, "database": ["foundation"], "practice": ["guest_practice"]}
    if profile == "statistics":
        return {"static": [*static, "related_phpunit"], "learning": ["learning_statistics"]}
    if profile == "admin-ui":
        return {
            "static": static,
            "guest-release": ["guest_release"],
            "auth": ["account_settings"],
        }
    if profile != "full":
        raise ValueError(f"Unknown profile: {profile}")
    return {
        "static": [*static, "phpunit"],
        "database": ["foundation"],
        "backup": ["guest_restore", "staging_archive"],
        "learning": ["bookmark_review", "mypage", "mock_tests", "effective_review", "learning_statistics"],
        "guest-release": ["guest_release"],
        "practice": ["guest_practice"],
        "auth": ["account_settings", "operations"],
        "aut-mysql": ["aut_support", "aut_registration"],
        **{f"admission-{part}": ["admission"] for part in range(1, 5)},
        "withdrawal": ["member_deletion", "formal_withdrawal"],
        "poc": ["poc03", "poc04", "poc07", "external_status"],
    }


def matrix(profile):
    rows = []
    for group, tests in groups(profile).items():
        required = ["validate", "dependencies"]
        if group not in {"static", "database", "backup", "poc"}:
            required.append("python_setup")
            if group != "aut-mysql":
                required.append("browser_setup")
        rows.append({
            "group": group,
            "partition": group.removeprefix("admission-") if group.startswith("admission-") else "",
            "required": required + tests,
        })
    return {"include": rows}


if __name__ == "__main__":
    print(json.dumps(matrix(sys.argv[1])))
