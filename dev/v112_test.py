"""Recette projets et support pour une démo locale jetable."""
import os
import subprocess
from pathlib import Path
from integration import args, call, today, token


def projects(party):
    uid = call('server_info')['user_id']
    pid = call('project_create', title='Assistance ' + token, thirdparty_id=party)['id']
    call('project_status', id=pid, action='open')
    tid = call('task_create', project_id=pid, label='Diagnostic')['id']
    other = call('task_create', project_id=pid, label='Intervention')['id']
    role = dict(id=tid, user_id=uid, role='TASKCONTRIBUTOR')
    call('task_assign', **dict(role, role='PROJECTLEADER'), reject=True)
    call('task_assign', **role)
    call('task_assign', **role, reject=True)
    links = call('task_roles', id=tid)['rows']
    assert {'TASKEXECUTIVE', 'TASKCONTRIBUTOR'} == {l['role_code'] for l in links}, links
    link = int(next(l['link_id'] for l in links if l['role_code'] == 'TASKCONTRIBUTOR'))
    call('task_assign', **dict(role, id=other), remove_link_id=link, reject=True)
    call('task_assign', **role, remove_link_id=link)
    assert call('task_roles', id=tid)['count'] == 1
    time_id = call('task_log_time', id=tid, date=today, minutes=30, note='Test')['time_id']
    record = dict(id=tid, time_id=time_id, expected_date=today, expected_seconds=1800)
    call('task_time_update', **dict(record, id=other), minutes=45, reject=True)
    call('task_time_update', **record, minutes=45)
    call('task_time_delete', **record, reject=True)
    record['expected_seconds'] = 2700
    data = call('task_time_list', id=tid, to=today, mine_only=False, **{'from': today})
    item, = data['rows']
    assert int(item['seconds']) == 2700 and item['note'] == 'Test' and int(item['user_id']) == uid, item
    tasks = call('task_list', project_id=pid)['rows']
    assert int(next(t['duration_effective'] for t in tasks if int(t['id']) == tid)) == 2700, tasks
    call('task_time_delete', **dict(record, id=other), reject=True)
    call('task_time_delete', **record)
    assert call('task_time_list', id=tid)['count'] == 0
    record['time_id'] = call('task_log_time', id=tid, date=today, minutes=45)['time_id']
    if os.environ.get('MCP_DEMO_HTDOCS'):
        protections(party, pid, other)
    call('project_status', id=pid, action='close')
    call('task_time_update', **record, minutes=10, reject=True)
    call('task_time_delete', **record, reject=True)
    print('Affectation, suivi, correction de mon temps et refus vérifiés.')


def protections(party, pid, tid):
    colleague = int(next(u['id'] for u in call('user_list', query='limited')['rows'] if u['login'] == 'limited'))
    call('task_assign', id=tid, user_id=colleague, reject=True)
    call('project_assign', id=pid, user_id=colleague)
    call('task_assign', id=tid, user_id=colleague)
    time_id = call('task_log_time', id=tid, date=today, minutes=5, note='Facturé')['time_id']
    fact = call('invoice_create', thirdparty_id=party)['id']
    call('invoice_add_line', id=fact, description='Assistance', quantity=1, unit_price_ht=5, vat_rate=20)
    doc = call('intervention_create', thirdparty_id=party, date=today, time='09:00', minutes=5, description='Assistance')
    subprocess.run(['php', str(Path(__file__).with_name('v112_fixture.php')), '--write-demo', str(fact), token,
                    str(tid), str(time_id), str(doc['id']), str(colleague)], check=True)
    mine, = call('task_time_list', id=tid)['rows']
    assert int(mine['linked']) == 1 and int(mine['time_id']) == time_id, mine
    items = call('task_time_list', id=tid, mine_only=False)['rows']
    assert len(items) == 2 and any(int(i['user_id']) == colleague for i in items), items
    for i in items:
        record = dict(id=tid, time_id=int(i['time_id']), expected_date=today, expected_seconds=int(i['seconds']))
        call('task_time_update', **record, minutes=10, reject=True)
        call('task_time_delete', **record, reject=True)
    call('intervention_validate', id=doc['id'], expected_ref=doc['ref'], expected_seconds=300, reject=True)
    print('Temps d’un collègue et temps ou fiche liés à une facture protégés.')


def support(party):
    other = call('thirdparty_create', name='Autre assistance MCP ' + token)['id']
    person = call('contact_create', thirdparty_id=party, lastname='Client')['id']
    outsider = call('contact_create', thirdparty_id=other, lastname='Autre')['id']

    def contacts(kind, target, role):
        tool = kind + '_contact'
        values = dict(target, role=role, contact_id=person)
        call(tool, **dict(values, contact_id=outsider), reject=True)
        call(tool, **dict(values, role='OTHER'), reject=True)
        call(tool, **values)
        call(tool, **values, reject=True)
        links = call(tool + 's', id=target['id'])['rows']
        link, = [l for l in links if int(l['contact_id']) == person and l['role_code'] == role]
        call(tool, **values, remove_link_id=999999, reject=True)
        call(tool, **values, remove_link_id=int(link['link_id']))
        assert not any(int(l['contact_id']) == person for l in call(tool + 's', id=target['id'])['rows'])

    ticket = call('ticket_create', thirdparty_id=party, subject='Assistance ' + token, message='Incident')
    tid = int(ticket['id'])
    target = dict(id=tid, expected_ref=ticket['ref'])
    call('ticket_priority', id=tid, severity='HIGH')
    contacts('ticket', target, 'SUPPORTCLI')
    call('ticket_add_message', id=tid, expected_ref='AUTRE', message='Refus', reject=True)
    private = call('ticket_add_message', **target, message='Interne ' + token)
    public = call('ticket_add_message', **target, message='Public ' + token, publish=True)
    assert not private['published'] and public['published']
    messages = call('ticket_messages', id=tid)['rows']
    assert [m['message'] for m in messages] == ['Public ' + token], messages
    internal = call('ticket_messages', id=tid, include_private=True)['rows']
    assert [int(m['is_private']) for m in internal] == [0, 1], internal
    assert [int(m['id']) for m in internal] == [public['message_id'], private['message_id']]
    assert call('ticket_get', id=tid)['message'] == 'Incident'
    print('Fil du ticket, séparation privé / public et contacts vérifiés.')

    def draft():
        doc = call('intervention_create', thirdparty_id=party, date=today, time='10:00', minutes=30, description='Diagnostic')
        return dict(id=int(doc['id']), expected_ref=doc['ref'])

    target = draft()
    other = draft()
    contacts('intervention', target, 'CUSTOMER')
    details = dict(date=today, time='11:00', minutes=20, description='Dépannage')
    call('intervention_save_line', **target, **details, action='update', reject=True)
    line = call('intervention_save_line', **target, **details, action='add')['line_id']
    extra = call('intervention_save_line', **target, **details, action='add')['line_id']
    call('intervention_remove_line', **other, line_id=extra, expected_seconds=1200, reject=True)
    call('intervention_remove_line', **target, line_id=extra, expected_seconds=600, reject=True)
    call('intervention_remove_line', **target, line_id=extra, expected_seconds=1200)
    edit = dict(details, action='update', line_id=line, minutes=45, expected_seconds=1200)
    call('intervention_save_line', **other, **edit, reject=True)
    call('intervention_save_line', **target, **edit)
    call('intervention_save_line', **target, **edit, reject=True)
    doc = call('intervention_get', id=target['id'])
    assert int(doc['seconds']) == 4500 and len(doc['lines']) == 2, doc
    call('intervention_close', **target, expected_seconds=4500, reject=True)
    call('intervention_validate', **target, expected_seconds=3000, reject=True)
    valid = call('intervention_validate', **target, expected_seconds=4500)
    assert int(valid['status']) == 1, valid
    call('intervention_close', **dict(target, expected_ref='AUTRE'), expected_seconds=4500, reject=True)
    target['expected_ref'] = valid['ref']
    call('intervention_remove_line', **target, line_id=line, expected_seconds=2700, reject=True)
    call('intervention_save_line', **target, **details, action='add', reject=True)
    closed = call('intervention_close', **target, expected_seconds=4500)
    assert int(closed['status']) == 3, closed
    call('intervention_close', **target, expected_seconds=4500, reject=True)
    print('Contacts de fiche, lignes, durée totale, validation, clôture et refus vérifiés.')


if __name__ == '__main__':
    if not args.write_demo:
        raise SystemExit('Utiliser --write-demo sur une démo locale jetable.')
    party = call('thirdparty_create', name='Assistance MCP ' + token)['id']
    projects(party)
    support(party)
