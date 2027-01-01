"""Recette achats locale sur une base jetable avec réceptions, demandes de prix et compte LOCALTEST."""
from decimal import Decimal


def main():
    from integration import args, call, token, today

    info = call("server_info")
    if not args.write_demo or info["read_only"] or info["email_enabled"]:
        raise SystemExit("Démo jetable en écriture, e-mails coupés, --write-demo requis.")
    supplier = call("thirdparty_create", name="Fournisseur " + token, fournisseur=1)["id"]
    product = call("product_create", ref=token, label="Produit", price_ht=25, vat_rate=20)["id"]
    warehouse = call("warehouse_create", ref="WH" + token)["id"]

    request = call("supplier_request_create", supplier_id=supplier, description="Câble", quantity=5)
    assert int(call("supplier_request_get", id=request["id"])["lines"][0]["quantity"]) == 5
    assert call("supplier_request_list", supplier_id=supplier)["count"] == 1
    call("supplier_request_create", supplier_id=supplier, description="Câble", quantity=0, reject=True)

    article = dict(product_id=product, supplier_id=supplier)
    base = dict(**article, supplier_ref="SUP-" + token, min_quantity=2, vat_rate=20, total_ht=24)
    call("supplier_price_save", **base, reject=True)
    created = call("supplier_price_save", **base, confirm=True)
    call("supplier_price_save", **base, confirm=True, reject=True)
    offer = dict(**base, confirm=True)
    offer["total_ht"] = 20
    call("supplier_price_save", **offer, expected_total_ht=25, reject=True)
    price = call("supplier_price_save", **offer, expected_total_ht=24)
    assert price["price_id"] == created["price_id"]
    assert float(call("supplier_price_list", **article)["rows"][0]["unit_price_ht"]) == 10
    history = call("supplier_price_history", product_id=product, price_id=price["price_id"])["rows"]
    assert [float(row["total_ht"]) for row in history[:2]] == [20, 24], history

    order = call("supplier_order_create", supplier_id=supplier, description="Transport",
                 quantity=1, unit_price_ht=5, vat_rate=20, service=True)
    obj = dict(kind="order", id=order["id"])
    line = dict(product_id=product, price_id=price["price_id"], description="Câble", quantity=5,
                unit_price_ht=10, vat_rate=20)
    for wrong in [dict(quantity=1), dict(unit_price_ht=9), dict(discount_percent=5), dict(price_id=0)]:
        call("supplier_add_line", **obj, **{**line, **wrong}, reject=True)
    added = call("supplier_add_line", **obj, **line)
    draft = call("supplier_get", **obj)
    assert draft["total_ttc"] == 66 and draft["line_count"] == 2, draft
    valid = call("supplier_validate", **obj, expected_ref=draft["ref"], expected_total_ttc=66)
    check = dict(id=order["id"], expected_ref=valid["ref"], expected_total_ttc=66)
    methods = call("supplier_order_methods")["rows"]
    method = next(int(m["id"]) for m in methods if m["code"] == "OrderByWWW")
    place = dict(**check, date=today, method_id=method)
    call("supplier_order_place", **place, reject=True)
    assert call("supplier_order_approve", **check)["status"] == 2
    placed = call("supplier_order_place", **place)
    assert placed["status"] == 3
    call("supplier_order_place", **place, reject=True)

    def stock():
        rows = call("stock_list", product_id=product, warehouse_id=warehouse)["rows"]
        return float(rows[0]["quantity"]) if rows else 0

    def params(doc):
        return dict(id=int(doc["id"]), revision=doc["revision"], expected_ref=doc["ref"])

    def receive(qty, ref, reject=False):
        result = call("supplier_reception_create", order_id=order["id"], expected_ref=placed["ref"],
                      warehouse_id=warehouse, supplier_ref=ref + token, reject=reject,
                      lines=[dict(line_id=added["line_id"], quantity=qty)])
        if not reject:
            return call("supplier_reception_get", id=int(result["id"]))

    receive(6, "BL-X", reject=True)
    expected = 0
    for qty, ref, status in [(2, "BL-A", 4), (3, "BL-B", 5)]:
        receipt = receive(qty, ref)
        assert stock() == expected
        receive(qty, ref, reject=True)
        receive(4, "BL-X", reject=True)
        call("supplier_reception_validate", **{**params(receipt), "revision": "stale"}, reject=True)
        call("supplier_reception_close", **params(receipt), reject=True)
        valid = call("supplier_reception_validate", **params(receipt))
        assert int(valid["status"]) == 1 and int(valid["order_status"]) == status, valid
        call("supplier_reception_validate", **params(valid), reject=True)
        assert stock() == expected + (qty if valid["stock_on_validation"] else 0)
        closed = call("supplier_reception_close", **params(valid))
        assert int(closed["status"]) == 2
        call("supplier_reception_close", **params(closed), reject=True)
        if valid["stock_on_validation"] or valid["stock_on_close"]:
            expected += qty
        assert stock() == expected
    assert call("supplier_reception_list", order_id=order["id"])["count"] == 2

    bank, = [a for a in call("bank_account_list", query="LOCALTEST")["rows"] if a["ref"] == "LOCALTEST"]
    account = int(bank["id"])
    invoice = call("supplier_invoice_create", supplier_id=supplier, supplier_ref=token, date=today,
                   due_date=today, description="Frais de port", amount_ht=5, vat_rate=20)
    obj = dict(kind="invoice", id=invoice["id"])
    call("supplier_add_line", **obj, **line)
    draft = call("supplier_get", **obj)
    assert draft["total_ttc"] == 66
    valid = call("supplier_validate", **obj, expected_ref=draft["ref"], expected_total_ttc=66)
    transfer = dict(invoice_id=invoice["id"], account_id=account, expected_ref=valid["ref"],
                    expected_balance=66, date=today, bank_reference=token + "-A", amount=10.12, confirm=True)
    def pay(reject=False, **overrides):
        return call("supplier_invoice_record_transfer", **{**transfer, **overrides}, reject=reject)

    for wrong in [dict(confirm=False), dict(amount=0), dict(amount=100), dict(expected_balance=25)]:
        pay(reject=True, **wrong)
    assert pay()["remaining_balance"] == 55.88
    pay(reject=True)
    pay(reject=True, expected_balance=55.88)
    assert pay(expected_balance=55.88, amount=55.88, bank_reference=token + "-B")["remaining_balance"] == 0
    assert call("supplier_invoice_payments", invoice_id=invoice["id"])["count"] == 2
    assert call("supplier_get", **obj)["status"] == 2
    current = call("bank_account_list", id=account)["rows"][0]
    assert Decimal(str(bank["balance"])) - Decimal(str(current["balance"])) == 66
    print("Demande de prix, tarifs, commande, réceptions partielles, stock et règlements fournisseur vérifiés.")


if __name__ == "__main__":
    main()
