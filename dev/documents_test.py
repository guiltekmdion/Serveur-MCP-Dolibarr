"""Génération native et lecture des PDF sur la démo locale avec modèles PDF actifs."""


def main():
    import base64
    from integration import args, call, rpc, token

    if not args.write_demo:
        raise SystemExit("Une démo jetable et --write-demo sont nécessaires.")
    info = call("server_info")
    assert not info["read_only"] and not info["email_enabled"]
    party = call("thirdparty_create", name="Documents " + token, client=1)["id"]
    for kind in ("proposal", "order", "invoice"):
        doc = call(kind + "_create", thirdparty_id=party)["id"]
        obj = dict(kind=kind, id=doc)
        call(kind + "_add_line", id=doc, quantity=1, description="Service", unit_price_ht=100, vat_rate=20)
        draft = call(kind + "_get", id=doc)
        call("document_build", **obj, expected_ref=draft["ref"], reject=True)
        call("sales_validate", **obj, expected_ref=draft["ref"], expected_total_ttc=120)
        valid = call(kind + "_get", id=doc)
        call("document_build", **obj, expected_ref="incorrect", reject=True)
        pdf = call("document_build", **obj, expected_ref=valid["ref"])
        assert pdf["name"] in {f["name"] for f in call("document_list", **obj)["rows"]}
        call("document_build", **obj, expected_ref=valid["ref"], reject=True)
        if info["download_enabled"]:
            for bad in ["../test.pdf", "/test.pdf", "absent.pdf", ".hidden.pdf", "sous-dossier/test.pdf"]:
                call("document_download", **obj, filename=bad, reject=True)
            result = rpc("tools/call", name="document_download", arguments=dict(obj, filename=pdf["name"]))
            resource = result["content"][0]["resource"]
            assert resource["mimeType"] == "application/pdf"
            data = base64.b64decode(resource["blob"], validate=True)
            assert data.startswith(b"%PDF-") and len(data) == pdf["bytes"]
            if info["upload_enabled"]:
                params = dict(obj, expected_ref=valid["ref"])
                call("document_attach", **params, pdf_base64="dGVzdA==", reject=True)
                attachment = call("document_attach", **params, pdf_base64=resource["blob"])
                assert attachment["bytes"] == len(data)
                call("document_attach", **params, pdf_base64=resource["blob"], reject=True)
                assert attachment["name"] in {f["name"] for f in call("document_list", **obj)["rows"]}
    print("Génération des trois PDF vérifiée. Lecture des fichiers activée =", info["download_enabled"], "Ajout activé =", info["upload_enabled"])


if __name__ == "__main__":
    main()
