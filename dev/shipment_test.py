"""Validation d’une expédition sur la démo jetable. Conserve les pièces de test."""


def main():
    from integration import args, call, token

    if not args.write_demo:
        raise SystemExit("Une démo jetable et --write-demo sont nécessaires.")
    info = call("server_info")
    assert not info["read_only"] and not info["email_enabled"]
    party = call("thirdparty_create", name="Expédition " + token, client=1)["id"]
    warehouse = call("warehouse_create", ref="WH" + token)["id"]
    product = call("product_create", ref=token, label="Produit " + token, price_ht=10, vat_rate=20)["id"]
    stock = dict(product_id=product, warehouse_id=warehouse)
    move = dict(**stock, label="Stock démo", confirm_ref=token)
    call("stock_movement_create", **move, quantity=6)
    order = call("order_create", thirdparty_id=party)["id"]
    for qty in (1.25, 2.75):
        call("order_add_line", id=order, product_id=product, quantity=qty, description="Produit")
    draft = call("order_get", id=order)
    call("sales_validate", kind="order", id=order, expected_ref=draft["ref"],
         expected_total_ttc=float(draft["total_ttc"]))
    shipment = call("shipment_create", order_id=order, warehouse_id=warehouse)["id"]
    before = call("shipment_get", id=shipment)
    assert int(before["status"]) == 0 and before["lines"]["count"] == 2
    call("shipment_validate", id=shipment, expected_ref=before["ref"] + "X", reject=True)
    assert call("shipment_get", id=shipment) == before
    if before["stock_on_validation"]:
        # Le stock disponible couvre chaque ligne séparément, mais pas leur cumul.
        call("stock_movement_create", **move, quantity=-3)
        call("shipment_validate", id=shipment, expected_ref=before["ref"], reject=True)
        assert call("shipment_get", id=shipment) == before
        call("stock_movement_create", **move, quantity=3)
    result = call("shipment_validate", id=shipment, expected_ref=before["ref"])
    assert result["stock_on_validation"] == before["stock_on_validation"]
    after = call("shipment_get", id=shipment)
    assert int(after["status"]) == result["status"] == 1
    assert after["ref"] == result["ref"] and after["ref"] != before["ref"]
    assert call("order_get", id=order)["status"] == 2
    call("shipment_validate", id=shipment, expected_ref=after["ref"], reject=True)
    expected = 2 if result["stock_on_validation"] else 6
    assert float(call("stock_list", **stock)["rows"][0]["quantity"]) == expected
    close = dict(id=shipment, expected_ref=after["ref"], expected_order_ref=call("order_get", id=order)["ref"], confirm_delivery=True)
    for invalid in [dict(confirm_delivery=False), dict(expected_order_ref="inconnue"), dict(expected_ref=before["ref"])]:
        call("shipment_close", **(close | invalid), reject=True)
    closed = call("shipment_close", **close)
    assert closed["status"] == 2 and int(call("shipment_get", id=shipment)["status"]) == 2
    assert closed["stock_on_close"] == before["stock_on_close"]
    assert call("order_get", id=order)["status"] == 3
    call("shipment_close", **close, reject=True)
    assert float(call("stock_list", **stock)["rows"][0]["quantity"]) == (2 if closed["stock_on_close"] else expected)
    print("Clôture du bon, commande livrée et refus de double clôture vérifiés.")
    print("Référence, statut de la commande, stock et refus de double validation vérifiés.")


if __name__ == "__main__":
    main()
