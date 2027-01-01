"""Contrôle du second accord sur une démo locale HTTP jetable, hors production.

Avec le compte et le mot de passe admin de démonstration et la politique de
recette exhaustive, lancer python3 dev/approval_test.py --write-demo [--compact].
L’utilitaire approve_demo ne s'active que sur demande lors des autres recettes.
"""
import html
import os
import re
import subprocess
import uuid
from concurrent.futures import ThreadPoolExecutor
from functools import lru_cache

from oauth_test import Demo, field

PAGE = "/custom/mcpserver/admin/approvals.php?request="
DEMO_KEYS = {"admin": "demo-mcp-key-123", "demo-approver-115": "demo-approver-115-key", "local-mail": "mail-fake-demo"}


def required(result):
    if not result.get("isError"):
        return None
    text = result["content"][0]["text"]
    if "MCP_APPROVAL_REQUIRED" not in text:
        return None
    match = re.search(re.escape(PAGE) + r"([a-f0-9]{32})\b", text)
    assert match, "Lien de décision absent"
    return match[1]


@lru_cache(maxsize=3)
def browser(login="admin"):
    from integration import args, rpc
    if login not in DEMO_KEYS:
        raise SystemExit("Compte de démonstration inconnu.")
    if not args.write_demo or os.getenv("MCPSERVER_DEMO") != "1" or not 1 <= args.port <= 65535:
        raise SystemExit("Démo isolée locale et --write-demo requis pour tester les accords.")
    info = rpc("tools/call", key=DEMO_KEYS[login], name="server_info", arguments={})["structuredContent"]
    assert info["entity"] == 1 and (info["user_id"] == 1) == (login == "admin")
    # Ne jamais envoyer les identifiants à l'URL retournée par l'outil.
    web = Demo(args.port)
    web.base = f"http://127.0.0.1:{args.port}"
    web.demo_login = login
    return web


def open_review(web, request):
    path = PAGE + request
    page = web.page(path)
    if 'id="login"' in page:
        page = web.request(path, web=True, form=dict(token=field(page, 'token'), actionlogin='login',
                           loginfunction='loginfunction', username=web.demo_login, password='admin'))[1]
    assert 'value="approve"' in page and 'value="deny"' in page, "Écran de décision absent"
    assert f"· {web.demo_login} ·" in page
    return page


def decide(request, decision, *, login="admin", expected=""):
    web = browser(login)
    page = open_review(web, request)
    assert expected in html.unescape(page)
    result = web.request(PAGE + request, web=True, form=dict(token=field(page, "token"), decision=decision))[1]
    assert ("Accord enregistré" if decision == "approve" else "Demande refusée") in result


def approve_demo(result, login="admin"):
    if os.getenv("MCP_DEMO_APPROVALS") != "1":
        return False
    request = required(result)
    if not request:
        return False
    decide(request, "approve", login=login)
    return True


def expire(request):
    # Vieillir uniquement la demande de cette recette, après contrôle de la démo.
    fixture = r"""
    if (PHP_SAPI !== 'cli' || getenv('MCPSERVER_DEMO') !== '1' || !getenv('MCP_DEMO_HTDOCS')) exit(1);
    define('NOSESSION', '1');
    require getenv('MCP_DEMO_HTDOCS').'/master.inc.php';
    if (!empty($dolibarr_main_prod) || $dolibarr_main_db_host !== '127.0.0.1' || (int) $conf->entity !== 1
        || !getDolGlobalInt('MAIN_DISABLE_ALL_MAILS') || $user->fetch(1) <= 0 || $user->api_key !== 'demo-mcp-key-123'
        || !preg_match('/^[a-f0-9]{32}$/D', $argv[1])) exit(2);
    $file = DOL_DATA_ROOT.'/mcpserver/approvals/1/1/'.$argv[1].'.json';
    $item = json_decode(file_get_contents($file), true, 8, JSON_THROW_ON_ERROR);
    if ($item['state'] !== 'approved') exit(3);
    $item['expires'] = time() - 1;
    if (!file_put_contents($file, json_encode($item), LOCK_EX)) exit(4);
    """
    subprocess.run(["php", "-r", fixture, request], check=True)


def main():
    from integration import args, call, rpc
    os.environ.pop("MCP_DEMO_APPROVALS", None)
    web = browser("admin")
    info = call("server_info")
    assert info["user_id"] == 1 and info["entity"] == 1 and not info["read_only"] and not info["email_enabled"]
    label = "Accord " + uuid.uuid4().hex[:12]
    party = call("thirdparty_create", name=label)["id"]

    def delete(name=label):
        tool, values = "thirdparty_delete", {"id": party, "confirm_name": name}
        if args.compact:
            tool, values = "dolibarr_write", {"name": tool, "arguments": values}
        return rpc("tools/call", name=tool, arguments=values)

    assert "bidirectionnels" in delete(label + "\u202e")["content"][0]["text"]
    refused = required(delete(label + " refus"))
    assert refused
    decide(refused, "deny", expected=label)
    assert "MCP_APPROVAL_DENIED" in delete(label + " refus")["content"][0]["text"]
    first = required(delete())
    assert first and first != refused and required(delete()) == first
    page = open_review(web, first)
    assert "thirdparty_delete" in page and label in page
    web.request(PAGE + first, web=True, form=dict(token="invalide", decision="approve"), status=(200, 400, 403))
    assert required(delete()) == first
    decide(first, "approve", expected=label)
    expire(first)
    current = required(delete())
    assert current and current != first
    web.request(PAGE + first, web=True, status=(409,))
    decide(current, "approve", expected=label)
    assert required(delete(label + " autre")) not in (None, current)
    assert call("thirdparty_get", id=party)["name"] == label
    with ThreadPoolExecutor(max_workers=2) as pool:
        results = list(pool.map(lambda _: delete(), range(2)))
    assert sum(bool(item.get("structuredContent", {}).get("deleted")) for item in results) == 1
    assert sum(bool(required(item)) for item in results) == 1
    call("thirdparty_get", id=party, reject=True)
    print("Accord web vérifié, refus, CSRF, expiration, changement d’arguments et usage unique concurrent.")


if __name__ == "__main__":
    main()
