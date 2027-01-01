"""Recette HTTP isolée. Modifie puis restaure les deux plafonds de l’entité 1 de la démo locale."""
import json
import os
import subprocess

CONFIG = r"""
if (PHP_SAPI !== 'cli' || getenv('MCPSERVER_DEMO') !== '1' || !getenv('MCP_DEMO_HTDOCS')) exit(1);
define('NOSESSION', '1');
require getenv('MCP_DEMO_HTDOCS').'/master.inc.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
$party = new Societe($db);
if (!empty($dolibarr_main_prod) || $dolibarr_main_db_host !== '127.0.0.1' || (int) $conf->entity !== 1
    || !getDolGlobalInt('MAIN_DISABLE_ALL_MAILS') || $user->fetch(1) <= 0 || $user->api_key !== 'demo-mcp-key-123'
    || $party->fetch((int) $argv[1]) <= 0 || $party->name !== 'Plafonds '.$argv[2]) {
    throw new RuntimeException('Démo locale requise avec le tiers de la recette.');
}
$values = json_decode($argv[3], true, 8, JSON_THROW_ON_ERROR);
$before = [];
$db->begin();
foreach (['MCPSERVER_MAX_DOCUMENT', 'MCPSERVER_MAX_PAYMENT'] as $i => $name) {
    $res = $db->query("SELECT value FROM ".MAIN_DB_PREFIX."const WHERE entity=1 AND name='".$name."'");
    if (!$res) throw new RuntimeException('Réglage inaccessible.');
    $before[] = $db->fetch_object($res)->value ?? null;
    if ($values !== null) {
        $ok = $values[$i] === null ? dolibarr_del_const($db, $name) : dolibarr_set_const($db, $name, $values[$i]);
        if ($ok < 0) {
            $db->rollback();
            throw new RuntimeException('Réglage de plafond refusé.');
        }
    }
}
$db->commit();
echo json_encode($before, JSON_THROW_ON_ERROR);
"""


def main():
    from integration import args, call, invoke, today, token

    if not args.write_demo or os.getenv("MCPSERVER_DEMO") != "1" or not os.getenv("MCP_DEMO_HTDOCS"):
        raise SystemExit("Démo jetable, MCPSERVER_DEMO=1, MCP_DEMO_HTDOCS et --write-demo requis.")
    info = call("server_info")
    if info["read_only"] or info["email_enabled"] or info["user_id"] != 1 or info["entity"] != 1:
        raise SystemExit("Démo locale en écriture, e-mails coupés, compte et entité de test requis.")
    party = call("thirdparty_create", name="Plafonds "+token, client=1, fournisseur=1)["id"]

    def settings(values=None):
        output = subprocess.check_output(["php", "-r", CONFIG, "--", str(party), token, json.dumps(values)])
        return json.loads(output)

    def blocked(tool, **params):
        reply = invoke(tool, reject=True, **params)
        assert "Plafond dépassé" in reply["content"][0]["text"], (tool, reply)

    original = settings()
    try:
        # Deux factures au seuil exact. Le premier essai échoue pour un centime TTC.
        from approval_test import browser, field
        web = browser()
        path = "/custom/mcpserver/admin/setup.php?tab=settings"
        page = web.page(path)
        if 'id="login"' in page:
            web.request(path, web=True, form=dict(token=field(page, 'token'), actionlogin='login',
                        loginfunction='loginfunction', username='admin', password='admin'))
        web.submit(path, action="setlimits", MCPSERVER_MAX_DOCUMENT="119,99", MCPSERVER_MAX_PAYMENT="0")
        assert settings() == ["119.99", "0"]
        web.submit(path, action="setlimits", MCPSERVER_MAX_DOCUMENT="999", MCPSERVER_MAX_PAYMENT="-1")
        assert settings() == ["119.99", "0"]
        web.submit(path, action="setlimits", MCPSERVER_MAX_DOCUMENT="119,99", MCPSERVER_MAX_PAYMENT="20")
        assert settings() == ["119.99", "20"]
        rows = []
        for i in range(2):
            doc = call("invoice_create", thirdparty_id=party)["id"]
            call("invoice_add_line", id=doc, description="Service", quantity=1, unit_price_ht=100, vat_rate=20)
            draft = call("invoice_get", id=doc)
            check = dict(kind="invoice", id=doc, expected_ref=draft["ref"], expected_total_ttc=120)
            if i == 0:
                blocked("sales_validate", **check)
                assert call("invoice_get", id=doc)["status"] == 0
                settings(["120", "20"])
            call("sales_validate", **check)
            inv = call("invoice_get", id=doc)
            rows.append(dict(invoice_id=doc, expected_ref=inv["ref"], expected_balance=120))

        bank, = [a for a in call("bank_account_list", query="LOCALTEST")["rows"] if a["ref"] == "LOCALTEST"]
        payment = dict(account_id=int(bank["id"]), date=today, bank_reference="LIM-"+token, confirm=True)
        blocked("invoice_record_transfer", **rows[0], **payment)
        allocations = [dict(rows[0], amount=10.01), dict(rows[1], amount=10)]
        blocked("invoice_record_payment", allocations=allocations, mode="VIR", expected_total=20.01, **payment)
        for row in rows:
            assert call("invoice_payment_list", invoice_id=row["invoice_id"])["count"] == 0
        allocations[0]["amount"] = 10
        call("invoice_record_payment", allocations=allocations, mode="VIR", expected_total=20, **payment)
        for row in rows:
            assert float(call("invoice_get", id=row["invoice_id"])["remaining_balance"]) == 110

        # L’activation n’a aucun montant fourni par l’appelant. Seul le contrôle
        # du contrat verrouillé peut empêcher l’engagement lorsque le seuil baisse.
        cid = call("contract_create", thirdparty_id=party, description="Support",
                   unit_price_ht=100, vat_rate=20, start=today)["id"]
        draft = call("contract_get", id=cid)
        contract = call("contract_validate", id=cid, expected_ref=draft["ref"], expected_total_ttc=120)
        service = dict(id=cid, expected_ref=contract["ref"], action="activate", date=today,
                       line_id=int(contract["lines"]["rows"][0]["id"]))
        from approval_test import browser, field
        web = browser()
        path = "/custom/mcpserver/admin/setup.php?tab=settings"
        page = web.page(path)
        if 'id="login"' in page:
            web.request(path, web=True, form=dict(token=field(page, 'token'), actionlogin='login',
                        loginfunction='loginfunction', username='admin', password='admin'))
        web.submit(path, action="setlimits", MCPSERVER_MAX_DOCUMENT="119,99", MCPSERVER_MAX_PAYMENT="0")
        assert settings() == ["119.99", "0"]
        web.submit(path, action="setlimits", MCPSERVER_MAX_DOCUMENT="999", MCPSERVER_MAX_PAYMENT="-1")
        assert settings() == ["119.99", "0"]
        web.submit(path, action="setlimits", MCPSERVER_MAX_DOCUMENT="119,99", MCPSERVER_MAX_PAYMENT="20")
        assert settings() == ["119.99", "20"]
        blocked("contract_service", **service)
        assert int(call("contract_get", id=cid)["lines"]["rows"][0]["status"]) == 0
        settings(["120", "20"])
        assert call("contract_service", **service)["line_status"] == 4

        # Une baisse de plafond entre validation et approbation autorise encore le refus.
        order = call("supplier_order_create", supplier_id=party, description="Transport",
                     quantity=2, unit_price_ht=50, vat_rate=20)["id"]
        draft = call("supplier_get", kind="order", id=order)
        valid = call("supplier_validate", kind="order", id=order, expected_ref=draft["ref"], expected_total_ttc=120)
        from approval_test import browser, field
        web = browser()
        path = "/custom/mcpserver/admin/setup.php?tab=settings"
        page = web.page(path)
        if 'id="login"' in page:
            web.request(path, web=True, form=dict(token=field(page, 'token'), actionlogin='login',
                        loginfunction='loginfunction', username='admin', password='admin'))
        web.submit(path, action="setlimits", MCPSERVER_MAX_DOCUMENT="119,99", MCPSERVER_MAX_PAYMENT="0")
        assert settings() == ["119.99", "0"]
        web.submit(path, action="setlimits", MCPSERVER_MAX_DOCUMENT="999", MCPSERVER_MAX_PAYMENT="-1")
        assert settings() == ["119.99", "0"]
        web.submit(path, action="setlimits", MCPSERVER_MAX_DOCUMENT="119,99", MCPSERVER_MAX_PAYMENT="20")
        assert settings() == ["119.99", "20"]
        check = dict(id=order, expected_ref=valid["ref"], expected_total_ttc=120)
        blocked("supplier_order_approve", **check)
        assert call("supplier_get", kind="order", id=order)["status"] == 1
        assert call("supplier_order_refuse", **check)["status"] == 9
    finally:
        settings(original)
        assert settings() == original
    print("Plafonds vérifiés sur validation, ventilation, activation de service, approbation et refus.")


if __name__ == "__main__":
    main()
