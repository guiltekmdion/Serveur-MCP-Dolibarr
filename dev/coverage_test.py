"""Recette complète sur une démo locale jetable avec toutes les options sauf l’envoi.

    python3 dev/coverage_test.py --write-demo --report [--compact]

Préparer les données décrites dans demo/README.md, un adhérent avec cotisation
et un second utilisateur interne actif. Crée des pièces et mouvements fictifs.
Les suppressions visent uniquement les données créées par cette exécution.
"""
import hashlib
import json
import uuid

import documents_test
import finance_test
import integration
import inventory_test
import purchase_test
import sales_test
import shipment_billing_test
import shipment_test
import subtotals_test
from integration import args, call, rejected, rpc, tested, today


def references():
    period = {"from": today, "to": today}
    for tool, values in [("category_list", {"type": 0}), ("currency_list", {}),
                         ("holiday_list", period), ("accounting_entry_list", period)]:
        page = call(tool, **values, limit=1)
        assert page["count"] == len(page["rows"]) <= 1
        call(tool, **values, limit=0, reject=True)
    for tool in ["holiday_list", "accounting_entry_list", "invoice_totals"]:
        call(tool, **{"from": "2027-01-02", "to": "2027-01-01"}, reject=True)
    members = call("member_list", limit=1)["rows"]
    assert members, "Préparer un adhérent avec cotisation dans la démo"
    member_id = int(members[0]["id"])
    detail = call("member_get", id=member_id)
    assert detail["ref"] == members[0]["ref"]
    fees = call("subscription_list", member_id=member_id, limit=1)["rows"]
    assert fees and detail["latest_subscription"] == fees[0]
    call("member_get", id=0, reject=True)
    call("subscription_list", member_id=0, reject=True)


def deletions(token):
    create = dict(name="Suppression " + token)
    preview = call("dolibarr_preview", operation="thirdparty_create", parameters=create)
    assert preview["executed"] is False and preview["operation"] == "thirdparty_create"
    assert not call("thirdparty_list", query=create["name"])["rows"]
    party = call("thirdparty_create", **create)["id"]
    assert call("thirdparty_get", id=party)["name"] == "Suppression " + token
    if args.compact:
        integration.invalid_call("dolibarr_write", name="thirdparty_delete", arguments={"id": party})
    else:
        integration.invalid_call("thirdparty_delete", id=party)
    call("thirdparty_delete", id=party, confirm_name="Autre " + token, reject=True)
    assert call("thirdparty_get", id=party)["name"] == "Suppression " + token
    assert call("thirdparty_delete", id=party, confirm_name="Suppression " + token)["deleted"]
    call("thirdparty_get", id=party, reject=True)
    call("thirdparty_delete", id=party, confirm_name="Suppression " + token, reject=True)
    product = call("product_create", ref=token, label="Suppression", price_ht=1, vat_rate=20)["id"]
    call("product_delete", id=product, confirm_ref=token + "-autre", reject=True)
    assert int(call("product_list", query=token)["rows"][0]["id"]) == product
    assert call("product_delete", id=product, confirm_ref=token)["deleted_id"] == product
    assert not call("product_list", query=token)["rows"]
    warehouse = call("warehouse_create", ref="WH" + token)["id"]
    current = call("warehouse_get", id=warehouse)
    assert current["ref"] == "WH" + token and int(current["status"]) == 1
    offset = 0
    while True:
        page = call("warehouse_list", limit=100, offset=offset)
        if current in page["rows"]:
            break
        assert page["count"] == 100
        offset += 100


def project(party, token, user):
    users = call("user_list", limit=100)["rows"]
    other = next((int(u["id"]) for u in users if int(u["id"]) != user), None)
    assert other, "Préparer un deuxième utilisateur interne actif dans la démo"
    pid = call("project_create", title=token, thirdparty_id=party)["id"]
    assert int(call("project_list", thirdparty_id=party, status=0)["rows"][0]["id"]) == pid
    call("project_update", id=pid, description="Mis à jour " + token)
    assert call("project_get", id=pid)["description"] == "Mis à jour " + token
    call("project_assign", id=pid, user_id=0, reject=True)
    assert call("project_assign", id=pid, user_id=other)["user_id"] == other
    call("project_assign", id=pid, user_id=other, reject=True)
    call("project_status", id=pid, action="open")
    call("project_status", id=pid, action="close")
    call("project_update", id=pid, description="Échec attendu", reject=True)
    assert call("project_get", id=pid)["status"] == 2


def sales(party):
    period = {"from": today, "to": today, "thirdparty_id": party}
    for kind in ["proposal", "invoice"]:
        doc = call(kind + "_create", date=today, thirdparty_id=party)["id"]
        call(kind + "_add_line", id=doc, description="Service", quantity=2, unit_price_ht=15, vat_rate=20)
        draft = call(kind + "_get", id=doc)
        if kind == "proposal":
            call("proposal_reminder_preview", id=doc, reject=True)
        else:
            assert int(call("invoice_totals", **period)["document_count"]) == 0
        validated = call("sales_validate", kind=kind, id=doc, expected_ref=draft["ref"], expected_total_ttc=36)
        if kind == "proposal":
            reminder = call("proposal_reminder_preview", id=doc)
            assert reminder["to"] == "client@example.invalid"
            assert reminder["ref"] == validated["ref"] and validated["ref"] in reminder["subject"]
        else:
            total = call("invoice_totals", **period)
            assert int(total["document_count"]) == 1 and float(total["total_ttc"]) == 36


def disabled_email():
    # Nom masqué et paramètres invalides. Aucun appel éligible à l’envoi.
    tool = "proposal_reminder_send"
    params = {"id": 0, "confirm_ref": "", "confirm_email": ""}
    if args.compact:
        result = rpc("tools/call", name="dolibarr_write", arguments={"name": tool, "arguments": params})
        assert result["isError"]
    else:
        integration.invalid_call(tool, **params)
    rejected[tool] += 1


def main():
    if not args.write_demo:
        raise SystemExit("Une démo jetable et --write-demo sont nécessaires.")
    info = integration.smoke()
    assert not info["read_only"] and not info["email_enabled"]
    catalog = integration.catalog()
    # Profil historique de la 1.7. Les scénarios complémentaires sont dans dev/v1*_test.py.
    assert len(catalog) >= 105, "Activer tous les domaines de la démo, les sous-totaux et les deux options PDF"
    assert catalog["dolibarr_preview"]["annotations"]["readOnlyHint"] is True
    disabled_email()
    references()
    token = uuid.uuid4().hex[:10]
    deletions(token)
    party = call("thirdparty_create", name="Recette " + token, email="client@example.invalid")["id"]
    project(party, token, info["user_id"])
    sales(party)
    print("Référentiels, suppressions, projets, relance sans envoi et totaux vérifiés.")
    integration.business()
    for suite in [finance_test, shipment_billing_test, sales_test, purchase_test, shipment_test,
                  inventory_test, documents_test, subtotals_test]:
        integration.token = uuid.uuid4().hex[:10]
        suite.main()
    additions = {"shipment_close", "dolibarr_preview"}
    assert additions <= set(tested) <= set(catalog) and len(set(tested) - additions) == 103, sorted(set(tested) - set(catalog))
    mode = "compact" if args.compact else "standard"
    print(f"Mode {mode} — {len(tested)} opérations exercées, {sum(tested.values())} succès et {sum(rejected.values())} refus attendus.")
    if args.report:
        encoded = json.dumps(catalog, sort_keys=True, separators=(",", ":")).encode()
        print(json.dumps({"mode": mode, "catalog_sha256": hashlib.sha256(encoded).hexdigest(),
                          "success": tested, "rejected": rejected}, sort_keys=True))


if __name__ == "__main__":
    main()
