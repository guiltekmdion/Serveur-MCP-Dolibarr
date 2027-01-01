<?php

/** Relecture de brouillons fictifs, sans accès à une instance ou à une base Dolibarr. */
use Dolibarr\McpServer\SalesReview;
use Mcp\Server\Exception\ToolCallException;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__.'/../vendor/autoload.php';

class Propal extends stdClass {}
class Commande extends stdClass {}
class Facture extends stdClass
{
    public const TYPE_STANDARD = 0;
    public const TYPE_CREDIT_NOTE = 2;
}
function getDolGlobalString(string $name): string
{
    return $GLOBALS['settings'][$name] ?? '';
}
function verifyReview(bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Prévisualisation incohérente, ligne '.debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['line']);
    }
}
function reviewRejected(callable $action, string $reason): void
{
    try {
        $action();
    } catch (ToolCallException $e) {
        verifyReview(str_contains($e->getMessage(), $reason));
        return;
    }
    throw new RuntimeException('Refus attendu pour '.$reason);
}

$settings = [];
foreach (['', '0', '100', '90.25', '100.000'] as $value) {
    verifyReview(SalesReview::normalizeDiscount($value) === $value);
}
verifyReview(SalesReview::normalizeDiscount(' 12,5 ') === '12.5');
foreach (['-1', '1e1', '100.01', 'NaN', '1,2.3', '0.123456789'] as $value) {
    reviewRejected(fn () => SalesReview::normalizeDiscount($value), 'invalide');
}

$sale = (object) [
    'id' => 42, 'rang' => 2, 'product_type' => 1, 'fk_product' => 3, 'desc' => 'Service',
    'qty' => 1, 'subprice' => 100, 'remise_percent' => 15, 'tva_tx' => 20, 'pa_ht' => 85,
    'total_ht' => 85, 'total_tva' => 17, 'total_ttc' => 102,
];
$title = (object) array_merge((array) $sale, ['id' => 41, 'product_type' => 9, 'desc' => 'Section',
    'rang' => 1, 'subprice' => 0, 'remise_percent' => 0, 'total_ht' => 0, 'total_tva' => 0, 'total_ttc' => 0]);
$subtotal = (object) array_merge((array) $title, ['id' => 43, 'rang' => 3, 'qty' => -1]);
foreach ([new Propal(), new Commande(), new Facture()] as $doc) {
    foreach (['id' => 24, 'socid' => 7, 'ref' => 'PROV', 'date' => 1, 'ref_client' => 'CMD',
        'cond_reglement_id' => 1, 'mode_reglement_id' => 2, 'type' => 0, 'status' => 0,
        'date_lim_reglement' => 2, 'delivery_date' => 3, 'fin_validite' => 4,
        'total_ht' => 85, 'total_tva' => 17, 'total_ttc' => 102, 'lines' => [$title, $sale, $subtotal]] as $key => $val) {
        $doc->$key = $val;
    }
    $review = SalesReview::inspect($doc, true);
    verifyReview(!$review['warnings'] && !$review['blocking']);
    SalesReview::check($doc, true, $review['revision']);
    foreach (['socid', 'date', 'ref_client', $doc instanceof Propal ? 'fin_validite' : 'mode_reglement_id'] as $key) {
        $other = clone $doc;
        $other->$key = 999;
        reviewRejected(fn () => SalesReview::check($other, true, $review['revision']), 'Brouillon modifié');
    }
    $title->desc = 'Autre section';
    reviewRejected(fn () => SalesReview::check($doc, true, $review['revision']), 'Brouillon modifié');
    $title->desc = 'Section';
    $doc->lines = array_reverse($doc->lines);
    reviewRejected(fn () => SalesReview::check($doc, true, $review['revision']), 'Brouillon modifié');
    $doc->lines = array_reverse($doc->lines);
}

// Une modification du coût ne change aucune donnée visible sans droit de marge.
$hidden = SalesReview::inspect($doc, false);
$sale->pa_ht = 90;
verifyReview(SalesReview::inspect($doc, false) === $hidden);
reviewRejected(fn () => SalesReview::check($doc, true, $review['revision']), 'Brouillon modifié');
verifyReview(str_contains(SalesReview::inspect($doc, true)['warnings'][0], 'coût connu'));
SalesReview::check($doc, true, null);
$settings['MCPSERVER_BLOCK_LOSS'] = '1';
reviewRejected(fn () => SalesReview::check($doc, true, null), 'Ligne n°2');
$hiddenBlocked = SalesReview::inspect($doc, false);
reviewRejected(fn () => SalesReview::check($doc, false, null), 'indisponible');
$sale->pa_ht = '';
verifyReview(SalesReview::inspect($doc, false) === $hiddenBlocked);
SalesReview::check($doc, true, null);
$settings['MCPSERVER_MAX_DISCOUNT'] = '15';
SalesReview::check($doc, true, null);
$sale->remise_percent = 15.01;
reviewRejected(fn () => SalesReview::check($doc, true, null), 'remise supérieure');
$sale->remise_percent = 100;
verifyReview(str_contains(SalesReview::inspect($doc, true)['warnings'][0], '100 %'));
$settings['MCPSERVER_MAX_DISCOUNT'] = 'invalide';
reviewRejected(fn () => SalesReview::check($doc, true, null), 'invalide');
$settings['MCPSERVER_MAX_DISCOUNT'] = '0';
$sale->remise_percent = 0;
$sale->subprice = 0;
verifyReview(str_contains(SalesReview::inspect($doc, true)['warnings'][0], 'nul'));
$sale->subprice = -2;
verifyReview(str_contains(SalesReview::inspect($doc, true)['warnings'][0], 'négatif'));
$sale->fk_remise_except = 10;
verifyReview(SalesReview::inspect($doc, true)['warnings'] === []);
$sale->fk_remise_except = null;
$doc->type = Facture::TYPE_CREDIT_NOTE;
verifyReview(SalesReview::inspect($doc, false)['warnings'] === [] && SalesReview::inspect($doc, false)['blocking'] === []);
$doc->type = Facture::TYPE_STANDARD;
$settings['MCPSERVER_STRICT_SALES'] = '1';
reviewRejected(fn () => SalesReview::check($doc, true, null), 'Révision du brouillon requise');
SalesReview::check($doc, true, SalesReview::inspect($doc, true)['revision']);
echo "Révision des brouillons, remises, gratuités, coûts, avoirs et confidentialité vérifiés.\n";
