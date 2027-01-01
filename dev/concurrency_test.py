"""Concurrence HTTP sur une démo locale jetable avec plusieurs processus PHP.

python3 dev/concurrency_test.py --write-demo [--compact]
La démo conserve les pièces fictives. Les mesures incluent le transport local.
"""
from concurrent.futures import ThreadPoolExecutor
from math import ceil
from statistics import median
from threading import Barrier
from time import perf_counter
import uuid

from integration import args, call, rpc


def race(workers, tool, values, refusal, key=None):
    start = Barrier(workers, timeout=15)
    if args.compact:
        tool, values = "dolibarr_write", {"name": tool, "arguments": values}

    def attempt(index):
        options = {}
        if key:
            # Même intention reçue via l’en-tête HTTP ou les métadonnées MCP.
            options["request_key" if index % 2 else "idempotency_key"] = key
        start.wait()
        return rpc("tools/call", name=tool, arguments=values, **options)

    with ThreadPoolExecutor(max_workers=workers) as pool:
        results = list(pool.map(attempt, range(workers)))
    accepted = [item["structuredContent"] for item in results if not item.get("isError")]
    rejected = [item for item in results if item.get("isError")]
    assert len(accepted) == 1 and len(rejected) == workers - 1, results
    assert all(refusal in item["content"][0]["text"] for item in rejected), rejected
    return accepted[0]


def read_load(invoice, party, product):
    workers = 4
    start = Barrier(workers, timeout=15)

    def check(doc):
        assert doc["id"] == invoice and doc["thirdparty_id"] == party and doc["status"] == 0
        assert float(doc["total_ttc"]) == 60 and len(doc["lines"]) == 1
        assert doc["lines"][0]["product_id"] == product and float(doc["lines"][0]["quantity"]) == 2

    # En compact, découvrir le schéma une fois avant de mesurer les lectures.
    check(call("invoice_get", id=invoice))

    def read_batch():
        timings = []
        start.wait()
        for _ in range(10):
            before = perf_counter()
            doc = call("invoice_get", id=invoice)
            timings.append((perf_counter() - before) * 1000)
            check(doc)
        return timings

    with ThreadPoolExecutor(max_workers=workers) as pool:
        jobs = [pool.submit(read_batch) for _ in range(workers)]
        samples = sorted(t for job in jobs for t in job.result())
    p95 = samples[ceil(len(samples) * 0.95) - 1]
    print(f"{len(samples)} lectures invoice_get contrôlées, {workers} clients, "
          f"médiane {median(samples):.1f} ms, p95 {p95:.1f} ms.")


def main():
    if not args.write_demo:
        raise SystemExit("Démo jetable et --write-demo requis.")
    info = call("server_info")
    if (info["user_id"] != 1 or info["entity"] != 1 or info["read_only"]
            or info["email_enabled"] or info["compact"] != args.compact):
        raise SystemExit("Vérifier le compte de démo, l’entité, les écritures, le mode et la désactivation des e-mails.")
    key = uuid.uuid4().hex
    ref = "CC" + key[:10]
    name = "Concurrence " + ref
    assert call("thirdparty_list", query=name)["count"] == 0
    party = race(8, "thirdparty_create", dict(name=name, client=1), "déjà demandée", key)["id"]
    parties = call("thirdparty_list", query=name)
    assert parties["count"] == 1 and parties["rows"][0]["id"] == party and parties["rows"][0]["name"] == name
    print("Mode", "compact" if args.compact else "standard", "— 8 créations avec la même clé, 7 refus, 1 tiers.")

    warehouse = call("warehouse_create", ref=ref)["id"]
    product = call("product_create", ref=ref, label="Article " + ref, price_ht=25, vat_rate=20)["id"]
    call("stock_movement_create", product_id=product, warehouse_id=warehouse, quantity=2,
         label="Test de concurrence", confirm_ref=ref)
    order = call("order_create", thirdparty_id=party)["id"]
    call("order_add_line", id=order, product_id=product, description="Article", quantity=2,
         unit_price_ht=25, vat_rate=20)
    call("sales_validate", kind="order", id=order, expected_ref=call("order_get", id=order)["ref"],
         expected_total_ttc=60)
    shipment = call("shipment_create", order_id=order, warehouse_id=warehouse)["id"]
    call("shipment_validate", id=shipment, expected_ref=call("shipment_get", id=shipment)["ref"])
    preview = call("shipment_billing_preview", shipment_id=shipment)
    assert preview["total_ttc"] == 60 and call("invoice_list", thirdparty_id=party)["count"] == 0
    # Aucune clé ici. La transaction doit protéger le BL même entre deux intentions distinctes.
    draft = race(2, "invoice_from_shipment", dict(shipment_id=shipment, expected_ref=preview["ref"],
                                                 expected_total_ttc=60), "Expédition déjà facturée")
    assert draft["status"] == 0 and draft["shipment_id"] == shipment
    for invoices in (call("invoice_list", thirdparty_id=party), call("shipment_get", id=shipment)["invoices"]):
        assert invoices["count"] == 1 and int(invoices["rows"][0]["id"]) == draft["id"], invoices
    print("2 demandes simultanées sans clé pour le même BL, 1 refus métier, 1 facture brouillon.")
    read_load(draft["id"], party, product)


if __name__ == "__main__":
    main()
