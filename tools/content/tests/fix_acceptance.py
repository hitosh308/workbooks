"""Run CNT-104-FIX01 regressions against the real CLI in an isolated filesystem."""
from concurrent.futures import ThreadPoolExecutor
import copy
from datetime import datetime, timedelta, timezone
import hashlib
import os
from pathlib import Path
import shutil
import subprocess
import tempfile

from acceptance import BASE, CLI, EXAMPLES, load, now, run, save


def check(number, condition):
    if not condition:
        raise AssertionError(f'FX-AC{number:02d}')
    print(f'FX-AC{number:02d} PASS', flush=True)


def receipt_for(release, environment, reference):
    return dict(
        environment=environment,
        registration_package_id=release['package_id'],
        registered_at='2026-01-02T00:00:00Z',
        receipt_reference=reference,
        s050=dict(status='COMMITTED', package_id=release['package_id'], package_hash=release['package_hash'],
                  version_hashes={f"{row['predicted_code']}/{row['version_no']}": row['predicted_content_hash']
                                  for row in release['records'].values() if not row['held']}),
    )


def digest(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def payload(blind, path, receipt):
    return dict(
        schema_version='blind-answer-2.0',
        environment=receipt['environment'],
        registration_package_id=receipt['registration_package_id'],
        distribution_id=blind['distribution_id'],
        blind_sha256=digest(path),
        answers=[dict(question_id=q['question_id'], choice_ids=ids, blind_answered_at=now())
                 for q, ids in zip(blind['questions'], [['C01'], ['C01', 'C03'], ['C02']])],
    )


def static_checks():
    root = BASE.parents[1]
    php = os.environ.get('PHP_CLI', 'php')
    files = sorted(BASE.glob('*.php')) + [CLI]
    for file in files:
        subprocess.run([php, '-l', str(file)], cwd=root, check=True, capture_output=True)
    tools = root / 'vendor/bin'
    for args in (['phpcs', *files], ['phpstan', 'analyse', '--no-progress', '--memory-limit=512M', *files]):
        result = subprocess.run([php, str(tools / args[0]), *map(str, args[1:])],
                                cwd=root, capture_output=True, text=True)
        if result.returncode:
            raise AssertionError(result.stdout + result.stderr)


def suite(tmp):
    source = load(EXAMPLES / 'production.json')
    config = load(EXAMPLES / 'exam-config.json')
    first = source['questions'][0]
    first['choices'][0]['code'] = 'ANSWER_KEY'
    first['choices'][1]['code'] = 'DISTRACTOR'
    first['correct_choice_codes'] = ['ANSWER_KEY']
    first.update(question_code='CORRECT', version_no=2,
                 update=dict(code='CORRECT_CODE', change_type='MINOR', change_reason='架空新版'))
    cfg = save(tmp / 'config.json', config)
    src = save(tmp / 'source.json', source)
    store = tmp / 'store'
    release = run('build', store, cfg, src, 'json')
    rel = release['release']['release_id']
    base = store / rel
    changed_receipt_store = tmp / 'other-receipt'
    # Snapshot the freshly built release, including its empty evidence inventories.
    shutil.copytree(store, changed_receipt_store)
    stage = (store, rel, 'staging')
    prod = (store, rel, 'production')
    receipt = receipt_for(release, 'staging', 'staging receipt')
    confirmed = run('reconcile', *stage, save(tmp / 'receipt.json', receipt))
    blind = run('blind-export', *stage)
    blind_path = base / 'staging/distribution/blind.json'
    baseline = blind_path.read_bytes()
    check(1, all(word not in baseline for word in (b'ANSWER_KEY', b'DISTRACTOR', b'CORRECT_CODE', b'is_correct',
                                                  b'content_hash', b'explanation', b'choices_map'))
          and blind['questions'][1]['required_selection_count'] is None
          and run('blind-export', *stage) == blind and blind_path.read_bytes() == baseline)
    answers = payload(blind, blind_path, receipt)
    sealed = run('blind-record', *stage, save(tmp / 'answer.json', answers))
    rule = save(tmp / 'rules.json', dict(
        status='APPROVED', environment='staging', certification='LAMP', exam='V1', version='FIXTURE',
        required_checks=['ANSWER_ACCURACY'], approval_reference='fixture only',
    ))
    target = confirmed['questions']['CORRECT']

    def assessment(at, score=1):
        return dict(
            environment='staging', registration_package_id=release['package_id'],
            distribution_id=blind['distribution_id'], answer_digest=sealed['answer_digest'],
            created_at=now(), rule_version='FIXTURE', reviews=[
                dict(target, production_id='CORRECT', reviewed_at=at, model_name=None, suitability_evidence='架空',
                     ratings={name: dict(coefficient=score, reason='試験値') for name in
                              ['accuracy', 'sources', 'scope', 'clarity', 'choices', 'learning', 'difficulty']},
                     critical_findings={f'NG-{i:02}': 'CLEAR' for i in range(1, 11)},
                     checks=[dict(check_code='ANSWER_ACCURACY', result='PASS', findings='試験値', evidence=['試験値'])])],
        )

    def evaluate(doc, status=0, context=stage):
        return run('review-build', *context, save(tmp / 'assessment.json', doc), rule, status=status)

    old_at = now()
    older = assessment(old_at)
    newer = assessment(now(), score=0)
    failed = evaluate(newer)
    item = load(base / 'staging/assessments/000001/review.json')['reviews'][0]
    check(2, item['blind_answer_ids'] == ['ANSWER_KEY'] and item['question_code'] == 'CORRECT_CODE'
          and item['version_no'] == 2 and item['content_hash'] == target['content_hash'])
    seal = base / 'staging/independent/answers.json'
    seal_digest = seal.with_suffix('.sha256')
    original = seal.read_bytes()
    swapped = load(seal)
    swapped['answers'][0]['choice_ids'] = ['C02']
    save(seal, swapped)
    tampered = evaluate(older, status=1)
    seal.unlink()
    missing = evaluate(older, status=1)
    seal.write_bytes(original)
    digest_bytes = seal_digest.read_bytes()
    seal_digest.unlink()
    missing_digest = run('report', *stage, status=1)
    seal_digest.write_bytes(digest_bytes)
    check(3, 'ダイジェスト' in tampered and '欠損' in missing and '欠損' in missing_digest)

    production_receipt = receipt_for(release, 'production', 'production receipt')
    run('reconcile', *prod, save(tmp / 'prod.json', production_receipt))
    other_blind = run('blind-export', *prod)
    other_path = base / 'production/distribution/blind.json'
    relabelled = dict(answers, environment='production')
    wrong_dist = dict(answers, distribution_id=other_blind['distribution_id'])
    other_stage = (changed_receipt_store, rel, 'staging')
    run('reconcile', *other_stage, save(tmp / 'changed-receipt.json', dict(receipt, receipt_reference='別の確定証跡')))
    new_blind = run('blind-export', *other_stage)
    check(4, digest(other_path) != digest(blind_path) and new_blind['distribution_id'] != blind['distribution_id']
          and run('blind-record', *prod, save(tmp / 'relabel.json', relabelled), status=1)
          and run('blind-record', *stage, save(tmp / 'wrong-id.json', wrong_dist), status=1)
          and run('blind-record', *other_stage, save(tmp / 'old-dist.json', answers), status=1)
          and payload(other_blind, other_path, production_receipt)['blind_sha256'] != answers['blind_sha256'])

    publication = dict(environment='staging', registration_package_id=release['package_id'], observed_at=now(),
                       export=dict(format='authoring-1', questions=[], exam_questions=[]))
    for row in confirmed['questions'].values():
        publication['export']['questions'].append(dict(certification='LAMP', code=row['question_code'],
            version_no=row['version_no'], content_hash=row['content_hash'], status='PUBLISHED'))
        publication['export']['exam_questions'].append(dict(certification='LAMP', exam='V1',
            question=row['question_code'], version_no=row['version_no'], status='ACTIVE'))
    obs = save(tmp / 'pub.json', publication)
    run('publication-record', *stage, obs)
    broken = tmp / 'incomplete'
    shutil.copytree(store, broken, ignore=shutil.ignore_patterns('registration'))
    incomplete = (broken, rel, 'staging')
    for operation, arguments in [('report', incomplete), ('release-manifest', incomplete[:2]),
                                 ('review-build', (*incomplete, tmp / 'assessment.json', rule)),
                                 ('publication-record', (*incomplete, obs))]:
        assert '欠損' in run(operation, *arguments, status=1)
    another = copy.deepcopy(source)
    another['release']['release_id'] = 'different-release'
    another_release = run('build', store, cfg, save(tmp / 'different.json', another), 'json')
    another_args = (store, 'different-release', 'staging')
    run('reconcile', *another_args, save(tmp / 'other.json', receipt_for(another_release, 'staging', 'other')))
    shutil.copytree(store / 'different-release/staging/registration', broken / rel / 'staging/registration')
    bad_other = run('report', *incomplete, status=1)
    check(5, '不一致' in bad_other and run('report', *stage)['published'] == 3)

    prior = evaluate(older)
    summary = run('report', *stage)
    check(6, failed['results']['CORRECT']['status'] == 'FAIL' and prior['results']['CORRECT']['status'] == 'PASS'
          and prior['file'] is None and summary['reviews']['CORRECT']['status'] == 'FAIL'
          and summary['independent_pass'] == 0)
    same_instant = datetime.fromisoformat(newer['reviews'][0]['reviewed_at']).astimezone(timezone(timedelta(hours=9)))
    conflict = assessment(same_instant.isoformat())
    check(7, '相反' in evaluate(conflict, status=1)
          and run('report', *stage)['reviews']['CORRECT']['status'] == 'FAIL')
    pass_doc = assessment(now())
    passed = evaluate(pass_doc)
    same = evaluate(pass_doc)
    same_offset = copy.deepcopy(pass_doc)
    utc_instant = datetime.fromisoformat(pass_doc['reviews'][0]['reviewed_at'])
    same_offset['reviews'][0]['reviewed_at'] = utc_instant.astimezone(timezone(timedelta(hours=9))).isoformat()
    reused = evaluate(same_offset)
    normal_retry = (passed == same and reused['duplicates'] == ['CORRECT'] and reused['file'] is None
                    and len(list((base / 'staging/assessments').iterdir())) == 3
                    and run('report', *stage)['independent_pass'] == 1)

    # A newer held evaluation supersedes a previous PASS while preserving the original review.
    held_doc = assessment(now())
    held_doc['reviews'][0]['critical_findings'].pop('NG-01')
    held = evaluate(held_doc)
    assert held['results']['CORRECT']['status'] == 'HELD' and run('report', *stage)['independent_pass'] == 0
    prior_pass = evaluate(pass_doc)
    assert prior_pass['results'] == passed['results'] and prior_pass['historical']
    assert prior_pass['file'] is None and not prior_pass['registration_eligible']
    assert prior_pass['historical_file'] == passed['file'] and run('report', *stage)['independent_pass'] == 0
    check(8, normal_retry and evaluate(assessment(now()))['results']['CORRECT']['status'] == 'PASS')

    for artifact_name in ('result.json', 'review.json'):
        file = base / 'staging/assessments/000001' / artifact_name
        previous = file.read_bytes()
        artifact = load(file)
        artifact['changed'] = True
        save(file, artifact)
        assert run('report', *stage, status=1)
        file.write_bytes(previous)
    snapshot = next((base / 'staging/publications').glob('*/publication.json'))
    old_snapshot = snapshot.read_bytes()
    changed = load(snapshot)
    changed['published_ids'] = []
    save(snapshot, changed)
    assert 'ダイジェスト' in run('report', *stage, status=1)
    snapshot.write_bytes(old_snapshot)
    legacy = (tmp / 'legacy' / rel)
    legacy.mkdir(parents=True)
    save(legacy / 'release.json', {'registration_schema': '1.0'})
    assert '旧形式' in run('release-manifest', legacy.parent, rel, status=1)

    mixed = copy.deepcopy(source)
    mixed['questions'][1]['update'] = dict(first['update'])
    mixed['questions'][1]['version_no'] = 3
    summary = run('report', *stage)
    check(9, '重複' in run('validate', cfg, save(tmp / 'versions.json', mixed), status=1)
          and summary['produced'] == summary['produced_versions'] == 5
          and summary['new_questions'] == 4 and summary['revised_questions'] == 1
          and summary['registered'] == summary['registered_versions'] == 3)

    for section, row in [('certifications', dict(code='OTHER', name='架空資格')),
                         ('exam_versions', dict(certification='LAMP', code='OTHER', name='架空試験版'))]:
        for update in (False, True):
            foreign = copy.deepcopy(source)
            foreign['masters'][section].append(dict(row, update=update))
            assert '対象外' in run('build', tmp / 'out-of-scope', cfg,
                                 save(tmp / 'out-of-scope.json', foreign), 'json', status=1)
    check(10, not (tmp / 'out-of-scope' / rel).exists())

    restored = tmp / 'backup [年末]'
    shutil.copytree(store, restored)
    check(11, run('report', restored, rel, 'staging') == run('report', *stage)
          and run('release-manifest', restored, rel) == run('release-manifest', store, rel))
    outside = tmp / 'separate'
    outside.mkdir()
    sentinel = outside / 'kept'
    sentinel.write_bytes(b'fixture')
    link = tmp / 'linked-store'
    link.symlink_to(outside, target_is_directory=True)
    assert 'シンボリック' in run('build', link, cfg, src, 'json', status=1)
    shutil.rmtree(restored / rel / 'production')
    (restored / rel / 'production').symlink_to(outside, target_is_directory=True)
    assert 'シンボリック' in run('reconcile', restored, rel, 'production', tmp / 'prod.json', status=1)
    linked_release = tmp / 'linked-release'
    linked_release.mkdir()
    (linked_release / rel).symlink_to(outside, target_is_directory=True)
    assert 'シンボリック' in run('build', linked_release, cfg, src, 'json', status=1)
    check(12, sorted(p.name for p in outside.iterdir()) == ['kept'] and sentinel.read_bytes() == b'fixture')

    m = 1048576
    for name, limit, operation in [
        ('config', m, lambda path: ('validate', path, src)),
        ('source', 8*m, lambda path: ('validate', cfg, path)),
        ('receipt', 2*m, lambda path: ('reconcile', *stage, path)),
        ('answer', 2*m, lambda path: ('blind-record', *stage, path)),
        ('assessment', 4*m, lambda path: ('review-build', *stage, path, rule)),
        ('publication', 32*m, lambda path: ('publication-record', *stage, path)),
    ]:
        big = tmp / f'large-{name}'
        with big.open('wb') as file:
            file.truncate(limit + 1)
        assert '容量上限' in run(*operation(big), status=1)
    nested = tmp / 'deep.json'
    nested.write_text('{"value":' + '[' * 70 + '0' + ']' * 70 + '}')
    check(13, 'depth' in run('validate', cfg, nested, status=1).lower())
    static_checks()
    check(14, True)

    # A ZIP rejected after the temporary bundle is opened must leave the release ID reusable.
    compressible = copy.deepcopy(source)
    compressible['release']['release_id'] = 'compressible'
    rows = []
    for i in range(58):
        row = copy.deepcopy(source['questions'][1])
        row.update(question_code=f'large{i}', body=str(i) + 'A' * 11995, explanation='A' * 11998)
        rows.append(row)
    compressible['questions'] = rows
    compressible_path = save(tmp / 'compressible.json', compressible)
    failed_store = tmp / 'failed-write'
    rejected = run('build', failed_store, cfg, compressible_path, 'zip', status=1)
    assert '圧縮率' in rejected and not (failed_store / 'compressible').exists()
    assert not list(failed_store.glob('.tmp-*'))
    assert run('build', failed_store, cfg, compressible_path, 'json')['file'] == 'content.json'

    # An interrupted writer leaves only a hidden, uncommitted bundle to ignore on retry.
    crash_store = tmp / 'crash-store'
    crash_store.mkdir()
    abandoned = crash_store / '.tmp-abandoned'
    abandoned.mkdir()
    (abandoned / 'content.json').write_text('{')
    with ThreadPoolExecutor(max_workers=4) as executor:
        builds = list(executor.map(lambda _: run('build', crash_store, cfg, src, 'zip'), range(4)))
    archive = crash_store / rel / 'content.zip'
    first_bytes = archive.read_bytes()
    check(15, all(build == builds[0] for build in builds)
          and run('build', crash_store, cfg, src, 'zip') == builds[0]
          and archive.read_bytes() == first_bytes and (abandoned / 'content.json').read_text() == '{')


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as directory:
        suite(Path(directory))
