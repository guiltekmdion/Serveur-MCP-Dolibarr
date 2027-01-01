"""Recette locale après chargement de dev/v115_setup.sql sur une démo jetable."""

import datetime
import os

from integration import args, call, rpc, token


def members():
    member_type = call("member_type_list")["rows"][0]
    fields = dict(firstname="Camille", lastname="Démo", email=token + "@example.test", member_type_id=int(member_type["id"]))
    call("member_create", **(fields | dict(member_type_id=999999)), reject=True)
    row = call("member_create", **fields)
    assert int(row["status"]) == -1
    assert call("member_list", email=fields["email"])["count"] == 1
    call("member_create", **fields, reject=True)
    key = dict(id=int(row["id"]), expected_ref=row["ref"])
    sub = dict(member_id=key["id"], expected_ref=row["ref"], amount=25, start_date="2027-01-01", end_date="2027-12-31")
    call("subscription_create", **sub, reject=True)
    call("member_status", **key, action="resiliate", reject=True)
    assert int(call("member_status", **key, action="validate")["status"]) == 1
    call("member_status", **key, action="validate", reject=True)
    call("subscription_create", **(sub | dict(amount=-1)), reject=True)
    call("subscription_create", **(sub | dict(end_date="2027-01-31")), reject=True)
    result = call("subscription_create", **sub)
    call("subscription_create", **sub, reject=True)
    latest = call("member_get", id=key["id"])
    assert int(call("subscription_get", id=result["id"])["member_id"]) == key["id"]
    assert latest["valid_until"][:10] == sub["end_date"]
    assert int(latest["latest_subscription"]["id"]) == result["id"]
    assert int(call("member_status", **key, action="resiliate")["status"]) == 0
    print("Adhésions et cotisations OK")


def review(tool, reject=False, **values):
    key = "demo-approver-115-key"
    if args.compact:
        op = "dolibarr_write" if tool.endswith("_status") else "dolibarr_read"
        values = {"name": tool, "arguments": values}
    else:
        op = tool
    result = rpc("tools/call", key=key, name=op, arguments=values)
    if os.getenv("MCP_DEMO_APPROVALS") == "1":
        from approval_test import approve_demo
        if approve_demo(result, login="demo-approver-115"):
            result = rpc("tools/call", key=key, name=op, arguments=values)
    assert "MCP_APPROVAL_REQUIRED" not in str(result.get("content", [])), "Accord web du second compte requis"
    assert bool(result.get("isError")) == reject, (tool, result)
    if not reject:
        return result["structuredContent"]


def workflow(leave):
    approver = int(os.getenv("DEMO_APPROVER_ID", "3"))
    if leave:
        tool = "holiday"
        policy = next(t for t in call("holiday_type_list")["rows"] if t["code"] == "LEAVE_PAID_FR")
    else:
        tool = "expense_report"
        policy = next(t for t in call("expense_type_list")["rows"] if t["code"] == "TF_TRIP")
    previous = call(tool + "_list", limit=1)["rows"]
    monday = datetime.date(2028, 2, 7)
    if previous:
        last = datetime.date.fromisoformat(previous[0]["start_date" if leave else "date_debut"][:10])
        # Trois lundis de février pour éviter les jours fériés de la démo française.
        feb = datetime.date(last.year + 1, 2, 1)
        monday = max(monday, feb + datetime.timedelta(days=(-feb.weekday()) % 7))
    for i, decision in enumerate(("approve", "refuse", "cancel")):
        day = (monday + datetime.timedelta(days=7*i)).isoformat()
        fields = dict(type_id=int(policy["id"]), description="Test " + token)
        if leave:
            fields.update(start_date=day, end_date=day, approver_id=approver, halfday=1)
            call("holiday_create", **(fields | dict(approver_id=1)), reject=True)
            call("holiday_create", **(fields | dict(approver_id=2)), reject=True)
            call("holiday_create", **(fields | dict(halfday=2)), reject=True)
        else:
            fields.update(date=day, amount_ttc=48.90, vat_rate=10)
        key = int(call(tool + "_create", **fields)["id"])
        if leave:
            call("holiday_create", **fields, reject=True)
        draft = call(tool + "_get", id=key)
        assert int(draft["status"]) == (1 if leave else 0)
        review(tool + "_get", id=key, reject=True)
        review(tool + "_get", id=key, to_approve=True, reject=True)
        args_ = dict(id=key, expected_ref=draft["ref"])
        if leave:
            assert draft["days"] == 0.5
            args_.update(expected_days=0.5)
            call("holiday_status", **(args_ | dict(expected_days=1)), action="submit", reject=True)
        else:
            edit = dict(fields, id=key, line_id=int(draft["lines"]["rows"][0]["id"]), expected_total_ttc=48.90, description="Correction", amount_ttc=50)
            call("expense_report_update_line", **(edit | dict(expected_total_ttc=99)), reject=True)
            call("expense_report_update_line", **(edit | dict(line_id=999999)), reject=True)
            changed = call("expense_report_update_line", **edit)
            assert changed["line_id"] == edit["line_id"]
            assert float(call("expense_report_get", id=key)["total_ttc"]) == 50
            args_.update(expected_total_ttc=50, approver_id=approver)
            call("expense_report_status", **(args_ | dict(approver_id=1)), action="submit", reject=True)
            call("expense_report_status", **(args_ | dict(expected_total_ttc=1)), action="submit", reject=True)
        submitted = call(tool + "_status", **args_, action="submit")
        assert submitted["status"] == 2 and submitted["ref"] != draft["ref"]
        call(tool + "_status", **args_, action="submit", reject=True)
        args_.pop("approver_id", None)
        args_["expected_ref"] = submitted["ref"]
        call(tool + "_status", **args_, action="approve", reject=True)
        assert key in [int(row["id"]) for row in review(tool + "_list", to_approve=True)["rows"]]
        pending = review(tool + "_get", id=key, to_approve=True)
        assert int(pending["approver_id"]) == approver and int(pending["user_id"]) == 1
        review(tool + "_status", **args_, action="refuse", reject=True)
        review(tool + "_status", **args_, action="cancel", reject=True)
        if decision == "cancel":
            changed = call(tool + "_status", **args_, action=decision)
            target = 4
        else:
            if decision == "refuse":
                args_["reason"] = "À revoir"
            changed = review(tool + "_status", **args_, action=decision)
            target = (3 if leave else 5) if decision == "approve" else (5 if leave else 99)
        assert changed["status"] == target
        assert int(call(tool + "_get", id=key)["status"]) == target
        review(tool + "_status", **args_, action=decision, reject=True)
        review(tool + "_get", id=key, to_approve=True, reject=True)
        if leave:
            after = next(t for t in call("holiday_type_list")["rows"] if t["code"] == policy["code"])
            assert float(after["balance"]) == float(policy["balance"] or 0) - 0.5
        again = {k: v for k, v in args_.items() if k != "reason"}
        if leave and decision == "cancel":
            assert call("holiday_status", **again, action="reopen")["status"] == 2
            assert call("holiday_status", **again, action="cancel")["status"] == 4
        elif not leave and decision == "refuse":
            assert call("expense_report_status", **again, action="reopen")["status"] == 0
        else:
            call(tool + "_status", **again, action="reopen", reject=True)
        print(tool, decision, "OK")


if __name__ == "__main__":
    if not args.write_demo:
        raise SystemExit("--write-demo requis sur une base locale jetable.")
    members()
    workflow(True)
    workflow(False)
