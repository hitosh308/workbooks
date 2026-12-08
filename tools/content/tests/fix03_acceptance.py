"""Exercise the actual filesystem commit boundaries of the offline CLI."""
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


def check(number, passed):
    assert passed, f'FX3-AC{number:02}'
    print(f'FX3-AC{number:02} PASS', flush=True)


def observe_rename(tmp, *args, observe, stop_after=False):
    """Observe a real rename in one child. Never replace the clock or enable a production test hook."""
    hook = tmp / 'observe.php'
    clock = tmp / 'rename.json'
    hook.write_text(r"""<?php
namespace ContentToolkit;
function rename(string $from, string $to): bool {
    if (basename($to) !== getenv('OBSERVE_NAME')) {
        return \rename($from, $to);
    }
    $before = (new \DateTimeImmutable())->format('Y-m-d\TH:i:s.uP');
    $wasPresent = file_exists($to);
    // Give the two real observations distinct microseconds on fast filesystems.
    usleep(1000);
    $ok = \rename($from, $to);
    $after = (new \DateTimeImmutable())->format('Y-m-d\TH:i:s.uP');
    file_put_contents(getenv('OBSERVE_CLOCK'), json_encode([$before, $wasPresent, $after, $ok]));
    if (getenv('STOP_AFTER') === '1') {
        exit(73);
    }
    return $ok;
}
""")
    result = subprocess.run(
        [os.environ.get('PHP_CLI', 'php'), '-d', f'auto_prepend_file={hook}', '-d', 'allow_url_fopen=0',
         '-d', 'disable_classes=PDO,mysqli',
         '-d', 'disable_functions=curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,socket_connect',
         str(CLI), *map(str, args)], capture_output=True, text=True, timeout=20,
        env=dict(os.environ, OBSERVE_NAME=observe, OBSERVE_CLOCK=str(clock), STOP_AFTER=str(int(stop_after))),
    )
    assert result.returncode == (73 if stop_after else 0), result.stderr
    if stop_after:
        assert result.stdout == ''
    return load(clock), json.loads(result.stdout) if result.stdout else None


def suite(tmp):
    store = tmp / 'store'
    rel = 'fx3-offline'
    source = load(EXAMPLES / 'production.json')
    source['release']['release_id'] = rel
    release = run('build', store, EXAMPLES / 'exam-config.json', save(tmp / 'src.json', source), 'json')
    stage = (store, rel, 'staging')
    base = store / rel / 'staging'
    ledger_path = store / rel / 'evidence-staging.json'
    receipt = receipt_for(release, 'staging', 'FX3 local fixture')
    verified = run('reconcile', *stage, save(tmp / 'receipt.json', receipt))

    def clone(name):
        return shutil.copytree(store, tmp / name)

    def report_error(copy_store):
        return run('report', copy_store, rel, 'staging', status=1)

    release_loss = clone('release-loss')
    (release_loss / rel / 'content.json').unlink()
    assert run('release-manifest', release_loss, rel, status=2)
    registration_only = clone('registration-loss')
    shutil.rmtree(registration_only / rel / 'staging/registration')
    assert '欠損' in report_error(registration_only)
    before_distribution = clone('before-distribution')
    (before, was_present, after, placed), blind = observe_rename(tmp, 'blind-export', *stage, observe='distribution')
    mapping = base / 'distribution/mapping.json'
    issued = datetime.fromisoformat(load(mapping)['issued_at'])
    assert not was_present and placed and datetime.fromisoformat(before) < datetime.fromisoformat(after) <= issued
    distribution_only = clone('distribution-loss')
    shutil.rmtree(distribution_only / rel / 'staging/distribution')
    assert '欠損' in run('blind-export', distribution_only, rel, 'staging', status=1)
    before_seal = clone('before-seal')
    assert 'answers' not in load(ledger_path)['stages']
    assert run('report', *stage)['registered'] == 3
    answers = payload(blind, base / 'distribution/blind.json', receipt)
    early = copy.deepcopy(answers)
    early['answers'][0]['blind_answered_at'] = before
    early_error = run('blind-record', *stage, save(tmp / 'early.json', early), status=1)
    assert not (base / 'independent').exists()
    equal = issued.astimezone(timezone(timedelta(hours=-3))).isoformat(timespec='microseconds')
    answers['answers'][0]['blind_answered_at'] = equal
    answer_input = save(tmp / 'answer.json', answers)
    sealed = run('blind-record', *stage, answer_input)
    # A later publication makes this a partial restore, even with a nonempty history.
    rows = [dict(certification='LAMP', code=r['question_code'], version_no=r['version_no'],
                 content_hash=r['content_hash'], status='DRAFT') for r in verified['questions'].values()]
    observation = dict(environment='staging', registration_package_id=release['package_id'], observed_at=now(),
                       export=dict(format='authoring-1', questions=rows, exam_questions=[]))
    run('publication-record', *stage, save(tmp / 'observation.json', observation))
    missing = clone('missing-seal')
    broken = (missing, rel, 'staging')
    missing_dir = missing / rel / 'staging/independent'
    shutil.rmtree(missing_dir)
    check(1, '欠損' in report_error(missing)
          and '欠損' in run('release-manifest', missing, rel, status=1)
          and '欠損' in run('review-build', *broken, answer_input, '-', status=1))
    intact_hash = digest(ledger_path)
    check(2, '欠損' in run('blind-record', *broken, answer_input, status=1)
          and not missing_dir.exists() and digest(missing / rel / ledger_path.name) == intact_hash)
    copied = clone('復元 [完全]')
    stamp = load(ledger_path)['stages']['answers']
    frozen = load(base / 'independent/answers.json')
    with ThreadPoolExecutor(4) as workers:
        retries = list(workers.map(lambda _: run('blind-record', copied, rel, 'staging', answer_input), range(4)))
    check(3, retries == [sealed] * 4 and run('blind-record', *stage, answer_input) == sealed
          and stamp['answer_record_id'] == frozen['answer_record_id'] and stamp['digest'] == sealed['answer_digest']
          and stamp['sealed_at'] == sealed['sealed_at'] and stamp['distribution_id'] == blind['distribution_id']
          and stamp['receipt_digest'] == load(ledger_path)['stages']['receipt']['digest']
          and stamp['files'] == {f.name: digest(f) for f in (base / 'independent').iterdir()}
          and run('release-manifest', copied, rel) == run('release-manifest', store, rel))
    check(4, '初回配布前' in early_error)
    check(5, run('blind-export', *stage) == blind and datetime.fromisoformat(load(mapping)['issued_at']) == issued
          and datetime.fromisoformat(frozen['answers'][0]['blind_answered_at']) == issued
          and digest(ledger_path) == intact_hash)

    for pristine, name, operation, extra in [
        (before_distribution, 'distribution', 'blind-export', []),
        (before_seal, 'independent', 'blind-record', [answer_input]),
    ]:
        snapshot = shutil.copytree(pristine, tmp / ('interrupted-' + name))
        args = (snapshot, rel, 'staging')
        path = snapshot / rel / 'staging' / name
        observe_rename(tmp, operation, *args, *extra, observe=name, stop_after=True)
        assert path.is_dir() and '欠損' in report_error(snapshot)
        assert '欠損' in run(operation, *args, *extra, status=1)
        if name == 'distribution':
            assert not (path / 'mapping.json').exists()
    # If the process dies after replacing the inventory, replay returns the committed bytes and time.
    for pristine, kind, operation, extra in [(before_distribution, 'mapping', 'blind-export', []),
                                              (before_seal, 'answers', 'blind-record', [answer_input])]:
        snapshot = shutil.copytree(pristine, tmp / ('after-ledger-' + kind))
        args = (snapshot, rel, 'staging')
        observe_rename(tmp, operation, *args, *extra, observe=ledger_path.name, stop_after=True)
        proof = load(snapshot / rel / ledger_path.name)['stages'][kind]
        retried = run(operation, *args, *extra)
        assert proof['distribution_id'] == retried['distribution_id']
        assert load(snapshot / rel / ledger_path.name)['stages'][kind] == proof
        if kind == 'answers':
            assert proof['sealed_at'] == retried['sealed_at'] and proof['digest'] == retried['answer_digest']
    check(6, True)

    timestamp = now()
    rules = save(tmp / 'rules.json', dict(status='APPROVED', environment='staging', certification='LAMP', exam='V1',
                 version='FX3', required_checks=['ANSWER_ACCURACY'], approval_reference='fixture'))
    row = dict(verified['questions']['L1'], production_id='L1', reviewed_at=timestamp, model_name=None,
               suitability_evidence='架空の根拠',
               ratings={name: dict(coefficient=1, reason='架空の判定') for name in
                       ['accuracy', 'sources', 'scope', 'clarity', 'choices', 'learning', 'difficulty']},
               critical_findings={f'NG-{i:02}': 'CLEAR' for i in range(1, 11)},
               checks=[dict(check_code='ANSWER_ACCURACY', result='PASS', findings='架空', evidence=['試験'])])
    review = save(tmp / 'review-input.json', dict(environment='staging', registration_package_id=release['package_id'],
                  distribution_id=blind['distribution_id'], answer_digest=sealed['answer_digest'],
                  created_at=timestamp, rule_version='FX3', reviews=[row]))
    assert run('review-build', *stage, review, rules)['registration_eligible']
    index = load(ledger_path)['records'][-1]
    for file in ['review.json', 'result.json', 'result.sha256']:
        for damage in (['missing', 'corrupt', 'byte-change'] if file == 'result.json' else ['missing', 'corrupt']):
            snapshot = clone(file + damage)
            parent = snapshot / rel / 'staging/assessments'
            final, pending = parent / index['id'], parent / index['pending']
            final.rename(pending)
            if damage == 'missing':
                (pending / file).unlink()
            elif damage == 'byte-change':
                with (pending / file).open('ab') as stream:
                    stream.write(b' ')
            else:
                (pending / file).write_bytes(b'{}')
            assert report_error(snapshot) and pending.is_dir() and not final.exists()
    incomplete = clone('missing-prerequisite')
    parent = incomplete / rel / 'staging/assessments'
    (parent / index['id']).rename(parent / index['pending'])
    shutil.rmtree(incomplete / rel / 'staging/independent')
    assert '欠損' in report_error(incomplete)
    assert not (parent / index['id']).exists() and (parent / index['pending']).is_dir()
    parent = base / 'assessments'
    (parent / index['id']).rename(parent / index['pending'])
    with ThreadPoolExecutor(4) as workers:
        reports = list(workers.map(lambda _: run('report', *stage), range(4)))
    check(7, reports.count(reports[0]) == 4 and reports[0]['independent_pass'] == 1
          and (parent / index['id']).is_dir() and not (parent / index['pending']).exists())


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as directory:
        suite(Path(directory))
