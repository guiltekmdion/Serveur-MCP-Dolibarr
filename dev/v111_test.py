"""Recette CRM sur démo locale avec opportunités, second utilisateur et catégorie client."""
from integration import args, call, token, today


def main():
    if not args.write_demo:
        raise SystemExit("Démo jetable et --write-demo requis.")
    name = "CRM " + token
    party = call("thirdparty_create", name=name)["id"]
    call("thirdparty_update", id=party, address="16 rue du Test", zip="45160", town="Olivet", phone="0200000000")
    assert call("thirdparty_get", id=party)["town"] == "Olivet"
    call("thirdparty_update", id=party, payment_term_id=0, reject=True)
    call("thirdparty_update", id=party, payment_term_id=2, payment_type_id=2)
    updated = call("thirdparty_get", id=party)
    assert updated["payment_term_id"] == updated["payment_type_id"] == 2
    cid = call("contact_create", thirdparty_id=party, lastname="Exemple")["id"]
    call("contact_update", id=cid, lastname="Test", firstname="Anne", job="Gestion", town="Olivet")
    assert call("contact_get", id=cid)["poste"] == "Gestion"
    project = call("project_create", title=name, thirdparty_id=party)
    stage = int(call("project_opportunity_stages")["rows"][0]["id"])
    data = dict(id=project["id"], expected_ref=project["ref"], amount=2400, stage_id=stage)
    call("project_opportunity_update", **data, probability=101, reject=True)
    assert call("project_opportunity_update", **data, probability=55)["opportunity"] == dict(stage_id=stage, amount=2400, probability=55)
    assert float(call("project_list", thirdparty_id=party)["rows"][0]["opportunity_amount"]) == 2400
    assert "invoices" in call("thirdparty_outstanding", id=party)
    agent = next(u for u in call("user_list", limit=100)["rows"] if int(u["id"]) != 1)
    data = dict(id=party, user_id=int(agent["id"]), expected_login=agent["login"], expected_name=name)
    for assign in (True, False):
        call("thirdparty_representative_set", **data, assign=assign)
        assert (data["user_id"] in [int(a["id"]) for a in call("thirdparty_representatives", id=party)["rows"]]) == assign
    cat = call("category_list", type=2)["rows"][0]
    for assign in (True, False):
        call("thirdparty_category_set", id=party, category_id=int(cat["id"]), expected_name=name, expected_label=cat["label"], assign=assign)
        assert bool(call("thirdparty_categories", id=party)["rows"]) == assign
    appointment = call("agenda_create", label=name, date=today, time="09:00", minutes=30, thirdparty_id=party)
    event = dict(id=appointment["id"], expected_label=name)
    call("agenda_delete", id=event["id"], expected_label="autre", reject=True)
    updated = call("agenda_update", **event, date=today, time="12:30", minutes=45, location="Agence")
    assert updated["location"] == "Agence" and "13:15" in updated["ends_at"]
    call("agenda_delete", **event)
    call("agenda_get", id=event["id"], reject=True)
    duplicate = call("thirdparty_create", name="Doublon " + token)["id"]
    merge = dict(keep_id=party, remove_id=duplicate, keep_name=name, remove_name="Doublon " + token)
    call("thirdparty_merge", **merge, reject=True)
    call("thirdparty_merge", **merge, confirm=True)
    call("thirdparty_get", id=duplicate, reject=True)
    assert call("thirdparty_get", id=party)["name"] == name
    print("Opportunités, tiers, contacts, encours, commerciaux, catégories, agenda et fusion vérifiés.")


if __name__ == "__main__":
    main()
