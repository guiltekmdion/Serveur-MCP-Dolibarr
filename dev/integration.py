"""Tests HTTP sur une démo Dolibarr locale, isolée et jetable. Aucune clé de production."""
import argparse
from collections import Counter
import datetime
from functools import lru_cache
import json
import os
import urllib.error
import urllib.request
import uuid

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument("--port", type=int, default=8080)
parser.add_argument("--host", help="Hôte configuré dans la démo, connexion toujours limitée à 127.0.0.1")
parser.add_argument("--write-demo", action="store_true", help="Crée des données fictives dans la démo")
parser.add_argument("--compact", action="store_true", help="Tester le mode compact déjà activé dans cette démo")
parser.add_argument("--report", action="store_true", help="Ajouter un bilan JSON par opération à la recette complète")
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
tested = Counter()
rejected = Counter()


def rpc(method, key="demo-mcp-key-123", *, host=None, origin=None, idempotency_key=None, request_key=None, **params):
    headers = {"Accept": "application/json, text/event-stream", "Content-Type": "application/json",
               "Mcp-Method": method, "MCP-Protocol-Version": version}
    if key:
        headers["DOLAPIKEY"] = key
    if host or args.host:
        headers["Host"] = host or args.host
    if idempotency_key is not None:
        headers["Idempotency-Key"] = idempotency_key
    if origin:
        headers["Origin"] = origin
    if "name" in params or "uri" in params:
        headers["Mcp-Name"] = params.get("name") or params["uri"]
    params["_meta"] = {"io.modelcontextprotocol/protocolVersion": version,
                       "io.modelcontextprotocol/clientCapabilities": {},
                       "io.modelcontextprotocol/clientInfo": {"name": "local-test", "version": "1"}}
    if request_key is not None:
        params["_meta"]["guiltek.fr/idempotencyKey"] = request_key
    body = {"jsonrpc": "2.0", "id": 1, "method": method, "params": params}
    request = urllib.request.Request(endpoint, json.dumps(body).encode(), headers)
    with http.open(request, timeout=30) as response:
        return json.load(response)["result"]


def invalid_call(tool, **values):
    """Un rejet de schéma du SDK est une erreur JSON-RPC, avant tout appel métier."""
    try:
        rpc("tools/call", name=tool, arguments=values)
    except urllib.error.HTTPError as error:
        assert error.code == 400
        assert json.load(error)["error"]["code"] == -32602
    else:
        raise AssertionError(f"Appel invalide accepté pour {tool}")


@lru_cache(maxsize=256)
def describe(tool):
    result = rpc("tools/call", name="dolibarr_describe", arguments={"name": tool})
    assert not result.get("isError"), (tool, result)
    schema = result["structuredContent"]
    assert schema["name"] == tool and schema["inputSchema"]["type"] == "object"
    assert isinstance(schema["annotations"]["readOnlyHint"], bool)
    return schema


def catalog():
    page = rpc("tools/list")
    assert not page.get("nextCursor")
    tools = {t["name"]: t for t in page["tools"]}
    assert len(tools) == len(page["tools"])
    if not args.compact:
        assert "dolibarr_search" not in tools, "Relancer avec --compact"
        return tools
    expected = {"server_info", "dolibarr_help", "dolibarr_search", "dolibarr_describe", "dolibarr_read"}
    assert set(tools) in (expected, expected | {"dolibarr_write"}), "Activer le mode compact sur la démo"
    assert all(t["annotations"]["readOnlyHint"] == (name != "dolibarr_write") for name, t in tools.items())
    available = {}
    total = None
    while total is None or len(available) < total:
        result = rpc("tools/call", name="dolibarr_search", arguments={"limit": 20, "offset": len(available)})
        assert not result.get("isError"), result
        data = result["structuredContent"]
        if total is None:
            total = data["total"]
        assert total == data["total"] and 0 < len(data["tools"]) <= 20
        for item in data["tools"]:
            name = item["name"]
            assert name not in available and "inputSchema" not in item
            schema = describe(name)
            assert item["readOnlyHint"] == schema["annotations"]["readOnlyHint"]
            available[name] = schema
        assert data["next_offset"] == (len(available) if len(available) < total else None)
    assert len(available) == total
    assert ("dolibarr_write" in tools) == any(not t["annotations"]["readOnlyHint"] for t in available.values())
    assert rpc("tools/list") == page, "La découverte a modifié le catalogue de cette connexion"
    return available


def compact_checks(info):
    def compact(operation, **values):
        return rpc("tools/call", name="dolibarr_" + operation, arguments=values)

    assert info["compact"] and compact("read", name="server_info", arguments={})["structuredContent"] == info
    for query in ["thirdparty_get", "supplier_get", "product_sell_price"]:
        data = compact("search", query=query, limit=1)["structuredContent"]
        assert data["tools"][0]["name"] == query, (query, data)
    for params in [dict(limit=0), dict(limit=21), dict(offset=-1), dict(query="x" * 513)]:
        invalid_call("dolibarr_search", **params)
    for hidden in ["nonexistent", "dolibarr_read", "proposal_reminder_send"]:
        assert compact("describe", name=hidden)["isError"]
    invalid_call("thirdparty_list", limit=1)
    invalid_call("dolibarr_read", name="thirdparty_list", arguments={"limit": "1"})
    if args.write_demo:
        for query, operation in [("sous-totaux", "sales_add_subtotal"), ("refuser un devis", "proposal_close"),
                                 ("VALIDITÉ du devis", "proposal_set_validity"),
                                 ("facturation partielle", "shipment_billing_preview")]:
            result = compact("search", query=query, limit=1)["structuredContent"]
            assert result["tools"][0]["name"] == operation, (query, result)
        assert compact("read", name="thirdparty_create", arguments={"name": token})["isError"]
        rows = compact("read", name="thirdparty_list", arguments={"query": token})
        assert rows["structuredContent"]["count"] == 0
    if not info["read_only"]:
        assert compact("write", name="thirdparty_list", arguments={})["isError"]


def invoke(tool, reject=False, **values):
    if args.compact:
        read = describe(tool)["annotations"]["readOnlyHint"]
        name = "dolibarr_read" if read else "dolibarr_write"
        values = {"name": tool, "arguments": values}
    else:
        name = tool
    result = rpc("tools/call", name=name, arguments=values)
    if os.getenv("MCP_DEMO_APPROVALS") == "1":
        from approval_test import approve_demo
        if approve_demo(result):
            result = rpc("tools/call", name=name, arguments=values)
    assert not result.get("isError") or "MCP_APPROVAL_REQUIRED" not in str(result.get("content", [])), "Accord web de la démo requis"
    assert bool(result.get("isError")) == reject, (tool, result)
    (rejected if reject else tested)[tool] += 1
    return result


def call(tool, reject=False, **values):
    result = invoke(tool, reject=reject, **values)
    if not reject:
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
    tools = catalog()
    names = set(tools)
    if args.compact:
        compact_checks(info)
    assert ("document_download" in names) == info["download_enabled"]
    assert ("document_attach" in names) == info["upload_enabled"]
    assert "proposal_reminder_send" not in names
    reads = {name for name, t in tools.items() if t["annotations"]["readOnlyHint"]}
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
    order = call("supplier_order_create", **supplier, quantity=2, unit_price_ht=20)
    assert int(call("supplier_order_list", supplier_id=party, status=0)["rows"][0]["id"]) == order["id"]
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
    assert int(call("ticket_list", **linked)["rows"][0]["id"]) == ticket
    event = dict(date=today, time="15:00", minutes=30, **linked)
    visit = call("intervention_create", description="Test", **event)["id"]
    call("intervention_get", id=visit)
    assert int(call("intervention_list", **linked)["rows"][0]["id"]) == visit
    meeting = call("agenda_create", label=token, **event)["id"]
    call("agenda_get", id=meeting)
    assert meeting in {int(e["id"]) for e in call("agenda_list", **linked)["rows"]}
    contract = call("contract_create", **linked, start=today, description="Support", unit_price_ht=50, vat_rate=20)["id"]
    call("contract_get", id=contract)
    assert int(call("contract_list", **linked)["rows"][0]["id"]) == contract


if __name__ == "__main__":
    info = smoke()
    if args.write_demo:
        assert not info["read_only"] and not info["email_enabled"]
        business()
    print(f"Succès pour {len(tested)} outils distincts, plus les refus attendus.")
