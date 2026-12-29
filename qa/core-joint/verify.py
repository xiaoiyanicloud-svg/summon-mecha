"""Read-only audit of this local acceptance run. Run from the repository root."""
from pathlib import Path
import hashlib
import json

root = Path(__file__).resolve().parents[2]
qa = root / 'qa'
here = qa / 'core-joint'
p2 = qa / 'skill-p2'
p1 = qa / 'scene-p1'
p0 = qa / 'core-review'


def read(path):
    return path.read_text(encoding='utf-8-sig')


def load(path):
    return json.loads(read(path))


def digest(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def check(ok, label):
    if not ok:
        raise ValueError(label)


def contains(path, *terms):
    for term in terms:
        check(term in read(path), f'{path.name} missing {term}')


# Check continuity through later edits without rewriting historical manifests.
archives = read(p2 / 'evidence.sha256').splitlines()
for line in archives:
    sha, filename = line.split(maxsplit=1)
    check(digest(p2 / filename) == sha, filename)
versions = {}
counts = {}
for directory in [p1, p2, here]:
    changes = load(directory / 'changes.json')
    counts[directory.name] = len(changes)
    for edit in changes:
        path = edit['path']
        if path in versions:
            check(versions[path] == edit['before_sha256'], 'non-contiguous change ' + path)
        versions[path] = edit['sha256']
for path, sha in versions.items():
    check(digest(root / path) == sha, 'current file changed ' + path)

a = load(p2 / 'after.json')
checks = {
    'A1': a['A1']['blocked'],
    'A2': a['A2']['blocked'] and a['A2']['confirmed'] == 'refunded'
    and a['A2']['net_cents'] == a['A2']['items_net_cents'] == 7500 and a['split']['sum'] == 209,
    'A3': a['A3']['partial'] and a['A3']['tickets'] == 2
    and a['A3']['after'] == dict(locked_stock=0, maintenance_stock=0, rentable_stock=2),
    'A4': a['A4']['reversed'] and a['A4']['counts']['active'] == 1
    and a['A4']['filter_ids'] == dict(active=[1], completed=[]),
    'A5': '真实机身序列号' in a['A5']['stopped'],
    'A6': not a['A6']['confirmed'] and dict(city='上海', quantity=2, audience=100, budget_yuan=8000,
        starts_at='2027-01-15T10:00:00+08:00').items() <= a['A6']['suggestions'].items(),
    'A7': not a['A7']['evidence_did'] and a['A7']['status'] == 'needs_confirmation'
    and a['A7']['after_hash_change'] == 'unverified',
}
check(all(checks.values()), checks)
contains(p0 / 'mysql-race-result.txt', 'PASS pay + cancel', 'PASS ship + finish', 'PASS double completion')
contains(p0 / 'backend-tests.txt', '63 passed (714 assertions)')
contains(p1 / 'operations.log', 'paused backlog=1', 'restart + redelivery: 1 todo, 1 receipt', 'admin replay ok')
contains(p2 / 'full.log', '264 passed (1610 assertions)', '1200 秒立刻拒绝', '换包失效', '未核销屏蔽授权')
contains(p2 / 'agent-host.log', 'Ran 157 tests', 'OK (skipped=1)')
contains(p2 / 'agent-http.log', "(True, 'OK'", 'VERSION_MISMATCH', 'EXPIRED', 'REVOKED')
contains(here / 'http.log', '7 passed (195 assertions)', 'SceneJointHttpTest', 'SceneP1HttpTest', 'CoreOrderProofTest')
contains(here / 'http-final.log', '1 passed (24 assertions)')
contains(here / 'build.log', 'complete uni-app build: h5', 'complete uni-app build: mp-weixin')
contains(here / 'frontend.log', 'pass 11', 'fail 0')
contains(here / 'contract.log', '契约检查通过')
contains(here / 'preflight.log', 'preflight 通过')
contains(here / 'cleanup.log', 'summon_mecha_step10_test', 'stopped')
for name in ['migration.log', 'deposit-migration.log']:
    contains(here / name, 'Pending', 'DONE', 'Ran', 'summon_mecha_step10_test')
for name, held in [('race.log', 0), ('race-reverse.log', 1)]:
    data = json.loads(read(here / name).splitlines()[0])
    check(data['held'] == held and data['occupied'] == 1 - held, name)
    contains(here / name, 'overdue blocked', 'repair blocked')
history = [json.loads(row) for row in read(here / 'history.jsonl').splitlines() if row]
check(len(history) == 5 and all(not row['count'] for row in history), 'history')
ready = load(here / 'readiness.json')
check(not ready['missing_columns'] and not ready['missing_tables'], 'schema')
for name, count in [('workflow', 156), ('sc3', 37), ('trace', 6)]:
    run = load(here / (name + '.json'))
    check(run['passed'] == count == len(run['tests']) and all(t['pass'] for t in run['tests'])
          and not run['failed'] and not run['transaction_level'] and not run['reported_errors'], name)
j = load(here / 'trace.json')['joint']
rental, own, reuse = j['rental'], j['own'], j['reuse']
for branch in (rental, own):
    account = branch['project_account']
    check(branch['state'] == 'accepted' and len(branch['tasks']) == 5 and all(t['state'] == 'done' for t in branch['tasks']), 'tasks')
    check(account['quote_line_delta_minor'] == account['quote_order_delta_minor'] == 0, 'delta')
    check(account['cash_in_minor'] - account['refund_paid_minor'] == account['net_cash_minor'], 'net')
    check(all(r['reviewed_by'] and r['reviewed_by'] != r['recorded_by'] for r in branch['records']), 'review')
    check(not branch['funds']['duplicate_receipt_records'] and not branch['funds']['requires_reconciliation'], 'duplicate')
    check(branch['metrics']['funnel']['paid_requests'] == branch['metrics']['funnel']['accepted_requests'] == 1, 'paid')
check(rental['project_account']['requires_review'] and not j['clean_return_control']['requires_review'], 'dispute')
check(rental['project_account']['deposit_returned_minor'] == 5000 and rental['todo']['assignee_id'] == 2
      and rental['escalation']['kind'] == 'todo_assigned', 'return')
check(len({row['returned_at'] for row in rental['returns'] if row['returned_at']}) == 2, 'staggered returns')
check([x['result'] for x in own['attempts']] == ['fail', 'pass'] and own['skill_refund'] == 'rejected', 'acceptance')
check(own['metrics']['tickets']['resolved_tickets'] == 2 and own['project_account']['refund_paid_minor'] == 100, 'service')
check(j['delivery']['source'] == 'user_reported' and j['delivery']['request_no'] == own['request']
      and len(j['delivery']['attempts']) == 2, 'delivery')
check(reuse['funnel']['quoted_requests'] == 2 and reuse['funnel']['paid_requests'] == 1
      and reuse['measured_minutes'] is None, 'reuse')
print(json.dumps(dict(software_assertions=checks, p2_evidence_verified=len(archives),
                      manifests=counts, current_files_verified=len(versions), local_only=True,
                      production_data='UNTESTED', hardware='HARDWARE_UNVERIFIED',
                      pilot='BLOCKED', readiness=ready['readiness']), indent=2, ensure_ascii=False))
