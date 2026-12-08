"""Regressions for evidence loss, review eligibility, and path validation."""
from concurrent.futures import ThreadPoolExecutor
import copy
from datetime import datetime, timedelta, timezone
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile

from acceptance import CLI, EXAMPLES, load, now, run, save
from fix_acceptance import digest, payload, receipt_for


def check(number, condition):
    if not condition:
        raise AssertionError(f'FX2-AC{number:02d}')
    print(f'FX2-AC{number:02d} PASS', flush=True)


def interrupt_publication(tmp, *args, phase):
    # Substitute rename only in this child process so both sides of the transaction
    # boundary can be interrupted deterministically without a production fault hook.
    hook = tmp / f'interrupt-{phase}.php'
    condition = ("str_starts_with(basename($from), '.ledger-')" if phase == 'before-ledger'
                 else "str_starts_with(basename($from), '.pending-')")
    hook.write_text(r"""<?php
namespace ContentToolkit;
function rename(string $from, string $to): bool {
    if (""" + condition + r""") {
        exit(73);
    }
    return \rename($from, $to);
}
""")
    result = subprocess.run(
        [os.environ.get('PHP_CLI', 'php'), '-d', f'auto_prepend_file={hook}', '-d', 'allow_url_fopen=0',
         '-d', 'disable_classes=PDO,mysqli',
         '-d', 'disable_functions=curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,socket_connect',
         str(CLI), 'publication-record', *map(str, args)],
        capture_output=True, text=True, timeout=20,
    )
    assert result.returncode == 73 and result.stdout == '', (result.returncode, result.stderr)


def suite(tmp):
    source = load(EXAMPLES / 'production.json')
    rel = source['release']['release_id'] = 'fixture-fix02'
    cfg = save(tmp / 'config.json', load(EXAMPLES / 'exam-config.json'))
    src = save(tmp / 'source.json', source)
    store = tmp / 'store'
    release = run('build', store, cfg, src, 'json')
    stage = (store, rel, 'staging')
    base = store / rel / 'staging'
    inventory = store / rel / 'evidence-staging.json'
    receipt = receipt_for(release, 'staging', 'FIX02 fixture')
    confirmed = run('reconcile', *stage, save(tmp / 'receipt.json', receipt))
    blind = run('blind-export', *stage)
    public = base / 'distribution/blind.json'
    mapping = base / 'distribution/mapping.json'
    mapping_digest = digest(mapping)
    issued = datetime.fromisoformat(load(mapping)['issued_at'])
    answers = payload(blind, public, receipt)
    acceptable = (issued.astimezone(timezone(timedelta(hours=9)))).isoformat(timespec='microseconds')
    for row in answers['answers']:
        row['blind_answered_at'] = acceptable
    too_old = copy.deepcopy(answers)
    too_old['answers'][0]['blind_answered_at'] = (issued - timedelta(microseconds=1)).isoformat()
    rejected_time = run('blind-record', *stage, save(tmp / 'early.json', too_old), status=1)
    sealed = run('blind-record', *stage, save(tmp / 'answers.json', answers))
    distribution_ok = ('初回配布前' in rejected_time and sealed['answered_count'] == 3
                       and run('blind-export', *stage) == blind and digest(mapping) == mapping_digest)
    rule_file = save(tmp / 'rules.json', dict(
        status='APPROVED', environment='staging', certification='LAMP', exam='V1', version='FIX02',
        required_checks=['ANSWER_ACCURACY'], approval_reference='fixture',
    ))

    def assessment(ids, status='PASS'):
        timestamp = now()
        reviews = []
        for key in ids:
            ratings = {criterion: dict(coefficient=1, reason='試験値') for criterion in
                       ['accuracy', 'sources', 'scope', 'clarity', 'choices', 'learning', 'difficulty']}
            flags = {f'NG-{i:02d}': 'CLEAR' for i in range(1, 11)}
            if status == 'HELD':
                del flags['NG-03']
            reviews.append(dict(confirmed['questions'][key], production_id=key, reviewed_at=timestamp,
                model_name=None, suitability_evidence='架空の評価', ratings=ratings, critical_findings=flags,
                checks=[dict(check_code='ANSWER_ACCURACY', result='PASS' if status == 'HELD' else status,
                             findings='架空の所見', evidence=['架空の出典'])]))
        return dict(environment='staging', registration_package_id=release['package_id'],
                    distribution_id=blind['distribution_id'], answer_digest=sealed['answer_digest'],
                    created_at=timestamp, rule_version='FIX02', reviews=reviews)

    def review(doc, status=0):
        return run('review-build', *stage, save(tmp / 'review-input.json', doc), rule_file, status=status)

    def publication(published):
        questions = []
        inclusions = []
        for row in confirmed['questions'].values():
            questions.append(dict(certification='LAMP', code=row['question_code'], version_no=row['version_no'],
                                  content_hash=row['content_hash'], status='PUBLISHED' if published else 'DRAFT'))
            inclusions.append(dict(certification='LAMP', exam='V1', question=row['question_code'],
                                   version_no=row['version_no'], status='ACTIVE' if published else 'DRAFT'))
        return dict(environment='staging', registration_package_id=release['package_id'], observed_at=now(),
                    export=dict(format='authoring-1', questions=questions, exam_questions=inclusions))

    def clone(name):
        copied = tmp / name
        shutil.copytree(store, copied)
        return copied

    def stop(copied, operation='report'):
        args = (copied, rel)
        if operation == 'release-manifest':
            return run(operation, *args, status=1)
        return run(operation, *args, 'staging', status=1)

    original = assessment(['L1', 'L2'])
    first = review(original)
    original_file = base / 'assessments/000001/review.json'
    original_bytes = original_file.read_bytes()
    original_record = (original_file.parent / 'result.json').read_bytes()
    last = review(assessment(['L1'], 'FAIL'))
    assert last['results']['L1']['status'] == 'FAIL' and run('report', *stage)['independent_pass'] == 1
    missing = clone('missing-last')
    shutil.rmtree(missing / rel / 'staging/assessments/000002')
    review_error = run('review-build', missing, rel, 'staging', tmp / 'review-input.json', rule_file, status=1)
    check(1, all('欠損' in error for error in [stop(missing), stop(missing, 'release-manifest'), review_error]))

    run('publication-record', *stage, save(tmp / 'public.json', publication(True)))
    current_obs = save(tmp / 'nonpublic.json', publication(False))
    run('publication-record', *stage, current_obs)
    assert run('report', *stage)['published'] == 0
    missing_pub = clone('missing-observation')
    buds = sorted((missing_pub / rel / 'staging/publications').iterdir())
    shutil.rmtree(buds[-1])
    check(2, '欠損' in stop(missing_pub) and '欠損' in run(
        'publication-record', missing_pub, rel, 'staging', current_obs, status=1))

    gap = clone('gap')
    shutil.rmtree(gap / rel / 'staging/assessments/000001')
    extra = clone('extra')
    shutil.copytree(base / 'assessments/000001', extra / rel / 'staging/assessments/000003')
    altered = clone('altered')
    altered_ledger = altered / rel / 'evidence-staging.json'
    data = load(altered_ledger)
    data['records'][0]['digest'] = '0' * 64
    save(altered_ledger, data)
    duplicated = clone('duplicated')
    duplicate_ledger = duplicated / rel / 'evidence-staging.json'
    data = load(duplicate_ledger)
    data['records'][1]['id'] = data['records'][0]['id']
    save(duplicate_ledger, data)
    check(3, '欠損' in stop(gap) and '混入' in stop(extra)
          and 'ダイジェスト' in stop(altered) and ('不正' in stop(duplicated)))

    statuses = ['FAIL', 'HELD', 'WARN']
    old_replays = []
    for status in statuses:
        review(assessment(['L1'], status))
        report = run('report', *stage)
        old_replays.append(review(original))
        assert report['reviews']['L1']['status'] == status and report['independent_pass'] == 1
    same_instant = copy.deepcopy(original)
    for row in same_instant['reviews']:
        row['reviewed_at'] = datetime.fromisoformat(row['reviewed_at']).astimezone(
            timezone(timedelta(hours=-5))).isoformat()
    normalized_retry = review(same_instant)
    check(4, all(item['historical'] and item['file'] is None and not item['registration_eligible']
                 and item['historical_file'] == first['file'] for item in old_replays)
          and normalized_retry['historical'] and not normalized_retry['registration_eligible'])

    report = run('report', *stage)
    manifest = run('release-manifest', store, rel)['environments']['staging']
    replacement_doc = dict(original, reissue_current=True, reviews=[original['reviews'][1]])
    replacement = review(replacement_doc)
    new_packages = sorted((base / 'assessments').glob('*/review.json'))
    latest_pack = load(new_packages[-1])
    check(5, report == manifest and len(report['historical_review_files']) >= 1
          and all(record['package_id'] != first['file']['package_id'] for record in report['review_files'])
          and replacement['registration_eligible'] and replacement['file']['package_id'] != first['file']['package_id']
          and len(latest_pack['reviews']) == 1
          and latest_pack['reviews'][0]['question_code'] == confirmed['questions']['L2']['question_code']
          and review(replacement_doc) == replacement)

    renewed_doc = assessment(['L1'])
    renewed = review(renewed_doc)
    check(6, original_file.read_bytes() == original_bytes
          and (original_file.parent / 'result.json').read_bytes() == original_record
          and load(original_file)['package_id'] == first['file']['package_id']
          and renewed['file']['package_id'] != first['file']['package_id']
          and renewed['results']['L1']['status'] == 'PASS' and review(renewed_doc) == renewed
          and run('report', *stage)['independent_pass'] == 2)
    check(7, distribution_ok)

    legacy = clone('legacy')
    legacy_dir = legacy / rel / 'staging'
    save(legacy_dir / 'receipt.json', receipt)
    save(legacy_dir / 'answers.json', answers)
    check(8, '旧形式' in stop(legacy) and '旧形式' in stop(legacy, 'release-manifest')
          and '旧形式' in run('blind-export', legacy, rel, 'staging', status=1)
          and (legacy_dir / 'receipt.json').exists())

    plain = tmp / 'plain-file'
    plain.write_bytes(b'unchanged')
    unusual = plain / '..' / 'rewritten-store'
    check(9, '祖先' in run('build', unusual, cfg, src, 'json', status=1)
          and not (tmp / 'rewritten-store').exists() and plain.read_bytes() == b'unchanged')

    baseline = run('report', *stage)
    old_ledger = inventory.read_bytes()
    interrupted_doc = save(tmp / 'interrupted.json', publication(True))
    interrupt_publication(tmp, *stage, interrupted_doc, phase='before-ledger')
    assert inventory.read_bytes() == old_ledger and run('report', *stage) == baseline
    interrupt_publication(tmp, *stage, interrupted_doc, phase='before-promotion')
    committed = load(inventory)
    assert len(committed['records']) == len(json.loads(old_ledger)['records']) + 1
    desired = committed['records'][-1]
    staged = base / 'publications' / desired['pending']
    assert staged.is_dir() and not (staged.parent / desired['id']).exists()
    truncated = clone('interrupted-partial')
    (truncated / rel / 'staging/publications' / desired['pending'] / 'publication.json').write_bytes(b'{')
    assert stop(truncated)
    with ThreadPoolExecutor(4) as pool:
        retries = list(pool.map(lambda _: run('publication-record', *stage, interrupted_doc), range(4)))
    check(10, all(result == retries[0] for result in retries)
          and load(inventory) == committed and not staged.exists()
          and run('report', *stage)['published'] == 3)

    complete = clone('復元 [完全]')
    incomplete = clone('復元 [台帳欠損]')
    (incomplete / rel / 'evidence-staging.json').unlink()
    check(11, digest(complete / rel / 'evidence-staging.json') == digest(inventory)
          and run('report', complete, rel, 'staging') == run('report', *stage)
          and run('release-manifest', complete, rel) == run('release-manifest', store, rel)
          and '台帳が欠損' in stop(incomplete))


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as directory:
        suite(Path(directory))
