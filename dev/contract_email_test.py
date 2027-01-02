"""Tester l'envoi exclusivement avec le collecteur sendmail local de la démo, sans réseau."""
from email import policy
from email.parser import BytesParser
from hashlib import sha256
import os
from pathlib import Path
import subprocess
from integration import args, call, token, today


def exercise():
    if not args.write_demo or os.getenv('MCPSERVER_DEMO') != '1' or args.host or not os.getenv('R'):
        raise SystemExit('Démo locale requise')
    root = Path(os.environ['R'])
    out = root / 'captured'
    assert args.port == 8082 and not list(out.iterdir())
    assert subprocess.check_output(['php', '-r', 'echo ini_get("sendmail_path");'], text=True) == str(root / 'capture')
    assert subprocess.check_output(['qdb', '-Nse', "SELECT value FROM llx_const WHERE name='MAIN_MAIL_SENDMODE'"], text=True).strip() == 'mail'
    address = 'contrats@example.invalid'
    cid = call('contract_create', thirdparty_id=call('thirdparty_create', name='Contrat mail ' + token, email=address)['id'],
               description='Suivi', quantity=1, vat_rate=20, unit_price_ht=100, start=today)['id']
    draft = call('contract_get', id=cid)
    ref = call('contract_validate', id=cid, expected_ref=draft['ref'], expected_total_ttc=120)['ref']
    pdf = call('contract_pdf_build', id=cid, expected_ref=ref)
    preview = call('contract_email_preview', id=cid)
    assert preview['to'] == address and pdf['sha256'] == preview['sha256']
    req = dict(id=cid, expected_ref=ref, confirm_email=address, expected_sha256=pdf['sha256'])
    tool = 'contract_email_send'
    plan = call('dolibarr_preview', operation=tool, parameters=req)
    assert not plan['executed'] and plan['requires_web_approval']
    for bad in [dict(expected_ref='X'), dict(confirm_email='autre@example.invalid'), dict(expected_sha256='0' * 64)]:
        call(tool, **(req | bad), reject=True)
    file, = (root / 'documents').rglob(pdf['name'])
    source = file.read_bytes()
    try:
        file.write_bytes(source + b'altered')
        call(tool, **req, reject=True)
        call('contract_email_preview', id=cid, reject=True)
    finally:
        file.write_bytes(source)
    assert not list(out.iterdir())
    assert call(tool, **req)['sent']
    call(tool, **req, reject=True)
    path, = out.iterdir()
    msg = BytesParser(policy=policy.default).parsebytes(path.read_bytes())
    assert str(msg['To']) == address and str(msg['Subject']) == preview['subject']
    attachment, = msg.iter_attachments()
    assert attachment.get_content_type() == 'application/pdf' and attachment.get_filename() == pdf['name']
    assert sha256(attachment.get_payload(decode=True)).hexdigest() == preview['sha256']
    print('Contrat, accord, destinataire, empreinte, pièce jointe et anti-doublon vérifiés. Un seul courriel capturé localement.')


if __name__ == '__main__':
    exercise()
