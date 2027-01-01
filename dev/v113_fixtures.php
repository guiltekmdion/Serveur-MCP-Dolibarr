<?php
/** Recette locale uniquement. Préparer une base jetable par mode tarifaire. */
$mode = $argv[2] ?? '';
if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== '--write-demo' || !getenv('H')
    || !in_array($mode, ['customer', 'quantity', 'segment'], true)) {
    exit(1);
}
define('NOSESSION', '1');
require getenv('H').'/master.inc.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
require_once DOL_DOCUMENT_ROOT.'/categories/class/categorie.class.php';
require_once DOL_DOCUMENT_ROOT.'/product/class/productcustomerprice.class.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
if ($user->fetch(1) <= 0 || !getDolGlobalInt('MAIN_DISABLE_ALL_MAILS')
    || !$db->num_rows($db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."user WHERE rowid=1 AND api_key='demo-mcp-key-123'"))) {
    throw new RuntimeException('Démo jetable locale requise.');
}
$user->getrights();
if (!isModEnabled('barcode')) {
    activateModule('modBarcode');
}
foreach ([
    'PRODUIT_SOUSPRODUITS' => 1,
    'PRODUIT_CUSTOMER_PRICES' => (int) ($mode === 'customer'),
    'PRODUIT_CUSTOMER_PRICES_BY_QTY' => (int) ($mode === 'quantity'),
    'PRODUIT_MULTIPRICES' => (int) ($mode === 'segment'),
    'PRODUIT_MULTIPRICES_LIMIT' => 2,
] as $name => $value) {
    dolibarr_set_const($db, $name, (string) $value, 'chaine', 0, '', 1);
    $conf->global->$name = (string) $value;
}
$tag = bin2hex(random_bytes(5));
$c = new Categorie($db);
$c->label = 'MCP-113-'.$tag;
$c->type = 0;
if ($c->create($user) <= 0) {
    throw new RuntimeException($c->error);
}
$p = new Product($db);
$p->ref = 'TEST-'.$tag;
$p->label = 'Tarif test';
$p->status = $p->status_buy = 1;
$p->type = 0;
$p->price_base_type = 'HT';
$p->price = 15;
$p->tva_tx = 20;
if ($p->create($user) <= 0) {
    throw new RuntimeException($p->error);
}
if ($mode === 'customer') {
    $s = new Societe($db);
    $s->name = 'Test '.$tag;
    $s->client = 1;
    $s->code_client = 'CU'.$tag;
    if ($s->create($user) <= 0) {
        throw new RuntimeException($s->error);
    }
    $t = new ProductCustomerPrice($db);
    $t->fk_soc = $s->id;
    $t->fk_product = $p->id;
    $t->date_begin = dol_now() - 172800;
    $t->price = 13;
    $t->price_base_type = 'HT';
    $t->tva_tx = 20;
    $t->recuperableonly = 0;
    $t->discount_percent = 10;
    if ($t->create($user) <= 0) {
        throw new RuntimeException($t->error);
    }
} elseif ($mode === 'quantity') {
    if ($p->updatePrice(16, 'HT', $user, 20, 0, 0, 0, 1) <= 0) {
        throw new RuntimeException($p->error);
    }
    // Jeu de données de test. Même schéma que htdocs/product/price.php.
    $ok = $db->query('INSERT INTO '.MAIN_DB_PREFIX.'product_price_by_qty (fk_product_price,price,unitprice,quantity,remise_percent,remise)'
        .' SELECT rowid, 100, 10, 10, 5, 0 FROM '.MAIN_DB_PREFIX.'product_price WHERE fk_product = '.(int) $p->id.' AND price_by_qty = 1 ORDER BY rowid DESC LIMIT 1');
    if (!$ok) {
        throw new RuntimeException($db->lasterror());
    }
} elseif ($p->updatePrice(12, 'HT', $user, 20, 0, 2) <= 0) {
    throw new RuntimeException($p->error);
}
echo (int) $p->id;
