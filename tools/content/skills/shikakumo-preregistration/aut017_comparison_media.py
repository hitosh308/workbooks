"""Build duplicate-review inputs from the fixed comparison population and media originals."""

import base64
import re
from pathlib import PurePosixPath

import contract as c

VERSION = "visual-1"
METHOD = "nfkc-casefold-bigram-jaccard-55-media-v2"
SNAPSHOT_LIMIT = 2 * c.MIB
IMAGE_LIMIT = c.MIB
EXTENSIONS = {"image/png": "png", "image/jpeg": "jpg", "image/webp": "webp"}


def registered_images(rows):
    """Validate the support member before using any image descriptor."""
    budget = SNAPSHOT_LIMIT
    result = {}
    for digest, entry in (rows or {}).items():
        mime, size, encoded, codes = (entry[field] for field in ("mime", "size", "base64", "codes"))
        c.require(re.fullmatch("[a-f0-9]{64}", digest) and mime in EXTENSIONS
                  and type(size) is int and 0 < size <= IMAGE_LIMIT
                  and len(encoded) == 4 * ((size + 2) // 3)
                  and isinstance(codes, list) and codes, "registered comparison image descriptor")
        budget -= len(encoded) + 128 + sum(len(code) + 3 for code in codes)
        c.require(budget >= 0, "registered comparison image capacity")
        raw = base64.b64decode(encoded, validate=True)
        c.require(c.file_record(raw) == {"sha256": digest, "size": size}, "registered comparison image changed")
        result[digest] = {"mime": mime, "size": size, "file": f"comparison/{digest}.{EXTENSIONS[mime]}", "codes": codes}
    return result


def registered(row, catalog, registry):
    images = []
    for code in [*row.get("media", []), *row.get("shared_material", {}).get("media", [])]:
        asset = catalog.get(code, {})
        digest = asset.get("sha256")
        witness = registry.get(digest, {})
        if code not in witness.get("codes", []) or witness["mime"] != asset.get("mime_type"):
            witness = {}
        images.append({"code": code, "sha256": digest} | c.fields(witness, ("mime", "size", "file")))
    if not images:
        return {}
    return {"comparison_media": images,
            "comparison_version": c.fields(row, ("code", "version_no", "content_hash"))}


def produced(row):
    images = []
    figures = row.get("comparison_media", [])
    for i, code in enumerate([*row.get("media", []), *row.get("shared_material", {}).get("media", [])]):
        figure = figures[i] if i < len(figures) else {}
        image = {"code": code, "sha256": figure.get("sha256")}
        if "comparison_version" in row and "data" in figure:
            image["data"] = figure["data"]
        images.append(image)
    if not images:
        return row
    return row | {"comparison_media": images, "comparison_version": row.get("comparison_version",
                  c.fields(row, ("local_id", "production_id", "version_no", "revision", "sha256")))}


def material(row):
    images = row.get("comparison_media", [])
    shared = row.get("shared_material")
    if shared is not None and not re.fullmatch("[a-f0-9]{64}", shared.get("material_sha256") or ""):
        return None
    if not images:
        return {"shared_material": shared} if shared is not None else {}
    version = row.get("comparison_version", {})
    if not re.fullmatch("[a-f0-9]{64}", version.get("content_hash") or version.get("sha256") or ""):
        return None
    if any(not re.fullmatch("[a-f0-9]{64}", image.get("sha256") or "")
           or ("data" not in image and "file" not in image) for image in images):
        return None
    return {"version": version, "images": images} | ({"shared_material": shared} if shared is not None else {})


def proofs(matches, target, pool):
    first = material(target)
    result = {}
    for ident in matches:
        other = material(pool[ident])
        if first == {} and other == {}:
            continue
        # The PHP canonical digest serializes empty associative data as an empty array.
        result[ident] = None if first is None or other is None else c.digest([first or [], other or []])
    return result


def attachments(data):
    rows = [*data["candidate_rows"].values(), *(item.get("target", {}) for item in data["items"].values())]
    return {PurePosixPath(image["file"]).stem: image
            for row in rows for image in row.get("comparison_media", []) if "file" in image}
