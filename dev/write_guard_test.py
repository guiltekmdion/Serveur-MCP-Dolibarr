"""Rejeu d’une écriture sur la démo locale. Aucune donnée réelle ni envoi de mail."""
import uuid
from integration import args, call, rpc


def create(name, **options):
    tool, values = "thirdparty_create", {"name": name}
    if args.compact:
        tool, values = "dolibarr_write", {"name": tool, "arguments": values}
    return rpc("tools/call", name=tool, arguments=values, **options)


def main():
    if not args.write_demo:
        raise SystemExit("Démo jetable et --write-demo requis.")
    key = uuid.uuid4().hex
    name = "Test rejeu " + key[:10]
    assert create(name, request_key="court")["isError"]
    assert create(name, request_key=key, idempotency_key=uuid.uuid4().hex)["isError"]
    assert call("thirdparty_list", query=name)["count"] == 0
    assert rpc("tools/call", name="server_info", arguments={}, request_key=key)["structuredContent"]["user_id"]
    party = create(name, request_key=key)["structuredContent"]["id"]
    for suffix, options in (("", {"idempotency_key": key}), (" bis", {"request_key": key})):
        error = create(name + suffix, **options)
        assert error["isError"] and "déjà demandée" in error["content"][0]["text"], error
    assert call("thirdparty_list", query=name)["count"] == 1
    assert call("thirdparty_delete", id=party, confirm_name=name)["deleted"]
    print("Clé d’écriture vérifiée via HTTP et métadonnées MCP.")


if __name__ == "__main__":
    main()
