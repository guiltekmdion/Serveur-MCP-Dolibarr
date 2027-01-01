"""Tester les profils et le formulaire sur une démo locale neuve et jetable uniquement."""
import os
from integration import args, call, rpc, invalid_call, token
from oauth_test import Demo, field

PAGE = "/custom/mcpserver/admin/policy.php"


def forbidden(name):
    if args.compact:
        assert rpc("tools/call", name="dolibarr_describe", arguments={"name": name})["isError"]
        if not call("server_info")["read_only"]:
            result = rpc("tools/call", name="dolibarr_write", arguments={"name": name, "arguments": {}})
            assert result["isError"]
    else:
        invalid_call(name)


def main():
    if not args.write_demo or os.getenv("MCPSERVER_DEMO") != "1":
        raise SystemExit("Démo jetable locale et --write-demo requis.")
    web = Demo(args.port)
    web.base = f"http://127.0.0.1:{args.port}"
    info = call("server_info")
    assert info["user_id"] == 1 and info["entity"] == 1 and not info["email_enabled"]
    assert info["read_only"] and info["profiles"]["entity"] == "observer"
    page = web.page(PAGE)
    assert 'id="login"' in page
    web.request(PAGE, web=True, form=dict(token=field(page, 'token'), actionlogin='login',
                loginfunction='loginfunction', username='admin', password='admin'))

    def choose(profile, target="entity", uid=0, **extra):
        page = web.page(f"{PAGE}?target={target}&uid={uid}")
        assert 'name="profile"' in page and 'value="proposal_create"' in page
        web.request(PAGE, web=True, form=dict(token=field(page, 'token'), target=target,
                    uid=uid, profile=profile, **extra), status=(302, 303))
        return call("server_info")

    forbidden("thirdparty_delete")
    assert not choose("custom", **{"allow[]": "thirdparty_create"})["read_only"]
    call("thirdparty_create", name="Test profils " + token)
    assert not choose("drafts")["read_only"]
    party = call("thirdparty_list", limit=1)["rows"][0]["id"]
    proposal = call("proposal_create", thirdparty_id=int(party))
    call("proposal_add_line", id=proposal["id"], description="Profil " + token, quantity=1, vat_rate=20, unit_price_ht=5)
    assert call("proposal_get", id=proposal["id"])["status"] == 0
    for name in ("sales_validate", "proposal_close", "invoice_record_transfer", "thirdparty_delete", "proposal_reminder_send"):
        forbidden(name)
    assert choose("observer", "user", 1)["read_only"]
    forbidden("proposal_create")
    assert choose("custom", "API", **{"allow[]": "thirdparty_list"})["read_only"]
    assert choose("inherit", "user", 1)["read_only"]
    forbidden("proposal_get")
    call("thirdparty_list", limit=1)
    assert not choose("inherit", "API")["read_only"]
    assert choose("custom", **{"allow[]": "thirdparty_get"})["read_only"]
    forbidden("thirdparty_list")
    assert call("thirdparty_get", id=int(party))["id"] == int(party)
    assert choose("observer")["read_only"]
    print("Profils entité, compte, clé et opérations personnalisées vérifiés via le formulaire et le MCP.")


if __name__ == "__main__":
    main()
