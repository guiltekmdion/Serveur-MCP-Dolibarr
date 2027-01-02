"""Contrats issus de ventes et PDF Strato, sur démo locale uniquement."""
import os
from integration import args, call, token, today


def exercise():
    if not args.write_demo or os.getenv('MCPSERVER_DEMO') != '1':
        raise SystemExit('Démo locale requise')
    email = 'contrats@example.invalid'
    party = call('thirdparty_create', name='Contrat ' + token, client=1, email=email)['id']
    for kind in ('proposal', 'order'):
        sale = call(kind + '_create', thirdparty_id=party)
        sid = sale['id']
        call(kind + '_add_line', id=sid, description='Support parc', quantity=2, unit_price_ht=30, vat_rate=20)
        ttc = 72
        if kind == 'order':
            warehouse = call('warehouse_create', ref='CM' + token)['id']
            product = call('product_create', ref='CM' + token, label='Boîtier ' + token, price_ht=10, vat_rate=20)['id']
            call('stock_movement_create', product_id=product, warehouse_id=warehouse, quantity=1,
                 label='Test contrat mixte', confirm_ref='CM' + token)
            goods = call('order_add_line', id=sid, description='Boîtier', quantity=1, product_id=product)['line_id']
            ttc += 12
        req = dict(kind=kind, id=sid, expected_ref=sale['ref'], expected_total_ttc=ttc)
        call('contract_from_sale', **req, start=today, reject=True)
        req['expected_ref'] = call('sales_validate', **req)['ref']
        call('contract_from_sale', **req, start=today, reject=True)
        if kind == 'proposal':
            call('proposal_close', decision='accepted', **{k: v for k, v in req.items() if k != 'kind'})
        else:
            req['expected_services_ttc'] = 72
        req['start'] = today
        for bad in [dict(expected_ref='X'), dict(expected_total_ttc=1), dict(expected_services_ttc=2), dict(end='2000-01-01')]:
            call('contract_from_sale', **(req | bad), reject=True)
        result = call('contract_from_sale', **req)
        assert result['status'] == 0 and result['total_ttc'] == 72
        call('contract_from_sale', **req, reject=True)
        cid = result['id']
        contract = call('contract_get', id=cid)
        line, = contract['lines']['rows']
        assert line['description'] == 'Support parc' and float(line['total_ttc']) == 72 and float(line['qty']) == 2
        call('contract_pdf_build', id=cid, expected_ref=contract['ref'], reject=True)
        if kind == 'order':
            call('sales_to_draft', kind=kind, id=sid, expected_ref=req['expected_ref'], expected_total_ttc=ttc, reject=True)
            call('invoice_from_order', order_id=sid, confirm_full_order=True, reject=True)
            delivery = call('shipment_create', order_id=sid, warehouse_id=warehouse, lines=[dict(line_id=goods, quantity=1)])['id']
            call('shipment_validate', id=delivery, expected_ref=call('shipment_get', id=delivery)['ref'])
            preview = call('shipment_billing_preview', shipment_id=delivery)
            assert preview['total_ttc'] == 12 and len(preview['lines']) == 1
            bill = call('invoice_from_shipment', shipment_id=delivery, expected_ref=preview['ref'], expected_total_ttc=12)
            ref = call('invoice_get', id=bill['id'])['ref']
            call('sales_validate', kind='invoice', id=bill['id'], expected_ref=ref, expected_total_ttc=12)
            assert call('invoice_get', id=bill['id'])['status'] == 1
            call('invoice_from_order', order_id=sid, confirm_full_order=True, reject=True)
            continue
        call('order_from_proposal', proposal_id=sid, reject=True)
        ref = call('contract_validate', id=cid, expected_ref=contract['ref'], expected_total_ttc=72)['ref']
        call('contract_pdf_build', id=cid, expected_ref='X', reject=True)
        call('contract_email_preview', id=cid, reject=True)
        pdf = call('contract_pdf_build', id=cid, expected_ref=ref)
        assert pdf['bytes'] > 500 and pdf['name'] == ref + '.pdf'
        call('contract_pdf_build', id=cid, expected_ref=ref, reject=True)
        preview = call('contract_email_preview', id=cid)
        assert preview['to'] == email and preview['sha256'] == pdf['sha256']
        call('contract_service', id=cid, expected_ref=ref, line_id=int(line['id']), action='activate', date=today)
        call('contract_email_preview', id=cid, reject=True)
        bill = call('invoice_from_contract', contract_id=cid, expected_ref=ref, expected_total_ttc=72)
        iid = bill['id']
        call('invoice_add_line', id=iid, description='Doublon', quantity=1, unit_price_ht=30, vat_rate=20, reject=True)
        original = call('invoice_get', id=iid)
        assert len(original['lines']) == 1 and float(original['total_ttc']) == 72
        done = call('sales_validate', kind='invoice', id=iid, expected_ref=original['ref'], expected_total_ttc=72)
        call('sales_to_draft', kind='invoice', id=iid, expected_ref=done['ref'], expected_total_ttc=72, reject=True)
        assert call('invoice_get', id=iid)['status'] == 1
    print('Facturation intégrale concurrente refusée, matériel seul sur bon, facture des services protégée et validée.')
    print('Contrats depuis devis signé et commande mixte, doublons, PDF, aperçu et changement de révision vérifiés.')


if __name__ == '__main__':
    exercise()
