"""Local CLI acceptance suite. Every receipt, rule and assessment here is a synthetic test observation."""
import copy
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
from datetime import datetime, timezone
from zipfile import ZipFile
from uuid import uuid4

BASE = Path(__file__).resolve().parents[1]
EXAMPLES = BASE / 'examples'
CLI = BASE.parents[1] / 'bin/content-toolkit'


def load(path):
    return json.loads(path.read_text())


def save(path, data):
    path.write_text(json.dumps(data, ensure_ascii=False, indent=2) + '\n')
    return path


def run(*args, status=0):
    result = subprocess.run([os.environ.get('PHP_CLI', 'php'), '-d', 'allow_url_fopen=0', '-d', 'disable_classes=PDO,mysqli',
                             '-d', 'disable_functions=stream_socket_client,fsockopen,pfsockopen,curl_exec,curl_multi_exec,socket_connect', str(CLI), *map(str, args)],
                            capture_output=True, text=True)
    if result.returncode != status:
        raise AssertionError(f'{args[0]}: {result.returncode}, expected {status}\n{result.stderr}')
    return json.loads(result.stdout) if result.stdout else result.stderr


def check(number, condition):
    if not condition:
        raise AssertionError(f'AC{number:02d}')
    print(f'AC{number:02d} PASS', flush=True)


def now():
    return datetime.now(timezone.utc).isoformat(timespec='microseconds')


def assessment_binding(seal_dir, blind):
    return dict(distribution_id=blind['distribution_id'],
                answer_digest=(seal_dir / 'answers.sha256').read_text().strip())


def retime(doc):
    doc['created_at'] = now()
    for row in doc['reviews']:
        row['reviewed_at'] = doc['created_at']
    return doc


def suite(tmp, sample_dir=None):
    cfg = tmp / 'config.json'
    src = tmp / 'source.json'
    store = tmp / 'store'
    original = load(EXAMPLES / 'production.json')
    config = load(EXAMPLES / 'exam-config.json')
    save(cfg, config)
    save(src, original)
    source_hashes = [hashlib.sha256(p.read_bytes()).digest() for p in [src,cfg]]
    validation = run('validate', cfg, src)
    check(1, validation['status'] == 'LOCAL_VALIDATED' and validation['questions'] == 5)

    def invalid(change):
        edited = copy.deepcopy(original)
        change(edited['questions'])
        return run('validate', cfg, save(tmp / 'bad.json', edited), status=1)

    check(2, invalid(lambda rows: rows[0].pop('body')) and
          invalid(lambda rows: rows[0].update(shuffle_enabled='true')))
    check(3, '分野' in invalid(lambda rows: rows[0].update(domain_code='missing')) and
          '正解' in invalid(lambda rows: rows[0].update(correct_choice_codes=['UNKNOWN'])))
    copied = copy.deepcopy(original)
    dup = dict(copied['questions'][0], question_code='OTHER')
    check_dup = '完全一致' in invalid(lambda rows: rows.append(dup))
    copied['questions'][1]['body'] = copied['questions'][0]['body']
    warned = run('validate', cfg, save(tmp / 'near.json', copied))
    check(4, check_dup and any(w['check'] == 'VAL-011' for w in warned['warnings']))

    release = run('build', store, cfg, src, 'zip')
    release_id = release['release']['release_id']
    directory = store / release_id
    empty_ledgers = {f'evidence-{env}.json': (directory/f'evidence-{env}.json').read_bytes()
                     for env in ['staging','production']} if sample_dir else {}
    args = (store, release_id, 'staging')
    artifact = directory / 'content.zip'
    with ZipFile(artifact) as archive:
        payload = json.loads(archive.read('content.json'))
        names = archive.namelist()
    single, multi, binary = payload['questions']
    check(5, single['local_id'] == 'L1' and multi['required_selection_count'] is None and
          [c['is_correct'] for c in multi['choices']] == [True, False, True] and
          binary['question_type'] == 'SINGLE' and len(binary['choices']) == 2 and 'production_metadata' not in single)
    check(6, payload['manifest']['schema_version'] == '1.0' and payload['exam_questions'][1]['question'] == multi['local_id'])
    too_big = copy.deepcopy(original)
    too_big['questions'][0]['body'] = 'x' * 12001
    large_bad = run('validate', cfg, save(tmp / 'oversize.json', too_big), status=1)
    # Each field valid, but the assembled content.json exceeds the reader's 2 MiB limit.
    large = copy.deepcopy(original)
    large['questions'] = [dict(single_input, body=f'{i}'+ '長'*11980, question_code=f'q{i}')
                          for i, single_input in enumerate([original['questions'][0]]*65)]
    size_bad = run('validate', cfg, save(tmp / 'large.json', large), status=1)
    check(7, names == payload['manifest']['files'] == ['content.json'] and large_bad and 'MiB' in size_bad
          and payload['manifest']['expected_counts'] == {k:len(v) for k,v in payload.items() if k != 'manifest'})
    # Frozen expected digest is independently checked with the application's canonical digest on the explicit DB read shape.
    row = dict(single)
    for key in ['local_id','version_no','certification']:
        row.pop(key)
    row['media_metadata'] = []
    vector = save(tmp/'vector.json', {'version':1,'content':row})
    expected = subprocess.check_output([os.environ.get('PHP_CLI','php'), '-r',
        'require $argv[1]; echo App\\Service\\Content\\ImportPackage::digest(json_decode(file_get_contents($argv[2])));',
        str(BASE.parents[1] / 'vendor/autoload.php'), str(vector)], text=True)
    check(8, expected == release['records']['L1']['predicted_content_hash'] and
          expected != release['records']['L1']['comparison_hash'] and release['package_hash'] != release['file_sha256'])
    common = {'environment':'staging','registration_package_id':release['package_id']}
    hashes = {f"{r['predicted_code']}/{r['version_no']}":r['predicted_content_hash']
              for r in release['records'].values() if not r['held']}
    receipt = dict(common, registered_at='2026-01-01T00:00:00Z', receipt_reference='TEST-ONLY simulated S050',
                   s050={'status':'COMMITTED','package_id':release['package_id'],'package_hash':release['package_hash'],'version_hashes':hashes})
    rec_file = save(tmp/'receipt.json', receipt)
    rec = run('reconcile', *args, rec_file)
    check(9, set(rec['questions']) == {'L1','L2','L3'} and rec['questions']['L1']['content_hash'] == expected)
    first_bytes = artifact.read_bytes()
    again = run('build', store, cfg, src, 'zip')
    check(10, again == release and artifact.read_bytes() == first_bytes)
    changed = copy.deepcopy(original)
    changed['questions'][0]['body'] += '（改訂）'
    changed_file = save(tmp/'changed.json',changed)
    refused = run('build', store, cfg, changed_file, 'zip', status=1)
    changed['release']['release_id'] = 'new-release'
    changed['questions'][0].update(version_no=2, update={'code':rec['questions']['L1']['question_code'],'change_type':'MINOR','change_reason':'標本'})
    rebuilt = run('build', store, cfg, save(changed_file, changed), 'json')
    update = load(store/'new-release/content.json')['questions'][0]
    check(11, refused and rebuilt['package_id'] != release['package_id'] and update['code'] == rec['questions']['L1']['question_code']
          and update['update'] is True and 'local_id' not in update)
    blind = run('blind-export', *args)
    check(12, set(blind) == {'schema_version','distribution_id','questions'}
          and blind['schema_version'] == 'blind-2.0'
          and all(set(q) == {'question_id','question_type','body','required_selection_count','choices'}
                  and all(set(c) == {'choice_id','body'} for c in q['choices']) for q in blind['questions'])
          and blind['questions'][1]['required_selection_count'] is None)
    blind_file = directory/'staging/distribution/blind.json'
    frozen = dict(common, schema_version='blind-answer-2.0', distribution_id=blind['distribution_id'],
                  blind_sha256=hashlib.sha256(blind_file.read_bytes()).hexdigest(), answers=[
        dict(question_id=q['question_id'], choice_ids=answer, blind_answered_at=now())
        for q,answer in zip(blind['questions'],[['C01'],['C01','C03'],['C02']])])
    answer_file = save(tmp/'answers.json', frozen)
    sealed = run('blind-record', *args, answer_file)
    tampered = copy.deepcopy(frozen)
    tampered['answers'][0]['choice_ids'] = ['C02']
    check(13, run('blind-record', *args, save(tmp/'tampered.json',tampered),status=1)
          and run('blind-record', *args, answer_file) == sealed)
    keys = ['accuracy','sources','scope','clarity','choices','learning','difficulty']
    rules = dict(status='APPROVED', environment='staging',certification=config['certification_code'],exam=config['exam_version_code'],
                 version='TEST-ONLY',required_checks=['ANSWER_ACCURACY'],approval_reference='isolated fixture only')
    rules_file = save(tmp/'rules.json',rules)
    reviewed = now()
    assessments = []
    # 89.5 = 100 -7.5(scope) -2(clarity) -1(difficulty).
    # 90.0 = 100 -10(sources). 90.5 = 100 -7.5(scope) -2(clarity).
    factors = [dict(scope=.5,clarity=.8,difficulty=.8),dict(sources=.5),dict(scope=.5,clarity=.8)]
    for (id_, q), changes in zip(rec['questions'].items(), factors):
        assessments.append(dict(q,production_id=id_,reviewed_at=reviewed,model_name=None,
            suitability_evidence='TEST-ONLY 形式検査',ratings={k:{'coefficient':changes.get(k,1),'reason':'形式試験値'} for k in keys},
            critical_findings={f'NG-{i:02}':'CLEAR' for i in range(1,11)},
            checks=[dict(check_code='ANSWER_ACCURACY',result='PASS',findings='架空の試験入力',evidence=['TEST-ONLY'])]))
    review = dict(common, **assessment_binding(directory/'staging/independent', blind), created_at=reviewed,rule_version='TEST-ONLY',reviews=assessments)
    def assess(doc, rules=rules_file):
        return run('review-build', *args, save(tmp/'assessment.json',doc),rules)
    scored = assess(review)
    check(14, [(r['unrounded'],r['score'],r['status']) for r in scored['results'].values()] ==
          [('89.5',89,'FAIL'),('90.0',90,'PASS'),('90.5',90,'PASS')])
    bad = copy.deepcopy(review)
    bad['reviews'][0]['critical_findings']['NG-01']='FOUND'
    bad['reviews'][1]['critical_findings'].pop('NG-10')
    bad['reviews'][2]['checks'][0]['check_code']='OPTIONAL'
    bad['reviews'][2]['checks'][0]['result']='NOT_CHECKED'
    blocked=assess(retime(bad))
    negative = copy.deepcopy(review)
    for row, result in zip(negative['reviews'], ['FAIL','NOT_CHECKED','WARN']):
        row['checks'][0]['result'] = result
    flags=assess(retime(negative))
    check(15, [r['status'] for r in blocked['results'].values()] == ['FAIL','HELD','HELD']
          and [r['status'] for r in flags['results'].values()] == ['FAIL','FAIL','WARN'])
    out = directory/'staging/assessments/000001/review.json'
    output=load(out)
    check(16, output['schema_version']=='review-1.0' and output['reviews'][1]['blind_answer_ids']==['A','C']
          and output['reviews'][0]['content_hash']==expected and scored['file']['sha256']==hashlib.sha256(out.read_bytes()).hexdigest())
    mismatch=copy.deepcopy(receipt)
    mismatch['s050']['version_hashes'][next(iter(hashes))]='0'*64
    no_receipt=run('review-build',store,release_id,'production',tmp/'assessment.json',rules_file,status=1)
    bad_hash=run('reconcile',*args,save(tmp/'bad-receipt.json',mismatch),status=1)
    early=copy.deepcopy(review)
    early['reviews'][0]['reviewed_at']='2019-01-01T00:00:00Z'
    before=run('review-build',*args,save(tmp/'before.json',early),rules_file,status=1)
    later=copy.deepcopy(receipt)
    later.update(environment='production',registered_at='2026-01-03T00:00:00Z')
    run('reconcile',store,release_id,'production',save(tmp/'late.json',later))
    run('blind-export',store,release_id,'production')
    transfer=run('blind-record',store,release_id,'production',save(tmp/'transfer.json',dict(frozen,environment='production')),status=1)
    check(17, no_receipt and bad_hash and before and transfer)
    candidate=assess(retime(copy.deepcopy(review)),EXAMPLES/'candidate-rules.json')
    check(18, candidate['file'] is None and all('CNT-122' in r['held'] for r in candidate['results'].values()))
    # A new real assessment in production would require new timestamps and evidence. This suite only simulates staging.
    assess(retime(review))
    report=run('report',*args)
    check(19, report['distribution']=={'domain_code':{'OP':5},'knowledge_item_code':{'SIGN':4,'PAUSE':1},
          'difficulty':{'BASIC':4,'STANDARD':1},'question_type':{'SINGLE':3,'MULTIPLE':1,'TRUE_FALSE':1}}
          and report['registered']==3 and report['independent_pass']==2 and report['published'] is None)
    observed=dict(common,observed_at=now(),export={'format':'authoring-1','questions':[],
                                                  'exam_questions':[]})
    for i,q in enumerate(rec['questions'].values()):
        observed['export']['questions'].append(dict(certification='LAMP',code=q['question_code'],version_no=1,
             content_hash=q['content_hash'],status='PUBLISHED' if i==1 else 'DRAFT'))
        observed['export']['exam_questions'].append(dict(certification='LAMP',exam='V1',question=q['question_code'],
             version_no=1,status='ACTIVE' if i==1 else 'DRAFT'))
    run('publication-record',*args,save(tmp/'observed.json',observed))
    after=run('report',*args)
    check(20, after['published']==1 and after['coverage']['KEYWORD']['verified']=={'covered':1,'total':2,'percent':50}
          and after['coverage']['ITEM']['published']['percent']==100 and after['coverage']['KEYWORD']['produced']['percent']==100 and after['coverage']['KEYWORD']['published']['percent']==50)
    ledger=run('release-manifest',store,release_id)
    check(21, ledger['file_sha256']==hashlib.sha256(first_bytes).hexdigest() and ledger['records']['L1']['version_no']==1
          and ledger['environments']['production']['independent_pass']==0)
    second_config=json.loads(json.dumps(config).replace('LAMP','WAVE').replace('V1','ALT'))
    second=json.loads(json.dumps(original).replace('LAMP','WAVE').replace('V1','ALT').replace('lamp-demo','wave-demo'))
    second_run=run('build',store,save(tmp/'second-config.json',second_config),save(tmp/'second.json',second),'json')
    check(22, second_run['config']['certification_code']=='WAVE' and second_run['config']['exam_version_code']=='ALT')
    check(23, release['records']['L4']['held']==['CNT-123'] and release['records']['L5']['held']==['CNT-124']
          and all(q['local_id'] not in ('L4','L5') for q in payload['questions']) and 'media_assets' not in payload)
    remote=run('validate','https://example.invalid/config.json',src,status=1)
    check(24, [hashlib.sha256(p.read_bytes()).digest() for p in [src,cfg]]==source_hashes and remote and ledger['environments']['production']['published'] is None)

    if sample_dir:
        sample_dir.mkdir(exist_ok=True)
        shutil.copyfile(artifact,sample_dir/'content.zip')
        (sample_dir/'content.json').write_bytes(ZipFile(artifact).read('content.json'))
        shutil.copyfile(blind_file,sample_dir/'blind.json')
        save(sample_dir/'independent-answers.json',frozen)
        # Published examples do not claim independent review or a production release.
        demo=copy.deepcopy(output)
        for r in demo['reviews']:
            r.update(score=0,blind_answer_ids=[],checks=[dict(check_code='ANSWER_ACCURACY',result='NOT_CHECKED',
                     findings='形式標本。実レビュー未実施。',evidence=[])],suitability_evidence=None)
        demo['rule_version']='SAMPLE-NOT-REVIEWED'
        demo['package_id']=str(uuid4())
        save(sample_dir/'review.json',demo)
        subprocess.run([os.environ.get('PHP_CLI','php'),'-r','define("ROOT",$argv[1]);require ROOT."/vendor/autoload.php"; App\\Service\\Content\\ImportPackage::readReview($argv[2]);',str(BASE.parents[1]),str(sample_dir/'review.json')],check=True)
        clean=tmp/'unobserved'/release_id
        clean.mkdir(parents=True)
        for f in ['release.json','release.sha256','content.zip']:
            shutil.copyfile(directory/f,clean/f)
        for name, data in empty_ledgers.items():
            (clean/name).write_bytes(data)
        save(sample_dir/'report.json',run('report',clean.parent,release_id,'staging'))
        save(sample_dir/'release-manifest.json',run('release-manifest',clean.parent,release_id))

if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as tmp:
        suite(Path(tmp), Path(sys.argv[2]) if sys.argv[1:2]==['--samples'] else None)
