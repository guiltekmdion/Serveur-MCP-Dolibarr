"""Parcours fournisseurs sur la démo locale uniquement."""


def main():
    from integration import args, call, smoke, today, token

    if not args.write_demo or smoke()["read_only"]:
        raise SystemExit("Utiliser --write-demo et la démo locale en écriture.")

    party = call("thirdparty_create", name="Fournisseur "+token, fournisseur=1)["id"]
    for kind in ["order", "invoice"]:
        data = dict(supplier_id=party, description="Transport", vat_rate=20)
        if kind == "order":
            doc = call("supplier_order_create", **data, quantity=2, unit_price_ht=50)
        else:
            doc = call("supplier_invoice_create", **data, supplier_ref=token, date=today, due_date=today, amount_ht=100)
        obj = dict(kind=kind, id=doc["id"])
        initial = call("supplier_get", **obj)
        assert initial["total_ttc"] == 120
        line = dict(description="Complément", quantity=2, unit_price_ht=10, vat_rate=10)
        added = call("supplier_add_line", **obj, **line)
        draft = call("supplier_get", **obj, limit=1, offset=1)
        assert draft["line_count"] == 2 and draft["lines"][0]["id"] == added["line_id"], (added, draft)
        assert draft["total_ttc"] == 142
        call("supplier_validate", **obj, expected_ref=initial["ref"], expected_total_ttc=120, reject=True)
        check = dict(expected_ref=draft["ref"], expected_total_ttc=142)
        valid = call("supplier_validate", **obj, **check)
        assert valid["status"] == 1 and valid["total_ttc"] == 142
        call("supplier_validate", **obj, **check, reject=True)
        call("supplier_add_line", **obj, **line, reject=True)
        if kind == "order":
            params = dict(id=doc["id"], expected_ref=valid["ref"], expected_total_ttc=142)
            call("supplier_order_approve", **params, second_level=True, reject=True)
            approved = call("supplier_order_approve", **params)
            assert approved["first_approver_id"]
            assert approved["status"] == (1 if approved["double_approval"] else 2)
            call("supplier_order_approve", **params, reject=True)
            call("supplier_order_approve", **params, second_level=True, reject=True)
        else:
            assert float(valid["remaining_balance"]) == 142
    print("Achats multilignes, montants, validations et approbations vérifiés.")


if __name__ == "__main__":
    main()
