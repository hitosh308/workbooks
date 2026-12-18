"""Exercise DEV-019 through the same TLS, browser and MySQL as the administrator suite."""
import subprocess

from browser import sql
from required_badges import check as check_badge


def verify(origin, container, member, admin, guest, password):
    def query(statement):
        return sql(container, statement).strip()

    def submit_forms(path, kind, bodies):
        requests = []
        for body in bodies:
            assert member.goto(origin + path).ok
            form = member.locator('main form').last
            fields = form.evaluate("f => Object.fromEntries(new FormData(f))")
            headers = {"Content-Type": "application/json", "X-CSRF-Token": fields.pop("_csrfToken"),
                       "X-Actor-Context": fields.pop("actor"), "X-Operation-Context": fields.pop("operation_context")}
            fields.pop("_method", None)
            fields.update(body)
            if 'question_version' in fields:
                fields['question_version'] = int(fields['question_version'])
            requests.append({"headers": headers, "body": fields})
        return requests

    def send(kind, requests):
        return member.evaluate("""async ([kind,requests]) => await Promise.all(requests.map(async r =>
          (await fetch('/api/v1/'+kind,{method:'POST',headers:r.headers,body:JSON.stringify(r.body)})).status))""",
                               [kind, requests])

    cert = 'certification-requests'
    form = '/' + cert + '/new'
    assert guest.request.get(origin + form).status == 401
    first = submit_forms(form, cert, [{"certification_name": "ＤＥＶ ０１"}])
    for _ in range(2):
        statuses = send(cert, first)
        assert statuses == [200], (statuses, list(first[0]["body"]))
    changed = dict(first[0], body=dict(first[0]['body'], certification_name='different'))
    assert send(cert, [changed]) == [409]
    mismatch = dict(first[0], headers=first[0]['headers'] | {'X-Actor-Context': 'stale'})
    assert send(cert, [mismatch]) == [403]
    missing = dict(first[0], headers={k: v for k, v in first[0]['headers'].items() if k != 'X-CSRF-Token'})
    assert send(cert, [missing]) == [403]
    assert send(cert, submit_forms(form, cert, [{"certification_name": "dev 01"}])) == [409]
    distinct = submit_forms(form, cert, [{"certification_name": "Fixture " + str(i)} for i in range(6)])
    assert sorted(send(cert, distinct)) == [200] * 4 + [429] * 2
    assert member.goto(origin + '/questions/practice-example-1').ok
    path = member.get_by_role('link', name='この問題の誤りを報告').get_attribute('href')
    report = 'question-reports'
    invalid = submit_forms(path, report, [{"report_type": "OTHER"}, {"report_type": "BODY", "description": "文"*1001}])
    assert send(report, invalid) == [422, 422]
    batch = submit_forms(path, report, [{"report_type": "BODY", "description": str(i)} for i in range(11)])
    assert sorted(send(report, batch)) == [200]*10 + [429]
    assert query("SELECT COUNT(*) FROM notification_outbox WHERE status='PENDING'") == '10'
    subprocess.run(["php", "bin/cake.php", "report_notifications"], check=True)
    assert query("SELECT COUNT(*) FROM notification_outbox WHERE retry_count=1 AND status='PENDING'") == '10'
    query("UPDATE notification_outbox SET next_retry_at=UTC_TIMESTAMP(6) WHERE status='PENDING'")
    subprocess.run(["php", "tests/Support/Dev008/member-fixtures.php", "deliver-fixture-notification"], check=True)
    assert query("SELECT COUNT(*) FROM notification_outbox WHERE retry_count=1 AND status='SENT' AND sent_at IS NOT NULL") == '1'
    assert query("SELECT COUNT(*) FROM question_reports") == '10'
    query("UPDATE rate_limit_counters SET expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND")
    subprocess.run(["php", "bin/cake.php", "report_notifications"], check=True)
    assert query("SELECT COUNT(*) FROM rate_limit_counters") == '0'
    assert member.goto(origin + form).ok
    member.get_by_label('資格名').fill('SSR fixture')
    member.get_by_role('button', name='送信する').click()
    assert '受け付けました。' in member.locator('main').inner_text()
    assert admin.goto(origin + '/admin').ok
    assert 'dev 01' in admin.locator('main').inner_text()
    admin.get_by_role('link', name='誤り報告管理').click()
    admin.get_by_role('link', name='詳細', exact=False).first.click()
    for name in ('priority', 'status'):
        check_badge(admin.locator(f'main [name="{name}"]'))
    admin.get_by_label('対応状態').select_option('CHECKING')
    admin.get_by_label('優先度').select_option('HIGH')
    admin.get_by_role('button', name='確定する').click()
    dialog = admin.get_by_role('dialog')
    for name in ('reason', 'current'):
        check_badge(dialog.locator(f'[name="{name}"]'))
    dialog.get_by_label('理由', exact=True).fill('verification')
    dialog.get_by_label('現在のパスワード').fill(password)
    form_node = admin.locator('main form').last
    action_url = form_node.evaluate('f => f.action')
    posted = form_node.evaluate('f => Object.fromEntries(new FormData(f))')
    with admin.expect_response(lambda response: response.request.method == "POST") as submitted:
        dialog.get_by_role('button', name='対応状態を変更').click()
    assert submitted.value.status == 303, submitted.value.text()
    assert admin.request.post(action_url, form=posted, max_redirects=0).status == 303
    assert admin.request.post(action_url, form=posted | {'priority': 'URGENT'}, max_redirects=0).status == 409
    assert query("SELECT COUNT(*) FROM admin_audit_logs WHERE action='report-update' AND result='OK'") == '1'
    assert 'verification' in admin.locator('main').inner_text()
    assert query("SELECT COUNT(*) FROM question_reports WHERE priority='HIGH' AND status='CHECKING'") == '1'
    login = ["php", "tests/Support/Dev008/member-fixtures.php", "operations-login"]
    for _ in range(2):
        subprocess.run(login, check=True)
    assert admin.goto(origin + '/admin/members').ok
    admin.get_by_label('会員ID・メール検索').fill('operations@example.invalid')
    admin.get_by_role('button', name='検索').click()
    admin.get_by_role('link', name='詳細', exact=False).click()
    check_badge(admin.get_by_label('操作', exact=True))
    for action, state in [('suspend', 'SUSPENDED'), ('resume', 'ACTIVE'), ('revoke', 'ACTIVE')]:
        admin.get_by_label('操作', exact=True).select_option(action)
        admin.get_by_role('button', name='確定する').click()
        dialog.get_by_label('理由', exact=True).fill('verification')
        dialog.get_by_label('現在のパスワード').fill(password)
        label = {'suspend': '利用停止', 'resume': '利用停止の解除', 'revoke': '全端末失効'}[action]
        with admin.expect_response(lambda response: response.request.method == "POST") as submitted:
            dialog.get_by_role('button', name=label, exact=True).click()
        assert submitted.value.status == 303, submitted.value.text()
        assert query("SELECT status FROM members WHERE google_sub='operations-control'") == state
        if action == "suspend":
            assert query("SELECT COUNT(*) FROM member_sessions s JOIN members m ON m.id=s.member_id "
                         "WHERE m.google_sub='operations-control' AND revoked_at IS NOT NULL") == '2'
            assert subprocess.run(login).returncode == 3
        if action == "resume":
            subprocess.run(login, check=True)
            # A fresh login advances the revision displayed on the member form.
            assert admin.reload().ok
        if action == "revoke":
            assert query("SELECT COUNT(*) FROM member_sessions s JOIN members m ON m.id=s.member_id "
                         "WHERE m.google_sub='operations-control' AND revoked_at IS NULL") == '0'
    assert query("SELECT COUNT(*) FROM admin_audit_logs WHERE target_type='member' AND result='OK'") == '3'
    print("PASS DEV-019 member submissions, concurrent limits, replay, retries, dashboard and management", flush=True)
