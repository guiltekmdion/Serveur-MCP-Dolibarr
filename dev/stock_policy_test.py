"""Changement de règle entre validation et clôture. Démo locale jetable uniquement.

MCP_DEMO_HTDOCS doit désigner les htdocs de la démo HTTP. Le test modifie
temporairement les quatre réglages de stock de l’entité 1 et deux lignes
de ses propres bons de test. L’exécuter seul.
"""
import json
import os
import subprocess

# L’article créé par HTTP vérifie que la CLI cible bien la même base de démonstration.
CONFIG = r"""
if (PHP_SAPI !== 'cli' || !getenv('MCP_DEMO_HTDOCS')) exit(1);
define('NOSESSION', '1');
require getenv('MCP_DEMO_HTDOCS').'/master.inc.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
$p = new Product($db);
if (!empty($dolibarr_main_prod) || $dolibarr_main_db_host !== '127.0.0.1' || (int) $conf->entity !== 1
    || !getDolGlobalInt('MAIN_DISABLE_ALL_MAILS') || $user->fetch(1) <= 0 || $user->api_key !== 'demo-mcp-key-123'
    || $p->fetch((int) $argv[1]) <= 0 || $p->ref !== $argv[2]) {
    throw new RuntimeException('Démo locale requise avec le produit de la recette.');
}
$values = json_decode($argv[3], true, 8, JSON_THROW_ON_ERROR);
if (isset($values['origin'])) {
    // Simuler un bon modifié après validation sans toucher au stock ni au journal de mouvements.
    [$table, $key, $field] = match ($values['origin']) {
        'reception' => ['receptiondet_batch', 'fk_reception', 'qty'],
        'shipping' => ['expeditiondet', 'fk_expedition', 'fk_entrepot']
    };
    $db->begin();
    $res = $db->query('UPDATE '.MAIN_DB_PREFIX.$table.' SET '.$field.' = '.(int) $values['after']
        .' WHERE '.$key.' = '.(int) $values['id'].' AND fk_product = '.(int) $p->id.' AND '.$field.' = '.(int) $values['before']);
    if (!$res || (int) $db->affected_rows($res) !== 1) {
        $db->rollback();
        throw new RuntimeException('Bon de test introuvable ou ambigu.');
    }
    $db->commit();
    exit('null');
}
$before = [];
$db->begin();
foreach (['RECEPTION', 'RECEPTION_CLOSE', 'SHIPMENT', 'SHIPMENT_CLOSE'] as $i => $key) {
    $name = 'STOCK_CALCULATE_ON_'.$key;
    $res = $db->query("SELECT value FROM ".MAIN_DB_PREFIX."const WHERE entity=1 AND name='".$name."'");
    if (!$res) throw new RuntimeException('Réglage inaccessible.');
    $before[] = $db->fetch_object($res)->value ?? null;
    if ($values !== null) {
        $ok = $values[$i] === null ? dolibarr_del_const($db, $name) : dolibarr_set_const($db, $name, $values[$i]);
        if ($ok < 0) {
            $db->rollback();
            throw new RuntimeException('Réglage de stock refusé.');
        }
    }
}
$db->commit();
echo json_encode($before, JSON_THROW_ON_ERROR);
"""


def main():
    from integration import args, call, today, token

    if not args.write_demo or not os.environ.get("MCP_DEMO_HTDOCS"):
        raise SystemExit("Démo jetable, MCP_DEMO_HTDOCS et --write-demo requis.")
    info = call("server_info")
    if info["read_only"] or info["email_enabled"] or info["user_id"] != 1 or info["entity"] != 1:
        raise SystemExit("Démo locale en écriture, e-mails coupés, compte et entité de test requis.")
    product = call("product_create", ref=token, label="Stock", price_ht=25, vat_rate=20)["id"]

    def settings(values=None):
        output = subprocess.check_output(["php", "-r", CONFIG, "--", str(product), token, json.dumps(values)])
        return json.loads(output)

    def verify(expected, count):
        rows = call("stock_list", product_id=product, warehouse_id=warehouse)["rows"]
        assert (float(rows[0]["quantity"]) if rows else 0) == expected, rows
        assert call("stock_movement_list", product_id=product, warehouse_id=warehouse)["count"] == count

    def mismatch(origin, doc, before, after, check):
        settings(dict(origin=origin, id=doc, before=before, after=after))
        try:
            check()
        finally:
            settings(dict(origin=origin, id=doc, before=after, after=before))

    original = settings()
    supplier = call("thirdparty_create", name="Fournisseur " + token, fournisseur=1)["id"]
    customer = call("thirdparty_create", name="Client " + token, client=1)["id"]
    warehouse = call("warehouse_create", ref="WH" + token)["id"]
    method = next(int(m["id"]) for m in call("supplier_order_methods")["rows"] if m["code"] == "OrderByWWW")
    try:
        for index, validation in enumerate((True, False)):
            policy = ["1", "0"] * 2 if validation else ["0", "1"] * 2
            settings(policy)
            order = call("supplier_order_create", supplier_id=supplier, product_id=product,
                         description="Stock", quantity=6, unit_price_ht=10, vat_rate=20)["id"]
            draft = call("supplier_get", kind="order", id=order)
            valid = call("supplier_validate", kind="order", id=order, expected_ref=draft["ref"], expected_total_ttc=72)
            check = dict(id=order, expected_ref=valid["ref"], expected_total_ttc=72)
            call("supplier_order_approve", **check)
            call("supplier_order_place", **check, method_id=method, date=today)
            receipt = call("supplier_reception_create", order_id=order, expected_ref=valid["ref"],
                           warehouse_id=warehouse, supplier_ref=token + str(index),
                           lines=[dict(line_id=draft["lines"][0]["id"], quantity=6)])
            rid = int(receipt["id"])
            call("supplier_reception_validate", id=rid, expected_ref=receipt["ref"], revision=receipt["revision"])
            if validation:
                mismatch("reception", rid, 6, 5, lambda: call(
                    "supplier_reception_close", id=rid, expected_ref=call("supplier_reception_get", id=rid)["ref"],
                    revision=call("supplier_reception_get", id=rid)["revision"], reject=True))
            # Relire la révision après bascule pour tester le mouvement lui-même.
            for reject in (True, False):
                settings(policy[::-1] if reject else policy)
                current = call("supplier_reception_get", id=rid)
                assert int(current["status"]) == 1
                call("supplier_reception_close", id=rid, expected_ref=current["ref"],
                     revision=current["revision"], reject=reject)
                posted = validation or not reject
                verify(index * 4 + 6 * posted, index * 2 + posted)

            sale = call("order_create", thirdparty_id=customer)["id"]
            call("order_add_line", id=sale, product_id=product, description="Stock", quantity=2)
            draft = call("order_get", id=sale)
            valid = call("sales_validate", kind="order", id=sale, expected_ref=draft["ref"], expected_total_ttc=60)
            sid = call("shipment_create", order_id=sale, warehouse_id=warehouse)["id"]
            shipment = call("shipment_validate", id=sid, expected_ref=call("shipment_get", id=sid)["ref"])
            if validation:
                other = call("warehouse_create", ref="WH2" + token)["id"]
                mismatch("shipping", sid, warehouse, other, lambda: call(
                    "shipment_close", id=sid, expected_ref=shipment["ref"], expected_order_ref=valid["ref"],
                    confirm_delivery=True, reject=True))
            for reject in (True, False):
                settings(policy[::-1] if reject else policy)
                assert int(call("shipment_get", id=sid)["status"]) == 1
                call("shipment_close", id=sid, expected_ref=shipment["ref"], expected_order_ref=valid["ref"],
                     confirm_delivery=True, reject=reject)
                posted = validation or not reject
                verify(index * 4 + 6 - 2 * posted, index * 2 + 1 + posted)
    finally:
        settings(original)
        assert settings() == original
    print("Bascules, quantité et entrepôt incohérents refusés, puis clôtures sans doublon ni mouvement manquant.")


if __name__ == "__main__":
    main()
