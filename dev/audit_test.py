"""Diagnostic du journal sur une démo locale de Dolibarr, sans écriture métier."""
import html
import os
import re
from integration import args, call, token, rpc
from oauth_test import Demo, field

AUDIT = "/custom/mcpserver/admin/audit.php"


def main():
    if not args.write_demo or os.getenv("MCPSERVER_DEMO") != "1" or not 1 <= args.port <= 65535:
        raise SystemExit("Démo jetable locale et --write-demo requis pour tester la session d’administration.")
    info = call("server_info")
    assert info["user_id"] == 1 and info["entity"] == 1 and info["compact"] == args.compact
    private = "NePasEnregistrer" + token
    call("thirdparty_list", query=private, limit=1)
    call("thirdparty_get", id=2147483647, reject=True)
    if not info['read_only'] and info['profiles']['entity'] == 'custom':
        from approval_test import required, decide
        name, values = 'thirdparty_delete', dict(id=2147483647, confirm_name=private)
        if args.compact:
            name, values = 'dolibarr_write', dict(name=name, arguments=values)
        request = required(rpc('tools/call', name=name, arguments=values))
        assert request
        decide(request, 'deny')
        assert 'MCP_APPROVAL_DENIED' in rpc('tools/call', name=name, arguments=values)['content'][0]['text']
    # Le client ne suit pas les redirections. Seule l’adresse locale de la démo peut recevoir cette session.
    web = Demo(args.port)
    web.base = f"http://127.0.0.1:{args.port}"
    page = web.page(AUDIT)
    assert 'id="login"' in page and "thirdparty_list" not in page
    login = re.search(r'<form\b[^>]*id="login"[^>]*action="([^"]+)"', page)
    assert login and html.unescape(login[1]).split("?")[0] == AUDIT
    form = dict(token=field(page, "token"), actionlogin="login", loginfunction="loginfunction",
                username="admin", password="admin")
    web.request(html.unescape(login[1]), web=True, form=form)
    page = web.page(AUDIT + "?audit_tool=thirdparty&audit_user=1&audit_app=api")
    assert "thirdparty_list</td>" in page and "thirdparty_get</td>" in page and "id=2147483647" in page
    assert "1 · admin</td>" in html.unescape(page)
    assert private not in page and "demo-mcp-key-123" not in page and "dolibarr_read</td>" not in page
    if not info['read_only'] and info['profiles']['entity'] == 'custom':
        for state in ('pending', 'blocked'):
            assert 'thirdparty_delete</td>' in web.page(AUDIT + '?audit_status=' + state)
    success = web.page(AUDIT + "?audit_status=ok&audit_tool=thirdparty")
    assert "thirdparty_list</td>" in success and "thirdparty_get</td>" not in success
    assert "thirdparty_list</td>" not in web.page(AUDIT + "?audit_user=2")
    assert "thirdparty_list</td>" not in web.page(AUDIT + "?audit_app=oauth")
    web.request(AUDIT, web=True, form=dict(token=field(web.page(AUDIT), "token"), audit_days=8), status=(400,))
    web.request(AUDIT, web=True, form=dict(token="invalide", audit_days=1), status=(403,))
    print("Journal HTTP filtré, conservation, accès administratif et absence de contenu sensible vérifiés.")


if __name__ == "__main__":
    main()
