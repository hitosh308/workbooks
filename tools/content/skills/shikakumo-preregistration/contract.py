"""Deterministic Work-side subset of the PHP preregistration contract."""

import hashlib
import io
import json
import math
import re
import stat
import unicodedata
import zipfile
from datetime import datetime, timedelta, timezone
from decimal import Decimal

MIB = 1024 * 1024
AUTHORING = "authoring-content.json"
COVERAGE = "coverage.json"
MASTER_SECTIONS = ("categories", "certifications", "sources", "knowledge_items", "exam_versions", "exam_domains")
CONTENT_FIELDS = ("knowledge", "question_type", "difficulty", "required_selection_count", "shuffle_enabled",
                  "body", "explanation", "choices", "sources", "media")
IDENTITY = ("package_id", "request_id", "run_id", "environment", "certification", "exam", "rule_version",
            "approval_ref", "skill_commit")
BATCH_IDENTITY = IDENTITY + ("attempt_id", "generation", "request_sha256")
APPROVED_REQUEST = "aut-production-request-3"
APPROVED_IDENTITY = BATCH_IDENTITY + ("approval_sha256", "created_by")
RULE = {"environment": "staging", "certification": "GENAI-PASSPORT", "exam": "2027-02",
        "rule_version": "CNT122-PRE-1.0", "approval_ref": "AUT007-J01"}
CHECKS = ("ANSWER_ACCURACY", "ANSWER_UNIQUENESS", "EXPLANATION_ACCURACY", "SOURCE_VALIDITY",
          "SYLLABUS_ALIGNMENT", "QUESTION_CLARITY", "CHOICE_QUALITY", "LEARNING_EFFECT", "DIFFICULTY",
          "KNOWLEDGE_ALIGNMENT", "DUPLICATION", "COPYRIGHT", "CONTENT_CURRENCY", "MEDIA_VALIDITY")
WEIGHTS = dict(zip(("accuracy", "sources", "scope", "clarity", "choices", "learning", "difficulty"),
                   (30, 20, 15, 10, 10, 10, 5)))
NG = {f"NG-{number:02d}" for number in range(1, 11)}
EVIDENCE_RULE = "AUT010-EVIDENCE-1"
WORK_PROCESS = "WORK_PROCESS"
PUBLIC_REFERENCE = "PUBLIC_SOURCE_REVIEW"
POPULATIONS = {"registered": "ALL_CERTIFICATIONS_ALL_VERSIONS", "work_in_progress": "WORK_IN_PROGRESS",
               "official_examples": "OFFICIAL_EXAMPLES"}


def require(condition, message):
    if not condition:
        raise ValueError(message)


def fields(value, names):
    return {name: value[name] for name in names if name in value}


def code(value):
    require(isinstance(value, str) and re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9_-]{0,63}", value), "invalid code")
    return value


def text(value):
    return isinstance(value, str) and bool(value.strip())


def instant(value):
    require(isinstance(value, str) and re.fullmatch(
        r"[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(\.[0-9]{1,6})?Z", value
    ), "UTC time required")
    return datetime.fromisoformat(value[:-1] + "+00:00")


def now():
    return datetime.now(timezone.utc).isoformat(timespec="microseconds").replace("+00:00", "Z")


def freshness(acquired, generated, verified, started):
    acquired, generated, verified, started = map(instant, (acquired, generated, verified, started))
    return acquired <= generated <= verified <= started <= acquired + timedelta(hours=36)


def no_duplicates(pairs):
    result = {}
    for key, value in pairs:
        require(key not in result, "duplicate JSON key")
        result[key] = value
    return result


def parse(raw, bounded=True):
    decoded = raw.decode("utf-8")
    # Match the completion scanner's structural token limit, skipping string interiors.
    tokens = re.finditer(r'"(?:[^"\\]|\\.)*"|[{},\[\]:]', decoded)
    depth = 0
    for count, match in enumerate(tokens, 1):
        token = match.group()
        depth += (token in ("{", "[")) - (token in ("}", "]"))
        require(depth < 64 and (not bounded or count <= 500000), "JSON exceeds contract limits")
    return json.loads(decoded, object_pairs_hook=no_duplicates,
                      parse_constant=lambda _: require(False, "nonfinite JSON number"))


def json_bytes(value):
    return json.dumps(value, ensure_ascii=False, separators=(",", ":"), allow_nan=False).encode()


def php_string(value):
    return json.dumps(value, ensure_ascii=False).replace("/", r"\/").replace("\u2028", r"\u2028").replace("\u2029", r"\u2029")


def php_float(value):
    require(math.isfinite(value), "nonfinite JSON number")
    number = repr(value)
    if "e" not in number:
        return number.removesuffix(".0")
    base, exponent = number.split("e")
    exponent = int(exponent)
    if -4 <= exponent < 17:
        return format(Decimal(number), "f").removesuffix(".0")
    return f"{base if '.' in base else base + '.0'}e{exponent:+d}"


def canonical(value, associative=True):
    """PHP ImportPackage::digest input. Objects survive the S050 whole-document hash."""
    if isinstance(value, dict):
        consecutive = [str(index) for index in range(len(value))]
        if associative and (list(value) == consecutive or sorted(value) == consecutive):
            return canonical([value[key] for key in consecutive], associative)
        return "{" + ",".join(php_string(key) + ":" + canonical(value[key], associative)
                              for key in sorted(value)) + "}"
    if isinstance(value, list):
        return "[" + ",".join(canonical(entry, associative) for entry in value) + "]"
    if isinstance(value, str):
        return php_string(value)
    if type(value) is float or (type(value) is int and not -(1 << 63) <= value < (1 << 63)):
        return php_float(float(value))
    return json.dumps(value, allow_nan=False)


def sha(raw):
    return hashlib.sha256(raw).hexdigest()


def digest(value, associative=True):
    return sha(canonical(value, associative).encode())


def content_digest(question):
    content = fields(question, CONTENT_FIELDS)
    content["sources"] = sorted(content["sources"], key=lambda row: tuple(row[key] for key in
                                ("code", "reference_location", "purpose")))
    content["media"] = sorted(content["media"])
    return digest(content)


def scope_digest(question, inclusion, manifest):
    registration = fields(question, ("local_id", "code", "version_no", "knowledge", "update", "change_type",
                                     "change_reason"))
    master = digest({section: [] for section in MASTER_SECTIONS})
    keys = IDENTITY
    if manifest["rule_version"] == "AUT012-PRE-1.0":
        approved = manifest.get("format") in (APPROVED_REQUEST, "aut-content-3")
        keys = APPROVED_IDENTITY if approved else BATCH_IDENTITY
    return digest({"inclusion": inclusion | {"domains": sorted(inclusion["domains"])}, "registration": registration,
                   "master_sha256": master, "support": manifest["support"], "identity": fields(manifest, keys)})


def answer_digest(review, item, revision):
    return digest(fields(review, ("target", "answered_at")) | fields(item, ("neutral_mapping", "fixed_answer")) |
                  fields(revision, ("blind_sha256", "support_sha256", "fixed_at", "distributed_at", "received_at")))


def disclosure(review, item, question):
    choices = {choice["code"]: choice for choice in question["choices"]}
    mapping = {choice["id"]: choice["code"] for choice in item["neutral_mapping"]["choices"]}
    return fields(review, ("answer_sha256", "disclosed_at")) | {
        "explanation": question["explanation"], "choices": [
            {"id": entry["id"]} | fields(choices[mapping[entry["id"]]], ("is_correct", "explanation"))
            for entry in item["blind"]["choices"]
        ]}


def score(ratings):
    require(ratings.keys() == WEIGHTS.keys(), "seven ratings required")
    factors = {1: 10, 0.8: 8, 0.5: 5, 0: 0, "1.0": 10, "0.8": 8, "0.5": 5, "0.0": 0}
    total = 0
    for name, weight in WEIGHTS.items():
        rating = ratings[name]
        coefficient = rating.get("coefficient")
        require(type(coefficient) in (int, float, str) and coefficient in factors
                and isinstance(rating.get("reason"), str) and rating["reason"].strip(" \t\n\r\0\v"),
                "rating coefficient and reason required")
        total += weight * factors[coefficient]
    return {"unrounded": f"{total // 10}.{total % 10}", "score": total // 10}


def comparison_digest(authoring, coverage):
    return sha(f"support-1\n{AUTHORING}:{authoring}\n{COVERAGE}:{coverage}\n".encode())


def read_support(raw, environment, limit=32 * MIB, *, batch=False, groups=False):
    names = {AUTHORING, COVERAGE}
    if batch:
        names.add("comparison-content.json")
    require(0 < len(raw) <= limit <= 100 * MIB and raw.startswith(b"PK\x03\x04"), "support ZIP bounds")
    with zipfile.ZipFile(io.BytesIO(raw)) as archive:
        entries = archive.infolist()
        require(len(entries) == len(names) + 1 and {item.filename for item in entries} == names | {"manifest.json"},
                "support member list")
        require(sum(item.file_size for item in entries) <= limit, "support expanded size")
        for item in entries:
            kind = stat.S_IFMT(item.external_attr >> 16)
            require(0 < item.file_size <= (8192 if item.filename == "manifest.json" else limit)
                    and kind in (0, stat.S_IFREG) and not item.flag_bits & 1
                    and item.compress_type in (zipfile.ZIP_STORED, zipfile.ZIP_DEFLATED), "support member format")
        manifest = parse(archive.read("manifest.json"))
        require(manifest["format"] == ("support-2" if batch else "support-1") and environment in {"staging", "production"}
                and manifest["environment"] == environment and re.fullmatch(r"[a-f0-9]{32}", manifest["snapshot_id"]),
                "support identity")
        acquired, generated = (manifest[name] for name in ("acquired_at", "generated_at"))
        require(len(acquired) == len(generated) == 27 and instant(acquired) <= instant(generated),
                "support timestamps")
        require(manifest["files"].keys() == names, "support manifest members")
        payloads = {}
        for name in names:
            content = archive.read(name)
            require(manifest["files"][name] == file_record(content), "support member digest")
            payloads[name] = parse(content, bounded=False)
    hashes = [manifest["files"][name]["sha256"] for name in (AUTHORING, COVERAGE)]
    require(manifest["comparison_digest"] == comparison_digest(*hashes), "support comparison digest")
    authoring, coverage = payloads[AUTHORING], payloads[COVERAGE]
    counts = manifest["counts"]
    require(all(type(count) is int and count >= 0 for count in counts.values())
            and authoring["format"] == ("authoring-2" if groups else "authoring-1")
            and coverage["format"] == "coverage-1", "support documents")
    totals = coverage["totals"]
    require(counts["questions"] == len(authoring["questions"]) == totals["versions"]
            and all(counts[key] == totals[key] for key in ("logical_questions", "inclusions", "published_active_inclusions")),
            "support coverage counts")
    for name, rows in authoring.items():
        if name != "format":
            require(isinstance(rows, list) and counts[name] == len(rows), "support authoring counts")
    if batch:
        from collections import Counter
        data = payloads["comparison-content.json"]
        require(data["format"] == "aut-comparison-2" and instant(data["cutoff"]) <= instant(generated)
                and data["registered"] == {"count": counts["questions"], "sha256": hashes[0]}
                and fields(data, ("format", "cutoff", "counts", "mapped_count")) == manifest["projection"]
                and (data["counts"] or {}) == dict(Counter(row["state"] for row in data["rows"])),
                "comparison projection mismatch")
        registered = {(row["code"], row["version_no"], content_digest(row)) for row in authoring["questions"]}
        require(data["mapped_count"] == len(data["registered_originals"])
                and all((row["code"], row["version_no"], row["sha256"]) in registered
                        for row in data["registered_originals"]), "registered original mismatch")
        for row in data["rows"] + data["registered_originals"]:
            require(row["environment"] == environment and row["production_id"] and row["request_id"]
                    and all(re.fullmatch("[a-f0-9]{64}", v) for v in
                            (row["sha256"], row["original"]["sha256"], row["original"]["object"])),
                    "missing comparison originals")
        return manifest, authoring, coverage, data
    return manifest, authoring, coverage


def file_record(raw):
    return {"size": len(raw), "sha256": sha(raw)}


def normalized(body, choices):
    require(text(body) and isinstance(choices, list) and choices
            and all(isinstance(choice, dict) and text(choice.get("body")) for choice in choices),
            "comparison choices must contain body text")
    def normalize(value):
        return " ".join(unicodedata.normalize("NFKC", value).casefold().split())
    return normalize(body), sorted(normalize(choice["body"]) for choice in choices)
