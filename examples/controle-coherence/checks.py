"""Comparateur local d'observations fictives, sans accès à Dolibarr.

python3 examples/controle-coherence/checks.py < observations.json
Entrée UTF-8 de 64 Kio au plus, tableau de 1 à 100 objets, par exemple
[{"case":"vente","complete":true,"linked":true,
  "values":{"ordered":10,"shipped":3,"drafts":2,"remaining":5}}]

Chaque objet représente UNE comparaison. Les deux attestations sont obligatoires.
Mettre complete à true après vérification des pages et permissions utiles,
déduplication des pièces et contrôle de la stabilité, de l’entité, de la période,
des unités, de la devise et des règles applicables.
Mettre linked à true après vérification du périmètre et des liens explicites.
Date, montant, libellé ou ressemblance ne suffisent jamais à relier des pièces.
Pour le CRM, linked atteste seulement que les fiches distinctes sont comparables.
Ces attestations relèvent de la préparation des observations, pas du programme.
Si une preuve manque, mettre le drapeau à false ou la valeur à null, jamais à zéro.

Utiliser des données fictives, sans texte libre. Les clés locales sont de petits
entiers positifs arbitraires, identiques pour deux valeurs identiques. Ne pas
fournir d'identifiants ERP, noms, adresses, numéros de série ou documents réels.
Les quantités et prix unitaires HT sont des entiers ou des chaînes décimales
avec huit décimales au plus.
Les champs par règle sont explicités dans compare(). Jeux avant et après dans
dev/observations_test.py. Les opérations citées sont des repères de lecture.
"""
import json
import re
import sys
from datetime import date
from decimal import Decimal

OK, GAP, REVIEW, UNKNOWN = "concordant", "écart constaté", "à confirmer", "non contrôlé"
MAX_BYTES = 65536

# Champs normalisés obligatoires, lectures utiles, justification du contrôle.
RULES = {
    "crm": ("keys", "thirdparty_list thirdparty_get",
            "Même nom et même courriel sur des fiches distinctes. Vérifier les établissements avant toute conclusion."),
    "vente": ("ordered shipped drafts remaining", "order_get shipment_list shipment_get",
              "Quantité commandée moins expéditions, réservations en brouillon et reliquat."),
    "stock": ("physical series", "product_get product_stock stock_list",
              "Stock physique comparé aux quantités par série. Une seule unité par série distincte."),
    "achat": ("received invoiced", "supplier_reception_get supplier_get",
              "Quantité reçue moins quantité facturée. Vérifier les livraisons partielles et les décalages de facturation."),
    "finance": ("total payments credits balance", "invoice_get invoice_payment_list",
                "TTC moins règlements imputés, crédits effectivement appliqués et reste à payer."),
    "projet": ("duration entries all_users", "project_get task_list task_time_list",
               "Durée effective de la tâche moins la somme des temps saisis sur toute sa durée."),
    "support": ("seconds lines", "intervention_get",
                "Durée de la fiche moins la somme de ses lignes. Ce contrôle ne prouve aucune facturation."),
    "conges": ("periods", "holiday_list holiday_get",
               "Chevauchement calendaire des demandes approuvées. Vérifier le calendrier de travail."),
    "adhesion": ("valid_until ends", "member_get subscription_list",
                 "Fin de validité moins la date de fin de cotisation la plus tardive. Vérifier le type d’adhésion."),
    "referentiel": ("term active_terms", "invoice_get dictionary_list",
                    "Condition de règlement de la pièce comparée aux conditions actives à ce jour. Vérifier les anciennes conditions."),
    "pieces": ("expected pdf_sizes", "document_list",
               "Présence de PDF non vides attendus selon la convention fournie. Le contenu reste inconnu."),
    "contrat": ("active suspended qty price model_qty model_price", "contract_get invoice_template_list",
                "Prestation et ligne de modèle actif liées. Comparer activation, quantités et prix unitaires HT."),
}


def require(condition):
    if not condition:
        raise ValueError


def integer(value, minimum=0, maximum=10**14):
    require(type(value) is int and minimum <= value <= maximum)
    return value


def number(value):
    require(type(value) in (str, int) and re.fullmatch(r"[0-9]{1,12}(?:\.[0-9]{1,8})?", str(value)))
    return Decimal(value)


def items(value, minimum=0, maximum=100):
    require(type(value) is list and minimum <= len(value) <= maximum)
    return value


def day(value):
    require(type(value) is str and re.fullmatch(r"[0-9]{4}-[0-9]{2}-[0-9]{2}", value))
    return date.fromisoformat(value).toordinal()


def difference(value, unit, status=GAP):
    return (status if value else OK), {"delta": format(value, "f") if isinstance(value, Decimal) else str(value), "unit": unit}


def compare(case, v):
    """Les quantités et montants déjà agrégés doivent porter sur les seules pièces reliées."""
    if case == "crm":
        # Une paire [clé du nom, clé du courriel] par fiche distincte, deux champs connus.
        pairs = [tuple(integer(x, 1) for x in items(pair, 2, 2)) for pair in items(v["keys"], 2)]
        return (REVIEW if len(set(pairs)) < len(pairs) else OK), {}
    if case == "vente":
        # Une ligne produit simple par source_line_id. BL annulés exclus, brouillons séparés.
        ordered, shipped, drafts, remaining = map(number, (v["ordered"], v["shipped"], v["drafts"], v["remaining"]))
        require(ordered > 0)
        return difference(ordered - shipped - drafts - remaining, "unités")
    if case == "stock":
        # Un produit batch_mode=2, tous entrepôts, lignes non nulles [clé série, quantité].
        physical = integer(v["physical"])
        rows = [(integer(k, 1), integer(q, 1)) for k, q in
                (items(row, 2, 2) for row in items(v["series"]))]
        if any(q != 1 for _, q in rows) or len({k for k, _ in rows}) != len(rows):
            return GAP, {"check": "unicité ou quantité de série"}
        return difference(physical - len(rows), "unités")
    if case == "achat":
        # Même ligne, reçus validés et factures fournisseur validées, sans retours ni avoirs.
        # supplier_get seul ne prouve pas toujours le lien ligne à ligne. Dans ce cas linked=false.
        return difference(number(v["received"]) - number(v["invoiced"]), "unités", REVIEW)
    if case == "finance":
        # Facture standard validée, montants en centimes. Les crédits disponibles ne sont pas
        # les crédits imputés. Si ces derniers ne sont pas vérifiables, credits=null.
        payments = sum(integer(x, 1) for x in items(v["payments"]))
        return difference(integer(v["total"]) - payments - integer(v["credits"]) - integer(v["balance"]), "centimes")
    if case in ("projet", "support"):
        # Ensemble de la tâche, tous intervenants, ou toutes les lignes ordinaires d'une fiche.
        if case == "projet":
            require(v["all_users"] is True)
            total, values = v["duration"], items(v["entries"])
        else:
            total, values = v["seconds"], items(v["lines"], 1)
        return difference(integer(total) - sum(integer(x) for x in values), "secondes")
    if case == "conges":
        # Même salarié, seules les demandes approuvées. Bornes inclusives et code halfday natif.
        periods = []
        for row in items(v["periods"], 2):
            start, end, half = items(row, 3, 3)
            integer(half, -1, 2)
            begin = 2 * day(start) + (half in (-1, 2))
            finish = 2 * day(end) + (half not in (1, 2))
            require(begin <= finish)
            periods.append((begin, finish))
        periods.sort()
        return (REVIEW if any(a[1] >= b[0] for a, b in zip(periods, periods[1:])) else OK), {}
    if case == "adhesion":
        # Même adhérent soumis à cotisation, dates de fin inclusives au format AAAA-MM-JJ.
        last = max(day(x) for x in items(v["ends"], 1))
        return difference(day(v["valid_until"]) - last, "jours", REVIEW)
    if case == "referentiel":
        # Clés locales cohérentes entre payment_term_id et dictionary_list(kind="payment_terms").
        terms = {integer(x, 1) for x in items(v["active_terms"], 1)}
        return (OK if integer(v["term"], 1) in terms else REVIEW), {}
    if case == "pieces":
        # Minimum attendu selon convention explicite, tailles en octets des PDF concernés.
        count = sum(integer(x) > 0 for x in items(v["pdf_sizes"]))
        return (REVIEW if count < integer(v["expected"], 1, 100) else OK), {}
    if case == "contrat":
        # Même fk_contract_line, même devise et cycle à prix fixe, sans prorata.
        require(type(v["active"]) is bool and v["suspended"] is False)
        qty, model_qty = number(v["qty"]), number(v["model_qty"])
        price, model_price = number(v["price"]), number(v["model_price"])
        require(qty > 0 and model_qty > 0)
        flags = [label for label, bad in (("prestation inactive", not v["active"]),
                 ("quantité", qty != model_qty), ("prix HT", price != model_price)) if bad]
        return (GAP if flags else OK), {"differences": flags}
    raise ValueError


def check(observation):
    """Retourner uniquement des libellés connus, les sources et les écarts calculés."""
    case = observation.get("case") if type(observation) is dict else None
    if type(case) is not str or case not in RULES:
        return {"case": None, "status": UNKNOWN, "reason": "Règle inconnue."}
    fields, sources, reason = RULES[case]
    result = {"case": case, "sources": sources.split(), "fields": fields.split()}
    if observation.get("complete") is not True or observation.get("linked") is not True:
        return dict(result, status=UNKNOWN, reason="Périmètre incomplet ou rattachement non vérifié.")
    try:
        require(set(observation) == {"case", "complete", "linked", "values"})
        values = observation["values"]
        require(type(values) is dict and set(values) == set(fields.split()))
        status, extra = compare(case, values)
    except (ValueError, TypeError, KeyError):
        return dict(result, status=UNKNOWN, reason="Valeur manquante, invalide ou hors du cas pris en charge.")
    if status == OK:
        reason = "Aucun écart sur les seuls champs comparés."
    return dict(result, status=status, reason=reason, **extra)


def unique_fields(pairs):
    obj = dict(pairs)
    require(len(obj) == len(pairs))
    return obj


def run(raw):
    """Traiter un tableau JSON borné sans lire de chemin ni interpréter son contenu."""
    require(len(raw) <= MAX_BYTES)
    data = json.loads(raw.decode("utf-8"), object_pairs_hook=unique_fields)
    return [dict(check(obs), index=i) for i, obs in enumerate(items(data, 1), 1)]


if __name__ == "__main__":
    try:
        print(json.dumps(run(sys.stdin.buffer.read(MAX_BYTES + 1)), ensure_ascii=False, indent=2))
    except (ValueError, RecursionError):
        print(json.dumps({"status": UNKNOWN, "reason": "JSON invalide ou limites dépassées."}, ensure_ascii=False))
        sys.exit(2)
