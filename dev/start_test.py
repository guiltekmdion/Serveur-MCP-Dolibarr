"""Tester les deux modes sur une démo HTTPS locale jetable avec profil Observateur."""
import argparse
import os
from oauth_test import Demo, field

PAGE = "/custom/mcpserver/admin/start.php"


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--port", type=int, default=18443)
    parser.add_argument("--write-demo", action="store_true")
    parser.add_argument("--compact", action="store_true")
    args = parser.parse_args()
    if not args.write_demo or os.getenv("MCPSERVER_DEMO") != "1" or not 1 <= args.port <= 65535:
        raise SystemExit("Démo HTTPS locale et --write-demo requis.")
    web = Demo(args.port, args.compact)

    def info():
        return web.rpc(name="server_info")["result"]["structuredContent"]

    before = info()
    assert before["user_id"] == 1 and before["entity"] == 1
    assert before["profiles"]["entity"] == "observer" and before["read_only"]
    page = web.login(PAGE)
    assert 'value="start"' in page and 'value="pause"' in page and web.resource in page
    assert 'demo-mcp-key-123' not in page
    web.request(PAGE, web=True, form=dict(token="invalide", action="pause"), status=(403,))
    assert before == info()
    web.request(PAGE, web=True, form=dict(token=field(web.page(PAGE), "token"), action="start",
                mode="invalide"), status=(400,))
    assert before == info()

    def change(action, mode):
        web.request(PAGE, web=True, form=dict(token=field(web.page(PAGE), "token"),
                    action=action, mode=mode), status=(303,))

    change("pause", "")
    assert 'value="pause"' not in web.page(PAGE)
    assert web.rpc(status=503)["error"]
    change("start", "compact" if args.compact else "standard")
    after = info()
    assert after["compact"] == args.compact and after["read_only"]
    assert before["profiles"] == after["profiles"]
    assert not any(after[k] for k in ("download_enabled", "upload_enabled", "email_enabled"))
    tools = web.tools()
    assert all(tools.values()) and "thirdparty_list" in tools and "invoice_list" not in tools
    assert "thirdparty_create" not in tools
    print("Démarrage HTTPS, CSRF, fermeture, reprise, domaine tiers et lecture seule vérifiés.")


if __name__ == "__main__":
    main()
