"""Tarifs et stocks sur une démo locale en tarification simple.

Optionnel : activer les lots, préparer un produit MCP-LOT-TEST avec un seul
lot non expiré en stock, puis définir MCP_DEMO_LOT=1. Le test inscrit deux
mouvements inverses sur ce lot. Les écritures de la démo sont conservées.
"""
import os


def check_batch(call, other_warehouse):
    rows = call("product_list", query="MCP-LOT-TEST")["rows"]
    product, = [int(p["id"]) for p in rows if p["ref"] == "MCP-LOT-TEST"]

    def batch():
        row, = call("stock_list", product_id=product, by_batch=True)["rows"]
        return row

    lot = batch()
    before = float(lot["quantity"])
    assert before >= 1 and lot["batch"]
    request = dict(product_id=product, warehouse_id=int(lot["warehouse_id"]),
                   confirm_ref="MCP-LOT-TEST", label="Contrôle du lot")
    call("stock_movement_create", **request, quantity=-1, reject=True)
    request["batch_id"] = int(lot["batch_id"])
    call("stock_movement_create", **dict(request, warehouse_id=other_warehouse), quantity=1, reject=True)
    call("stock_movement_create", **request, quantity=-before-1, reject=True)
    call("stock_movement_create", **request, quantity=1)
    assert float(batch()["quantity"]) == before + 1
    call("stock_movement_create", **request, quantity=-1)
    assert batch() == lot
    print("Lot existant et refus de mouvement sur un autre entrepôt vérifiés.")


def main():
    from integration import args, call, token

    if not args.write_demo:
        raise SystemExit("Une démo jetable et --write-demo sont nécessaires.")
    info = call("server_info")
    assert not info["read_only"] and not info["email_enabled"]
    party = call("thirdparty_create", name="Tarifs " + token, client=1)["id"]
    product = call("product_create", ref=token, label="Produit", price_ht=10, vat_rate=20)["id"]
    quote = dict(product_id=product, thirdparty_id=party)
    call("product_sell_price", **quote, quantity=0, reject=True)
    assert call("product_sell_price", **quote, quantity=2.5)["total_ht"] == 25
    call("product_update_price", id=product, price_ht=11, price_level=2, reject=True)
    assert call("product_sell_price", **quote)["total_ht"] == 10
    call("product_update_price", id=product, price_ht=11)
    price = call("product_sell_price", **quote, quantity=2.5)
    assert price["total_ht"] == 27.5 and price["quantity_price_id"] is None
    assert round(price["total_ht"] + price["total_vat"], 2) == price["total_ttc"]
    warehouse = call("warehouse_create", ref="WH" + token)["id"]
    stock = dict(product_id=product, warehouse_id=warehouse)
    request = dict(**stock, confirm_ref=token, label="Contrôle du stock")
    call("stock_movement_create", **request, quantity=1, batch_id=1, reject=True)
    call("stock_movement_create", **request, quantity=5)
    call("stock_movement_create", **request, quantity=-6, reject=True)
    call("stock_movement_create", **request, quantity=-2)
    assert float(call("stock_list", **stock)["rows"][0]["quantity"]) == 3
    assert call("stock_movement_list", **stock)["count"] == 2
    print("Tarif de vente, changement de prix et corrections de stock vérifiés.")
    if os.environ.get("MCP_DEMO_LOT") == "1":
        check_batch(call, warehouse)


if __name__ == "__main__":
    main()
