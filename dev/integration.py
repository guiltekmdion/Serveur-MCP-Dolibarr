"""Tests HTTP sur une démo Dolibarr locale, isolée et jetable. Aucune clé de production."""
import argparse
import datetime
import json
import urllib.error
import urllib.request
import uuid

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument("--port", type=int, default=8080)
parser.add_argument("--host", help="Hôte configuré dans la démo, connexion toujours limitée à 127.0.0.1")
parser.add_argument("--write-demo", action="store_true", help="Crée des données fictives dans la démo")
args = parser.parse_args()
endpoint = f"http://127.0.0.1:{args.port}/custom/mcpserver/mcp/server.php"
if not __debug__:
    raise SystemExit("Exécuter sans -O pour conserver les assertions.")


class LocalOnly(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        raise AssertionError("Redirection interdite")


http = urllib.request.build_opener(urllib.request.ProxyHandler({}), LocalOnly())
version = "2026-07-28"
today = datetime.date.today().isoformat()
token = uuid.uuid4().hex[:10]
tested = set()


def rpc(method, key="demo-mcp-key-123", *, host=None, origin=None, **params):
    headers = {"Accept": "application/json, text/event-stream", "Content-Type": "application/json",
               "Mcp-Method": method, "MCP-Protocol-Version": version}
    if key:
        headers["DOLAPIKEY"] = key
    if host or args.host:
        headers["Host"] = host or args.host
    if origin:
        headers["Origin"] = origin
    if "name" in params or "uri" in params:
        headers["Mcp-Name"] = params.get("name") or params["uri"]
    params["_meta"] = {"io.modelcontextprotocol/protocolVersion": version,
                       "io.modelcontextprotocol/clientCapabilities": {},
                       "io.modelcontextprotocol/clientInfo": {"name": "local-test", "version": "1"}}
    body = {"jsonrpc": "2.0", "id": 1, "method": method, "params": params}
    request = urllib.request.Request(endpoint, json.dumps(body).encode(), headers)
    with http.open(request, timeout=30) as response:
        return json.load(response)["result"]


def call(tool, reject=False, **values):
    result = rpc("tools/call", name=tool, arguments=values)
    assert bool(result.get("isError")) == reject, (tool, result)
    if not reject:
        tested.add(tool)
        return result["structuredContent"]


def smoke():
    for options, code in [({"key": ""}, 401), ({"key": "bad-key"}, 403),
                          ({"host": "other.invalid"}, 403), ({"origin": "https://other.invalid"}, 403)]:
        try:
            rpc("tools/list", **options)
        except urllib.error.HTTPError as err:
            assert err.code == code
        else:
            raise AssertionError("Requête non autorisée acceptée")
    info = call("server_info")
    page = rpc("tools/list")
    tools = page["tools"]
    names = {t["name"] for t in tools}
    assert len(names) == len(tools) and not page.get("nextCursor")
    assert ("document_download" in names) == info["download_enabled"]
    assert ("document_attach" in names) == info["upload_enabled"]
    assert "proposal_reminder_send" not in names
    reads = {t["name"] for t in tools if t["annotations"]["readOnlyHint"]}
    assert {"server_info", "thirdparty_list", "supplier_get", "product_sell_price"} <= reads
    assert (names == reads) == info["read_only"]
    if not info["read_only"]:
        assert {"supplier_validate", "invoice_record_transfer", "shipment_create"} <= names - reads
    uris = {r["uri"] for r in rpc("resources/list")["resources"]}
    uri = "dolibarr://server/info"
    assert {uri, "dolibarr://help"} == uris
    assert "dolibarr_help" in reads
    summary = call("dolibarr_help")
    assert summary["mode"] == "summary" and not summary["articles"]
    guide = json.loads(rpc("resources/read", uri="dolibarr://help")["contents"][0]["text"])
    assert guide["mode"] == "guide"
    assert {t["id"] for t in summary["topics"]} == {a["id"] for a in guide["articles"]}
    assert all(a["steps"] and set(a["tools"]) <= names for a in guide["articles"])
    for query, topic in [("Comment facturer une expédition partielle ?", "facturation-expedition"),
                         ("Comment facturer uniquement les trois articles que je viens d’expédier ?", "facturation-expedition"),
                         ("Comment régler partiellement ma facture ?", "paiement-partiel"),
                         ("shipment_billing_preview", "facturation-expedition"), ("devis", "devis"),
                         ("Comment utiliser les sous-totaux sur un devis ?", "sous-totaux"),
                         ("validité du devis", "devis"), ("refuser une commande fournisseur", "commande-fournisseur")]:
        result = call("dolibarr_help", query=query)
        assert result["mode"] == "results" and result["articles"][0]["id"] == topic, (query, result)
    assert call("dolibarr_help", query="xyzzy")["mode"] == "summary"
    context = json.loads(rpc("resources/read", uri=uri)["contents"][0]["text"])
    assert context == info
    prompts = {p["name"] for p in rpc("prompts/list")["prompts"]}
    assert prompts == {"customer_brief", "payment_calendar"}
    for name, values in [("customer_brief", {"thirdparty_id": "1"}),
                         ("payment_calendar", {"from": today, "to": today})]:
        assert rpc("prompts/get", name=name, arguments=values)["messages"]
    call("thirdparty_list", limitt=5, reject=True)
    call("thirdparty_list", limit=0, reject=True)
    call("thirdparty_list", offset=-1, reject=True)
    call("thirdparty_list", limit=101, reject=True)
    call("thirdparty_list", limit=1)
    print(f"{len(names)} outils, deux prompts et deux ressources vérifiés.")
    return info


def business():
    party = call("thirdparty_create", name="Démo "+token, email="client@example.invalid", fournisseur=1)["id"]
    linked = {"thirdparty_id": party}
    assert call("thirdparty_list", query=token)["rows"][0]["id"] == party
    call("thirdparty_update", id=party, name="Modifié "+token)
    assert call("thirdparty_get", id=party)["name"] == "Modifié "+token
    contact = call("contact_create", **linked, lastname=token)["id"]
    call("contact_update", id=contact, mobile="0612345678")
    assert call("contact_get", id=contact)["phone_mobile"] == "0612345678"
    assert call("contact_list", **linked)["count"] == 1
    call("contact_delete", id=contact, confirm_lastname="incorrect", reject=True)
    call("contact_delete", id=contact, confirm_lastname=token)
    product = call("product_create", ref=token, label="Produit", price_ht=10, vat_rate=20)["id"]
    call("product_update_price", id=product, price_ht=15)
    assert float(call("product_get", id=product)["price_ht"]) == 15
    warehouse = call("warehouse_create", ref="WH"+token)["id"]
    stock = {"product_id": product, "warehouse_id": warehouse}
    for quantity in [5, -2]:
        call("stock_movement_create", **stock, quantity=quantity, confirm_ref=token, label="Test")
    assert float(call("stock_list", **stock)["rows"][0]["quantity"]) == 3
    assert call("stock_movement_list", **stock)["count"] == 2
    for kind in ["proposal", "order", "invoice"]:
        doc = call(kind+"_create", **linked)["id"]
        call(kind+"_add_line", id=doc, quantity=3, description="Service", unit_price_ht=100, vat_rate=20)
        draft = call(kind+"_get", id=doc)
        assert float(draft["total_ttc"]) == 360
        call("sales_validate", kind=kind, id=doc, expected_ref=draft["ref"], expected_total_ttc=10, reject=True)
        assert call(kind+"_get", id=doc)["status"] == 0
        assert call(kind+"_list", **linked)["count"] == 1
        if kind == "proposal":
            call("order_from_proposal", proposal_id=doc, reject=True)
        if kind == "order":
            call("invoice_from_order", order_id=doc, reject=True)
    supplier = dict(supplier_id=party, description="Transport", vat_rate=20)
    call("supplier_order_create", **supplier, quantity=2, unit_price_ht=20)
    call("supplier_invoice_create", **supplier, supplier_ref=token, date=today, due_date=today, amount_ht=100)
    assert float(call("supplier_invoice_list", supplier_id=party)["rows"][0]["total_ttc"]) == 120
    project = call("project_create", title=token, **linked)["id"]
    call("project_status", id=project, action="open")
    task = call("task_create", project_id=project, label="Essai")["id"]
    call("task_progress", id=task, progress=50)
    call("task_log_time", id=task, date=today, minutes=30)
    assert int(call("task_list", project_id=project, mine_only=True)["rows"][0]["progress"]) == 50
    ticket = call("ticket_create", **linked, subject=token, message="Test")["id"]
    call("ticket_priority", id=ticket, severity="HIGH")
    assert call("ticket_get", id=ticket)["severity_code"] == "HIGH"
    event = dict(date=today, time="15:00", minutes=30, **linked)
    visit = call("intervention_create", description="Test", **event)["id"]
    call("intervention_get", id=visit)
    meeting = call("agenda_create", label=token, **event)["id"]
    call("agenda_get", id=meeting)
    contract = call("contract_create", **linked, start=today, description="Support", unit_price_ht=50, vat_rate=20)["id"]
    call("contract_get", id=contract)


if __name__ == "__main__":
    info = smoke()
    if args.write_demo:
        assert not info["read_only"] and not info["email_enabled"]
        business()
    print(f"Succès pour {len(tested)} outils distincts, plus les refus attendus.")
