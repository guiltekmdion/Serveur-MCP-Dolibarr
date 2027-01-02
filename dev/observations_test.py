"""Cas fictifs et anonymes. Exécuter avec python3 dev/observations_test.py, sans serveur."""
import json
from pathlib import Path
import re
import runpy
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[1]
SCRIPT = ROOT / "examples" / "controle-coherence" / "checks.py"
checks = runpy.run_path(str(SCRIPT))
check = checks["check"]
UNKNOWN, OK, GAP, REVIEW = "non contrôlé", "concordant", "écart constaté", "à confirmer"

# Cas, état avant, valeurs avant, seules données changées après, écart initial éventuel.
CASES = [
    ("crm", REVIEW, dict(keys=[[1, 2], [1, 2]]), dict(keys=[[1, 2], [1, 3]]), None),
    ("vente", GAP, dict(ordered=10, shipped=3, drafts=2, remaining=6), dict(remaining=5), "-1"),
    ("stock", GAP, dict(physical=2, series=[[1, 1], [1, 1]]), dict(series=[[1, 1], [2, 1]]), None),
    ("achat", REVIEW, dict(received="2.25", invoiced="3.00"), dict(received="3.00"), "-0.75"),
    ("finance", GAP, dict(total=12000, payments=[3000, 1000], credits=2000, balance=8000), dict(balance=6000), "-2000"),
    ("projet", GAP, dict(duration=5400, entries=[1800, 2700], all_users=True), dict(entries=[1800, 3600]), "900"),
    ("support", GAP, dict(seconds=3600, lines=[1200, 1800]), dict(seconds=3000), "600"),
    ("conges", REVIEW, dict(periods=[["2028-02-28", "2028-02-29", 1], ["2028-02-29", "2028-03-01", 0]]),
     dict(periods=[["2028-02-28", "2028-02-29", 1], ["2028-02-29", "2028-03-01", -1]]), None),
    ("adhesion", REVIEW, dict(valid_until="2027-01-30", ends=["2027-01-31", "2026-01-31"]),
     dict(valid_until="2027-01-31"), "-1"),
    ("referentiel", REVIEW, dict(term=2, active_terms=[1, 3]), dict(active_terms=[1, 2, 3]), None),
    ("pieces", REVIEW, dict(expected=1, pdf_sizes=[0]), dict(pdf_sizes=[1234]), None),
    ("contrat", GAP, dict(active=False, suspended=False, qty=3, price="12.25", model_qty=2, model_price="12.20"),
     dict(active=True, model_qty=3, model_price="12.250"), None),
]


def observation(case, values):
    return {"case": case, "complete": True, "linked": True, "values": values}


def main():
    if not __debug__:
        raise SystemExit("Exécuter sans -O pour conserver les assertions.")
    reads = set(re.findall(r"^\| \x60([a-z0-9_]+)\x60 \| Lecture \|",
                           (ROOT / "docs" / "CATALOGUE.md").read_text(encoding="utf-8"), re.M))
    assert {row[0] for row in CASES} == set(checks["RULES"])
    before_cases = []
    after_cases = {}
    for case, status, values, correction, delta in CASES:
        before = observation(case, values)
        after = observation(case, {**values, **correction})
        before_cases.append(before)
        after_cases[case] = after
        result = check(before)
        assert result["status"] == status and result.get("delta") == delta and result["reason"], result
        assert result["sources"] and set(result["sources"]) <= reads, result
        assert check(after)["status"] == OK, check(after)
        for flag in ("complete", "linked"):
            for value in (False, None, 1, "true"):
                assert check(dict(before, **{flag: value}))["status"] == UNKNOWN
        for field in values:
            missing = dict(values)
            del missing[field]
            assert check(observation(case, missing))["status"] == UNKNOWN
            assert check(observation(case, {**values, field: None}))["status"] == UNKNOWN

    def changed(case, **fields):
        return check(observation(case, {**after_cases[case]["values"], **fields}))

    assert changed("stock", physical=3)["delta"] == "1"
    assert changed("stock", series=[[1, 2]])["status"] == GAP
    assert changed("vente", ordered="0.3", shipped="0.1", remaining="0.2", drafts=0)["status"] == OK
    assert changed("finance", payments=[], credits=0, balance=12000)["status"] == OK
    assert changed("finance", credits=False)["status"] == UNKNOWN
    assert changed("finance", payments=[1] * 101)["status"] == UNKNOWN
    assert changed("projet", all_users=False)["status"] == UNKNOWN
    assert changed("contrat", suspended=True)["status"] == UNKNOWN
    assert check(before_cases[-1])["differences"] == ["prestation inactive", "quantité", "prix HT"]
    assert changed("conges", periods=[["2027-02-29", "2027-03-01", 0]] * 2)["status"] == UNKNOWN
    assert changed("conges", periods=[["2028-02-29", "2028-02-29", 2]] * 2)["status"] == UNKNOWN
    for invalid in ("0.000000001", "1e10", "NaN", "Infinity", "", -1, True, 0.1, [], {}):
        assert changed("vente", ordered=invalid)["status"] == UNKNOWN
    marker = "Texte fictif à ne pas reproduire"
    for bad in (None, {}, {"case": marker}, {"case": []}, dict(before_cases[0], note=marker)):
        result = check(bad)
        assert result["status"] == UNKNOWN and marker not in str(result)

    def cli(raw, code):
        result = subprocess.run([sys.executable, "-B", str(SCRIPT)], input=raw, capture_output=True, timeout=5)
        assert result.returncode == code and not result.stderr, result
        return json.loads(result.stdout)

    rows = cli(json.dumps(before_cases).encode(), 0)
    assert [r["index"] for r in rows] == list(range(1, len(CASES) + 1))
    assert [r["status"] for r in rows] == [r[1] for r in CASES]
    for bad in (b"{}", b"[]", b'[{"complete":true,"complete":false}]',
                json.dumps([{}] * 101).encode(), b" " * 65536 + b"[{}]", b"\xff"):
        assert cli(bad, 2)["status"] == UNKNOWN
    print(f"{len(CASES)} comparaisons locales avant/après, lectures du catalogue, cas incomplets et limites vérifiés.")


if __name__ == "__main__":
    main()
