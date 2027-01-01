"""Démo locale jetable uniquement, en euros, avec un compte courant fictif LOCALTEST.

    python3 dev/finance_test.py --port 8080 --write-demo

Crée des factures, encaissements et frais fictifs, sans contacter de banque.
Activer les notes de frais et les taux de TVA français pour la démo.
"""
from decimal import Decimal


def exercise(call, today, token):
    info = call("server_info")
    assert not info["read_only"] and not info["email_enabled"]
    accounts = call("bank_account_list", query="LOCALTEST")["rows"]
    bank, = [a for a in accounts if a["ref"] == "LOCALTEST" and a["currency_code"] == "EUR"
             and int(a["account_type"]) == 1]
    account_id = int(bank["id"])
    initial = Decimal(str(bank["balance"]))

    def assert_credit(amount):
        account = call("bank_account_list", id=account_id)["rows"][0]
        assert Decimal(str(account["balance"])) - initial == Decimal(amount)

    party = call("thirdparty_create", name="Démo règlements " + token)["id"]

    def invoice():
        doc = call("invoice_create", thirdparty_id=party)["id"]
        call("invoice_add_line", id=doc, description="Service", quantity=1, unit_price_ht=100, vat_rate=20)
        draft = call("invoice_get", id=doc)
        call("sales_validate", kind="invoice", id=doc, expected_ref=draft["ref"], expected_total_ttc=120)
        inv = call("invoice_get", id=doc)
        assert inv["status"] == 1 and float(inv["remaining_balance"]) == 120
        return dict(invoice_id=doc, expected_ref=inv["ref"], expected_balance=120,
                    account_id=account_id, date=today, bank_reference="VIR-" + token, confirm=True)

    def pay(values, reject=False, **changes):
        return call("invoice_record_transfer", reject=reject, **{**values, **changes})

    first, second = invoice(), invoice()
    for change in (dict(confirm=False), dict(expected_ref="invalide"), dict(expected_balance=90),
                   dict(bank_reference="  "), dict(amount=0), dict(amount=-1), dict(amount=120.01),
                   dict(amount=1.001), dict(date="2099-01-01")):
        pay(first, reject=True, **change)
    assert_credit("0")

    partial = pay(first, amount=40.27)
    assert not partial["paid"] and partial["remaining_balance"] == 79.73
    current = call("invoice_get", id=first["invoice_id"])
    assert current["status"] == 1 and float(current["remaining_balance"]) == 79.73
    pay(first, reject=True, amount=40.27)
    pay(first, reject=True, amount=10, expected_balance=79.73)
    pay(first, reject=True, amount=10, expected_balance=79.73, bank_reference=first["bank_reference"].lower())
    pay(second, reject=True, amount=40.27)
    assert_credit("40.27")

    rest = dict(first, bank_reference="FIN-" + token, expected_balance=79.73)
    final = pay(rest)  # Sans amount, compatibilité avec le règlement intégral.
    assert final["amount"] == 79.73 and final["paid"] and final["remaining_balance"] == 0
    assert final["payment_id"] != partial["payment_id"]
    assert call("invoice_get", id=first["invoice_id"])["status"] == 2
    pay(rest, reject=True)
    assert_credit("120")
    assert pay(second, amount=120, bank_reference="TOT-" + token)["paid"]
    assert_credit("240")
    print("Règlements partiels, soldes, banque, doublons et refus vérifiés.")



def expenses(call, today):
    import datetime

    day = datetime.timedelta(days=1)
    end = datetime.date.fromisoformat(today)
    offset = 0
    while True:
        page = call("expense_report_list", offset=offset, limit=100)
        for report in page["rows"]:
            end = min(end, datetime.date.fromisoformat(report["date_debut"]) - day)
        if page["count"] < 100:
            break
        offset += 100
    start = end - day
    transport = next(t for t in call("expense_type_list")["rows"] if t["code"] == "TF_TRIP")
    line = dict(type_id=int(transport["id"]), description="Trajet aller", amount_ttc=48.90, vat_rate=10)
    create = dict(line, date=start.isoformat(), end_date=end.isoformat())
    call("expense_report_create", **dict(create, end_date=(start-day).isoformat()), reject=True)
    report = call("expense_report_create", **create)["id"]
    add = dict(line, id=report, date=end.isoformat(), description="Retour", amount_ttc=51.10)
    for change in (dict(date=(start-day).isoformat()), dict(date=(end+day).isoformat()),
                   dict(type_id=0), dict(amount_ttc=-1), dict(vat_rate=101)):
        call("expense_report_add_line", **{**add, **change}, reject=True)
    assert call("expense_report_get", id=report)["lines"]["count"] == 1
    added = call("expense_report_add_line", **add)
    details = call("expense_report_get", id=report)
    assert int(details["status"]) == 0 and float(details["total_ttc"]) == 100
    assert details["lines"]["count"] == 2
    new = next(row for row in details["lines"]["rows"] if int(row["id"]) == added["line_id"])
    assert new["date"] == end.isoformat() and new["comments"] == "Retour"
    print("Ajout d’une dépense, contrôle des dates et total de la note vérifiés.")


def main():
    from integration import args, call, today, token

    if not args.write_demo:
        raise SystemExit("Une démo locale jetable et --write-demo sont nécessaires.")
    exercise(call, today, token)
    expenses(call, today)


if __name__ == "__main__":
    main()
