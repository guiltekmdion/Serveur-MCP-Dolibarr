"""Recette complète des parcours métier et de la concurrence sur la démo MariaDB jetable. Voir docs/V115.md."""
import json
import os
from pathlib import Path
import re
import runpy
import subprocess
import uuid

import integration as api

here = Path(__file__).resolve().parent


def run(suite):
    api.token = uuid.uuid4().hex[:10]
    runpy.run_path(str(here / (suite + '.py')), run_name='__main__')


def main():
    if not api.args.write_demo or not os.getenv('MCP_DEMO_HTDOCS') or not os.getenv('DEMO_APPROVER_ID'):
        raise SystemExit('Démo locale requise avec les données de recette. Voir docs/V115.md.')
    if os.getenv('MCP_PRODUCT_FIXTURES'):
        raise SystemExit('Retirer MCP_PRODUCT_FIXTURES avant de démarrer la recette complète.')
    os.environ['H'] = os.environ['MCP_DEMO_HTDOCS']
    os.environ['DEMO_MARGINS'] = '1'
    report, api.args.report = api.args.report, False
    run('coverage_test')
    run('write_guard_test')
    run('concurrency_test')
    run('stock_policy_test')
    for version in range(8, 16):
        run(f'v1{version}_test')
    for suite in ('contract_life_test', 'contract_billing_test', 'recurring_test', 'contract_conversion_test'):
        run(suite)
    # Les modes tarifaires de cette base jetable sont modifiés en fin de parcours.
    for mode in ('quantity', 'segment', 'customer'):
        fixture = subprocess.check_output(['php', str(here / 'v113_fixtures.php'), '--write-demo', mode], text=True)
        os.environ.update(MCP_PRODUCT_ID=fixture.strip(), MCP_PRODUCT_FIXTURES=mode)
        run('v113_test')
    docs = (here.parent / 'docs' / 'CATALOGUE.md').read_text(encoding='utf-8')
    expected = set(re.findall(r'^\| `([a-z_0-9]+)` \|', docs, re.M)) - {'proposal_reminder_send', 'contract_email_send'}
    assert expected and set(api.tested) == expected, sorted(expected ^ set(api.tested))
    print(f'{len(expected)} opérations distinctes, {sum(api.tested.values())} appels réussis et {sum(api.rejected.values())} refus attendus comptabilisés.')
    if report:
        print(json.dumps({'success': api.tested, 'rejected': api.rejected}, sort_keys=True))


if __name__ == '__main__':
    main()
