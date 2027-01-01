"""Recette OAuth sur une démo HTTPS jetable, avec le compte et la clé publics de la démo.

    python3 dev/oauth_test.py --port 18443 --write-demo [--compact]

Le certificat du serveur local doit être approuvé (SSL_CERT_FILE si nécessaire).
Aucune redirection n'est suivie. Chaque client créé est supprimé à la fin.
"""
import argparse
import base64
import contextlib
import hashlib
import html
import http.cookiejar
import json
import re
import secrets
import urllib.error
import urllib.parse
import urllib.request


ROOT = "/custom/mcpserver"
ADMIN = ROOT + "/admin/oauth.php"
OAUTH = ROOT + "/oauth"
MCP = ROOT + "/mcp/server.php"
CALLBACK = "http://127.0.0.1:49192/callback"
READ = "mcp.read"
WRITE = "mcp.read mcp.write"


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def field(page, name):
    match = re.search(fr'<input\b[^>]*\bname="{name}"[^>]*\bvalue="([^"]+)"', page)
    assert match, f"Champ {name} absent"
    return match[1]


def enabled(page):
    # Le bouton propose la valeur opposée à celle enregistrée.
    switch = re.search(r'<button\b[^>]*name="value" value="([01])"', page)
    assert switch, "Réglage OAuth introuvable"
    return switch[1] == "0"


class Demo:
    def __init__(self, port, compact=False):
        self.compact = compact
        self.port = port
        self.base = f"https://127.0.0.1:{port}"
        self.resource = self.base + MCP
        self.cookies = http.cookiejar.CookieJar()
        self.web = urllib.request.build_opener(urllib.request.ProxyHandler({}), NoRedirect(),
                                              urllib.request.HTTPCookieProcessor(self.cookies))
        # Le client OAuth et les appels MCP ne doivent jamais hériter de la session admin.
        self.api = urllib.request.build_opener(urllib.request.ProxyHandler({}), NoRedirect())

    def request(self, path, *, web=False, form=None, body=None, headers=None, status=(200,)):
        headers = dict(headers or {})
        if form is not None:
            body = urllib.parse.urlencode(form).encode()
            headers["Content-Type"] = "application/x-www-form-urlencoded"
            if web:
                headers["Referer"] = self.base + path
        req = urllib.request.Request(self.base + path, body, headers)
        try:
            response = (self.web if web else self.api).open(req, timeout=30)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            # Ne jamais afficher de code, secret, jeton ou URL de consentement dans les journaux.
            assert response.status in status, f"{path.split('?')[0]} a renvoyé HTTP {response.status}"
            return response.headers, response.read().decode()

    def page(self, path):
        return self.request(path, web=True)[1]

    def submit(self, path, **params):
        return self.request(path, web=True, form=dict(token=field(self.page(path), "token"), **params))[1]

    def login(self, path):
        assert not self.cookies, "Session déjà ouverte"
        page = self.page(path)
        login = re.search(r'<form\b[^>]*id="login"[^>]*action="([^"]+)"', page)
        assert login, "Formulaire de connexion Dolibarr absent"
        action = html.unescape(login[1])
        # Dolibarr ajoute mainmenu, mais doit préserver tous les paramètres OAuth.
        suffix = "&" if "?" in path else "?"
        assert action in (path, path + suffix + "mainmenu=home"), "Demande perdue à la connexion"
        form = dict(token=field(page, "token"), actionlogin="login", loginfunction="loginfunction",
                    username="admin", password="admin")
        _, result = self.request(action, web=True, form=form)
        assert any(cookie.secure for cookie in self.cookies), "Cookie sécurisé requis"
        return result

    def discovery(self):
        issuer = self.base + OAUTH
        headers, _ = self.request(MCP, status=(401,))
        assert f'resource_metadata="{issuer}/resource.php"' in headers["WWW-Authenticate"]
        metadata = json.loads(self.request(OAUTH + "/metadata.php")[1])
        resource = json.loads(self.request(OAUTH + "/resource.php")[1])
        assert metadata["issuer"] == issuer
        assert metadata["authorization_endpoint"] == issuer + "/authorize.php"
        assert metadata["token_endpoint"] == issuer + "/token.php"
        assert metadata["code_challenge_methods_supported"] == ["S256"]
        assert {"authorization_code", "refresh_token"} <= set(metadata["grant_types_supported"])
        methods = set(metadata["token_endpoint_auth_methods_supported"])
        assert {"none", "client_secret_post", "client_secret_basic"} <= methods
        assert resource["resource"] == self.resource and resource["authorization_servers"] == [issuer]
        assert set(resource["scopes_supported"]) == set(WRITE.split())

    def authorize(self, client_id, decision, login=False, scope=WRITE):
        verifier = secrets.token_urlsafe(48)
        digest = hashlib.sha256(verifier.encode()).digest()
        challenge = base64.urlsafe_b64encode(digest).rstrip(b"=").decode()
        state = secrets.token_urlsafe(24)
        params = dict(response_type="code", client_id=client_id, redirect_uri=CALLBACK, state=state,
                      resource=self.resource, scope=scope, code_challenge_method="S256", code_challenge=challenge)
        path = OAUTH + "/authorize.php"
        if decision == "deny":
            for change in (dict(resource=self.base + "/autre"), dict(code_challenge_method="plain"),
                           dict(redirect_uri=CALLBACK + "/autre")):
                invalid = path + "?" + urllib.parse.urlencode({**params, **change})
                headers, _ = self.request(invalid, web=True, status=(400,))
                assert "Location" not in headers
        url = path + "?" + urllib.parse.urlencode(params)
        page = self.login(url) if login else self.page(url)
        assert f'name="decision" value="{decision}"' in page, "Consentement attendu absent"
        assert ('name="decision" value="approve"' in page) == (scope == WRITE)
        form = dict(token=field(page, "token"), consent_id=field(page, "consent_id"), decision=decision)
        headers, _ = self.request(path, web=True, form=form, status=(302, 303))
        redirect = urllib.parse.urlsplit(headers["Location"])
        assert redirect._replace(query="").geturl() == CALLBACK
        query = urllib.parse.parse_qs(redirect.query)
        assert query["state"] == [state] and query["iss"] == [self.base + OAUTH]
        if decision == "deny":
            assert query["error"] == ["access_denied"] and "code" not in query
            return
        assert "error" not in query and len(query["code"]) == 1
        return dict(grant_type="authorization_code", redirect_uri=CALLBACK, code=query["code"][0],
                    code_verifier=verifier, resource=self.resource)

    def exchange(self, client, grant, error=None, *, basic=False):
        auth = {}
        if basic:
            credentials = f'{client["client_id"]}:{client["client_secret"]}'.encode()
            auth["Authorization"] = "Basic " + base64.b64encode(credentials).decode()
        form = grant if basic else {**client, **grant}
        headers, body = self.request(OAUTH + "/token.php", form=form, headers=auth,
                                     status=(400, 401) if error else (200,))
        result = json.loads(body)
        if error:
            assert result.get("error") == error, f"Refus attendu {error}"
            assert "access_token" not in result and "refresh_token" not in result
            return
        assert "no-store" in headers["Cache-Control"]
        assert result["token_type"].lower() == "bearer" and result["expires_in"] > 0
        assert result["access_token"] and result["refresh_token"]
        return result

    def rpc(self, access=None, revoked=False, name=None, arguments=None, status=200):
        version = "2026-07-28"
        method = "tools/call" if name else "tools/list"
        headers = {"Accept": "application/json, text/event-stream", "Content-Type": "application/json",
                   "Mcp-Method": method, "MCP-Protocol-Version": version}
        if access is None:
            headers["DOLAPIKEY"] = "demo-mcp-key-123"
        else:
            headers["Authorization"] = "Bearer " + access
        meta = {"io.modelcontextprotocol/protocolVersion": version,
                "io.modelcontextprotocol/clientCapabilities": {}}
        params = {"_meta": meta}
        if name:
            headers["Mcp-Name"] = name
            params.update(name=name, arguments=arguments or {})
        body = json.dumps(dict(jsonrpc="2.0", id=1, method=method, params=params)).encode()
        status = (401,) if revoked else (status,)
        reply, data = self.request(MCP, body=body, headers=headers, status=status)
        if revoked:
            assert 'error="invalid_token"' in reply["WWW-Authenticate"]
            return
        return json.loads(data)

    def tools(self, access=None):
        result = self.rpc(access)["result"]
        assert not result.get("nextCursor")
        visible = {tool["name"]: tool["annotations"]["readOnlyHint"] for tool in result["tools"]}
        assert ("dolibarr_search" in visible) == self.compact, "Vérifier le mode de la démo et --compact"
        if not self.compact:
            return visible
        operations = {}
        offset = 0
        while offset is not None:
            reply = self.rpc(access, name="dolibarr_search", arguments={"limit": 20, "offset": offset})
            page = reply["result"]["structuredContent"]
            for item in page["tools"]:
                assert item["name"] not in operations
                operations[item["name"]] = item["readOnlyHint"]
            offset = page["next_offset"]
            assert offset is None or offset == len(operations) > 0
        assert len(operations) == page["total"]
        assert ("dolibarr_write" in visible) == (False in operations.values())
        return operations

    def exercise(self, client, other, catalog):
        cid = client["client_id"]
        confidential = "client_secret" in client
        grant = self.authorize(cid, "readonly", login=True)
        # Le second client enregistré utilise la même URL de retour, mais ne peut pas échanger ce code.
        self.exchange(other, grant, "invalid_grant", basic="client_secret" in other)
        if confidential:
            self.exchange(dict(client_id=cid), grant, "invalid_request")
            incorrect = dict(client, client_secret=secrets.token_hex(32))
            self.exchange(incorrect, grant, "invalid_client", basic=True)
            self.exchange(client, dict(grant, client_id=other["client_id"]), "invalid_client", basic=True)
        self.exchange(client, dict(grant, resource=self.base + "/autre"), "invalid_target")
        self.exchange(client, dict(grant, code_verifier=secrets.token_urlsafe(48)), "invalid_grant")
        tokens = self.exchange(client, grant)
        assert tokens["scope"] == READ
        self.exchange(client, dict(grant_type="refresh_token", refresh_token=tokens["refresh_token"],
                                   resource=self.resource, scope=WRITE), "invalid_scope")
        # Une connexion sans écriture ne peut pas en demander l’aperçu.
        readable = {name: ro for name, ro in catalog.items() if ro and name != "dolibarr_preview"}
        assert self.tools(tokens["access_token"]) == readable
        access = tokens["access_token"]
        inputs = {"name": "Écriture OAuth interdite"}
        denied = self.rpc(access, name="thirdparty_create", arguments=inputs, status=400)
        assert denied["error"]["code"] == -32602 and "Tool not found" in denied["error"]["message"]
        if self.compact:
            request = {"name": "thirdparty_create", "arguments": inputs}
            denied = self.rpc(access, name="dolibarr_write", arguments=request, status=400)
            assert denied["error"]["code"] == -32602
            assert self.rpc(access, name="dolibarr_read", arguments=request)["result"]["isError"]
            hidden = self.rpc(access, name="dolibarr_describe", arguments={"name": "thirdparty_create"})
            assert hidden["result"]["isError"]
            info = self.rpc(access, name="dolibarr_read", arguments={"name": "server_info"})
            assert info["result"]["structuredContent"]["read_only"]
        self.exchange(client, grant, "invalid_grant")
        self.rpc(tokens["access_token"], revoked=True)

        self.authorize(cid, "deny", scope=READ)
        grant = self.authorize(cid, "approve")
        tokens = self.exchange(client, grant, basic=confidential)
        assert set(tokens["scope"].split()) == set(WRITE.split())
        assert self.tools(tokens["access_token"]) == catalog
        refresh = dict(grant_type="refresh_token", refresh_token=tokens["refresh_token"], resource=self.resource)
        self.exchange(client, dict(refresh, resource=self.base + "/autre"), "invalid_target")
        rotated = self.exchange(client, refresh, basic=confidential)
        assert rotated["refresh_token"] != tokens["refresh_token"]
        assert self.tools(rotated["access_token"]) == catalog
        self.exchange(client, refresh, "invalid_grant")
        self.rpc(rotated["access_token"], revoked=True)

        current = self.exchange(client, self.authorize(cid, "approve"))
        assert self.tools(current["access_token"]) == catalog
        page = self.submit(OAUTH + "/connections.php", action="revoke", client_id=cid)
        assert page.rstrip().endswith("</html>") and cid not in page, "Page de révocation incomplète"
        self.rpc(current["access_token"], revoked=True)
        self.exchange(client, dict(refresh, refresh_token=current["refresh_token"]), "invalid_grant")

    @contextlib.contextmanager
    def client(self, confidential):
        page = self.submit(ADMIN, action="oauthadd", name="Démo " + secrets.token_hex(5),
                           redirect_uri=CALLBACK, confidential=int(confidential))
        cid = re.search(r'<code id="mcp-oauth-client-id">([^<]+)</code>', page)
        assert cid, "Client OAuth non créé"
        client = dict(client_id=cid[1])
        try:
            secret = re.search(r'<code id="mcp-oauth-secret">([^<]+)</code>', page)
            assert bool(secret) == confidential
            if secret:
                client["client_secret"] = secret[1]
            yield client
        finally:
            self.submit(ADMIN, action="oauthremove", client_id=cid[1])
            assert cid[1] not in self.page(ADMIN), "Client OAuth encore enregistré"

    def disable(self, clients, catalog):
        # Ne pas révoquer les autorisations d'autres applications installées sur la démo.
        page = self.page(ADMIN)
        registered = re.findall(r'<input\b[^>]*name="client_id" value="([^"]+)"', page)
        if (set(registered) != {c["client_id"] for c in clients}
                or page.count('value="oauthremove"') != len(clients)):
            print("Désactivation non testée, présence possible d'autres clients.")
            return
        issued = []
        for client in clients:
            grant = self.authorize(client["client_id"], "readonly")
            tokens = self.exchange(client, grant)
            assert self.tools(tokens["access_token"])["server_info"]
            issued.append((client, tokens))
        try:
            page = self.submit(ADMIN, action="oauthenable", value=0)
            assert not enabled(page)
            self.request(OAUTH + "/metadata.php", status=(404,))
            assert self.tools() == catalog
        finally:
            self.submit(ADMIN, action="oauthenable", value=1)
        # Une simple coupure temporaire ne suffit pas, les anciens jetons doivent rester inutilisables.
        self.discovery()
        for client, tokens in issued:
            self.rpc(tokens["access_token"], revoked=True)
            refresh = dict(grant_type="refresh_token", refresh_token=tokens["refresh_token"], resource=self.resource)
            self.exchange(client, refresh, "invalid_grant")
        print("Révocation des jetons confirmée après désactivation puis réactivation.")

    def run(self):
        catalog = self.tools()
        assert catalog["server_info"] and not catalog["thirdparty_create"], "Démo en écriture requise"
        self.login("/index.php")
        initial = enabled(self.page(ADMIN))
        try:
            if not initial:
                page = self.submit(ADMIN, action="oauthenable", value=1)
                assert enabled(page), "Activation OAuth impossible"
            self.discovery()
            with self.client(False) as public, self.client(True) as confidential:
                # Chaque client commence dans un navigateur sans la session d'administration.
                for client, other in ((public, confidential), (confidential, public)):
                    Demo(self.port, self.compact).exercise(client, other, catalog)
                    print("Flux OAuth vérifié pour le client", "confidentiel" if client is confidential else "public")
                if not initial:
                    self.disable((public, confidential), catalog)
        finally:
            if not initial and enabled(self.page(ADMIN)):
                self.submit(ADMIN, action="oauthenable", value=0)
            assert enabled(self.page(ADMIN)) == initial, "Réglage OAuth non restauré"
        assert self.tools() == catalog
        print("Réglage OAuth restauré et clé de démonstration vérifiée.")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__, allow_abbrev=False)
    parser.add_argument("--port", type=int, default=18443)
    parser.add_argument("--write-demo", action="store_true")
    parser.add_argument("--compact", action="store_true", help="Mode compact activé sur la démo")
    args = parser.parse_args()
    if not __debug__ or not args.write_demo or not 1 <= args.port <= 65535:
        parser.error("Démo HTTPS locale en écriture requise. Utiliser --write-demo et Python sans -O.")
    Demo(args.port, args.compact).run()
