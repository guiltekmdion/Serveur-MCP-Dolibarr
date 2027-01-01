"""Recette en euros sur démo locale jetable uniquement, avec les droits contrats et banque."""
import os
import subprocess
from pathlib import Path
from decimal import Decimal
from integration import args, call, today, token


def exercise():
    party = call('thirdparty_create', name='Services MCP ' + token)['id']
    created = call('contract_create', thirdparty_id=party, description='Support',
                   unit_price_ht=100, vat_rate=20, start=today)
    cid = int(created['id'])
    contract = call('contract_get', id=cid)
    first = int(contract['lines']['rows'][0]['id'])
    target = dict(id=cid, expected_ref=contract['ref'])
    line = dict(target, description='Maintenance', start=today, end='2099-12-01', quantity=1, vat_rate=20, unit_price_ht=20)
    call('contract_save_line', **line, action='update', reject=True)
    call('contract_save_line', **line, action='update', line_id=999999, reject=True)
    second = call('contract_save_line', **line, action='add')['line_id']
    edited = dict(line, quantity=2, action='update', line_id=second)
    assert call('contract_save_line', **edited)['line_id'] == second
    extra = call('contract_save_line', **line, action='add')['line_id']
    call('contract_remove_line', **target, line_id=extra, expected_line_ttc=48, reject=True)
    call('contract_remove_line', **target, line_id=extra, expected_line_ttc=24)
    call('contract_validate', **target, expected_total_ttc=120, reject=True)
    current = call('contract_validate', **target, expected_total_ttc=168)
    assert int(current['status']) == 1 and current['lines']['count'] == 2, current
    target['expected_ref'] = current['ref']
    call('contract_save_line', **edited, reject=True)
    service = dict(target, date=today, line_id=first)
    call('contract_service', **service, action='stop', reject=True)
    assert call('contract_service', **service, action='activate')['line_status'] == 4
    call('contract_service', **service, action='activate', reject=True)
    billing = dict(contract_id=cid, expected_ref=current['ref'], expected_total_ttc=168)
    call('invoice_from_contract', **billing, reject=True)
    call('contract_service', **target, date=today, line_id=second, action='activate')
    call('invoice_from_contract', **dict(billing, expected_total_ttc=120), reject=True)
    inv = call('invoice_from_contract', **billing)['id']
    call('invoice_from_contract', **billing, reject=True)
    invoice = call('invoice_get', id=inv)
    assert invoice['status'] == 0 and float(invoice['total_ttc']) == 168 and len(invoice['lines']) == 2, invoice
    call('contract_service', **service, action='stop')
    call('contract_close', **target, expected_count=2, reject=True)
    call('contract_close', **target, expected_count=1)
    final = call('contract_get', id=cid)
    assert all(int(item['status']) == 5 for item in final['lines']['rows'])
    print('Contrat, activation, facturation, refus de doublon et clôture vérifiés.')
    call('sales_validate', kind='invoice', id=inv, expected_ref=invoice['ref'], expected_total_ttc=168)

    def new_invoice(thirdparty):
        doc = call('invoice_create', thirdparty_id=thirdparty)['id']
        call('invoice_add_line', id=doc, description='Mise en place', quantity=1, unit_price_ht=50, vat_rate=20)
        draft = call('invoice_get', id=doc)
        call('sales_validate', kind='invoice', id=doc, expected_ref=draft['ref'], expected_total_ttc=60)
        return doc

    def allocate(doc, amount):
        entry = call('invoice_get', id=doc)
        return dict(invoice_id=doc, expected_ref=entry['ref'], expected_balance=float(entry['remaining_balance']), amount=amount)

    bill = new_invoice(party)
    other = new_invoice(call('thirdparty_create', name='Autre client MCP ' + token)['id'])
    bank, = [a for a in call('bank_account_list', query='LOCALTEST')['rows'] if a['ref'] == 'LOCALTEST']
    bank_id = int(bank['id'])
    initial = Decimal(str(bank['balance']))
    a, b, c = allocate(inv, 168), allocate(bill, 30.75), allocate(other, 30.75)
    payment = dict(allocations=[a,b], expected_total=198.75, mode='VIR', date=today, account_id=bank_id,
                   bank_reference='DISP-' + token, confirm=True)
    for change in (dict(allocations=[a,c]), dict(allocations=[a,a], expected_total=336), dict(expected_total=168),
                   dict(confirm=False), dict(allocations=[a,dict(b,expected_balance=58)]), dict(mode='INC')):
        call('invoice_record_payment', **dict(payment, **change), reject=True)
    assert call('invoice_payment_list', invoice_id=bill)['count'] == 0
    result = call('invoice_record_payment', **payment)
    assert result['allocations'][0]['paid'] and result['allocations'][1]['remaining_balance'] == 29.25
    call('invoice_record_payment', **payment, reject=True)
    for doc, amount in [(inv,168), (bill,30.75)]:
        row, = call('invoice_payment_list', invoice_id=doc)['rows']
        assert int(row['id']) == result['payment_id'] and float(row['amount']) == amount
    bank_now = call('bank_account_list', id=bank_id)['rows'][0]
    assert Decimal(str(bank_now['balance'])) - initial == Decimal('198.75')
    matches = [r for r in call('bank_entry_list', account_id=bank_id, **{'from':today, 'to':today})['rows']
               if r['reference'] == payment['bank_reference']]
    assert len(matches) == 1 and float(matches[0]['amount']) == 198.75
    call('invoice_record_payment', **dict(payment, allocations=[allocate(bill, 15)], expected_total=15), reject=True)
    call('invoice_record_payment', **dict(payment, allocations=[allocate(bill, 15)], expected_total=15, mode='CB',
                                         bank_reference='CB-' + token))
    assert call('invoice_credit_list', thirdparty_id=party)['count'] == 0
    call('invoice_apply_credit', invoice_id=bill, expected_ref=b['expected_ref'], expected_balance=14.25,
         credit_id=999999999, source_ref='INVALIDE', expected_credit=10, confirm=True, reject=True)
    assert call('invoice_template_list', thirdparty_id=party)['count'] == 0
    call('invoice_template_list', id=999999999, reject=True)
    if os.getenv('MCP_DEMO_HTDOCS'):
        subprocess.run(['php', str(Path(__file__).with_name('v110_fixture.php')), '--write-demo', str(inv), token], check=True)
        tpl, = call('invoice_template_list', thirdparty_id=party)['rows']
        model = call('invoice_template_list', id=int(tpl['id']))
        assert model['lines']['count'] == 2 and int(model['suspended']) == 1
        credit, = call('invoice_credit_list', thirdparty_id=party)['rows']
        values = dict(invoice_id=bill, expected_ref=b['expected_ref'], expected_balance=14.25,
                      credit_id=int(credit['credit_id']), source_ref=credit['source_ref'], expected_credit=12, confirm=True)
        for changes in (dict(confirm=False), dict(source_ref='invalide'), dict(expected_credit=11), dict(expected_balance=14),
                        dict(invoice_id=other, expected_ref=c['expected_ref'], expected_balance=60)):
            call('invoice_apply_credit', **dict(values, **changes), reject=True)
        assert call('invoice_apply_credit', **values)['remaining_balance'] == 2.25
        call('invoice_apply_credit', **values, reject=True)
        assert call('invoice_credit_list', thirdparty_id=party)['count'] == 0
        assert float(call('invoice_get', id=bill)['remaining_balance']) == 2.25
        print('Modèle, avoir, isolement des tiers et refus de réutilisation vérifiés.')
    print('Règlement ventilé et carte, refus, historique, banque et listes vérifiés.')


if __name__ == '__main__':
    if not args.write_demo:
        raise SystemExit('Utiliser --write-demo uniquement sur une démo jetable.')
    exercise()
