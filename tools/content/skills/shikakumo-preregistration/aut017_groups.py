"""Fixed shared material, membership and group-wide outcomes for the third contract."""

import os
import subprocess
from pathlib import Path

import contract as c
import aut017_media as media
from aut017_input import validate_markdown

CHECKS = {
    "SHARED_MATERIAL", "GROUP_QUESTION_ALIGNMENT", "GROUP_INDEPENDENT_ANSWER", "GROUP_ANSWER_LEAK",
    "GROUP_DATA_ACCURACY", "GROUP_MATERIAL_ACCESSIBILITY", "GROUP_MEMBERSHIP", "GROUP_DISTINCT_JUDGMENT",
}


def membership(plan):
    groups = {}
    for slot in plan:
        if "group" in slot:
            groups.setdefault(slot["group"]["id"], []).append(slot["number"])
    return groups


def freeze(draft, attempt, group, revision, store):
    c.require(isinstance(draft, dict) and set(draft) in ({"body", "media"}, {"body", "media", "figures"})
              and c.text(draft["body"]) and len(draft["body"]) <= 12000, "invalid shared material")
    material = draft | {"explanation": "", "choices": []}
    figures = []
    if "figures" in material:
        material, figures, images = media.freeze(material, attempt, group["id"], revision)
        media.presentation(material, figures)
        for name, raw in images.items():
            store(name, raw)
    else:
        c.require(material["media"] == [], "unbound shared image")
        validate_markdown(material)
    fixed = c.fields(material, ("body", "media")) | {"figures": figures}
    try:
        digest = subprocess.run(
            [os.environ.get("PHP_CLI", "php"), str(Path(__file__).with_name("aut017_s050.php")), "shared-material"],
            input=c.json_bytes(fixed), capture_output=True, check=True, timeout=5,
        ).stdout.decode("ascii")
    except (OSError, subprocess.SubprocessError) as error:
        raise ValueError("shared material rendering failed") from error
    return fixed | {"material_sha256": digest}


def figures(row):
    return [*row.get("figures", []), *row.get("shared_material", {}).get("figures", [])]


def digest(shared):
    return c.digest(c.fields(shared, ("body", "media")) | {
        "images": [figure["bytes"] for figure in shared["figures"]],
    })


def images(shared):
    return [c.fields(figure["asset"], ("code", "file")) | figure["bytes"] for figure in shared["figures"]]


def status(groups, slots):
    by_number = {row["number"]: row for row in slots}
    for numbers in groups.values():
        members = [by_number[n] for n in numbers]
        if any(row["state"] != "PASS" for row in members):
            for row in members:
                if row["state"] == "PASS":
                    row.update(state="HELD", reason="another member did not pass")


def projection(binding, plan, accepted):
    by_number = {row["inclusion"]["sort_order"]: row for row in accepted}
    result = []
    for ident, numbers in membership(plan).items():
        members = [by_number[n] for n in numbers if n in by_number]
        if not members:
            continue
        c.require(len(members) == len(numbers), "partial question group")
        shared = members[0]["shared_material"]
        result.append(c.fields(binding, ("certification", "exam")) | {
            "code": "g-" + c.sha(f'{binding["attempt_id"]}/{ident}'.encode())[:32],
            "version_no": 1, "body": shared["body"], "media": shared["media"],
            "members": [{"question": row["question"]["local_id"], "version_no": 1, "position": i}
                        for i, row in enumerate(members, 1)],
        })
    return result
