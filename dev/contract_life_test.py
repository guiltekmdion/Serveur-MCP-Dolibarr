"""Contrats avec tarifs explicites sur démo locale uniquement."""
import os
from integration import args, call, token, today


def exercise():
    party = call('thirdparty_create', name='Contrat ' + token)['id']
    service = call('product_create', ref='SUB-' + token, label='Abonnement ' + token, price_ht=30, vat_rate=20, service=True)['id']
    item = call('product_create', ref='BOX-' + token, label='Matériel ' + token, price_ht=50, vat_rate=20)['id']
    product = dict(product_id=service, expected_product_ref='SUB-' + token)
    first = dict(thirdparty_id=party, description='Licence', start=today, end='2090-10-25', unit_price_ht=30, vat_rate=20)
    call('contract_create', **first, product_id=service, reject=True)
    call('contract_create', **first, product_id=service, expected_product_ref='XXX', reject=True)
    call('contract_create', **first, product_id=item, expected_product_ref='BOX-' + token, reject=True)
    cid = int(call('contract_create', **first, **product)['id'])

    def read():
        return call('contract_get', id=cid)

    def target(c):
        return dict(id=cid, expected_ref=c['ref'], expected_revision=c['revision'])

    c = read()
    assert c['total_ttc'] == 36 and c['line_count'] == 1
    line = c['lines']['rows'][0]
    assert int(line['product_id']) == service
    lid = int(line['id'])
    draft = dict(id=cid, expected_ref=c['ref'])
    added = dict(description='Extension', quantity=1, unit_price_ht=5, vat_rate=20, start=today)
    second = call('contract_save_line', action='add', **draft, **added, **product)['line_id']
    call('contract_save_line', action='update', line_id=second, **draft, **added, reject=True)
    call('contract_save_line', action='update', line_id=second, **draft, **dict(added, quantity=2), **product)
    call('contract_update_header', **target(c), customer_ref='Ancienne révision', draft=True, reject=True)
    c = call('contract_update_header', **target(read()), customer_ref='PO-' + token, draft=True)
    assert c['customer_ref'] == 'PO-' + token and c['total_ttc'] == 48
    assert call('contract_get', id=cid, limit=1, offset=1)['revision'] == c['revision']
    call('contract_add_service', **target(c), expected_total_ttc=54, **added, reject=True)
    c = call('contract_validate', **draft, expected_total_ttc=48)
    c = call('contract_update_header', **target(c), contract_date='2025-01-15')
    assert c['date_contrat'].startswith('2025-01-15') and c['customer_ref'] == 'PO-' + token
    call('contract_update_header', **target(c), contract_date=today, customer_ref='deux champs', reject=True)
    params = dict(id=cid, expected_ref=c['ref'], line_id=lid, date=today)
    call('contract_service', **params, action='activate')
    c = read()
    call('contract_add_service', **target(c), expected_total_ttc=60, **added, **product, reject=True)
    assert read() == c, 'Une erreur de TTC doit annuler tout ajout.'
    third = call('contract_add_service', **target(c), expected_total_ttc=54, **added, **product)
    assert third['line_status'] == 0
    call('contract_add_service', **target(c), expected_total_ttc=60, **added, **product, reject=True)
    c = read()
    assert c['line_count'] == 3 and c['total_ttc'] == 54
    assert int(c['lines']['rows'][2]['product_id']) == service
    previous = c['lines']['rows'][0]
    for changes in (dict(end='2000-05-01'), dict(quantity=-1), dict(unit_price_ht=-1), dict(), dict(quantity=1), dict(quantity=2)):
        call('contract_amend_service', **target(c), line_id=lid, expected_total_ttc=54, **changes, reject=True)
    assert read() == c, 'Toute modification refusée doit conserver le contrat intact.'
    call('contract_amend_service', **target(c), line_id=lid, expected_total_ttc=102, quantity=2, unit_price_ht=35)
    updated = read()
    assert updated['total_ttc'] == 102 and updated['revision'] != c['revision']
    call('contract_amend_service', **target(c), line_id=lid, expected_total_ttc=102, end='2091-10-25', reject=True)
    call('contract_amend_service', **target(updated), line_id=lid, expected_total_ttc=102, end='2091-10-25')
    current = read()
    line = current['lines']['rows'][0]
    assert line['date_fin_validite'].startswith('2091-10-25') and float(line['qty']) == 2 and float(line['subprice']) == 35
    for field in ('date_ouverture', 'date_ouverture_prevue', 'product_id', 'status', 'description'):
        assert line[field] == previous[field]
    assert current['lines']['rows'][1:] == c['lines']['rows'][1:]
    call('contract_service', **params, action='stop')
    closed = read()
    call('contract_amend_service', **target(closed), line_id=lid, expected_total_ttc=102, end='2092-10-25', reject=True)
    assert read() == closed
    print('Contrats, services catalogue, en-tête, tarifs, échéance, montant et révision contrôlés.')


if __name__ == '__main__':
    if not args.write_demo or os.getenv('MCPSERVER_DEMO') != '1':
        raise SystemExit('Utiliser --write-demo sur une démo locale jetable uniquement.')
    exercise()
