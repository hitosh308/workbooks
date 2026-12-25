"""Generate the AI response schema, instructions and example for each fixed delivery."""

from functools import lru_cache

from jsonschema import Draft202012Validator

import batch
import contract as c
from aut017_input import PNG_REQUIRED, RESOURCES
import aut017_media as media

TEXT = {"type": "string", "pattern": r"\S"}
NOTE = TEXT | {"maxLength": 12000}
BOOL = {"type": "boolean"}
CODE = {"type": "string", "pattern": "^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$"}
UTC = {"type": "string", "format": "date-time", "pattern": r"^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?Z$"}
OBSERVED_UTC = {"anyOf": [UTC, {"type": "null"}]}
URL = {"type": "string", "pattern": "^https://", "maxLength": 2048}
CHECK_RESULTS = ("PASS", "FAIL", "NOT_CHECKED")
COMPARISON_RESULTS = ("CLEAR", "FOUND", "NOT_CHECKED")
RIGHTS_ASSESSMENTS = ("service", "provenance", "third_party", "materials")
OFFICIAL_STATUSES = ("PUBLISHED", "NOT_PUBLISHED", "UNVERIFIED", "UNAVAILABLE")


def obj(properties, optional=()):
    return {"type": "object", "properties": properties,
            "required": [key for key in properties if key not in optional], "additionalProperties": False}


def array(items, **limits):
    return {"type": "array", "items": items, **limits}


def enum(*values):
    return {"enum": list(values)}


def mapping(key, value):
    return {"type": "object", "propertyNames": key, "additionalProperties": value}


def ref(name):
    return {"$ref": f"#/$defs/{name}"}


@lru_cache
def content_defs():
    definitions = c.parse((RESOURCES / "content/import.schema.json").read_bytes())["$defs"]
    # Include only the definitions reachable from the author fields.
    def names(value):
        if isinstance(value, dict):
            if "$ref" in value:
                yield value["$ref"].removeprefix("#/$defs/")
            for child in value.values():
                yield from names(child)
        elif isinstance(value, list):
            for child in value:
                yield from names(child)

    properties = c.fields(definitions["question"]["properties"], c.CONTENT_FIELDS)
    selected = {}
    pending = list(names(properties))
    while pending:
        name = pending.pop()
        if name not in selected:
            selected[name] = definitions[name]
            pending.extend(names(selected[name]))
    return properties, selected


def label(maximum):
    return {"type": "string", "pattern": r"^[ -~]*[!-~][ -~]*$", "maxLength": maximum}


def pair(left, right):
    return {"type": "array", "prefixItems": [left, right], "minItems": 2, "maxItems": 2}


NUMBER = {"type": "integer", "minimum": 0, "maximum": 10000}
CELL = NUMBER | {"maximum": 2}
FIGURE = obj({
    "origin": {"const": "ORIGINAL"}, "alt_text": TEXT | {"maxLength": 200}, "rights_notes": NOTE,
    "data": {"oneOf": [
        obj({"kind": {"const": kind}, "title": label(65), "x_label": label(32), "y_label": label(32),
             "points": array(pair(label(7) if kind == "bar" else NUMBER, NUMBER), minItems=1, maxItems=maximum)})
        for kind, maximum in (("bar", 8), ("scatter", 40))
    ] + [obj({"kind": {"const": "diagram"}, "title": label(65),
              "nodes": array(obj({"id": label(8), "label": label(17), "column": CELL, "row": CELL}),
                             minItems=1, maxItems=9),
              "edges": array(pair(label(8), label(8)), minItems=1, maxItems=18)})]},
})
FIGURES = array(ref("figure"), minItems=1, maxItems=4)
FIGURE_CODES = array(enum(*(f"figure-{i}" for i in range(1, 5))), maxItems=4, uniqueItems=True)
POSITION = obj({"url": URL, "location": TEXT})
OFFICIAL = obj({
    "status": enum(*OFFICIAL_STATUSES), "complete": BOOL, "range": TEXT, "method": TEXT,
    "basis": TEXT, "items": mapping(CODE, POSITION),
})
OFFICIAL_CONFIRMATION = obj({
    "input_sha256": {"type": "string"},
    "results": {"type": "object"},
    "observations": array(obj({field: {"type": "string"} for field in ("id", "url", "location", "opened_at")})),
})
RIGHT = {"status": TEXT | {"description": "許可を確認した場合だけ PERMITTED。"}, "terms": NOTE, "basis": NOTE}
CHECK = {"result": enum(*CHECK_RESULTS), "findings": NOTE, "evidence": array(NOTE, minItems=1, maxItems=100)}
DEFECT = obj({"id": CODE, "scope": enum("ITEM", "BATCH"), "reason": NOTE})
SEMANTIC = {"result": enum(*COMPARISON_RESULTS), "goal": TEXT, "conditions": TEXT,
            "basis": TEXT, "distractors": TEXT}
SELECTED = obj(POSITION["properties"] | {"result": enum(*COMPARISON_RESULTS), "basis": TEXT})


def author_schema(item):
    slot = item["slot"]
    fmt, allocation = slot["format"], slot["allocation"]
    count = fmt["choice_count"]
    properties = content_defs()[0] | {
        "question_type": {"const": fmt["question_type"]},
        "knowledge": {"const": allocation["knowledge_code"]},
        "difficulty": {"const": allocation["difficulty"]},
        "required_selection_count": {"const": fmt["required_selection_count"]},
        "choices": array(ref("choice"), minItems=count, maxItems=count,
                         contains={"properties": {"is_correct": {"const": True}}},
                         minContains=fmt["correct_count"]["min"], maxContains=fmt["correct_count"]["max"]),
    }
    required = fmt.get("media") == PNG_REQUIRED
    if required:
        properties |= {"media": FIGURE_CODES, "figures": FIGURES}
    else:
        properties["media"] = {"const": []}
    if "group" in slot:
        shared = {"body": NOTE, "media": FIGURE_CODES if required else {"const": []}}
        if required:
            shared["figures"] = FIGURES
        properties["shared_material"] = obj(shared, ("figures",))
    return obj(properties, ("figures",) if "group" in slot else ())


def image_receipts(images):
    # A missing receipt means unavailable and is evaluated by the existing quality gate.
    return obj({row["code"]: {"const": row["sha256"]} for row in images}, [row["code"] for row in images])


def solve_schema(blind):
    fields = {
        "question_id": {"const": blind["question_id"]},
        "ids": array(enum(*(row["id"] for row in blind["choices"])), uniqueItems=True,
                     description="解答できる場合は指定選択数を返す。単一選択は1つ。解答不能は懸念を添える。"),
        "concerns": array(TEXT, description="懸念事項を1件ずつ文字列で記録する。懸念がない場合のみ []。"),
    }
    if "images" in blind:
        fields["images_seen"] = image_receipts(blind["images"])
    return obj(fields)


def review_schema(quality):
    codes = quality["checks"]
    checks = {"type": "array", "items": obj(CHECK | {"check_code": enum(*codes)}),
              "minItems": len(codes), "maxItems": len(codes),
              "allOf": [{"contains": {"properties": {"check_code": {"const": code}}}, "maxContains": 1}
                        for code in codes]}
    sources = {row["code"]: row for row in quality["source_catalog"]}
    claims = []
    for source in quality["sources"]:
        catalog = sources[source["code"]]
        fields = {key: {"const": source[key]} for key in batch.REFERENCE_FIELDS} | {
            "url": {"const": catalog["url"]}, "basis": NOTE, "checked_at": OBSERVED_UTC, "rights": obj(RIGHT),
        }
        if catalog.get("public_url"):
            fields["public_link"] = obj({"url": {"const": catalog["public_url"]}} | RIGHT)
        claims.append(obj(fields, ("public_link",)))
    # The receiver compares the reference set. The order of this array is free.
    rights = obj({"authorship_rights": obj(RIGHT), "rights_checked_at": OBSERVED_UTC,
                  "sources": array({"anyOf": claims}, maxItems=len(claims),
                                   uniqueItems=True) if claims else {"const": []}})
    fields = {"checks": checks, "recommendations": array(NOTE, maxItems=100),
              "suitability_evidence": NOTE, "major_defects": array(DEFECT, maxItems=100), "rights": rights}
    if "production_rights" in quality:
        fields["rights_assessment"] = obj({
            key: obj({"result": enum(*CHECK_RESULTS), "basis": NOTE}) for key in RIGHTS_ASSESSMENTS
        })
    if media.CHECKS & set(codes):
        fields["images_seen"] = image_receipts(media.review_images(quality))
    return obj(fields)


def comparison_schema(item, official):
    proofs = item.get("media_evidence", {})
    semantic = {key: obj(SEMANTIC | ({"media_evidence": {"const": proofs[key]}}
                                     if proofs.get(key) is not None else {}), ("media_evidence",))
                for key in item["candidate_ids"]}
    reviews = {}
    for key, original in official.items():
        selected = mapping(CODE, SELECTED)
        if original["fixed"]["verification_mode"] == "ALL":
            selected = obj({ident: obj({name: {"const": value} for name, value in position.items()} | {
                "result": enum(*COMPARISON_RESULTS), "basis": TEXT,
            }) for ident, position in original["scope"]["items"].items()})
        reviews[key] = obj({"method": TEXT, "range": TEXT, "complete": BOOL,
                            "selected": selected, "outstanding": array(TEXT), "searched": array(TEXT)})
    return obj({"semantic": obj(semantic), "official": obj(reviews)})


INSTRUCTIONS = {
    "official": "固定参照ごとに公開状態、版、範囲、調査方法、利用条件を確認し、確認した版と利用条件の根拠を basis に記録する。PUBLISHED かつ ALL の確認済み資料は全設問の識別子・URL・位置を items に記録する。RELATED_CANDIDATES と非公開確認では items は空オブジェクト。viewing_plan の位置・読み取り種別・検索条件を使う。PDF取得、一覧、部分抽出のみは閲覧に数えない。未確認範囲があれば complete は false。公式本文・選択肢は転記しない。",
    "author": "STD-001と各枠の固定計画に従い、選択肢コードを重複させず、指定された正解数・参照箇所を守る。同一大問の shared_material は全小問で完全に同一にする。図表は自作し、media を figure-1 から figures の順に並べて Markdown で参照する。PNG必須枠では解答前に見える図表を用意する。改訂では指摘を解消する。",
    "solve": "提示された問題と添付のみを使い、提示順の選択肢から独立解答する。他の会話、作問原本、履歴を参照しない。懸念は文字列配列に記録し、懸念がない場合のみ [] を使う。images_seen には実際に閲覧できた添付だけを記録する。",
    "review": "固定解答を変更せず正解集合、全選択肢、根拠、版・権利、指定された全チェックと比較母集団を確認する。権利資料は固定の参照行ごとに1件記録し、checked_at は実際の観測時刻を使う。必要な観測時刻がない場合は null とし、確認できない資料や権利は所見と NOT_CHECKED に記録する。production_rights がある場合は固定された規約と制作証跡を確認し、rights_assessment の4項目に各設問の具体的な根拠を記録する。著作物性や独占的権利の成立を利用可否と混同しない。rights_checked_at は当該改訂・枠の実測記録の値をそのまま使い、欠落時は null。添付の確認値は実際に閲覧した画像に限る。未確認事項に合格を返さない。",
    "recheck": "固定済みの解答・品質原票を維持し、変更された比較候補について重複を再確認する。",
}
COMPARISON_INSTRUCTION = (
    "確認した非重複は CLEAR、重複は FOUND、未確認は NOT_CHECKED。画像の media_evidence は実際に照合できた場合のみ返す。"
    "公式資料は実測観測IDを searched に使う。ALL は固定された全IDと位置、RELATED_CANDIDATES は実査した候補だけを selected に記録する。"
    "固定範囲を range に使い、承認済みの候補検索と実際の観測位置を照合する。候補IDは実観測のURLと位置から生成した item ID を使う。未確認対象は outstanding に残す。候補がなくても範囲・方法と公開元調査を記録する。"
)


def example(schema, definitions):
    """Illustrate the response structure. Evidence and judgments are supplied by the AI."""
    if "$ref" in schema:
        return example(definitions[schema["$ref"].split("/")[-1]], definitions)
    if schema == OBSERVED_UTC:
        return None
    if "const" in schema:
        return schema["const"]
    if "enum" in schema:
        return next((item for item in ("NOT_CHECKED", "UNVERIFIED") if item in schema["enum"]), schema["enum"][0])
    for keyword in ("oneOf", "anyOf"):
        if keyword in schema:
            return example(schema[keyword][0], definitions)
    if schema.get("type") == "object":
        return {key: example(schema["properties"][key], definitions) for key in schema.get("required", [])}
    if schema.get("type") == "array":
        if "prefixItems" in schema:
            return [example(item, definitions) for item in schema["prefixItems"]]
        if "allOf" in schema:
            return [
                example(schema["items"], definitions) | {
                    "check_code": part["contains"]["properties"]["check_code"]["const"]}
                for part in schema["allOf"]]
        if schema.get("minItems"):
            return [example(schema["items"], definitions) for _ in range(schema["minItems"])]
        return []
    if schema.get("type") == "boolean":
        return False
    if schema.get("type") == "integer":
        return schema.get("minimum", 0)
    return "記入"


def response_contract(stage, data):
    definitions = {}
    if stage == "official":
        fields = {
            key: OFFICIAL if item["fixed"].get("verification_mode") == "ALL"
            else obj(OFFICIAL["properties"] | {"items": {"const": {}}})
            for key, item in data.items()
        }
    elif stage == "author":
        definitions = content_defs()[1] | {"figure": FIGURE}
        fields = {key: author_schema(item) for key, item in data.items()}
    elif stage == "solve":
        fields = {key: solve_schema(item) for key, item in data.items()}
    else:
        fields = {}
        for key, item in data["items"].items():
            body = {"comparison": comparison_schema(item, data["official"])}
            if stage == "review":
                body["quality"] = review_schema(item["quality"])
            fields[key] = obj(body)
    schema = obj(fields) | {"$schema": "https://json-schema.org/draft/2020-12/schema"}
    if definitions:
        schema["$defs"] = definitions
    template = example(schema, definitions)
    if stage == "author":
        for key, draft in template.items():
            slot = data[key]["slot"]
            fmt = slot["format"]
            for i, choice in enumerate(draft["choices"], 1):
                choice.update(code=f"C{i}", is_correct=i <= fmt["correct_count"]["min"])
            source = slot["allocation"]["evidence"][0]
            draft["sources"] = [{"code": source["source_code"], "reference_location": source["reference_location"],
                                 "purpose": "ANSWER"}]
            if fmt.get("media") == PNG_REQUIRED:
                draft.update(body="図表を使う問題文\n\n![](media:figure-1)", media=["figure-1"], figures=[{
                    "origin": "ORIGINAL", "alt_text": "実際の図表の代替テキスト", "rights_notes": "利用条件の根拠を記入",
                    "data": {"kind": "bar", "title": "Example", "x_label": "Group", "y_label": "Count",
                             "points": [["A", 4], ["B", 7]]},
                }])
    return {
        "instructions": INSTRUCTIONS[stage] + (COMPARISON_INSTRUCTION if stage in ("review", "recheck") else "")
        + " 応答本体はJSONオブジェクト1個。テンプレートの例示値を実際の判断と根拠で置き換え、観測や時刻を作らない。",
        "schema": schema, "template": template,
    }


def violations(schema, output):
    validator = Draft202012Validator(schema, format_checker=Draft202012Validator.FORMAT_CHECKER)
    for error in validator.iter_errors(output):
        path = list(error.absolute_path)
        if error.validator == "required":
            for field in error.validator_value:
                if field not in error.instance:
                    yield path + [field], error.schema["properties"][field], "required field missing"
        elif error.validator == "additionalProperties":
            for field in error.instance.keys() - error.schema["properties"].keys():
                yield path + [field], "omit this field", "unexpected field"
        else:
            yield path, {error.validator: error.validator_value}, f"violates {error.validator}"
