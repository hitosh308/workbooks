"""Verify fixed production publications without extracting archives to disk."""

import io
import json
import re
import stat
import sys
import zipfile
from datetime import timedelta, timezone
from functools import lru_cache
from pathlib import Path
from typing import NoReturn

from jsonschema import Draft202012Validator
from markdown_it import MarkdownIt
from referencing import Registry, Resource

import batch
import contract as c

RESOURCES = Path(__file__).resolve().parents[4] / "resources"
LIMIT = 32 * c.MIB
JSON_LIMIT = 8 * c.MIB
JST = timezone(timedelta(hours=9))
RULE = "AUT012-PRE-1.0"
MEDIA_RULE = "AUT012-PRE-MEDIA-1.0"
GROUP_RULE = "AUT012-PRE-GROUP-1.0"
GROUP_COMPARISON = "visual-group-1"
PNG_REQUIRED = "PNG_REQUIRED"
NO_MEDIA = "NONE"
CONTEXT = ("environment", "production_date")
IDENTITY = ("order", "request_uuid", "certification", "exam", "question_count", "profile_revision",
            "profile_sha256", "quality_rule", "skill_sha", "submission")
SINGLE = "aut018-request-1"
SINGLE_IDENTITY = IDENTITY[1:]
ACTIVE = {"DRAFT", "PUBLISHED"}
DRIVE_ID = re.compile(r"[A-Za-z0-9_-]{1,128}\Z")
VERSION = re.compile(r"[1-9][0-9]{0,19}\Z")


class Capacity(ValueError):
    pass


class NoCurrentRequest(ValueError):
    pass


def within(condition, detail):
    if not condition:
        raise Capacity(detail)


@lru_cache
def validator_for(name):
    path, _, fragment = name.partition("#")
    document = c.parse((RESOURCES / path).read_bytes())
    origin = "https://schemas.workbooks.invalid/" + path
    registry = Registry().with_resources(
        (entry.get("$id", "https://schemas.workbooks.invalid/" + location + "/" + file.name),
         Resource.from_contents(entry))
        for location in ("content", "catalog")
        for file in (RESOURCES / location).glob("*.schema.json")
        for entry in [c.parse(file.read_bytes())]
    )
    ref = document.get("$id", origin) + ("#" + fragment if fragment else "")
    return Draft202012Validator({"$ref": ref}, registry=registry,
                                format_checker=Draft202012Validator.FORMAT_CHECKER)



def schema(name, value):
    error = next(validator_for(name).iter_errors(value), None)
    c.require(error is None, f"{name}: invalid at {error.json_path}" if error else "")


@lru_cache
def markdown_parser():
    parser = MarkdownIt("commonmark", {"maxNesting": 24}).enable("table")
    # Expose unsafe destinations as tokens so they can be rejected instead of parsed as plain text.
    parser.validateLink = lambda _: True
    return parser


def validate_markdown(question):
    parser = markdown_parser()
    codes = {"body": set(), "explanation": set()}
    for field, references in codes.items():
        for markdown in [question[field], *(row[field] for row in question["choices"])]:
            tokens = parser.parse(markdown)
            for item in tokens:
                for token in [item, *(item.children or [])]:
                    if token.type == "link_open":
                        c.require(batch.allowed_source_url(token.attrGet("href")), "S050 Markdown or media violation")
                    if token.type == "image":
                        src = token.attrGet("src")
                        c.require(src.startswith("media:") and not token.content and token.attrGet("title") is None
                                  and f"![]({src})" in markdown and src[6:] in question["media"],
                                  "S050 Markdown or media violation")
                        references.add(src[6:])
                    c.require(token.type not in ("html_block", "html_inline"), "S050 Markdown or media violation")
    c.require(codes["body"] | codes["explanation"] == set(question["media"]), "unreferenced image")
    return codes


def members(raw, names, limit, member_limits=None):
    within(0 < len(raw) <= limit, "ZIP transfer size exceeds capacity")
    c.require(raw.startswith(b"PK\x03\x04"), "ZIP signature")
    with zipfile.ZipFile(io.BytesIO(raw)) as archive:
        entries = archive.infolist()
        c.require(len(entries) == len(names) and {row.orig_filename for row in entries} == set(names),
                  "unexpected or duplicate ZIP member")
        within(sum(row.file_size for row in entries) <= limit, "ZIP expansion exceeds capacity")
        data = {}
        for row in entries:
            ceiling = (member_limits or {}).get(row.filename, limit)
            data[row.filename] = read_member(archive, row, ceiling)
    return data


def read_member(archive, row, ceiling):
    c.require(row.filename == row.orig_filename and not row.flag_bits & 1
              and stat.S_IFMT(row.external_attr >> 16) in (0, stat.S_IFREG)
              and row.compress_type in (zipfile.ZIP_STORED, zipfile.ZIP_DEFLATED), "unsafe ZIP member")
    within(0 < row.file_size <= ceiling, f"{row.filename}: ZIP member size exceeds capacity")
    data = archive.read(row)
    c.require(len(data) == row.file_size, "ZIP member size mismatch")
    return data


def reject_legacy_publication(raw, env, date, limit, error) -> NoReturn:
    """Recognize a previous day's legacy ZIP during cutover without reading its external queue."""
    c.require(raw.startswith(b"PK\x03\x04"), "ZIP signature")
    with zipfile.ZipFile(io.BytesIO(raw)) as archive:
        records = [row for row in archive.infolist() if row.orig_filename == "manifest.json"]
        c.require(len(records) == 1, "unexpected or duplicate ZIP member")
        manifest = c.parse(read_member(archive, records[0], JSON_LIMIT))
    if manifest.get("format") != "aut017-day-1":
        raise error
    schema("content/aut017-day-1.schema.json", manifest)
    c.require(manifest["environment"] == env, "wrong request environment")
    refs = [manifest["support"], *(row["request"] for row in manifest["requests"])]
    files = members(raw, {"manifest.json", *(ref["path"] for ref in refs)}, limit, {"manifest.json": JSON_LIMIT})
    for ref in refs:
        c.require(c.file_record(files[ref["path"]]) == c.fields(ref, ("size", "sha256")), "legacy member hash mismatch")
    if manifest["production_date"] < date:
        raise NoCurrentRequest("past publication")
    raise ValueError("legacy publication requires the AUT-017 input contract")


def drive_check(stage, role, expected, observed, mismatches):
    if mismatches:
        def safe_version(value):
            return value if isinstance(value, str) and VERSION.fullmatch(value) else None

        print(json.dumps({"event": "aut017_drive_changed", "stage": stage, "role": role,
                          "expected_version": safe_version(expected), "observed_version": safe_version(observed),
                          "mismatches": mismatches}), file=sys.stderr)
        raise ValueError(f"{stage}: {', '.join(mismatches)} mismatch")


def connector_file(observed, raw, expected_id, parent, name, mime, environment, stage, role, base=None):
    version = observed.get("version")
    props = observed.get("properties") or {}
    fields = {
        "id": expected_id == observed.get("id") and DRIVE_ID.fullmatch(expected_id),
        "parents": observed.get("parents") == [parent],
        "name": observed.get("name") == name,
        "mimeType": observed.get("mimeType") == mime,
        "trashed": observed.get("trashed", False) is False,
        "environment": isinstance(props, dict) and props.get("workbooks_environment", environment) == environment,
        "size": observed.get("size") is None or str(observed["size"]) == str(len(raw)),
        "sha256Checksum": observed.get("sha256Checksum") is None or observed["sha256Checksum"] == c.sha(raw),
        "version": version is None or isinstance(version, str) and VERSION.fullmatch(version)
        and (base is None or int(version) >= int(base)),
    }
    drive_check(stage, role, base, version, [field for field, matches in fields.items() if not matches])


def observed_file(before, after, raw, expected_id, parent, name, mime, environment, stage, role):
    connector_file(before, raw, expected_id, parent, name, mime, environment, stage, role)
    base, current = before.get("version"), after.get("version")
    connector_file(after, raw, expected_id, parent, name, mime, environment, stage, role, base)
    if base is not None and current is not None and base != current:
        # Both observations must identify the downloaded bytes when their versions differ.
        drive_check(stage, role, base, current, [
            field for field in ("size", "sha256Checksum")
            if before.get(field) is None or after.get(field) is None
        ])
    return current if current is not None else base


def contract_version(rule):
    return {MEDIA_RULE: 2, GROUP_RULE: 3}.get(rule, 1)


def group_sizes(count, settings):
    config = settings.get("question_groups", {})
    percentage = config.get("percentage", 0)
    if not percentage:
        return []
    partitions = {0: []}
    for size in range(1, count + 1):
        for part in config["sizes"]:
            if size - part in partitions:
                partitions[size] = [part, *partitions[size - part]]
                break
    if percentage == 100:
        c.require(count in partitions, "group sizes cannot fill reservation")
        return partitions[count]
    return partitions[min(partitions, key=lambda size: abs(size * 100 - count * percentage))]


def verify_groups(request):
    sizes = group_sizes(request["question_count"], request["settings"])
    c.require(not sizes or request["question_count"] <= 5, "group pilot limit")
    expected = [{"id": f"g-{i}", "size": size, "position": position}
                for i, size in enumerate(sizes, 1) for position in range(1, size + 1)]
    heads = {}
    for i, slot in enumerate(request["plan"]):
        group = expected[i] if i < len(expected) else None
        c.require(slot.get("group") == group, "fixed group membership or order")
        if group:
            selected = c.fields(slot, ("format_code", "allocation", "media"))
            c.require(heads.setdefault(group["id"], selected) == selected, "fixed group format or allocation")


def scopes(request, authoring, coverage):
    target = (request["certification"], request["exam"])

    def pair(row):
        return (row["certification"], row["exam"]) == target

    def active(row):
        return row["status"] in ACTIVE

    c.require(any(row["certification"] == target[0] and active(row) for row in coverage["certifications"])
              and any(pair(row) and active(row) for row in coverage["exam_versions"]), "inactive certification/exam")
    domains = {row["domain"] for row in coverage["exam_domains"] if pair(row) and active(row)}
    knowledge = {row["knowledge"] for row in coverage["knowledge_items"] if active(row)}
    counts = {row["knowledge"] for row in coverage["exam_knowledge"] if pair(row)}
    relations = {(row["knowledge"], row["domain"]) for row in coverage["domain_knowledge"] if pair(row)}
    links = {(row["source"], row["domain"], row["reference_location"]) for row in authoring["exam_sources"]
             if pair(row)}
    # authoring-1 exposes source identity and content. The issuer checks source status in its planning read.
    sources = {row["code"]: row for row in authoring["sources"]}
    settings = request["settings"]
    formats = {row["code"]: row for row in settings["formats"]}
    allocations = settings["allocations"]
    c.require(formats and len(formats) == len(settings["formats"]) and allocations
              and settings["official_references"], "empty or duplicate production settings")
    for fmt in formats.values():
        low, high = (fmt["correct_count"][key] for key in ("min", "max"))
        required = fmt["required_selection_count"]
        c.require(1 <= low <= high <= fmt["choice_count"] and (required is None or low == high == required)
                  and (fmt["question_type"] != "SINGLE" or low == high == 1), "format selection contract")
    covered = set()
    for allocation in allocations:
        item = allocation["knowledge_code"]
        assigned = set(allocation.get("format_codes", formats))
        scope = set(allocation["domain_codes"])
        c.require(assigned and assigned <= formats.keys() and scope <= domains and item in knowledge and item in counts
                  and {(item, domain) for domain in scope} <= relations
                  and c.text(allocation.get("learning_goal")), "allocation scope")
        evidence_domains = set()
        for ref in allocation.get("evidence", []):
            source, domain, location = (ref[k] for k in ("source_code", "domain_code", "reference_location"))
            c.require(source in sources and batch.allowed_source_url(sources[source]["url"])
                      and (source, domain, location) in links and (domain is None or domain in scope),
                      "allocation source outside fixed masters")
            evidence_domains.add(domain)
        c.require(None in evidence_domains or scope <= evidence_domains, "allocation source coverage")
        covered.update(assigned)
    c.require(covered == formats.keys(), "format without a compatible allocation")
    for ref in settings["official_references"]:
        if ref["status"] in ("UNVERIFIED", "UNAVAILABLE") and "source_code" not in ref:
            continue
        if ref["status"] in ("PUBLISHED", "NOT_PUBLISHED"):
            c.require(all(c.text(ref.get(key)) for key in ("scope", "checked_at", "verification_evidence"))
                      and (ref["status"] != "PUBLISHED" or "verification_mode" in ref and c.text(ref.get("usage_terms"))),
                      "fixed official reference incomplete")
        if plan := ref.get("viewing_plan"):
            c.require(all(batch.allowed_source_url(row["url"]) for row in (
                *plan.get("items", {}).values(), *plan.get("searches", []),
            )), "official viewing plan requires HTTPS")
        source = sources.get(ref.get("source_code"))
        c.require(source and source["source_type"] == "OFFICIAL" and batch.allowed_source_url(source["url"])
                  and any(row[0] == ref["source_code"] for row in links), "official source outside fixed masters")
    media = any(fmt.get("media") == PNG_REQUIRED for fmt in formats.values())
    grouped = request["quality_rule"] == GROUP_RULE
    c.require((grouped and request.get("media_comparison") == GROUP_COMPARISON)
              or (request["quality_rule"] == (MEDIA_RULE if media else RULE)
                  and "question_groups" not in settings and ("media_comparison" not in request or media)),
              "fixed quality rule")
    c.require(not media or request["question_count"] <= 5, "image pilot limit")
    if grouped:
        verify_groups(request)
    c.require(len(request["plan"]) == request["question_count"], "plan quantity")
    for number, slot in enumerate(request["plan"], 1):
        index, fmt = slot["allocation"], slot["format_code"]
        c.require(slot["number"] == number and index <= len(allocations) and fmt in formats
                  and fmt in allocations[index - 1].get("format_codes", formats)
                  and slot.get("media") == (formats[fmt].get("media", NO_MEDIA) if media else None),
                  "plan format, allocation or media")
    return sources


class Support:
    def __init__(self, support, env, limit, group_contract):
        self.support = c.read_support(support, env, limit, batch=True, groups=group_contract)
        manifest, authoring, coverage, projection = self.support
        self.proof = c.fields(manifest, ("snapshot_id", "acquired_at", "generated_at", "files", "counts", "projection"))
        self.incomplete = projection.get("incomplete", [])
        c.require(isinstance(self.incomplete, list), "comparison incomplete scope")
        for partial in self.incomplete:
            for field in ("request_id", "run_id", "attempt_id"):
                c.code(partial[field])
            c.require(partial["missing"] in (None, "evidence", "completion")
                      and all(isinstance(partial.get(field), list) for field in ("recovered", "unconfirmed")),
                      "comparison incomplete scope")
            recovered, unconfirmed = (set(c.code(ident) for ident in partial[field])
                                      for field in ("recovered", "unconfirmed"))
            c.require(not recovered & unconfirmed and recovered <= {
                row["production_id"] for row in projection["rows"]
                if all(row.get(key) == partial[key] for key in ("request_id", "run_id", "attempt_id"))
            }, "comparison incomplete scope links")
        self.rows = {f"{kind}/{i}": row for kind, rows in (
            ("registered", authoring["questions"]), ("prior", projection["rows"])
        ) for i, row in enumerate(rows, 1)}
        materials = {}
        for group in authoring.get("question_groups", []):
            for member in group["members"]:
                key = (group["certification"], member["question"], member["version_no"])
                c.require(key not in materials, "duplicate registered group member")
                materials[key] = c.fields(group, ("body", "media", "material_sha256"))
        for key, row in self.rows.items():
            if materials and key.startswith("registered/"):
                shared = materials.pop((row["certification"], row["code"], row["version_no"]), None)
                if shared is not None:
                    self.rows[key] = row | {"shared_material": shared}
        c.require(not materials, "missing registered group member")
        hashes = {row["code"]: row["sha256"] for row in authoring.get("media_assets", []) if row.get("sha256")}
        for key, row in self.rows.items():
            if key.startswith("registered/"):
                images = [{"sha256": hashes[code]} for code in row["media"] if code in hashes]
                if images:
                    self.rows[key] = row | {"comparison_media": images}


class Day(Support):
    def __init__(self, queue_raw, day_raw, observation, trust, started, limit=LIMIT):
        c.require(trust["environment"] in ("staging", "production") and 0 < limit <= 100 * c.MIB
                  and all(DRIVE_ID.fullmatch(trust[key]) for key in ("queue_id", "day_id", "parent_id", "folder_id"))
                  and trust["day_id"] != trust["queue_id"], "invalid trusted fixed files")
        within(len(queue_raw) <= JSON_LIMIT and len(day_raw) <= limit, "publication exceeds transfer capacity")
        env = trust["environment"]
        versions = {}
        for kind, raw, name, mime in (
            ("queue", queue_raw, "aut017-queue.json", "application/json"),
            ("day", day_raw, "aut017-requests.zip", "application/zip"),
        ):
            versions[kind] = observed_file(
                *observation[kind], raw, trust[kind + "_id"], trust["parent_id"], name, mime, env, "publication-read", kind
            )
        queue = c.parse(queue_raw)
        schema("content/aut017-queue-1.schema.json", queue)
        date = c.instant(started).astimezone(JST).date().isoformat()
        c.require(c.fields(queue, CONTEXT) == {"environment": env, "production_date": date}, "wrong environment/JST day")
        day_ref = queue["day_zip"]
        c.require(c.fields(day_ref, ("size", "sha256", "file_id")) ==
                  c.file_record(day_raw) | {"file_id": trust["day_id"]}, "day ZIP reference mismatch")
        first_day_version = observation["day"][0].get("version") or versions["day"]
        if first_day_version is not None and int(first_day_version) < int(day_ref["version"]):
            drive_check("day ZIP reference", "day", day_ref["version"], first_day_version, ["version"])
        entries = queue["requests"]
        c.require(sum(row["question_count"] for row in entries) <= 500
                  and len({row["request_uuid"] for row in entries}) == len(entries), "day reservation bounds")
        for order, row in enumerate(entries, 1):
            c.require(row["order"] == order and row["skill_sha"] == trust["skill_sha"] and row["quality_rule"] in (RULE, MEDIA_RULE, GROUP_RULE)
                      and row["submission"]["folder_id"] == trust["folder_id"]
                      and row["request"]["path"] == f"requests/{row['request_uuid']}.zip", "queue request identity")
        day_names = {"manifest.json", "support.zip"} | {row["request"]["path"] for row in entries}
        archives = members(day_raw, day_names, limit, {"manifest.json": JSON_LIMIT})
        day_manifest = archives.pop("manifest.json")
        day = c.parse(day_manifest)
        c.require(day == c.fields(queue, (*CONTEXT, "support", "requests")) | {"format": "aut017-day-1"},
                  "day manifest mismatch")
        support = archives.pop("support.zip")
        c.require(c.file_record(support) == c.fields(day["support"], ("sha256", "size")), "shared support mismatch")
        group_contract = any(entry["quality_rule"] == GROUP_RULE for entry in entries)
        c.require(not group_contract or all(entry["quality_rule"] == GROUP_RULE for entry in entries),
                  "mixed group support contracts")
        super().__init__(support, env, limit, group_contract)
        authoring, coverage = self.support[1:3]
        # Nested members count against the same expansion budget used when issuing the day.
        expanded = len(day_manifest)
        with zipfile.ZipFile(io.BytesIO(support)) as archive:
            c.require(all(row.filename == row.orig_filename for row in archive.infolist()), "unsafe support member")
            expanded += sum(row.file_size for row in archive.infolist())
        self.requests = []
        for entry in entries:
            ref = entry["request"]
            raw = archives[ref["path"]]
            c.require(c.file_record(raw) == c.fields(ref, ("sha256", "size")), "request ZIP reference mismatch")
            request_raw = members(raw, {"request.json"}, limit, {"request.json": JSON_LIMIT})["request.json"]
            expanded += len(request_raw)
            within(expanded <= limit, "nested day expansion exceeds capacity")
            request = c.parse(request_raw)
            request_version = 3 if entry["quality_rule"] == GROUP_RULE else 1
            schema(f"content/aut017-request-{request_version}.schema.json", request)
            c.require(c.fields(request, (*CONTEXT, "support", *IDENTITY)) ==
                      c.fields(queue, (*CONTEXT, "support")) | c.fields(entry, IDENTITY)
                      and request["settings"]["exam_version_code"] == request["exam"]
                      and c.digest(request["settings"]) == request["profile_sha256"], "request/settings binding mismatch")
            self.requests.append((request, ref["sha256"], scopes(request, authoring, coverage)))
        queue_ref = c.file_record(queue_raw) | {"file_id": trust["queue_id"], "version": versions["queue"]}
        self.originals = {"queue": queue_ref, "day_zip": day_ref, "support": queue["support"]}
        self.observation = observation
        self.started = started


class SingleRequest(Support):
    def __init__(self, raw, observation, trust, started, acquired, limit=LIMIT):
        env = trust["environment"]
        c.require(env in ("staging", "production") and 0 < limit <= 100 * c.MIB
                  and all(DRIVE_ID.fullmatch(trust[key]) for key in ("request_id", "parent_id", "folder_id")),
                  "invalid trusted fixed file")
        date = c.instant(started).astimezone(JST).date().isoformat()
        fetched = c.instant(acquired)
        c.require(c.instant(started) <= fetched <= c.instant(c.now())
                  and fetched.astimezone(JST).date().isoformat() == date, "invalid request acquisition time")
        within(len(raw) <= limit, "publication exceeds transfer capacity")
        c.require(set(observation) == {"request_zip"}, "unexpected Drive observation")
        version = observed_file(*observation["request_zip"], raw, trust["request_id"], trust["parent_id"],
                                "aut017-requests.zip", "application/zip", env, "publication-read", "request_zip")
        if not raw:
            raise NoCurrentRequest("empty fixed ZIP")
        try:
            files = members(raw, {"manifest.json", "request.json", "support.zip"}, limit,
                            {"manifest.json": JSON_LIMIT, "request.json": JSON_LIMIT})
        except Capacity:
            raise
        except ValueError as error:
            reject_legacy_publication(raw, env, date, limit, error)
        manifest = c.parse(files["manifest.json"])
        name = f"content/{SINGLE}.schema.json"
        schema(name, manifest)
        c.require(manifest["environment"] == env, "wrong request environment")
        for member, record in manifest["files"].items():
            c.require(c.file_record(files[member]) == record, "request member hash mismatch")
        data = c.parse(files["request.json"])
        schema(name + "#/$defs/payload", data)
        identity = c.fields(manifest, (*CONTEXT, *SINGLE_IDENTITY))
        request = identity | data
        rule = request["quality_rule"]
        group_contract = rule == GROUP_RULE
        comparison = {GROUP_RULE: GROUP_COMPARISON, MEDIA_RULE: "visual-1"}.get(rule)
        c.require(data.get("media_comparison") == comparison, "wrong media comparison contract")
        c.require(request["settings"]["exam_version_code"] == request["exam"]
                  and c.digest(request["settings"]) == request["profile_sha256"], "request/settings binding mismatch")
        support = files["support.zip"]
        super().__init__(support, env, limit, group_contract)
        with zipfile.ZipFile(io.BytesIO(support)) as archive:
            total = sum(row.file_size for row in archive.infolist())
        within(total + len(files["request.json"]) + len(files["manifest.json"]) <= limit,
               "request expansion exceeds capacity")
        self.request = request
        self.catalog = scopes(request, *self.support[1:3])
        if manifest["production_date"] < date:
            raise NoCurrentRequest("past publication")
        c.require(manifest["production_date"] == date, "future request date")
        c.require(request["skill_sha"] == trust["skill_sha"]
                  and request["submission"]["folder_id"] == trust["folder_id"], "unapproved request identity")
        if "request_uuid" in trust:
            c.require(request["request_uuid"] == trust["request_uuid"], "unexpected request UUID")
        original = c.file_record(raw) | {"file_id": trust["request_id"]}
        if version is not None:
            original["version"] = version
        self.originals = {"request_zip": original}
        self.observation = observation
        self.started, self.acquired = started, acquired
