"""Original PNG generation and byte-bound inputs for the AUT-017 media contract."""

import os
import re
import subprocess
from pathlib import Path

import contract as c
from aut017_input import validate_markdown, within

CHECKS = {
    "MEDIA_QUESTION_ALIGNMENT", "MEDIA_DATA_ACCURACY", "MEDIA_SOLUTION_ALIGNMENT",
    "MEDIA_READABILITY", "MEDIA_ALT_TEXT", "MEDIA_ANSWER_LEAK", "MEDIA_RIGHTS", "MEDIA_DUPLICATE",
}
IMAGE_PATH = re.compile(r"images/m-[a-f0-9]{32}\.png\Z")
IMAGE_MAX = 2 * c.MIB


def freeze(draft, attempt, number, revision):
    specs = draft["figures"]
    c.require(isinstance(specs, list) and 1 <= len(specs) <= 4
              and draft["media"] == [f"figure-{i}" for i in range(1, len(specs) + 1)], "invalid figure list")
    metadata, images, replacements = [], {}, {}
    for i, spec in enumerate(specs, 1):
        c.require(isinstance(spec, dict) and spec.keys() == {"data", "origin", "alt_text", "rights_notes"}
                  and spec["origin"] == "ORIGINAL" and c.text(spec["alt_text"]) and len(spec["alt_text"]) <= 200
                  and c.text(spec["rights_notes"]) and len(spec["rights_notes"]) <= 12000, "figure rights or alt text")
        code = "m-" + c.sha(f"{attempt}/{number}/{revision}/{i}".encode())[:32]
        file = f"images/{code}.png"
        try:
            png = subprocess.run(
                [os.environ.get("PHP_CLI", "php"), str(Path(__file__).with_name("aut017_s050.php")), "figure"],
                input=c.json_bytes(spec["data"]), capture_output=True, check=True, timeout=5,
            ).stdout
        except (OSError, subprocess.SubprocessError) as error:
            raise ValueError("figure rendering failed") from error
        within(0 < len(png) <= IMAGE_MAX, "figure size")
        c.require(png.startswith(b"\x89PNG\r\n\x1a\n"), "figure rendering failed")
        asset = {"code": code, "file": file, **c.fields(spec, ("alt_text", "rights_notes"))}
        metadata.append({"asset": asset, "method": "gd-figure-1", "bytes": c.file_record(png)})
        images[file] = png
        replacements[f"![](media:figure-{i})"] = f"![](media:{code})"

    def replace(text):
        for old, new in replacements.items():
            text = text.replace(old, new)
        return text

    question = {key: value for key, value in draft.items() if key != "figures"}
    question["choices"] = [dict(choice) for choice in draft["choices"]]
    for field in ("body", "explanation"):
        question[field] = replace(question[field])
        for choice in question["choices"]:
            choice[field] = replace(choice[field])
    question["media"] = [figure["asset"]["code"] for figure in metadata]
    return question, metadata, images


def presentation(question, figures, *, shared_visible=False):
    refs = validate_markdown(question)
    c.require(refs["body"] or shared_visible, "at least one figure must be visible before answering")
    visible, hidden = [], []
    for figure in figures:
        asset = figure["asset"]
        side = visible if asset["code"] in refs["body"] else hidden
        side.append(c.fields(asset, ("code", "file")) | figure["bytes"])
    return visible, hidden


def seen(images, output):
    return output.get("images_seen") == {row["code"]: row["sha256"] for row in images}


def review_images(prompt):
    return [image for key in ("blind", "disclosure") for image in prompt.get(key, {}).get("images", [])] + [
        image for peer in prompt.get("group_review", []) for image in peer["images"]
    ]
