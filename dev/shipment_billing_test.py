"""Deux livraisons, deux factures. Démo locale en devise société uniquement."""


def main():
    from integration import args, call, token

    if not args.write_demo:
        raise SystemExit("Une démo jetable et --write-demo sont nécessaires.")
    info = call("server_info")
    assert not info["read_only"] and not info["email_enabled"]
    party = call("thirdparty_create", name="Livraisons " + token, client=1)["id"]
    warehouse = call("warehouse_create", ref="BL" + token)["id"]
    product = call("product_create", ref=token, label="Article", price_ht=25, vat_rate=20)["id"]
    call("stock_movement_create", product_id=product, warehouse_id=warehouse, quantity=10,
         label="Test de facturation", confirm_ref=token)
    order = call("order_create", thirdparty_id=party)["id"]
    call("order_add_line", id=order, product_id=product, quantity=10, description="Article")
    draft = call("order_get", id=order)
    line = draft["lines"][0]["id"]
    call("sales_validate", kind="order", id=order, expected_ref=draft["ref"], expected_total_ttc=300)
    # Le prix catalogue change après la commande. Les deux factures doivent conserver le prix convenu.
    call("product_update_price", id=product, price_ht=34)
    for index, qty in enumerate([3, 7]):
        shipment = call("shipment_create", order_id=order, warehouse_id=warehouse,
                        lines=[dict(line_id=line, quantity=qty)])["id"]
        call("shipment_billing_preview", shipment_id=shipment, reject=True)
        before = call("shipment_get", id=shipment)
        result = call("shipment_validate", id=shipment, expected_ref=before["ref"])
        preview = call("shipment_billing_preview", shipment_id=shipment)
        assert not preview["warnings"]
        assert preview["ref"] == result["ref"] and preview["order_id"] == order
        assert preview["lines"][0]["quantity"] == qty
        assert preview["total_ht"] == 25 * qty and preview["total_ttc"] == 30 * qty
        req = dict(shipment_id=shipment, expected_ref=result["ref"], expected_total_ttc=30 * qty)
        call("invoice_from_shipment", **dict(req, expected_total_ttc=300), reject=True)
        call("invoice_from_shipment", **dict(req, expected_ref="incorrect"), reject=True)
        call("invoice_from_order", order_id=order, reject=True)
        assert call("invoice_list", thirdparty_id=party)["count"] == index
        created = call("invoice_from_shipment", **req)
        assert created["status"] == 0 and created["total_ttc"] == 30 * qty
        links = call("shipment_get", id=shipment)["invoices"]
        assert links["count"] == 1 and int(links["rows"][0]["id"]) == created["id"]
        bill = call("invoice_get", id=created["id"])
        assert len(bill["lines"]) == 1 and float(bill["lines"][0]["quantity"]) == qty
        assert float(bill["lines"][0]["unit_price_ht"]) == 25
        call("invoice_from_shipment", **req, reject=True)
        call("shipment_billing_preview", shipment_id=shipment, reject=True)
        call("sales_validate", kind="invoice", id=created["id"], expected_ref=bill["ref"],
             expected_total_ttc=30 * qty)
        call("invoice_from_order", order_id=order, confirm_full_order=True, reject=True)
    assert call("shipment_list", order_id=order)["count"] == 2
    bills = call("invoice_list", thirdparty_id=party)["rows"]
    assert len(bills) == 2 and sum(float(b["total_ttc"]) for b in bills) == 300
    print("Deux expéditions de 3 et 7 unités facturées à 90 et 210 TTC, sans doublon.")


if __name__ == "__main__":
    main()
