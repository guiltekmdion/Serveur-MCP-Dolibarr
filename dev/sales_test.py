"""Parcours de vente sur la démo locale uniquement. Les pièces validées sont conservées."""

from datetime import date, timedelta


def main():
    from integration import args, call, invalid_call, rejected, token

    if not args.write_demo:
        raise SystemExit("Une démo jetable et --write-demo sont nécessaires.")
    info = call("server_info")
    assert not info["read_only"] and not info["email_enabled"]
    party = call("thirdparty_create", name="Ventes " + token, client=1)["id"]
    warehouse = call("warehouse_create", ref="WH" + token)["id"]
    product = call("product_create", ref=token, label="Produit " + token, price_ht=10, vat_rate=20)["id"]
    call("stock_movement_create", product_id=product, warehouse_id=warehouse,
         quantity=6, label="Essai local", confirm_ref=token)

    def validate(kind, doc_id):
        draft = call(kind + "_get", id=doc_id)
        assert draft["status"] == 0 and float(draft["total_ht"]) == 60
        total = float(draft["total_ttc"])
        request = dict(kind=kind, id=doc_id, expected_ref=draft["ref"], expected_total_ttc=total)
        call("sales_validate", **dict(request, expected_ref="ERR"), reject=True)
        call("sales_validate", **dict(request, expected_total_ttc=total + 0.01), reject=True)
        outcome = call("sales_validate", **request)
        assert outcome["validated"] and outcome["status"] == 1 and outcome["validated_on"]
        assert outcome["ref"] != draft["ref"]
        result = call(kind + "_get", ref=outcome["ref"])
        assert result["id"] == doc_id and result["status"] == 1
        call("sales_validate", **dict(request, expected_ref=outcome["ref"]), reject=True)
        return result

    customer = dict(thirdparty_id=party)
    for invalid in [dict(valid_days=0), dict(valid_days=3651), dict(valid_until="2027-02-29"),
                    dict(date="2024-01-02", valid_until="2024-01-01"),
                    dict(valid_days=10, valid_until="2028-03-01")]:
        call("proposal_create", **customer, **invalid, reject=True)
    assert call("proposal_list", **customer)["count"] == 0

    # Un historique périmé reste consultable et modifiable tant qu'il est en brouillon.
    old = call("proposal_create", **customer, date="2024-02-28", valid_days=1)
    assert old["valid_until"] == "2024-02-29" and old["expired"] and not old["validated_on"]
    call("proposal_add_line", id=old["id"], quantity=1, description="Service", unit_price_ht=60, vat_rate=20)
    call("sales_validate", kind="proposal", id=old["id"], expected_ref=old["ref"], expected_total_ttc=72, reject=True)
    call("proposal_set_validity", id=old["id"], valid_until="2024-02-20", expected_ref=old["ref"], reject=True)
    call("proposal_set_validity", id=old["id"], valid_until="2029-01-01", expected_ref="ERR", reject=True)
    changed = call("proposal_set_validity", id=old["id"], valid_until="2030-01-01", expected_ref=old["ref"])
    assert changed["status"] == 0 and changed["valid_until"] == "2030-01-01"
    assert call("proposal_get", id=old["id"])["valid_until"] == changed["valid_until"]

    for decision, status in [("refused", 3), ("accepted", 2)]:
        if decision == "refused":
            created = call("proposal_create", **customer)
            today = date.fromisoformat(created["date"])
            assert date.fromisoformat(created["valid_until"]) > today
        else:
            # La date limite elle-même est incluse, indépendamment de l'heure du test.
            created = call("proposal_create", **customer, date=(today - timedelta(days=1)).isoformat(),
                           valid_until=today.isoformat())
        assert not created["expired"]
        proposal = created["id"]
        call("sales_validate", kind="proposal", id=proposal, expected_ref=created["ref"], expected_total_ttc=0, reject=True)
        call("proposal_add_line", id=proposal, quantity=6, description="Article", product_id=product)
        call("proposal_close", id=proposal, decision=decision, expected_ref=created["ref"], expected_total_ttc=72, reject=True)
        validated = validate("proposal", proposal)
        assert validated["valid_until"] == created["valid_until"] and not validated["accepted_on"]
        call("proposal_set_validity", id=proposal, valid_until=(today + timedelta(days=60)).isoformat(),
             expected_ref=validated["ref"], reject=True)
        request = dict(id=proposal, decision=decision, expected_ref=validated["ref"])
        total = float(validated["total_ttc"])
        call("proposal_close", **request, expected_total_ttc=total + 1, reject=True)
        invalid = dict(request, decision="maybe", expected_total_ttc=total)
        if args.compact:
            invalid_call("dolibarr_write", name="proposal_close", arguments=invalid)
        else:
            invalid_call("proposal_close", **invalid)
        rejected["proposal_close"] += 1
        call("proposal_close", **dict(request, expected_ref=created["ref"]), expected_total_ttc=total, reject=True)
        call("proposal_close", **request, expected_total_ttc=total, reason="<b>Motif</b>", reject=True)
        response = call("proposal_close", **request, expected_total_ttc=total, reason="Réponse du client " + token)
        assert response["status"] == status and response["decision"] == decision
        assert bool(response["accepted_on"]) == (decision == "accepted")
        closed = call("proposal_get", id=proposal)
        assert closed["status"] == status and token not in str(closed)
        rows = call("proposal_list", **customer, status=status)["rows"]
        assert len(rows) == 1 and rows[0]["valid_until"] == created["valid_until"]
        assert rows[0]["status_label"] == closed["status_label"] and not rows[0]["expired"]
        call("proposal_close", **request, expected_total_ttc=total, reject=True)
        if decision == "refused":
            call("order_from_proposal", proposal_id=proposal, reject=True)

    order = call("order_from_proposal", proposal_id=proposal)["id"]
    call("order_from_proposal", proposal_id=proposal, reject=True)
    order_line = validate("order", order)["lines"][0]
    assert order_line["remaining_to_ship"] == 6
    shipping = dict(order_id=order, warehouse_id=warehouse)
    first = dict(line_id=order_line["id"], quantity=1.25)
    call("shipment_create", **shipping, linez=[first], reject=True)
    call("shipment_create", **shipping, lines=[first, first], reject=True)
    call("shipment_create", **shipping, lines=[first])
    call("shipment_create", **shipping, lines=[dict(first, quantity=5)], reject=True)
    assert call("order_get", id=order)["lines"][0]["remaining_to_ship"] == 4.75
    shipment = call("shipment_create", **shipping)["id"]
    assert float(call("shipment_get", id=shipment)["lines"]["rows"][0]["qty"]) == 4.75
    call("shipment_create", **shipping, reject=True)
    invoice = call("invoice_from_order", order_id=order)["id"]
    assert float(call("invoice_get", id=invoice)["total_ttc"]) == total
    call("invoice_from_order", order_id=order, reject=True)
    print("Devis accepté et refusé, commande, expéditions partielles et facture vérifiés.")


if __name__ == "__main__":
    main()
