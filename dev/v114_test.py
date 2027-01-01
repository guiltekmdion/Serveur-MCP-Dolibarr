"""Recette locale. MCP_DEMO_HTDOCS doit pointer vers la démo jetable."""
import os
from pathlib import Path
import subprocess
from integration import args, call, invoke, token, today


def main():
    if not args.write_demo or not os.getenv('MCP_DEMO_HTDOCS'):
        raise SystemExit('Démo jetable et --write-demo requis.')
    subprocess.run(['php', str(Path(__file__).with_name('v114_fixture.php')), '--write-demo', token], check=True)
    for kind in ('countries', 'payment_terms', 'payment_types', 'units', 'vat', 'shipping'):
        assert call('dictionary_list', kind=kind)['count'], kind
    assert all(int(x['country_id']) == 1 for x in call('dictionary_list', kind='vat', country_id=1)['rows'])
    call('dictionary_list', kind='user', reject=True)
    articles = call('knowledge_list', query=token)['rows']
    assert len(articles) == 1
    assert call('knowledge_get', id=int(articles[0]['id']))['answer'] == 'Exemple'
    call('knowledge_get', id=int(articles[0]['id']) - 1, reject=True)
    print("Dictionnaires, visibilité et lecture des articles vérifiés.")
    party = call('thirdparty_create', name='Documentation ' + token, client=1)['id']
    for kind in ('invoice', 'order', 'proposal'):
        doc = call(kind + '_create', thirdparty_id=party)
        target = dict(id=doc['id'], kind=kind)
        fields = call('sales_extrafields', **target)['fields']
        assert 'mcphidden' not in fields and fields['mcptext']['value'] == ''
        edit = dict(**target, expected_ref=doc['ref'], expected_value='', value='Lot 3')
        for bad in ['mcphidden', 'unknown']:
            call('sales_set_extrafield', **edit, key=bad, reject=True)
        edit['key'] = 'mcptext'
        call('sales_set_extrafield', **edit)
        call('sales_set_extrafield', **dict(edit, value='Lot 4'), reject=True)
        assert call('sales_extrafields', **target)['fields']['mcptext']['value'] == 'Lot 3'
    call('proposal_add_line', id=doc['id'], quantity=1, description='Test', unit_price_ht=20, vat_rate=20)
    result = call('sales_validate', **target, expected_ref=doc['ref'], expected_total_ttc=24)
    call('sales_set_extrafield', **dict(edit, expected_ref=result['ref'], expected_value='Lot 3', value='Lot 5'), reject=True)
    call('proposal_close', id=doc['id'], decision='accepted', expected_ref=result['ref'], expected_total_ttc=24)
    order = call('order_from_proposal', proposal_id=doc['id'])['id']
    assert int(call('sales_links', **target, target_kind='order')['rows'][0]['id']) == order
    assert int(call('sales_links', id=order, kind='order', target_kind='proposal')['rows'][0]['id']) == doc['id']
    print("Champs visibles, refus et liens bidirectionnels vérifiés.")
    contract = call('contract_create', thirdparty_id=party, description='Support', unit_price_ht=100, vat_rate=20, start=today)
    target = dict(kind='contract', id=contract['id'])
    assert call('document_list', **target)['rows'] == []
    ref = call('contract_get', id=contract['id'])['ref']
    ref = call('contract_validate', id=contract['id'], expected_ref=ref, expected_total_ttc=120)['ref']
    subprocess.run(['php', str(Path(__file__).with_name('v114_fixture.php')), '--write-demo', token, str(contract['id'])], check=True)
    assert 'recette.pdf' in [item['name'] for item in call('document_list', **target)['rows']]
    result = invoke('document_download', **target, filename='recette.pdf')
    assert result['content'][0]['resource']['mimeType'] == 'application/pdf'
    call('document_download', **target, filename='../recette.pdf', reject=True)
    call('document_build', **target, expected_ref=ref, reject=True)
    print("Liste des pièces du contrat et refus d’écriture vérifiés.")


if __name__ == '__main__':
    main()
