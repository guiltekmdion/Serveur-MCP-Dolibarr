"""Deux livraisons par commande, avec et sans sous-totaux si activés sur la démo."""


def main():
    from integration import args, call, catalog, token

    if not args.write_demo:
        raise SystemExit("Une démo jetable et --write-demo sont nécessaires.")
    info = call("server_info")
    assert not info["read_only"] and not info["email_enabled"]
    validate_after_shipment(call, token)
    deliveries(call, token, structured=False)
    review_billing(call, token)
    names = set(catalog())
    if {"sales_add_title", "sales_add_subtotal"} <= names:
        deliveries(call, token + "S", structured=True)
    else:
        print("Titres et sous-totaux indisponibles sur cette démo, parcours structuré ignoré.")


def validate_after_shipment(call, token):
    # Le brouillon intégral précède un envoi partiel. Il faut reconfirmer à la validation.
    party = call("thirdparty_create", name="Facturation " + token, client=1)["id"]
    warehouse = call("warehouse_create", ref="TEST" + token)["id"]
    product = call("product_create", ref="TEST" + token, label="Article TEST" + token, price_ht=25, vat_rate=20)["id"]
    call("stock_movement_create", product_id=product, warehouse_id=warehouse, quantity=2,
         label="Test", confirm_ref="TEST" + token)
    order = call("order_create", thirdparty_id=party)["id"]
    line = call("order_add_line", id=order, product_id=product, quantity=2, description="Article")["line_id"]
    draft = call("order_get", id=order)
    call("sales_validate", kind="order", id=order, expected_ref=draft["ref"], expected_total_ttc=60)
    invoice = call("invoice_from_order", order_id=order)["id"]
    bill = call("invoice_get", id=invoice)
    shipment = call("shipment_create", order_id=order, warehouse_id=warehouse,
                    lines=[dict(line_id=line, quantity=1)])["id"]
    before = call("shipment_get", id=shipment)
    call("shipment_validate", id=shipment, expected_ref=before["ref"])
    req = dict(kind="invoice", id=invoice, expected_ref=bill["ref"], expected_total_ttc=60)
    call("sales_validate", **req, reject=True)
    assert call("invoice_get", id=invoice)["status"] == 0
    extra = call("invoice_add_line", id=invoice, description="Écart", unit_price_ht=5, vat_rate=20, quantity=1)
    call("sales_validate", **dict(req, expected_total_ttc=66), confirm_full_order=True, reject=True)
    call("sales_remove_line", kind="invoice", id=invoice, line_id=extra["line_id"])
    call("sales_validate", **req, confirm_full_order=True, expected_difference_ttc=0.01, reject=True)
    call("sales_validate", **req, confirm_full_order=True)
    assert call("invoice_get", id=invoice)["status"] == 1
    print("Facturation intégrale reconfirmée après livraison partielle.")


def review_billing(call, token):
    party = call("thirdparty_create", name="Arrondis " + token, client=1)["id"]
    warehouse = call("warehouse_create", ref="WHR" + token)["id"]
    product = call("product_create", ref="R" + token, label="Article R" + token, price_ht=1.02, vat_rate=20)["id"]
    call("stock_movement_create", product_id=product, warehouse_id=warehouse, quantity=4,
         label="Test des arrondis", confirm_ref="R" + token)
    for service in (False, True):
        order = call("order_create", thirdparty_id=party)["id"]
        line = call("order_add_line", id=order, product_id=product, quantity=2, description="Article")["line_id"]
        if service:
            call("order_add_line", id=order, description="Installation", unit_price_ht=5, vat_rate=20, quantity=1)
        total = 8.45 if service else 2.45
        call("sales_validate", kind="order", id=order, expected_ref=call("order_get", id=order)["ref"],
             expected_total_ttc=total)
        # À 20 % de TVA, deux BL à 1,22 TTC font 2,44 contre 2,45 sur la ligne de commande.
        for index, qty in enumerate([2] if service else [1, 1]):
            sid = call("shipment_create", order_id=order, warehouse_id=warehouse,
                       lines=[dict(line_id=line, quantity=qty)])["id"]
            call("shipment_validate", id=sid, expected_ref=call("shipment_get", id=sid)["ref"])
            preview = call("shipment_billing_preview", shipment_id=sid)
            assert preview["order_total_ttc"] == total
            assert preview["cumulative_ttc"] == (2.45 if service else (index + 1) * 1.22)
            assert preview["difference_ttc"] == (-0.01 if index else None)
            if service:
                assert len(preview["warnings"]) == 1 and "services" in preview["warnings"][0]
            if index:
                assert len(preview["warnings"]) == 1 and "cumul TTC" in preview["warnings"][0]
            draft = call("invoice_from_shipment", shipment_id=sid, expected_ref=preview["ref"],
                         expected_total_ttc=preview["total_ttc"])
            req = dict(kind="invoice", id=draft["id"], expected_ref=call("invoice_get", id=draft["id"])["ref"],
                       expected_total_ttc=draft["total_ttc"])
            call("sales_validate", **req, expected_difference_ttc=0.01, reject=True)
            if index:
                call("sales_validate", **req, reject=True)
                req["expected_difference_ttc"] = -0.01
            assert call("invoice_get", id=draft["id"])["status"] == 0
            done = call("sales_validate", **req)
            for key in ("warnings", "order_total_ttc", "cumulative_ttc", "difference_ttc"):
                assert preview[key] == draft[key] == done[key]
    print("Cumul TTC reconfirmé à un centime près, services hors BL signalés jusqu’à la validation.")


def deliveries(call, token, structured):
    party = call("thirdparty_create", name="Livraisons " + token, client=1)["id"]
    warehouse = call("warehouse_create", ref="BL" + token)["id"]
    product = call("product_create", ref=token, label="Article " + token, price_ht=25, vat_rate=20)["id"]
    call("stock_movement_create", product_id=product, warehouse_id=warehouse, quantity=10,
         label="Test de facturation", confirm_ref=token)
    order = call("order_create", thirdparty_id=party)["id"]
    if structured:
        title = call("sales_add_title", kind="order", id=order, title="Matériel")["line_id"]
    line = call("order_add_line", id=order, product_id=product, quantity=10, description="Article")["line_id"]
    if structured:
        subtotal = call("sales_add_subtotal", kind="order", id=order, title_id=title)["line_id"]
    draft = call("order_get", id=order)
    call("sales_validate", kind="order", id=order, expected_ref=draft["ref"], expected_total_ttc=300)
    if structured:
        assert [int(item["id"]) for item in draft["lines"]] == [title, line, subtotal]
        for marker in (title, subtotal):
            call("shipment_create", order_id=order, warehouse_id=warehouse,
                 lines=[dict(line_id=marker, quantity=1)], reject=True)
    # Le prix catalogue change après la commande. Les deux factures doivent conserver le prix convenu.
    call("product_update_price", id=product, price_ht=34)
    for index, qty in enumerate([3, 7]):
        shipment = call("shipment_create", order_id=order, warehouse_id=warehouse,
                        lines=[dict(line_id=line, quantity=qty)])["id"]
        call("shipment_billing_preview", shipment_id=shipment, reject=True)
        before = call("shipment_get", id=shipment)
        result = call("shipment_validate", id=shipment, expected_ref=before["ref"])
        preview = call("shipment_billing_preview", shipment_id=shipment)
        if structured:
            assert len(preview["warnings"]) == 1 and "sans les titres ni les sous-totaux" in preview["warnings"][0]
        else:
            assert not preview["warnings"]
        assert preview["ref"] == result["ref"] and preview["order_id"] == order
        assert len(preview["lines"]) == 1 and preview["lines"][0]["order_line_id"] == line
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
        call("invoice_add_line", id=created["id"], description="Supplément", unit_price_ht=5,
             vat_rate=20, quantity=1, reject=True)
        call("invoice_from_shipment", **req, reject=True)
        call("shipment_billing_preview", shipment_id=shipment, reject=True)
        done = call("sales_validate", kind="invoice", id=created["id"], expected_ref=bill["ref"],
                    expected_total_ttc=30 * qty)
        assert preview["warnings"] == created["warnings"] == done["warnings"]
        assert done["difference_ttc"] == (0 if index else None)
        call("invoice_from_order", order_id=order, confirm_full_order=True, reject=True)
    assert call("shipment_list", order_id=order)["count"] == 2
    bills = call("invoice_list", thirdparty_id=party)["rows"]
    assert len(bills) == 2 and sum(float(b["total_ttc"]) for b in bills) == 300
    case = "Commande avec sous-totaux" if structured else "Commande simple"
    print(f"{case} facturée en deux livraisons de 90 et 210 TTC, sans doublon.")


if __name__ == "__main__":
    main()
