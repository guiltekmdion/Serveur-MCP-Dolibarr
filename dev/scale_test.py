"""Charge HTTP sur une démo MariaDB jetable vierge, profil Observateur et quatre connexions.

Une base neuve par mode. Depuis htdocs/custom/mcpserver avec MCPSERVER_DEMO=1,
MCP_DEMO_HTDOCS pointant vers htdocs et un serveur PHP à plusieurs processus,
lancer python3 dev/scale_test.py --write-demo [--compact] [--port 8080].
Le jeu synthétique est conservé dans la démo. Les temps incluent le transport local.
"""
from concurrent.futures import ThreadPoolExecutor
from math import ceil
import os
from pathlib import Path
from statistics import median
import subprocess
from threading import Barrier
from time import perf_counter

from integration import args, call, rpc

WORKERS = 4
REPEATS = 10
YEAR = {"from": "2025-01-01", "to": "2025-12-31"}
TOTAL_HT = sum((1 + i % 100) * (1 + i % 5) for i in range(50000))


def tools(_):
    names = {t["name"] for t in rpc("tools/list")["tools"]}
    if args.compact:
        assert names == {"server_info", "dolibarr_help", "dolibarr_search", "dolibarr_describe", "dolibarr_read"}
    else:
        assert {"invoice_get", "thirdparty_list", "product_list", "invoice_totals"} <= names
        assert not names.intersection({"dolibarr_preview", "invoice_create", "thirdparty_create"})


def lookup(tool, query, expected, ambiguous):
    data = call(tool, query=query, limit=1)
    assert data["count"] == 1 and int(data["rows"][0]["id"]) == expected
    assert data["selection"]["status"] == ("ambiguous" if ambiguous else "single")
    assert data["selection"]["has_more"] is ambiguous


def invoice(i):
    n = 1 + (i * 7919) % 50000
    doc = call("invoice_get", ref=f"FA-{n:05d}")
    assert doc["id"] == n and doc["status"] == 1 and doc["thirdparty_id"] == 1 + (n - 1) % 20000
    line, = doc["lines"]
    assert line["product_id"] == 1 + (n - 1) % 10000 and float(line["quantity"]) == 1 + (n - 1) % 5
    assert round(float(doc["total_ttc"]) * 100) == 120 * (1 + (n - 1) % 100) * (1 + (n - 1) % 5)


def totals(_):
    data = call("invoice_totals", **YEAR)
    assert data["currency"] == "EUR" and int(data["document_count"]) == 50000
    assert float(data["total_ht"]) == TOTAL_HT and float(data["total_ttc"]) == TOTAL_HT * 1.2


def measure(label, action):
    action(0)  # Précharger le schéma et vérifier le résultat hors chronométrage.
    start = Barrier(WORKERS, timeout=30)

    def series(worker):
        timings = []
        start.wait()
        for step in range(REPEATS):
            before = perf_counter()
            action(1 + step * WORKERS + worker)
            timings.append((perf_counter() - before) * 1000)
        return timings

    with ThreadPoolExecutor(max_workers=WORKERS) as pool:
        samples = sorted(t for batch in pool.map(series, range(WORKERS)) for t in batch)
    p95 = samples[ceil(len(samples) * 0.95) - 1]
    print(f"{label} — {len(samples)} succès, médiane {median(samples):.1f} ms, p95 {p95:.1f} ms")


def main():
    if not args.write_demo or args.host or os.getenv("MCPSERVER_DEMO") != "1" or not os.getenv("MCP_DEMO_HTDOCS"):
        raise SystemExit("Démo jetable locale, MCPSERVER_DEMO=1, MCP_DEMO_HTDOCS et --write-demo requis.")
    info = call("server_info")
    assert info["user_id"] == info["entity"] == 1 and info["compact"] == args.compact and info["currency"] == "EUR"
    assert info["read_only"] and not info["email_enabled"] and info["profiles"]["entity"] == "observer"
    subprocess.run(["php", str(Path(__file__).with_name("scale_fixtures.php")), "--write-demo"], check=True)
    print("Compact" if args.compact else "Standard", f"— Dolibarr {info['dolibarr']}, MCP {info['module']}, "
          f"{WORKERS} connexions, même compte, 20 000 tiers, 10 000 produits, 50 000 factures à une ligne.")
    totals(0)
    measure("tools/list", tools)
    measure("Tiers, code unique", lambda i: lookup("thirdparty_list", f"CL-{20000-i:05d}", 20000-i, False))
    measure("Tiers, nom ambigu", lambda i: lookup("thirdparty_list", f"Atelier {10000-i:05d}", 19999-2*i, True))
    measure("Produit, référence unique", lambda i: lookup("product_list", f"ART-{10000-i:05d}", 10000-i, False))
    measure("Produit, libellé ambigu", lambda i: lookup("product_list", f"Composant {5000-i:05d}", 9999-2*i, True))
    measure("invoice_get", invoice)
    measure("invoice_totals", totals)


if __name__ == "__main__":
    main()
