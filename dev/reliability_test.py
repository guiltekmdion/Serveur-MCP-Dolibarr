"""Recette 2.7 sur une démo locale neuve, profil complet, réglages commerciaux par défaut."""
import os
import subprocess

from approval_test import browser, decide, required
from confirmations_test import PAGE as CONFIRMATIONS, write
from integration import args, call, invoke, rpc, token
from oauth_test import field

SETUP = "/custom/mcpserver/admin/setup.php?tab=settings"


def selection(tool, query, status, count, more=False, **page):
    result = call(tool, query=query, **page)
    assert result["count"] == len(result["rows"]) == count, result
    assert result["selection"]["status"] == status, result
    assert result["selection"]["has_more"] is more, result
    return result["rows"]


def validation(doc):
    return dict(kind="proposal", id=doc["id"], expected_ref=doc["ref"],
                expected_total_ttc=float(doc["total_ttc"]), expected_revision=doc["review"]["revision"])


def rejected(tool, reason, **values):
    result = invoke(tool, reject=True, **values)
    assert reason in result["content"][0]["text"].lower(), (tool, result)


def approvals():
    # Avec accès à la démo, vérifier aussi les demandes qui ne seraient pas renvoyées au client.
    if not os.getenv("MCP_DEMO_HTDOCS"):
        return None
    fixture = r"""
    if (PHP_SAPI !== 'cli' || getenv('MCPSERVER_DEMO') !== '1') exit(1);
    define('NOSESSION', '1');
    require getenv('MCP_DEMO_HTDOCS').'/master.inc.php';
    if (!empty($dolibarr_main_prod) || $dolibarr_main_db_host !== '127.0.0.1' || (int) $conf->entity !== 1
        || !getDolGlobalInt('MAIN_DISABLE_ALL_MAILS') || $user->fetch(1) <= 0 || $user->api_key !== 'demo-mcp-key-123') exit(2);
    $files = glob(DOL_DATA_ROOT.'/mcpserver/approvals/1/1/*.json');
    if ($files === false) exit(3);
    echo json_encode(array_map('basename', $files), JSON_THROW_ON_ERROR);
    """
    return subprocess.check_output(["php", "-r", fixture])


def preview(operation, parameters, *, web_approval=False, reject=False):
    # Appel brut pour ne jamais déclencher l’accord automatique des autres recettes.
    name, values = "dolibarr_preview", dict(operation=operation, parameters=parameters)
    if args.compact:
        name, values = "dolibarr_read", dict(name=name, arguments=values)
    result = rpc("tools/call", name=name, arguments=values)
    assert not required(result) and bool(result.get("isError")) == reject, result
    if not reject:
        data = result["structuredContent"]
        assert data["operation"] == operation and data["executed"] is False, data
        assert data["requires_web_approval"] is web_approval and data["effect"] and data["next"], data
        return data


def rule(web, operation, mode):
    page = web.page(CONFIRMATIONS + "?target=API")
    form = dict(token=field(page, "token"), target="API", operation=operation, mode=mode)
    web.request(CONFIRMATIONS, web=True, form=form, status=(303,))


def preview_permissions(web, first):

    before = approvals()
    create = dict(name=first, client=1)
    preview("thirdparty_create", create)
    for invalid in [dict(client=1), dict(name=first, client="non"), dict(name=first, unexpected=True)]:
        preview("thirdparty_create", invalid, reject=True)
    preview("thirdparty_list", dict(query=first), reject=True)
    preview("dolibarr_preview", dict(operation="thirdparty_create", parameters=create), reject=True)
    preview("proposal_reminder_send", dict(id=1, confirm_ref=token, confirm_email="client@example.invalid"), reject=True)
    try:
        rule(web, "thirdparty_create", "web")
        preview("thirdparty_create", create, web_approval=True)
        rule(web, "thirdparty_create", "block")
        preview("thirdparty_create", create, reject=True)
    finally:
        rule(web, "thirdparty_create", "inherit")
    assert approvals() == before
    selection("thirdparty_list", first, "none", 0)


def preview_amounts():
    first = dict(invoice_id=1, expected_ref="SECRET", expected_balance=30, amount=20)
    last = dict(invoice_id=2, expected_ref="SECRET", expected_balance=20, amount=20)
    payment = dict(allocations=[first, last], expected_total=40, account_id=1, mode="VIR",
                   date="2027-01-02", bank_reference="SECRET")
    before = approvals()
    plan = preview("invoice_record_payment", payment, web_approval=True)
    assert "SECRET" not in str(plan) and plan["amount_check"]["amount"] == 40
    assert [row["remaining_balance"] for row in plan["requested"]["allocations"]] == [10, 0]
    for changes in (dict(allocations=[first, first]), dict(expected_total=41),
                    dict(allocations=[first, dict(last, amount=21)], expected_total=41)):
        preview("invoice_record_payment", payment | changes, reject=True)
    stock = dict(product_id=1, warehouse_id=2, quantity=-5, label="SECRET", confirm_ref="SECRET")
    result = preview("stock_movement_create", stock, web_approval=True)
    assert "SECRET" not in str(result) and result["requested"]["quantity"] == -5
    shipment = preview("shipment_create", dict(order_id=2, warehouse_id=2))
    assert shipment["requested"]["all_remaining"]
    assert approvals() == before


def strict_choices(web, first, party, other, second_party, item, ref, line):
    # L’assistant a choisi une fiche plausible et copié son code, sans accord humain.
    create = dict(thirdparty_id=party, expected_customer=first)
    second_code = call("thirdparty_list", query=other)["rows"][0]["customer_code"]
    wrong = dict(thirdparty_id=second_party, expected_customer=second_code)
    rule(web, "proposal_create", "direct")
    try:
        before = approvals()
        for choice in [wrong, create]:
            plan = preview("proposal_create", choice, web_approval=True)
            assert plan["approval_basis"] == "strict_selection" and "strict" in plan["approval_reason"]
            assert "client" in plan["selection_warning"]
        assert approvals() == before
        request = required(write("proposal_create", **wrong))
        assert request and call("proposal_list", thirdparty_id=second_party)["count"] == 0
        decide(request, "deny", expected=other)
        assert "MCP_APPROVAL_DENIED" in str(write("proposal_create", **wrong))
        assert call("proposal_list", thirdparty_id=second_party)["count"] == 0
        pending = required(write("proposal_create", **create))
        assert pending and pending != request
        decide(pending, "approve", expected=first)
        # Changer un paramètre ne peut pas réutiliser cette décision.
        changed = required(write("proposal_create", valid_days=42, **create))
        assert changed and changed != pending
        doc = write("proposal_create", **create)["structuredContent"]["id"]
        assert required(write("proposal_create", **create))
        assert call("proposal_get", id=doc)["thirdparty_id"] == party
    finally:
        rule(web, "proposal_create", "inherit")

    add = dict(line, id=doc, expected_product_ref=ref)
    assert preview("proposal_add_line", add, web_approval=True)["selection_warning"]
    pending = required(write("proposal_add_line", **add))
    assert pending and not call("proposal_get", id=doc)["lines"]
    decide(pending, "approve", expected=ref)
    assert not write("proposal_add_line", **add).get("isError")
    assert required(write("proposal_add_line", **add))
    added, = call("proposal_get", id=doc)["lines"]
    assert added["product_id"] == item

    # Conserver le parcours direct des fiches sans ambiguïté.
    single = "Unique" + token
    unique = call("thirdparty_create", name=single, client=1)["id"]
    choice = dict(thirdparty_id=unique, expected_customer=single)
    assert "selection_warning" not in preview("proposal_create", choice)
    free = write("proposal_create", **choice)["structuredContent"]["id"]
    assert free > 0 and "price_context" not in call("proposal_get", id=free)
    values = dict(description="Assistance", quantity=1, unit_price_ht=100, vat_rate=20)
    assert "selection_warning" not in preview("proposal_add_line", dict(id=free, **values))
    assert not write("proposal_add_line", id=free, **values).get("isError")
    draft = call("proposal_get", id=free)
    assert draft["lines"][0]["product_id"] == 0 and float(draft["lines"][0]["unit_price_ht"]) == 100
    assert "product_id = 0" in draft["price_context"] and "aucun article" in draft["price_context"]
    # L’assistant a gardé le dernier brouillon créé au lieu du numéro demandé.
    recent = call("proposal_create", **choice)["id"]
    recent_ref = call("proposal_get", id=recent)["ref"]
    wrong = dict(id=recent, **values)
    assert "brouillons" in preview("proposal_add_line", wrong, web_approval=True)["selection_warning"]
    pending = required(write("proposal_add_line", **wrong))
    assert pending and not call("proposal_get", id=recent)["lines"]
    decide(pending, "deny", expected=recent_ref)
    assert "MCP_APPROVAL_DENIED" in str(write("proposal_add_line", **wrong))
    target = dict(id=free, **values)
    pending = required(write("proposal_add_line", **target))
    assert pending
    decide(pending, "approve", expected=draft["ref"])
    assert not write("proposal_add_line", **target).get("isError")
    assert len(call("proposal_get", id=free)["lines"]) == 2 and not call("proposal_get", id=recent)["lines"]


def validate_once(doc):
    name, values = "sales_validate", validation(doc)
    if args.compact:
        name, values = "dolibarr_write", dict(name=name, arguments=values)
    return rpc("tools/call", name=name, arguments=values)


def agree(doc):
    # L’accord est donné avant la dernière vérification, jamais simulé côté serveur.
    result = validate_once(doc)
    request = required(result)
    assert request, result
    decide(request, "approve", expected=doc["ref"])


def edit(doc, **changes):
    line, = doc["lines"]
    call("sales_update_line", kind="proposal", id=doc["id"], line_id=line["id"],
         revision=line["revision"], expected_ref=doc["ref"], expected_total_ttc=float(doc["total_ttc"]), **changes)
    return call("proposal_get", id=doc["id"])


def main():
    if not args.write_demo or args.host or os.getenv("MCPSERVER_DEMO") != "1":
        raise SystemExit("Démo jetable locale avec MCPSERVER_DEMO=1 et --write-demo requise.")
    web = browser()
    info = call("server_info")
    assert info["user_id"] == 1 and info["entity"] == 1 and info["compact"] == args.compact
    assert info["profiles"]["entity"] == "custom" and not info["read_only"] and not info["email_enabled"]
    os.environ["MCP_DEMO_APPROVALS"] = "1"
    page = web.page(SETUP)
    assert 'id="login"' in page
    web.request(SETUP, web=True, form=dict(token=field(page, "token"), actionlogin="login",
                loginfunction="loginfunction", username="admin", password="admin"))

    def settings(strict, discount="", loss=False):
        web.submit(SETUP, action="setsalesguard", MCPSERVER_STRICT_SALES=str(int(strict)),
                   MCPSERVER_BLOCK_LOSS=str(int(loss)), MCPSERVER_MAX_DISCOUNT=discount)

    base = "Atelier " + token
    first, other = base + " Nord", base + " Sud"
    selection("thirdparty_list", base, "none", 0)
    preview_permissions(web, first)
    preview_amounts()
    party = call("thirdparty_create", name=first, client=1)["id"]
    second_party = call("thirdparty_create", name=other, client=1)["id"]
    selection("thirdparty_list", base, "ambiguous", 1, True, limit=1)
    selection("thirdparty_list", base, "ambiguous", 1, offset=1)
    selection("thirdparty_list", base, "incomplete", 0, offset=2)
    assert selection("thirdparty_list", first, "single", 1)[0]["id"] == party

    label, ref, second = "Capteur " + token, "A-" + token, "B-" + token
    item = call("product_create", ref=ref, label=label, price_ht=100, vat_rate=20)["id"]
    call("product_create", ref=second, label=label, price_ht=100, vat_rate=20)
    selection("product_list", label, "ambiguous", 1, True, limit=1)
    assert {row["ref"] for row in selection("product_list", label, "ambiguous", 2)} == {ref, second}
    assert int(selection("product_list", ref, "single", 1)[0]["id"]) == item

    # Les homonymes exigent une référence même si le contrôle strict est désactivé.
    quote = call("proposal_create", thirdparty_id=party)["id"]
    line = dict(description=label, quantity=1, product_id=item, unit_price_ht=100, vat_rate=20)
    rejected("proposal_add_line", "expected_product_ref", id=quote, **line)
    assert not call("proposal_get", id=quote)["lines"]
    unique = call("product_create", ref="C-" + token, label="Module " + token, price_ht=100, vat_rate=20)["id"]
    try:
        settings(True, "15,00")
        assert call("server_info")["sales_strict"]
        # Une saisie invalide ne doit écraser aucun des trois réglages.
        settings(False, "100.01", True)
        assert call("server_info")["sales_strict"]
        strict_choices(web, first, party, other, second_party, item, ref, line)
        for kind in ("proposal", "order", "invoice"):
            before = call(kind + "_list", thirdparty_id=party)["count"]
            rejected(kind + "_create", "expected_customer", thirdparty_id=party)
            rejected(kind + "_create", "expected_customer", thirdparty_id=party, expected_customer=other)
            assert call(kind + "_list", thirdparty_id=party)["count"] == before
            doc = call(kind + "_create", thirdparty_id=party, expected_customer=first)["id"]
            rejected(kind + "_add_line", "expected_product_ref", id=doc, product_id=unique, description="Module", quantity=1)
            rejected(kind + "_add_line", "expected_product_ref", id=doc, expected_product_ref=second, **line)
            assert not call(kind + "_get", id=doc)["lines"]
            call(kind + "_add_line", id=doc, expected_product_ref=ref, **line)
            state = call(kind + "_get", id=doc)
            assert "avant remise" in state["price_context"] and "vérifié séparément" in state["price_context"]
            assert state["status"] == 0 and state["thirdparty_id"] == party
            assert len(state["lines"]) == 1 and state["lines"][0]["product_id"] == item
            assert float(state["total_ttc"]) == 120
            assert state["review"]["revision"] and not state["review"]["blocking"]
            assert isinstance(state["review"]["warnings"], list)
            if kind == "proposal":
                initial = state

        # Même référence et même TTC, mais la ligne est corrigée entre accord et exécution.
        missing = validation(initial)
        del missing["expected_revision"]
        rejected("sales_validate", "révision", **missing)
        agree(initial)
        changed = edit(initial, description="Libellé corrigé")
        assert changed["ref"] == initial["ref"] and changed["total_ttc"] == initial["total_ttc"]
        assert changed["lines"][0]["description"] == "Libellé corrigé"
        assert changed["review"]["revision"] != initial["review"]["revision"]
        preview("sales_validate", validation(initial), reject=True)
        rejected("sales_validate", "modifié", **validation(initial))
        assert call("proposal_get", id=initial["id"])["status"] == 0

        # Dépasser le seuil d’un centième de point reste interdit après accord web.
        excessive = edit(changed, discount_percent=15.01)
        assert "remise" in str(excessive["review"]["blocking"]).lower(), excessive["review"]
        preview("sales_validate", validation(excessive), reject=True)
        agree(excessive)
        rejected("sales_validate", "remise", **validation(excessive))
        assert call("proposal_get", id=initial["id"])["status"] == 0
        corrected = edit(excessive, discount_percent=15)
        assert not corrected["review"]["blocking"] and float(corrected["total_ttc"]) == 102
        # Le coût est autorisé sur la démo complète. Un TTC stable ne suffit pas.
        loss = edit(corrected, cost_price_ht=86)
        assert "coût" in str(loss["review"]["warnings"]) and not loss["review"]["blocking"]
        settings(True, "15", True)
        loss = call("proposal_get", id=initial["id"])
        assert "coût" in str(loss["review"]["blocking"]) and loss["review"]["revision"] != corrected["review"]["revision"]
        preview("sales_validate", validation(loss), reject=True)
        agree(loss)
        rejected("sales_validate", "coût", **validation(loss))
        assert call("proposal_get", id=initial["id"])["status"] == 0
        corrected = edit(loss, cost_price_ht=85)
        assert not corrected["review"]["blocking"] and float(corrected["total_ttc"]) == 102
        agree(corrected)
        before = approvals()
        # La révision reste obligatoire même quand l'accord web est désactivé.
        params = validation(corrected)
        baseline = preview("sales_validate", params, web_approval=True)
        assert baseline["approval_basis"] == "default_web"
        assert "par défaut" in baseline["approval_reason"] and "révision" in baseline["approval_reason"]
        try:
            rule(web, "sales_validate.proposal", "direct")
            direct = preview("sales_validate", params)
            assert direct["approval_basis"] == "configured_direct" and "révision" in direct["approval_reason"]
            preview("sales_validate", {k: v for k, v in params.items() if k != "expected_revision"}, reject=True)
        finally:
            rule(web, "sales_validate.proposal", "inherit")
        document = baseline["document"]
        assert document["ref"] == corrected["ref"] and document["thirdparty_id"] == party
        assert float(document["total_ttc"]) == 102 and document["line_count"] == 1
        assert document["review"]["revision"] == corrected["review"]["revision"]
        assert approvals() == before and call("proposal_get", id=initial["id"]) == corrected
        # L’accord doit rester utilisable au premier appel réel, sans seconde décision.
        result = validate_once(corrected)
        assert not result.get("isError") and result["structuredContent"]["validated"], result
        assert call("proposal_get", id=initial["id"])["status"] == 1
    finally:
        settings(False)
    print("Sélections sous accord unique, accès direct sans ambiguïté, aperçus financiers et stock, révisions et marges vérifiés.")


if __name__ == "__main__":
    main()
