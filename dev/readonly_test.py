"""Contrôler le profil de lecture seule de la démo HTTP, y compris les opérations masquées."""
from pathlib import Path
import re
from integration import args, call, catalog, invalid_call, rpc


def main():
    info = call("server_info")
    if args.write_demo or not info["read_only"] or info["compact"] != args.compact or info["email_enabled"]:
        raise SystemExit("Démo en lecture seule, sans envoi et sans --write-demo requise.")
    visible = catalog()
    assert "dolibarr_preview" not in visible
    assert visible and all(item["annotations"]["readOnlyHint"] for item in visible.values())
    docs = (Path(__file__).resolve().parents[1] / "docs" / "CATALOGUE.md").read_text(encoding="utf-8")
    writes = set(re.findall(r"^\| `([a-z0-9_]+)` \| Écriture \|", docs, re.M))
    assert writes and writes.isdisjoint(visible)
    for name in sorted(writes):
        # Une écriture n’est jamais invoquée avec des paramètres métier valides.
        if args.compact:
            response = rpc("tools/call", name="dolibarr_search", arguments={"query": name})
            assert not response.get("isError") and response["structuredContent"]["tools"] == [], name
            assert rpc("tools/call", name="dolibarr_describe", arguments={"name": name})["isError"], name
        else:
            invalid_call(name)
    if args.compact:
        invalid_call("dolibarr_write", name="thirdparty_create", arguments={})
    print(f"{len(visible)} lectures disponibles, {len(writes)} écritures absentes et inaccessibles.")


if __name__ == "__main__":
    main()
