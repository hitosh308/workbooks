"""Read-only response checks and one correction per delivery in the private workspace."""

from hashlib import sha256

import aut017_contract as contracts
import contract as c
import produce as p
from aut017_input import JSON_LIMIT, PNG_REQUIRED, validate_markdown, within


CORRECTION_RULE = (
    "この会話で直前に実際に返したグループ全体のJSONを、エラーと出力契約に従って1回訂正する。"
    "既に形式が正しい解答・懸念・判断・作問内容を維持する。独立解答の文字列の懸念は原文を配列に残す。"
    "必要な閲覧を再度行った場合は今回の実測観測だけを使い、観測や時刻を推測しない。"
)


def response_output(event):
    if "raw_output" not in event:
        return event["output"], None
    original = event["raw_output"]
    c.require(isinstance(original, str), "raw response evidence must be text")
    try:
        value = c.parse(original.encode())
        encoded = c.json_bytes(value)
    except ValueError:
        c.require("output" not in event, "parsed response differs from raw response")
        return None, "response must be one valid JSON object"
    c.require("output" not in event or encoded == c.json_bytes(event["output"]),
              "parsed response differs from raw response")
    return value, None


def author_conditions(data, response, valid):
    shared = {}
    for key in valid:
        slot = data[key]["slot"]
        draft = response[key]
        codes = [choice["code"] for choice in draft["choices"]]
        if len(codes) != len(set(codes)):
            yield [key, "choices"], "unique choice codes", "duplicate choice code"
        fixed = {(row["source_code"], row["reference_location"]) for row in slot["allocation"]["evidence"]}
        if not any(row["purpose"] in ("ANSWER", "EXPLANATION") for row in draft["sources"]) or any(
            (row["code"], row["reference_location"]) not in fixed for row in draft["sources"]
        ):
            yield [key, "sources"], "fixed allocation references including ANSWER or EXPLANATION", "invalid source assignment"
        material = draft.get("shared_material")
        if material is not None:
            group_id = slot["group"]["id"]
            if shared.setdefault(group_id, material) != material:
                yield [key, "shared_material"], "identical shared material in every member", "different shared material"
        visible = False
        for path, question in (([key, "shared_material"], material), ([key], draft)):
            if question is None:
                continue
            figures = question.get("figures", [])
            if question["media"] != [f"figure-{i}" for i in range(1, len(figures) + 1)]:
                yield path + ["media"], "one sequential media code per figure", "media and figures differ"
                continue
            for i, figure in enumerate(figures):
                data_spec = figure["data"]
                if not figure_identifiers_match(data_spec):
                    yield path + ["figures", i, "data"], "unique bar labels or valid diagram IDs and positions", \
                        "figure identifiers do not match"
            try:
                markdown = question if path == [key] else question | {"explanation": "", "choices": []}
                visible_here = bool(validate_markdown(markdown)["body"])
                if path != [key] and figures and not visible_here:
                    yield path + ["body"], "shared figure visible before solving", "figure only visible after disclosure"
                visible = visible or visible_here
            except ValueError as error:
                yield path, "S050 Markdown with every figure referenced", str(error)
        if slot["format"].get("media") == PNG_REQUIRED and not visible:
            yield [key, "media"], "at least one figure visible to the solver", "visible figure missing"


def figure_identifiers_match(data):
    if data["kind"] == "bar":
        return len({point[0] for point in data["points"]}) == len(data["points"])
    if data["kind"] == "diagram":
        ids = {node["id"] for node in data["nodes"]}
        positions = {(node["column"], node["row"]) for node in data["nodes"]}
        return len(ids) == len(positions) == len(data["nodes"]) and all(
            left != right and {left, right} <= ids for left, right in data["edges"]
        )
    return True


def comparison_drafts(original_event, original, corrected_event, corrected):
    fixed = original if isinstance(original, dict) else {}
    result = {key: (corrected_event, draft) for key, draft in corrected.items() if isinstance(draft, dict)} \
        if isinstance(corrected, dict) else {}
    for key, draft in fixed.items():
        if not isinstance(draft, dict):
            continue
        try:
            c.normalized(draft.get("body"), draft.get("choices"))
        except ValueError:
            result.setdefault(key, (original_event, draft))
        else:
            result[key] = (original_event, draft)
    return result


def reported_batch_defect(output):
    if not isinstance(output, dict):
        return False
    for item in output.values():
        review = item.get("quality") if isinstance(item, dict) else None
        defects = review.get("major_defects") if isinstance(review, dict) else None
        if isinstance(defects, list) and any(
            isinstance(row, dict) and row.get("scope") == "BATCH" for row in defects
        ):
            return True
    return False


def solve_changed(original, revised, delivery):
    if not isinstance(original, dict) or not isinstance(revised, dict):
        return False
    for ident, blind in delivery["input"].items():
        before, after = original.get(ident), revised.get(ident)
        if not isinstance(before, dict) or not isinstance(after, dict):
            continue
        ids, concerns = before.get("ids"), before.get("concerns")
        if isinstance(ids, list) and all(isinstance(i, str) for i in ids):
            if len(set(ids)) == len(ids) and set(ids) <= {choice["id"] for choice in blind["choices"]}:
                if after.get("ids") != ids:
                    return True
        valid_concerns = isinstance(concerns, list) and all(map(c.text, concerns))
        if valid_concerns and after.get("concerns") != concerns:
            return True
        if c.text(concerns) and isinstance(after.get("concerns"), list) and concerns not in after["concerns"]:
            return True
    return False


def inspect(stage, revision, group, delivery, event):
    output, malformed = response_output(event)
    schema = delivery["response_contract"]["schema"]
    if malformed:
        issues = [([], "valid JSON object", malformed)]
    else:
        issues = list(contracts.violations(schema, output))
        if stage == "author" and isinstance(output, dict):
            invalid = {path[0] for path, _, _ in issues if path}
            issues.extend(author_conditions(delivery["input"], output, delivery["input"].keys() - invalid))
    results = []
    for path, expected, reason in issues:
        unbound_draft = stage == "author" and reason == "unexpected field" and len(path) == 1
        results.append({
            "stage": stage, "revision": revision, "group": group, "problem_id": path[0] if path else None,
            "field": path[1:], "expected": expected, "reason": reason,
            "recoverable": not unbound_draft, "batch_stop": unbound_draft,
        })
    return output, results


def correction_path(work, stage, revision, group):
    return work.home / str(revision) / "corrections" / stage / group


def prepare(work, stage, revision, group, delivery, event, issues):
    c.require("raw_output" in event or work.day["simulated"], "exact original AI response is missing")
    contract = delivery["response_contract"]
    prompt = {
        "instructions": CORRECTION_RULE,
        "errors": issues,
        "response_contract": contract,
    }
    raw = c.json_bytes(prompt)
    within(len(raw) <= JSON_LIMIT, "correction instruction exceeds capacity")
    directory = correction_path(work, stage, revision, group)
    directory.mkdir(mode=0o700, parents=True, exist_ok=True)
    p.atomic(directory / "original.json", c.json_bytes(event))
    p.atomic(directory / "prompt.txt", raw)
    return {"path": str(directory / "prompt.txt"), "context_id": event["context_id"],
            "prompt_sha256": sha256(raw).hexdigest()}


def corrected(work, stage, revision, group, original, event, delivery):
    directory = correction_path(work, stage, revision, group)
    c.require((directory / "original.json").read_bytes() == c.json_bytes(original),
              "original response changed after correction was requested")
    prompt = (directory / "prompt.txt").read_bytes()
    c.require(isinstance(event.get("sent_prompt"), str) and event["sent_prompt"].encode() == prompt
              and event.get("prompt_sha256") == sha256(prompt).hexdigest()
              and event["context_id"] == original["context_id"]
              and c.instant(original["received_at"]) <= c.instant(event["sent_at"])
              and c.instant(event["sent_at"]) >= c.instant(p.load(directory / "issued.json")["issued_at"]),
              "correction conversation, instruction, or timeline does not match")
    c.require("raw_output" in event or work.day["simulated"], "exact corrected AI response is missing")
    if stage == "solve":
        c.require(event["launch"] == original["launch"], "correction must reuse the original independent launch")
    output, errors = inspect(stage, revision, group, delivery, event)
    if stage == "solve" and solve_changed(response_output(original)[0], output, delivery):
        errors.append({
            "stage": stage, "revision": revision, "group": group, "problem_id": None,
            "field": [], "expected": "the original selected IDs and concerns",
            "reason": "correction changed the independent answer or removed a concern", "recoverable": False,
        })
    if stage == "review":
        c.require(not (errors and reported_batch_defect(output)), "batch-wide major defect in corrected review")
    return output, errors


def record_correction(work, stage, revision, group, event, errors):
    path = correction_path(work, stage, revision, group)
    p.atomic(path / "response.json", c.json_bytes(event))
    p.save(path / "result.json", {"recovered": not errors, "errors": errors})


def summary(work):
    entries = []
    for issued in sorted(work.home.glob("[012]/corrections/*/*/issued.json")):
        directory = issued.parent
        revision, _, stage, group = directory.relative_to(work.home).parts
        result, response = directory / "result.json", directory / "response.json"
        entries.append({
            "stage": stage, "revision": int(revision), "group": group,
            "issued": c.file_record(issued.read_bytes()),
            "original": c.file_record((directory / "original.json").read_bytes()),
            "prompt": c.file_record((directory / "prompt.txt").read_bytes()),
            "response": c.file_record(response.read_bytes()) if response.exists() else None,
            "recovered": result.exists() and p.load(result)["recovered"],
        })
    return {
        "requested": len(entries), "recovered": sum(row["recovered"] for row in entries),
        "unrecovered": sum(not row["recovered"] for row in entries), "groups": entries,
    }
