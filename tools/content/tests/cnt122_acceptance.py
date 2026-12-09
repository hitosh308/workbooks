"""Exercise CNT122-1.0 through the offline CLI with synthetic receipts and answers."""

import copy
import hashlib
from pathlib import Path
from tempfile import TemporaryDirectory

from acceptance import EXAMPLES, assessment_binding, check, load, now, retime, run, save


def suite(tmp):
    configs = EXAMPLES.parent / 'rules/CNT122-1.0'
    staging = load(configs / 'approved-rules.staging.json')
    production = load(configs / 'approved-rules.production.json')
    cert, exam, version = (staging[k] for k in ('certification', 'exam', 'version'))
    required = staging['required_checks']
    web = load(configs / 'quality-approved-rules.web.json')
    candidate = EXAMPLES / 'candidate-rules.json'
    check(1, staging['environment'] == 'staging' and production == staging | {'environment': 'production'}
          and len(set(required)) == 14 and required == load(candidate)['required_checks']
          and web == {cert: {exam: {'version': version, 'required_checks': required}}})

    config = load(EXAMPLES / 'exam-config.json')
    config.update(certification_code=cert, exam_version_code=exam)
    source = load(EXAMPLES / 'production.json')
    masters = source['masters']
    masters['certifications'][0]['code'] = cert
    masters['exam_versions'][0].update(certification=cert, code=exam)
    masters['exam_domains'][0].update(certification=cert, exam=exam)
    masters['media_assets'].append(dict(code='CLIP', external_provider='YOUTUBE', external_media_id='fixture1234',
                                        rights_notes='試験専用'))
    for row in source['questions']:
        row.update(certification_code=cert, exam_version_code=exam)
    source['questions'][1]['media'] = ['CLIP']
    store = tmp / 'store'
    release = run('build', store, save(tmp / 'config.json', config), save(tmp / 'source.json', source), 'json')
    release_id = release['release']['release_id']
    hashes = {f"{r['predicted_code']}/{r['version_no']}": r['predicted_content_hash']
              for r in release['records'].values() if not r['held']}

    def prepare(env):
        args = (store, release_id, env)
        common = dict(environment=env, registration_package_id=release['package_id'])
        receipt = dict(common, registered_at='2026-01-01T00:00:00Z', receipt_reference='TEST-ONLY receipt',
                       s050=dict(status='COMMITTED', package_id=release['package_id'], package_hash=release['package_hash'],
                                 version_hashes=hashes))
        records = run('reconcile', *args, save(tmp / 'receipt.json', receipt))['questions']
        blind = run('blind-export', *args)
        base = store / release_id / env
        answers = dict(common, schema_version='blind-answer-2.0', distribution_id=blind['distribution_id'],
                       blind_sha256=hashlib.sha256((base / 'distribution/blind.json').read_bytes()).hexdigest(),
                       answers=[dict(question_id=q['question_id'], choice_ids=choices, blind_answered_at=now())
                                for q, choices in zip(blind['questions'], [['C01'], ['C01', 'C03'], ['C01']])])
        run('blind-record', *args, save(tmp / 'answers.json', answers))
        scope = assessment_binding(base / 'independent', blind)
        doc = dict(common, **scope, rule_version=version, reviews=[])
        weights = ['accuracy', 'sources', 'scope', 'clarity', 'choices', 'learning', 'difficulty']
        grades = {'L1': dict(scope=.5, clarity=.8, difficulty=.8), 'L2': dict(sources=.5), 'L3': {}}
        for id_, target in records.items():
            checks = [dict(check_code=code, result='PASS', findings='隔離試験', evidence=['TEST-ONLY'])
                      for code in required]
            if id_ != 'L2':
                checks[-1].update(result='N/A', evidence=[], reason='媒体なし')
            doc['reviews'].append(dict(target, production_id=id_, model_name=None, suitability_evidence='TEST-ONLY',
                ratings={k: dict(coefficient=grades[id_].get(k, 1), reason='隔離試験') for k in weights},
                critical_findings={f'NG-{i:02}': 'CLEAR' for i in range(1, 11)}, checks=checks))
        return args, base, retime(doc)

    args, base, doc = prepare('staging')
    staging_file = configs / 'approved-rules.staging.json'

    def evaluate(data, rules=staging_file, status=0):
        return run('review-build', *args, save(tmp / 'assessment.json', data), rules, status=status)

    missing_rule = evaluate(retime(copy.deepcopy(doc)), '-')
    draft = evaluate(retime(copy.deepcopy(doc)), candidate)
    check(2, missing_rule['file'] is None and draft['file'] is None)
    bad_rules = save(tmp / 'rules.json', staging | {'required_checks': required[:-1]})
    check(3, '必須14項目' in evaluate(doc, bad_rules, status=1)
          and '不一致' in evaluate(doc, configs / 'approved-rules.production.json', status=1))
    result = evaluate(retime(doc))
    check(4, [(r['score'], r['status']) for r in result['results'].values()] == [(89, 'FAIL'), (90, 'PASS'), (100, 'FAIL')]
          and load(base / 'assessments/000003/review.json')['environment'] == 'staging')

    defective = copy.deepcopy(doc)
    defective['reviews'][0]['checks'].pop()
    defective['reviews'][1]['checks'][0].update(result='NOT_CHECKED')
    defective['reviews'][2]['critical_findings']['NG-09'] = 'FOUND'
    rows = evaluate(retime(defective))['results']
    check(5, rows['L1']['held'] == ['MISSING_CHECK'] and rows['L2']['status'] == 'FAIL'
          and rows['L3']['major_defects'] == ['NG-09'])
    warning = copy.deepcopy(doc)
    warning['reviews'] = [warning['reviews'][1]]
    warning['reviews'][0]['checks'][10].update(result='WARN')
    warning['reviews'][0]['critical_findings']['NG-09'] = 'NOT_CHECKED'
    held = evaluate(retime(warning))
    warning['reviews'][0]['critical_findings']['NG-09'] = 'CLEAR'
    retained = evaluate(retime(warning))
    old = evaluate(doc)
    check(6, held['results']['L2']['held'] == ['NG_NOT_CHECKED'] and held['file'] is None
          and retained['results']['L2']['status'] == 'WARN' and old['file'] is None and old['historical'])

    for index, check_index, result in [(0, -1, 'PASS'), (1, -1, 'N/A'), (1, 10, 'N/A')]:
        wrong = copy.deepcopy(doc)
        wrong['reviews'][index]['checks'][check_index].update(result=result, reason='隔離')
        assert '適用外判定' in evaluate(retime(wrong), status=1)
    wrong = copy.deepcopy(doc)
    del wrong['reviews'][0]['checks'][-1]['reason']
    assert '適用外理由' in evaluate(retime(wrong), status=1)
    wrong['reviews'][0]['checks'][-1]['check_code'] = 'SYSTEM_BODY_MATCH'
    check(7, '予約コード' in evaluate(retime(wrong), status=1))

    for key, value in [('question_code', 'WRONG'), ('version_no', 2), ('content_hash', '0' * 64)]:
        wrong = copy.deepcopy(doc)
        wrong['reviews'][0][key] = value
        assert '実登録対象不一致' in evaluate(retime(wrong), status=1)
    prod_args, prod_base, prod_doc = prepare('production')
    swapped = dict(doc, environment='production')
    production_file = configs / 'approved-rules.production.json'
    wrong_binding = run('review-build', *prod_args, save(tmp / 'swapped.json', swapped), production_file, status=1)
    prod = run('review-build', *prod_args, save(tmp / 'prod.json', prod_doc), production_file)
    check(8, '固定解答' in wrong_binding and prod['registration_eligible']
          and load(prod_base / 'assessments/000001/review.json')['environment'] == 'production')


if __name__ == '__main__':
    with TemporaryDirectory() as tmp:
        suite(Path(tmp))
