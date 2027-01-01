"""Parcours sur démo locale isolée, module Marges facultatif."""


def main():
    from integration import args, call, token
    import os

    if not args.write_demo:
        raise SystemExit("--write-demo requis sur une démo jetable.")
    party = call("thirdparty_create", name="Édition " + token, client=1)["id"]
    contact = call("contact_create", thirdparty_id=party, lastname="Édition")["id"]
    outsider = call("thirdparty_create", name="Autre " + token, client=1)["id"]
    foreign = call("contact_create", thirdparty_id=outsider, lastname="Autre")["id"]
    product = call("product_create", ref="L" + token, label="Article L" + token, price_ht=25, vat_rate=20)["id"]
    for kind in ("proposal", "order", "invoice"):
        doc = call(kind + "_create", thirdparty_id=party)
        key = dict(id=doc["id"], kind=kind)
        get = lambda **kw: call(kind + "_get", id=key["id"], **kw)
        parent = call("sales_add_title", **key, title="Système")["line_id"]
        child = call("sales_add_title", **key, title="Pose", level=2)["line_id"]
        target = call(kind + "_add_line", id=key["id"], description="Matériel", quantity=1, product_id=product)["line_id"]
        other = call(kind + "_add_line", id=key["id"], description="Déplacement", quantity=1, unit_price_ht=20, vat_rate=10)["line_id"]
        call("sales_add_subtotal", **key, title_id=child)
        call("sales_add_subtotal", **key, title_id=parent)
        call(kind + "_get", ref_ext="inexistant-" + token, reject=True)
        call(kind + "_get", ref_ext=token, ref=doc["ref"], reject=True)
        before = get()
        assert float(before["total_ttc"]) == 52
        change = dict(**key, line_id=target, expected_ref=doc["ref"], expected_total_ttc=52,
                      revision=before["lines"][2]["revision"])
        for bad in [dict(quantity=0), dict(unit_price_ht=-5), dict(discount_percent=101), dict(description="<i>html</i>"),
                    dict(line_id=child, quantity=1), dict(expected_total_ttc=0, quantity=3), dict(revision="x", quantity=4)]:
            call("sales_update_line", **(change | bad), reject=True)
        assert before == get()
        call("sales_update_line", **change, quantity=2, unit_price_ht=50, discount_percent=10, description="Matériel réseau")
        after = get()
        assert [x["id"] for x in after["lines"]] == [x["id"] for x in before["lines"]]
        assert [x["subtotal_ht"] for x in after["lines"][4:]] == [110, 110]
        assert float(after["total_ttc"]) == 130 and after["lines"][2]["description"] == "Matériel réseau"
        check = dict(**key, expected_ref=doc["ref"], expected_total_ttc=130)
        call("sales_update_line", **check, line_id=target, description="Périmé", revision=change["revision"], reject=True)
        call("sales_move_line", **check, line_id=target, position=5, reject=True)
        call("sales_move_line", **check, line_id=target, position=4)
        after = get()
        assert [x["id"] for x in after["lines"][2:4]] == [other, target]
        assert [x["subtotal_ht"] for x in after["lines"][4:]] == [110, 110]
        assert "cost_price_ht" not in after["lines"][3]
        if os.getenv("DEMO_MARGINS") == "1":
            call("sales_update_line", **check, line_id=target, revision=after["lines"][3]["revision"], cost_price_ht=30)
            margins = get(with_margins=True)["lines"][3]
            assert margins["revision"] != after["lines"][3]["revision"]
            call("sales_update_line", **check, line_id=target, revision=after["lines"][3]["revision"], cost_price_ht=52, reject=True)
            assert float(get(with_margins=True)["lines"][3]["cost_price_ht"]) == 30
            assert float(margins["cost_price_ht"]) == 30 and float(margins["margin_percent"]) == 50, margins
            call("sales_update_line", **check, line_id=target, revision=margins["revision"], description="Matériel modifié")
            assert float(get(with_margins=True)["lines"][3]["cost_price_ht"]) == 30
        header = dict(**key, expected_ref=doc["ref"])
        call("sales_update_header", **header, payment_method_id=999999, customer_ref="XYZ", reject=True)
        assert not get()["customer_ref"]
        call("sales_update_header", **header, payment_term_id=2, payment_method_id=2, customer_ref=token)
        after = get()
        assert int(after["payment_term_id"]) == int(after["payment_method_id"]) == 2 and after["customer_ref"] == token, after
        if kind == "invoice":
            from datetime import date
            assert (date.fromisoformat(after["due_date"]) - date.fromisoformat(after["date"])).days == 30
        linked = dict(**header, role_code="BILLING", contact_id=contact)
        call("sales_contact", **(linked | dict(contact_id=foreign)), action="add", reject=True)
        call("sales_contact", **linked, action="add")
        call("sales_contact", **linked, action="add", reject=True)
        assert int(call("sales_contacts", **key)["rows"][0]["contact_id"]) == contact
        call("sales_contact", **linked, action="remove")
        assert call("sales_contacts", **key)["count"] == 0
        call("sales_to_draft", **check, reject=True)
        piece = call("sales_validate", **check)
        valid = dict(id=key["id"], expected_ref=piece["ref"], expected_total_ttc=130)
        call("sales_update_line", **valid, kind=kind, line_id=target, revision=after["lines"][3]["revision"], quantity=1, reject=True)
        if kind == "order":
            call("order_status", **valid, action="reopen", reject=True)
            assert call("order_status", **valid, action="close")["status"] == 3
            assert call("order_status", **valid, action="reopen")["status"] == 1
        call("sales_to_draft", **check, reject=True)
        assert call("sales_to_draft", kind=kind, **valid)["status"] == 0
        print(kind, "OK")


if __name__ == "__main__":
    main()
