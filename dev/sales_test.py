"""Parcours de vente sur la démo locale uniquement. Les pièces validées sont conservées."""


def main():
    from integration import args, call, token

    if not args.write_demo:
        raise SystemExit("Une démo jetable et --write-demo sont nécessaires.")
    info = call("server_info")
    assert not info["read_only"] and not info["email_enabled"]
    party = call("thirdparty_create", name="Ventes " + token, client=1)["id"]
    warehouse = call("warehouse_create", ref="WH" + token)["id"]
    product = call("product_create", ref=token, label="Produit", price_ht=10, vat_rate=20)["id"]
    call("stock_movement_create", product_id=product, warehouse_id=warehouse,
         quantity=6, label="Essai local", confirm_ref=token)

    def validate(kind, doc_id):
        draft = call(kind + "_get", id=doc_id)
        assert draft["status"] == 0 and float(draft["total_ht"]) == 60
        call("sales_validate", kind=kind, id=doc_id, expected_ref=draft["ref"],
             expected_total_ttc=float(draft["total_ttc"]))
        return call(kind + "_get", id=doc_id)

    for decision, status in [("refused", 3), ("accepted", 2)]:
        proposal = call("proposal_create", thirdparty_id=party)["id"]
        call("proposal_add_line", id=proposal, quantity=6, description="Article", product_id=product)
        validated = validate("proposal", proposal)
        request = dict(id=proposal, decision=decision, expected_ref=validated["ref"])
        total = float(validated["total_ttc"])
        call("proposal_close", **request, expected_total_ttc=total + 1, reject=True)
        assert call("proposal_close", **request, expected_total_ttc=total)["status"] == status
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
