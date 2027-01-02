"""Tester les règles de confirmation sur une démo locale jetable en écriture, sans envoi."""
import os

from approval_test import browser, decide, required
from integration import args, call, invalid_call, rpc, today, token
from oauth_test import field

PAGE = "/custom/mcpserver/admin/confirmations.php"
SETUP = "/custom/mcpserver/admin/setup.php?tab=settings"
QUOTE = "sales_validate.proposal"


def write(tool, **values):
    if args.compact:
        tool, values = "dolibarr_write", dict(name=tool, arguments=values)
    return rpc("tools/call", name=tool, arguments=values)


def main():
    if not args.write_demo or os.getenv("MCPSERVER_DEMO") != "1":
        raise SystemExit("Démo jetable locale et --write-demo requis.")
    os.environ.pop("MCP_DEMO_APPROVALS", None)
    web = browser()
    info = call("server_info")
    assert info["user_id"] == 1 and info["entity"] == 1 and info["compact"] == args.compact
    assert info["profiles"]["entity"] == "custom" and not info["read_only"] and not info["email_enabled"]
    page = web.page(PAGE + "?target=entity")
    assert 'id="login"' in page
    web.request(PAGE + "?target=entity", web=True, form=dict(token=field(page, "token"), actionlogin="login",
                loginfunction="loginfunction", username="admin", password="admin"))

    def rule(operation, mode, target="entity", amount="", status=303):
        page = web.page(PAGE + "?target=entity")
        assert 'name="operation"' in page and QUOTE in page
        form = dict(token="invalide" if status == 403 else field(page, "token"),
                    target=target, operation=operation, mode=mode, amount=amount)
        if target == "user":
            form["uid"] = 1
        web.request(PAGE + "?tab=confirmations", web=True, form=form, status=(status,))

    def check_basis(operation, params, basis, required):
        data = call("dolibarr_preview", operation=operation, parameters=params)
        assert data["approval_basis"] == basis and data["approval_reason"], data
        assert data["requires_web_approval"] is required and data["executed"] is False
        assert "MCPSERVER_" not in data["approval_reason"]
        return data["approval_reason"]

    create = "thirdparty_create"
    check_basis(create, {"name": token}, "default_direct", False)
    rule(create, "block", status=403)
    rule(create, "limit", amount="100", status=400)
    rule(QUOTE, "limit", amount="-1", status=400)
    rule(QUOTE, "limit", amount="", status=400)
    rule(QUOTE, "direct", amount="100", status=400)
    rule("sales_validate", "direct", status=400)
    rule(QUOTE, "direct", target="profile_unknown", status=400)
    rule("thirdparty_get", "block", status=400)
    party = call(create, name="Seuil " + token, client=1)["id"]

    # Une création directe devient soumise à accord, même si un compte demande un accès direct.
    label = "Conflit " + token
    rule(create, "web", "profile_custom")
    rule(create, "direct", "user")
    check_basis(create, {"name": label}, "configured_web", True)
    request = required(write(create, name=label))
    assert request and call("thirdparty_list", query=label)["count"] == 0
    decide(request, "approve", expected=label)
    rule(create, "block", "API")
    # Même un accord déjà donné n'autorise pas une opération désormais interdite.
    if args.compact:
        search = rpc("tools/call", name="dolibarr_search", arguments={"query": create})
        assert search["structuredContent"]["tools"] == []
        assert rpc("tools/call", name="dolibarr_describe", arguments={"name": create})["isError"]
        assert write(create, name=label)["isError"]
    else:
        assert create not in {tool["name"] for tool in rpc("tools/list")["tools"]}
        invalid_call(create, name=label)
    assert call("thirdparty_list", query=label)["count"] == 0
    for target in ("API", "user", "profile_custom"):
        rule(create, "inherit", target)
    other = call(create, name="Direct " + token)
    delete = dict(id=other["id"], confirm_name="Direct " + token)
    rule("thirdparty_delete", "direct", "user")
    check_basis("thirdparty_delete", delete, "configured_direct", False)
    assert call("thirdparty_delete", **delete)["deleted"]
    rule("thirdparty_delete", "inherit", "user")

    def draft(kind):
        doc = call(kind + "_create", thirdparty_id=party)["id"]
        call(kind + "_add_line", id=doc, description="Service", quantity=1, unit_price_ht=100, vat_rate=20)
        data = call(kind + "_get", id=doc)
        assert data["status"] == 0 and float(data["total_ttc"]) == 120
        return dict(kind=kind, id=doc, expected_ref=data["ref"], expected_total_ttc=120)

    # La limite inclut le seuil exact. Le plafond bloquant reste prioritaire.
    rule(QUOTE, "limit", amount="120,00")
    page = web.page(PAGE + "?target=entity&q=devis")
    assert 'value="limit" selected' in page and 'value="120.00"' in page
    exact = draft("proposal")
    check_basis("sales_validate", exact, "within_threshold", False)
    try:
        web.submit(SETUP, action="setlimits", MCPSERVER_MAX_DOCUMENT="119,99", MCPSERVER_MAX_PAYMENT="")
        rejected = write("sales_validate", **exact)
        assert rejected["isError"] and "Plafond dépassé" in rejected["content"][0]["text"]
        assert call("proposal_get", id=exact["id"])["status"] == 0
    finally:
        web.submit(SETUP, action="setlimits", MCPSERVER_MAX_DOCUMENT="", MCPSERVER_MAX_PAYMENT="")
    validated = call("sales_validate", **exact)
    assert validated["validated"]
    # Le seuil du classement ne s’applique qu’à une acceptation, jamais à un refus.
    rule("proposal_close", "limit", amount="120")
    close = dict(id=exact["id"], expected_ref=validated["ref"], expected_total_ttc=120, reason="Réponse " + token)
    check_basis("proposal_close", dict(close, decision="refused"), "amount_unavailable", True)
    assert required(write("proposal_close", decision="refused", **close))
    assert call("proposal_close", decision="accepted", **close)["decision"] == "accepted"
    rule("proposal_close", "inherit")
    invoice = draft("invoice")
    assert "par défaut" in check_basis("sales_validate", invoice, "default_web", True)
    assert required(write("sales_validate", **invoice))
    assert call("invoice_get", id=invoice["id"])["status"] == 0

    # La clé impose un seuil plus bas que l'entité. Un faux montant ne valide rien.
    rule(QUOTE, "limit", "API", "119.99")
    above = draft("proposal")
    check_basis("sales_validate", above, "above_threshold", True)
    low = write("sales_validate", **dict(above, expected_total_ttc=100))
    assert low["isError"] and not required(low)
    request = required(write("sales_validate", **above))
    assert request and call("proposal_get", id=above["id"])["status"] == 0
    decide(request, "approve", expected=above["expected_ref"])
    assert call("sales_validate", **above)["validated"]
    rule(QUOTE, "inherit", "API")
    rule(QUOTE, "inherit")
    assert required(write("sales_validate", **draft("proposal")))
    # Un paiement réparti entre deux factures est contrôlé sur son total.
    rule("sales_validate.invoice", "limit", amount="120")
    parts = []
    for doc in (invoice, draft("invoice")):
        result = call("sales_validate", **doc)
        parts.append(dict(invoice_id=doc["id"], expected_ref=result["ref"], expected_balance=120, amount=10))
    rule("sales_validate.invoice", "inherit")
    bank, = [a for a in call("bank_account_list", query="LOCALTEST")["rows"] if a["ref"] == "LOCALTEST"]
    rule("invoice_record_payment", "limit", amount="20")
    payment = dict(account_id=int(bank["id"]), date=today, mode="VIR", confirm=True,
                   allocations=parts, bank_reference="MCP25-" + token)
    parts[0]["amount"] = 10.01
    assert required(write("invoice_record_payment", expected_total=20.01, **payment))
    low = write("invoice_record_payment", expected_total=20, **payment)
    assert low["isError"] and not required(low)
    for row in parts:
        assert call("invoice_payment_list", invoice_id=row["invoice_id"])["count"] == 0
    parts[0]["amount"] = 10
    assert call("invoice_record_payment", expected_total=20, **payment)["payment_id"] > 0
    for row in parts:
        assert float(call("invoice_get", id=row["invoice_id"])["remaining_balance"]) == 110
    rule("invoice_record_payment", "inherit")
    print("Règles par profil, compte, clé et entité, interdiction, accord, accès direct, seuil TTC et plafond vérifiés.")


if __name__ == "__main__":
    main()
