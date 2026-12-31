"""Sections natives, sans données réelles. Utiliser uniquement la démo jetable."""


def main():
    from integration import args, call, token

    if not args.write_demo:
        raise SystemExit("Une démo jetable et --write-demo sont nécessaires.")
    info = call("server_info")
    assert not info["read_only"] and not info["email_enabled"]
    party = call("thirdparty_create", name="Sections " + token, client=1)["id"]

    def add_sections(kind):
        doc_id = call(kind + "_create", thirdparty_id=party)["id"]
        doc = dict(kind=kind, id=doc_id)
        call("sales_add_title", **doc, title="Niveau sans parent", level=2, reject=True)
        call("sales_add_title", **doc, title="Titre hors limite", level=3, reject=True)
        parent = call("sales_add_title", **doc, title="Matériel & prestation")["line_id"]
        call("sales_add_title", **doc, title="Matériel & prestation", reject=True)
        call("sales_remove_line", **doc, line_id=parent, reject=True)
        empty = call(kind + "_get", id=doc_id)
        assert len(empty["lines"]) == 1 and empty["open_title_ids"] == [parent]
        call("sales_validate", **doc, expected_ref=empty["ref"], expected_total_ttc=0, reject=True)
        call(kind + "_add_line", id=doc_id, description="Service", quantity=2, unit_price_ht=19.95, vat_rate=20)
        child = call("sales_add_title", **doc, title="Livraison", level=2)["line_id"]
        call(kind + "_add_line", id=doc_id, description="Livraison sur site", quantity=1, unit_price_ht=10, vat_rate=10)
        call("sales_add_subtotal", **doc, title_id=parent, reject=True)
        call("sales_add_subtotal", **doc, title_id=child)
        call("sales_add_subtotal", **doc, title_id=child, reject=True)
        call("sales_add_subtotal", **doc, title_id=parent)
        call("sales_add_subtotal", **doc, title_id=parent, reject=True)
        return doc_id

    def check(kind, doc_id):
        doc = call(kind + "_get", id=doc_id)
        lines = doc["lines"]
        assert [x["line_type"] for x in lines] == ["title", "service", "title", "service", "subtotal", "subtotal"], doc
        assert doc["open_title_ids"] == []
        assert [lines[i]["level"] for i in [0, 2, 4, 5]] == [1, 2, 2, 1]
        assert all(lines[i]["quantity"] is None and "remaining_to_ship" not in lines[i] for i in [0, 2, 4, 5])
        assert lines[4]["title_id"] == lines[2]["id"] and lines[5]["title_id"] == lines[0]["id"]
        assert lines[4]["subtotal_ht"] == 10 and lines[5]["subtotal_ht"] == 49.90, lines
        assert float(doc["total_ht"]) == 49.90 and float(doc["total_ttc"]) == 58.88
        return doc

    def validate(kind, doc_id):
        doc = check(kind, doc_id)
        call("sales_validate", kind=kind, id=doc_id, expected_ref=doc["ref"], expected_total_ttc=58.88)
        call("sales_add_title", kind=kind, id=doc_id, title="Trop tard", reject=True)
        piece = check(kind, doc_id)
        pdf = call("document_build", kind=kind, id=doc_id, expected_ref=piece["ref"])
        assert pdf["bytes"] > 0
        return piece

    proposal = validate("proposal", add_sections("proposal"))
    call("proposal_close", id=proposal["id"], decision="accepted", expected_ref=proposal["ref"], expected_total_ttc=58.88)
    order = validate("order", call("order_from_proposal", proposal_id=proposal["id"])["id"])
    validate("invoice", call("invoice_from_order", order_id=order["id"])["id"])
    for kind in ["order", "invoice"]:
        check(kind, add_sections(kind))
    print("Titres et sous-totaux imbriqués sur trois types de pièce, conversions, refus et PDF vérifiés.")


if __name__ == "__main__":
    main()
