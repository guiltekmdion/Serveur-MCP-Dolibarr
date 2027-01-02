"""Contrats mixtes et prorata, uniquement sur démo locale."""
import os
from integration import args, call, token

def exercise():
    assert args.write_demo and os.getenv('MCPSERVER_DEMO')=='1'
    party=call('thirdparty_create', name='Contrat mixte '+token)['id']
    cid=call('contract_create', thirdparty_id=party, description='Infogérance', unit_price_ht=100, vat_rate=20, start='2024-01-01')['id']
    draft=call('contract_get',id=cid)
    first=int(draft['lines']['rows'][0]['id'])
    other=call('contract_save_line',id=cid,expected_ref=draft['ref'],action='add',description='Supervision',quantity=1,unit_price_ht=50,vat_rate=20,start='2024-01-01')['line_id']
    ref=call('contract_validate',id=cid,expected_ref=draft['ref'],expected_total_ttc=180)['ref']
    for i in [first,other]:
        call('contract_service',id=cid,expected_ref=ref,line_id=i,action='activate',date='2024-01-01')
    call('contract_service',id=cid,expected_ref=ref,line_id=first,action='stop',date='2024-01-30')
    selection=dict(contract_id=cid,expected_ref=ref,line_ids=[other])
    for ids in ([first],[first,other],[other,other],[999999]):
        call('contract_billing_preview',**dict(selection,line_ids=ids),reject=True)
    alerts=call('contract_alerts',thirdparty_id=party)
    assert alerts['count']==1 and int(alerts['rows'][0]['line_id'])==other and int(alerts['rows'][0]['no_line_billing_link'])==1
    call('contract_alerts',days=-1,reject=True)
    full=call('contract_billing_preview',**selection)
    assert full['total_ht']==50 and full['total_ttc']==60
    values=dict(selection,start='2024-02-15',end='2024-02-29',cycle_start='2024-02-01',cycle_end='2024-02-29')
    for ch in [dict(start='2024-01-31'),dict(end='2024-02-30'),dict(cycle_end='2024-02-28')]:
        call('contract_billing_preview',**dict(values,**ch),reject=True)
    preview=call('contract_billing_preview',**values)
    assert preview['days']==15 and preview['cycle_days']==29 and preview['total_ht']==25.86 and preview['total_ttc']==31.03,preview
    new=dict(values,expected_revision=preview['revision'],expected_total_ttc=preview['total_ttc'])
    for ch in [dict(expected_revision=full['revision']),dict(expected_total_ttc=60)]:
        call('invoice_from_services',**dict(new,**ch),reject=True)
    inv=call('invoice_from_services',**new)['id']
    result=call('invoice_get',id=inv)
    assert result['status']==0 and len(result['lines'])==1 and float(result['total_ttc'])==31.03
    call('invoice_from_services',**new,reject=True)
    call('contract_billing_preview',**selection,reject=True)
    call('contract_billing_preview',**selection,start='2024-02-29',end='2024-03-15',reject=True)
    march=dict(selection,start='2024-03-01',end='2024-03-31')
    p=call('contract_billing_preview',**march)
    assert p['total_ttc']==60
    second=call('invoice_from_services',**march,expected_revision=p['revision'],expected_total_ttc=60)['id']
    assert float(call('invoice_get',id=second)['total_ttc'])==60
    assert call('contract_alerts',thirdparty_id=party)['count']==0
    print('Contrat mixte, période bissextile, chevauchement, doublon et facture suivante vérifiés.')

if __name__=='__main__':
    exercise()
