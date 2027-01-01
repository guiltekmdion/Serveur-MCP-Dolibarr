"""Recette en démo locale de la gestion produits de Dolibarr 24."""
import os


def main():
    from integration import args, call, token

    info = call("server_info")
    if not args.write_demo or info["read_only"] or info["email_enabled"]:
        raise SystemExit("Démo jetable en écriture, e-mails coupés, --write-demo requis.")
    mode = os.environ.get("MCP_PRODUCT_FIXTURES")
    if mode:
        fixture = int(os.environ["MCP_PRODUCT_ID"])
        if mode == "quantity":
            grid = call("product_price_grid", product_id=fixture)
            tier, = grid["tiers"]["rows"]
            assert float(tier["unit_price"]) == 10 and float(tier["min_quantity"]) == 10, grid
            assert float(tier["discount_percent"]) == 5
            print("Palier de quantité et remise vérifiés.")
            return
        if mode == "segment":
            grid = call("product_price_grid", product_id=fixture, price_level=2)
            assert float(grid["levels_ht"]["2"]) == 12, grid
            print("Tarif par niveau vérifié.")
            return
        assert mode == "customer"
        customer, = call("product_customer_prices", product_id=fixture)["rows"]
        buyer = int(customer["thirdparty_id"])
        assert float(customer["price_ht"]) == 13 and float(customer["discount_percent"]) == 10
        assert call("product_customer_prices", product_id=fixture, thirdparty_id=buyer)["count"] == 1
        print("Tarif client et remise vérifiés.")

    def product(prefix="", **options):
        return call("product_create", ref=prefix + token, label="Produit", price_ht=25, vat_rate=20, **options)["id"]

    article = product()
    item = dict(product_id=article)
    call("product_update", id=article, expected_ref="wrong", label="X", reject=True)
    call("product_update", id=article, expected_ref=token, reject=True)
    changed = call("product_update", id=article, expected_ref=token, label="Matériel", description="Support",
                   ref_ext="Externe" + token, buy=False)
    assert changed["label"] == "Matériel" and changed["description"] == "Support" and int(changed["tobuy"]) == 0, changed
    assert int(call("product_list", query="Externe" + token)["rows"][0]["id"]) == article
    grid = call("product_price_grid", **item)
    assert float(grid["levels_ht"][0]) == 25 and grid["tiers"]["count"] == 0, grid
    call("product_price_grid", **item, price_level=3, reject=True)
    warehouse = call("warehouse_create", ref="WH" + token)["id"]
    call("warehouse_update", id=warehouse, expected_ref="wrong", town="Orléans", reject=True)
    location = call("warehouse_update", id=warehouse, expected_ref="WH" + token, town="Olivet", zip="45160")
    assert location["town"] == "Olivet" and location["zip"] == "45160"
    call("stock_movement_create", **item, warehouse_id=warehouse, confirm_ref=token, quantity=5, label="Exemple")
    stock = call("product_stock", **item)
    assert stock["real"] == stock["theoretical"] == 5, stock
    print("Fiche, grille de prix, entrepôt et stock vérifiés.")

    tracked = product("LOT", track_batches=True)
    lot = dict(product_id=tracked, expected_ref="LOT" + token, batch="N" + token)
    call("stock_lot_create", **lot, eatby="2026-02-31", reject=True)
    created = call("stock_lot_create", **lot, eatby="2031-02-01")
    call("stock_lot_create", **lot, reject=True)
    assert call("stock_lot_get", lot_id=int(created["lot_id"]))["batch"] == "N" + token
    assert call("stock_lot_list", product_id=tracked)["count"] == 1
    assert call("product_stock", product_id=tracked)["real"] == 0
    first = dict(product_id=tracked, warehouse_id=warehouse, confirm_ref="LOT" + token, label="Premier mouvement")
    lot_id = int(created["lot_id"])
    call("stock_movement_create", **first, lot_id=lot_id, quantity=-1, reject=True)
    call("stock_movement_create", **first, lot_id=lot_id, quantity=3)
    call("stock_movement_create", **first, lot_id=lot_id, quantity=3, reject=True)
    batch, = call("stock_list", product_id=tracked, by_batch=True)["rows"]
    assert int(batch["lot_id"]) == lot_id and float(batch["quantity"]) == 3
    call("stock_movement_create", **first, batch_id=int(batch["batch_id"]), quantity=-1)
    assert call("product_stock", product_id=tracked)["real"] == 2
    print("Lot, première entrée, dédoublonnage et sortie vérifiés.")

    attr = call("product_attribute_create", ref="COL" + token, label="Couleur")["attribute_id"]
    val = call("product_attribute_create", attribute_id=attr, ref="BL" + token, label="Bleu")["value_id"]
    assert int(call("product_attributes", attribute_id=attr)["rows"][0]["value_id"]) == val
    variant = dict(**item, expected_ref=token, expected_price_ht=25, new_ref="NEW" + token, price_delta_ht=5)
    call("product_variant_create", **variant, values=[val, val], reject=True)
    call("product_variant_create", **dict(variant, new_ref=token), values=[val], reject=True)
    child = call("product_variant_create", **variant, values=[val])["id"]
    call("product_variant_create", **dict(variant, new_ref="NEW2" + token), values=[val], reject=True)
    assert float(call("product_get", id=child)["price_ht"]) == 30
    assert int(call("product_variants", **item)["rows"][0]["variant_id"]) == child
    assert int(call("product_variants", product_id=child)["rows"][0]["parent_id"]) == article
    call("product_update", id=article, expected_ref=token, label="X", reject=True)
    print("Attributs, variantes et prix de la déclinaison vérifiés.")

    if mode:
        kit = product("KIT")
        part = product("PART")
        component = dict(product_id=kit, expected_ref="KIT" + token, component_id=part,
                         component_ref="PART" + token, quantity=2, stock_linked=False)
        call("product_kit_component", **component)
        call("product_kit_component", **component, reject=True)
        call("product_kit_component", **dict(component, product_id=part, component_id=kit, expected_ref="PART" + token,
                                            component_ref="KIT" + token), reject=True)
        assert int(call("product_kit", product_id=kit)["rows"][0]["product_id"]) == part
        assert int(call("product_kit", product_id=part, parents=True)["rows"][0]["product_id"]) == kit
        call("product_kit_component", **component, remove=True)
        assert call("product_kit", product_id=kit)["count"] == 0
        category = call("category_list", query="MCP-113", type=0)["rows"][0]
        link = dict(product_id=part, expected_ref="PART" + token, category_id=int(category["id"]))
        call("product_set_category", **link, linked=True)
        assert call("product_categories", product_id=part)["rows"][0]["id"] == category["id"]
        call("product_set_category", **link, linked=False)
        assert call("product_categories", product_id=part)["count"] == 0
        code = next(int(t["id"]) for t in call("product_barcode_types")["rows"] if t["code"] == "C128")
        call("product_update", id=part, expected_ref="PART" + token, barcode=token, barcode_type_id=code)
        call("product_update", id=kit, expected_ref="KIT" + token, barcode=token, barcode_type_id=code, reject=True)
        assert int(call("product_list", barcode=token)["rows"][0]["id"]) == part
        print("Kits, catégories et codes-barres vérifiés.")


if __name__ == "__main__":
    main()
