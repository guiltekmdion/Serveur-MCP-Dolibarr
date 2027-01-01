<?php
/** Démo jetable locale. Crée un avoir converti et un modèle suspendu, absents des écritures MCP. */
if (PHP_SAPI !== 'cli' || ($argv[1] ?? null) !== '--write-demo' || !getenv('MCP_DEMO_HTDOCS')) {
    http_response_code(404);
    exit(1);
}
define('NOSESSION', '1');
require getenv('MCP_DEMO_HTDOCS').'/master.inc.php';
require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture-rec.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/price.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/discount.class.php';

$source = new Facture($db);
if (!empty($dolibarr_main_prod) || $dolibarr_main_db_host !== '127.0.0.1' || !getDolGlobalInt('MAIN_DISABLE_ALL_MAILS')
    || $user->fetch(1) <= 0 || $user->api_key !== 'demo-mcp-key-123' || $source->fetch((int) $argv[2]) <= 0
    || $source->fetch_thirdparty() <= 0 || $source->thirdparty->name !== 'Services MCP '.$argv[3]) {
    throw new RuntimeException('Démo locale requise avec la facture de cette recette.');
}
$user->getrights();
$template = new FactureRec($db);
$template->title = 'Modèle de démo '.$argv[3];
$template->cond_reglement_id = 1;
$template->unit_frequency = "m";
$template->suspended = 1;
if ($template->create($user, $source->id) <= 0) {
    throw new RuntimeException($template->error);
}

$credit = new Facture($db);
$credit->socid = $source->socid;
$credit->type = Facture::TYPE_CREDIT_NOTE;
$credit->fk_facture_source = $source->id;
$credit->date = dol_now();
if ($credit->fetch_thirdparty() <= 0 || $credit->create($user) <= 0 || $credit->addline('Retour démo', 10, 1, 20, type: 1) <= 0
    || $credit->fetch($credit->id) <= 0 || $credit->validate($user) <= 0 || (float) $credit->total_ttc !== -12.0) {
    throw new RuntimeException('Avoir invalide '.$credit->error);
}
$discount = new DiscountAbsolute($db);
$discount->description = '(CREDIT_NOTE)';
$discount->fk_soc = $discount->socid = $credit->socid;
$discount->fk_facture_source = $credit->id;
$discount->total_ht = $discount->amount_ht = 10;
$discount->total_tva = $discount->amount_tva = 2;
$discount->total_ttc = $discount->amount_ttc = 12;
$discount->tva_tx = 20;
if ($discount->create($user) <= 0 || $credit->setPaid($user) < 0) {
    throw new RuntimeException('Conversion en crédit impossible '.$discount->error);
}
