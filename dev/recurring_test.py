"""Contrat, récurrence mensuelle et exécution du planificateur sur démo locale."""
import os
import subprocess
from datetime import date
from integration import args, call, today, token


def generation(template, contract, active, months=12, ttc=300):
    # Avancer la prochaine exécution de CE modèle uniquement. Annuler la simulation en fin de transaction.
    fixture = r"""
    if (PHP_SAPI !== 'cli' || getenv('MCPSERVER_DEMO') !== '1' || !getenv('MCP_DEMO_HTDOCS')) exit(1);
    define('NOSESSION', '1');
    require getenv('MCP_DEMO_HTDOCS').'/master.inc.php';
    require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
    require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture-rec.class.php';
    require_once DOL_DOCUMENT_ROOT.'/core/lib/date.lib.php';
    require_once DOL_DOCUMENT_ROOT.'/core/lib/price.lib.php';
    $rec = new FactureRec($db);
    $id = (int) $argv[1];
    if (!empty($dolibarr_main_prod) || $dolibarr_main_db_host !== '127.0.0.1' || (int) $conf->entity !== 1
        || !getDolGlobalInt('MAIN_DISABLE_ALL_MAILS') || $user->fetch(1) <= 0 || $user->api_key !== 'demo-mcp-key-123'
        || $id <= 0 || $rec->fetch($id) <= 0 || $rec->auto_validate || $rec->fetch_thirdparty() <= 0
        || $rec->thirdparty->name !== 'Recurring MCP '.$argv[2]) exit(2);
    $user->getrights();
    $db->begin();
    $now = dol_now();
    $date = dol_mktime(12, 0, 0, (int) date('m', $now), 1, (int) date('Y', $now));
    if ($rec->setNextDate($date) <= 0 || $rec->createRecurringInvoices($id) !== 0 || $rec->createRecurringInvoices($id) !== 0) exit(3);
    $res = $db->query('SELECT f.rowid, f.fk_statut, f.total_ttc, d.date_start, d.date_end, e.fk_source FROM '.MAIN_DB_PREFIX.'facture f'
        .' LEFT JOIN '.MAIN_DB_PREFIX.'facturedet d ON d.fk_facture=f.rowid'
        .' LEFT JOIN '.MAIN_DB_PREFIX.'element_element e ON e.fk_target=f.rowid AND e.targettype=\'facture\' AND e.sourcetype=\'contrat\''
        .' WHERE f.fk_fac_rec_source='.$id);
    $expected = (int) $argv[4];
    if (!$res || $db->num_rows($res) !== $expected) exit(4);
    if ($expected) {
        $r = $db->fetch_object($res);
        $next = dol_time_plus_duree($date, (int) $argv[5], 'm', 1, 'tzserver');
        if ((int) $r->fk_statut !== 0 || (float) $r->total_ttc !== (float) $argv[6] || (int) $r->fk_source !== (int) $argv[3]
            || substr($r->date_start,0,10) !== date('Y-m-d', $date)
            || substr($r->date_end,0,10) !== date('Y-m-d', dol_time_plus_duree($next,-1,'d'))
            || $rec->fetch($id) <= 0 || (int) $rec->nb_gen_done !== 1 || (int) $rec->date_when !== $next) exit(5);
    }
    $db->rollback();
    """
    subprocess.run(['php', '-r', fixture, str(template), token, str(contract), str(int(active)), str(months), str(ttc)], check=True)


def exercise():
    assert args.write_demo and os.getenv('MCPSERVER_DEMO') == '1'
    party = call('thirdparty_create', name='Recurring MCP ' + token)['id']
    draft = call('contract_create', thirdparty_id=party, description='Infogérance', start=today,
                 unit_price_ht=100, vat_rate=20)
    cid = int(draft['id'])
    contract = call('contract_get', id=cid)
    target = dict(id=cid, expected_ref=contract['ref'])
    line = int(contract['lines']['rows'][0]['id'])
    validated = call('contract_validate', **target, expected_total_ttc=120)
    target['expected_ref'] = validated['ref']
    call('contract_service', **target, line_id=line, date=today, action='activate')
    bill = call('invoice_from_contract', contract_id=cid, expected_ref=target['expected_ref'], expected_total_ttc=120)
    invoice = call('invoice_get', id=bill['id'])
    year = date.today().year + 1
    create = dict(invoice_id=bill['id'], expected_ref=invoice['ref'], expected_revision=invoice['review']['revision'],
                  expected_total_ttc=120, title='Récurrence ' + token, payment_term_id=1, next_date=f'{year}-01-01', months=1, max_runs=12)
    for change in (dict(expected_revision='invalid'), dict(expected_total_ttc=99), dict(next_date=today), dict(max_runs=-1)):
        call('invoice_template_create', **dict(create, **change), reject=True)
    assert call('invoice_template_list', thirdparty_id=party)['count'] == 0
    model = call('invoice_template_create', **create)
    call('invoice_template_create', **dict(create, title='Bis ' + token), reject=True)
    assert call('invoice_template_list', thirdparty_id=party)['count'] == 1
    assert int(model['suspended']) == 1 and int(model['auto_validate']) == 0
    assert int(model['lines']['rows'][0]['fk_contract_line']) == line
    assert int(model['lines']['rows'][0]['date_start_fill']) == int(model['lines']['rows'][0]['date_end_fill']) == 1
    tid = int(model['id'])
    lid = int(model['lines']['rows'][0]['id'])
    schedule = dict(id=tid, expected_revision=model['revision'], action='reschedule',
                    next_date=f'{year}-02-01', months=12, max_runs=2)
    rescheduled = call('invoice_template_schedule', **schedule)
    assert int(rescheduled['frequency']) == 12 and int(rescheduled['nb_gen_max']) == 2
    call('invoice_template_schedule', **dict(schedule, next_date=f'{year}-03-01'), reject=True)
    price = dict(id=tid, expected_revision=rescheduled['revision'], line_id=lid, unit_price_ht=125, quantity=2, expected_total_ttc=300)
    call('invoice_template_price', **dict(price, expected_total_ttc=149), reject=True)
    call('invoice_template_price', **dict(price, line_id=9999999), reject=True)
    repriced = call('invoice_template_price', **price)
    call('invoice_template_schedule', id=tid, expected_revision=repriced['revision'], action='resume', reject=True)
    assert float(repriced['total_ttc']) == 300
    amend = dict(**target, line_id=line, expected_revision=call('contract_get', id=cid)['revision'])
    call('contract_amend_service', **amend, unit_price_ht=125, quantity=2, expected_total_ttc=300)
    active = call('invoice_template_schedule', id=tid, expected_revision=repriced['revision'], action='resume')
    assert int(active['suspended']) == 0
    stats = call('invoice_template_analysis', thirdparty_id=party)
    assert stats['mrr_ht'] == 20.83 and stats['arr_ht'] == 250 and stats['models_included'] == 1, stats
    assert 'monthly_gross_margin' not in stats
    call('contract_service', **target, line_id=line, date=today, action='stop', reject=True)
    call('contract_close', **target, expected_count=1, reject=True)
    amend['expected_revision'] = call('contract_get', id=cid)['revision']
    call('contract_amend_service', **amend, unit_price_ht=110, expected_total_ttc=264, reject=True)
    call('invoice_template_price', **dict(price, expected_revision=active['revision'], quantity=1, expected_total_ttc=150), reject=True)
    generation(tid, cid, True)
    stopped = call('invoice_template_schedule', id=tid, expected_revision=active['revision'], action='suspend')
    assert int(stopped['suspended']) == 1
    stats = call('invoice_template_analysis', thirdparty_id=party)
    assert stats['mrr_ht'] == stats['arr_ht'] == stats['models_included'] == 0, stats
    assert 'monthly_gross_margin' not in stats
    generation(tid, cid, False)
    # Le dernier passage doit couvrir une période intégrale jusqu'à sa veille d'anniversaire.
    call('contract_amend_service', **amend, end=f'{year}-12-31', expected_total_ttc=300)
    aligned = dict(schedule, next_date=f'{year}-01-01', months=1, max_runs=12, expected_revision=stopped['revision'])
    for change in (dict(max_runs=0), dict(max_runs=13), dict(next_date=f'{year}-01-02')):
        call('invoice_template_schedule', **dict(aligned, **change), reject=True)
    bounded = call('invoice_template_schedule', **aligned)
    assert int(bounded['nb_gen_max']) == 12 and int(bounded['suspended']) == 1
    call('contract_service', **target, line_id=line, date=today, action='stop')
    call('invoice_template_schedule', id=tid, expected_revision=bounded['revision'], action='resume', reject=True)
    assert int(call('invoice_template_list', id=tid)['suspended']) == 1
    assert float(call('invoice_get', id=bill['id'])['total_ttc']) == 120
    # Une facture portant déjà sur le mois du premier passage ne doit pas servir à le doubler.
    another = call('contract_create', thirdparty_id=party, description='Suivi', start=today,
                   unit_price_ht=100, vat_rate=20)
    other = int(another['id'])
    record = call('contract_get', id=other)
    service = int(record['lines']['rows'][0]['id'])
    ref = call('contract_validate', id=other, expected_ref=record['ref'], expected_total_ttc=120)['ref']
    call('contract_service', id=other, expected_ref=ref, line_id=service, date=today, action='activate')
    period = dict(contract_id=other, expected_ref=ref, line_ids=[service], start=f'{year}-01-01', end=f'{year}-01-31')
    preview = call('contract_billing_preview', **period)
    partial = call('invoice_from_services', **period, expected_revision=preview['revision'], expected_total_ttc=120)
    source = call('invoice_get', id=partial['id'])
    overlap = dict(create, invoice_id=partial['id'], expected_revision=source['review']['revision'],
                   expected_ref=source['ref'], title='Relais ' + token)
    call('invoice_template_create', **overlap, reject=True)
    followup = call('invoice_template_create', **dict(overlap, next_date=f'{year}-02-01'))
    assert int(followup['suspended']) == 1
    # Ajout d'une prestation, arrêt de l'ancienne puis reprise sur la seule prestation restante.
    fid = int(followup['id'])
    contract_ref = dict(id=other, expected_ref=ref)
    added = call('contract_add_service', **contract_ref, expected_revision=call('contract_get', id=other)['revision'],
                 expected_total_ttc=180, description='Supervision', unit_price_ht=50, vat_rate=20, quantity=1, start=today)
    new_line = added['line_id']
    selection = dict(id=fid, expected_revision=followup['revision'], contract_line_id=new_line, action='add', expected_total_ttc=180)
    for change in (dict(), dict(contract_line_id=line), dict(action='remove', contract_line_id=service, expected_total_ttc=0)):
        call('invoice_template_service', **dict(selection, **change), reject=True)
    call('contract_service', **contract_ref, line_id=new_line, date=today, action='activate')
    call('invoice_template_service', **dict(selection, expected_total_ttc=181), reject=True)
    pair = call('invoice_template_service', **selection)
    assert float(pair['total_ttc']) == 180 and pair['lines']['count'] == 2
    assert {int(x['fk_contract_line']) for x in pair['lines']['rows']} == {service, new_line}
    call('invoice_template_service', **dict(selection, expected_revision=pair['revision'], expected_total_ttc=240), reject=True)
    active_pair = call('invoice_template_schedule', id=fid, expected_revision=pair['revision'], action='resume')
    remove = dict(id=fid, expected_revision=active_pair['revision'], contract_line_id=service, action='remove', expected_total_ttc=60)
    call('invoice_template_service', **remove, reject=True)
    pause = call('invoice_template_schedule', id=fid, expected_revision=active_pair['revision'], action='suspend')
    call('contract_service', **contract_ref, line_id=service, date=today, action='stop')
    call('invoice_template_schedule', id=fid, expected_revision=pause['revision'], action='resume', reject=True)
    remove['expected_revision'] = pause['revision']
    call('invoice_template_service', **dict(remove, expected_total_ttc=61), reject=True)
    remaining = call('invoice_template_service', **remove)
    assert float(remaining['total_ttc']) == 60 and remaining['lines']['count'] == 1
    assert int(remaining['lines']['rows'][0]['fk_contract_line']) == new_line
    call('invoice_template_service', **dict(selection, contract_line_id=service, expected_revision=remaining['revision']), reject=True)
    resumed = call('invoice_template_schedule', id=fid, expected_revision=remaining['revision'], action='resume')
    generation(fid, other, True, months=1, ttc=60)
    assert float(call('invoice_get', id=partial['id'])['total_ttc']) == 120
    call('invoice_template_schedule', id=fid, expected_revision=resumed['revision'], action='suspend')
    print('Modèle, lien, calendrier, prix, suspension, reprise et génération native sans doublon vérifiés.')


if __name__ == '__main__':
    exercise()
