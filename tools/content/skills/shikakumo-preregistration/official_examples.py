"""Import a reviewed official-example inventory and its legally retainable acquisition records."""

import argparse
import os
import re
from pathlib import Path
from urllib.parse import urlsplit

import contract as c
import produce as p


def capture(manifest, originals, target):
    c.require(manifest["format"] == "aut-official-capture-1" and manifest["status"] == "VERIFIED"
              and all(manifest[k] == c.RULE[k] for k in ("certification", "exam"))
              and c.text(manifest["basis"]) and c.instant(manifest["acquired_at"]) <= c.instant(c.now()),
              "official-example inventory is unverified")
    c.require(isinstance(manifest["sources"], list) and manifest["sources"], "document the official source inventory")
    sources = []
    seen = set()
    for source in manifest["sources"]:
        locator = urlsplit(source["url"])
        filename = c.code(source["capture_id"])
        c.require(source["status"] == "ACQUIRED" and locator.scheme == "https" and bool(locator.hostname)
                  and locator.username is None and locator.password is None
                  and c.text(source["edition"]) and c.text(source["terms"])
                  and c.instant(source["acquired_at"]) <= c.instant(manifest["acquired_at"])
                  and isinstance(source["examples"], list) and type(source["count"]) is int
                  and source["count"] == len(source["examples"]), "official source acquisition is incomplete")
        for row in source["examples"]:
            ident = c.code(row["id"])
            c.require(ident not in seen and c.text(row["example_number"]) and c.text(row["location"])
                      and type(row["revision"]) is int and row["revision"] >= 1 and c.text(row["body"])
                      and isinstance(row["choices"], list) and row["choices"] and all(map(c.text, row["choices"])),
                      "invalid example projection")
            seen.add(ident)
        path = originals / filename
        c.require(path.is_file() and not path.is_symlink(), "approved source original is missing")
        with path.open("rb") as handle:
            raw = handle.read(32 * c.MIB + 1)
        c.require(0 < len(raw) <= 32 * c.MIB and re.fullmatch(r"[0-9a-f]{64}", source["sha256"])
                  and c.sha(raw) == source["sha256"], "approved source bytes differ")
        original = "sha-" + source["sha256"]
        p.atomic(target / original, raw)
        sources.append(c.fields(source, ("url", "edition", "terms", "acquired_at", "examples", "count")) | {
            "original": original, **c.file_record(raw)})
    c.require(type(manifest["count"]) is int and manifest["count"] == len(seen) <= 500, "official example count")
    index = c.fields(manifest, ("status", "certification", "exam", "basis", "acquired_at", "count")) | {
        "format": "aut-official-example-index-1", "sources": sources}
    p.save(target / "index.json", index)
    return {"official_index_sha256": c.digest(index), "count": len(seen)}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("inventory", type=Path)
    parser.add_argument("originals", type=Path)
    parser.add_argument("target", type=Path)
    args = parser.parse_args()
    os.umask(0o077)
    args.target.mkdir(mode=0o700, parents=True, exist_ok=True)
    c.require(not args.target.is_symlink() and args.target.stat().st_mode & 0o077 == 0, "private index store required")
    return capture(p.load(args.inventory), args.originals, args.target)


if __name__ == "__main__":
    print(c.json_bytes(main()).decode())
