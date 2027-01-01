<?php

/** Contrôles hors base avec les fonctions monétaires natives de Dolibarr. */
use Dolibarr\McpServer\Limits;
use Mcp\Server\Exception\ToolCallException;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__.'/../vendor/autoload.php';
define('DOL_DOCUMENT_ROOT', $argv[1] ?? dirname(__DIR__, 3));
require_once DOL_DOCUMENT_ROOT.'/core/lib/functions.lib.php';

function refused(callable $action): void
{
    try {
        $action();
    } catch (ToolCallException $exception) {
        return;
    }
    throw new RuntimeException('Le contrôle du plafond aurait dû refuser cette opération.');
}

$settings = (object) ['MAIN_MAX_DECIMALS_TOT' => 2];
$conf = (object) ['global' => $settings, 'currency' => 'EUR'];
if (Limits::normalize('') !== '' || Limits::normalize('10,25') !== '10.25' || Limits::normalize('0') !== '0') {
    throw new RuntimeException('Normalisation monétaire incorrecte.');
}
foreach ([' ', ' -1', '-1', '+1', '.99', '10.001', '1e2', '1 000', 'NaN', '1,2.0', '1000000000000'] as $value) {
    refused(fn () => Limits::normalize($value));
}
Limits::payment(120);
$settings->MCPSERVER_MAX_PAYMENT = '0';
refused(fn () => Limits::payment(0.01));
$settings->MCPSERVER_MAX_DOCUMENT = '24.01';
$settings->MCPSERVER_MAX_PAYMENT = '10';
Limits::document('24.01000000', 'EUR');
Limits::payment(10);
refused(fn () => Limits::payment(10.01));
refused(fn () => Limits::document(-24.02));
refused(fn () => Limits::document(1, 'GBP'));
refused(fn () => Limits::document(1, ['EUR']));
foreach ([NAN, INF, null, '', '12EUR', 10.001] as $invalid) {
    refused(fn () => Limits::document($invalid));
}
$contract = [(object) ['total_ttc' => 12], (object) ['total_ttc' => '12.01']];
Limits::contract($contract);
refused(fn () => Limits::contract([...$contract, (object) ['total_ttc' => 0.01]]));
refused(fn () => Limits::contract([(object) []]));
refused(fn () => Limits::contract([(object) ['total_ttc' => INF]]));
foreach (['sales_validate', 'supplier_validate', 'supplier_order_approve', 'supplier_order_place', 'contract_validate',
    'proposal_close', 'expense_report_status'] as $operation) {
    $args = ['expected_total_ttc' => 24.01, 'decision' => 'accepted', 'action' => 'approve'];
    if (!Limits::supportsApprovalThreshold($operation) || !Limits::directAmount($operation, $args, 24.01)
        || Limits::directAmount($operation, $args, 24.00)) {
        throw new RuntimeException('Seuil TTC incorrect pour '.$operation);
    }
    $args['expected_total_ttc'] = 25;
    refused(fn () => Limits::preflight($operation, $args));
}
foreach (['invoice_record_transfer' => 'expected_balance', 'invoice_record_payment' => 'expected_total',
    'invoice_apply_credit' => 'expected_credit', 'supplier_invoice_record_transfer' => 'amount', 'subscription_create' => 'amount'] as $operation => $field) {
    if (!Limits::supportsApprovalThreshold($operation) || !Limits::directAmount($operation, [$field => 10], 10)
        || Limits::directAmount($operation, [$field => 10.01], 10)) {
        throw new RuntimeException('Seuil de règlement incorrect pour '.$operation);
    }
    refused(fn () => Limits::preflight($operation, [$field => 11]));
}
Limits::preflight('proposal_close', ['decision' => 'refused', 'expected_total_ttc' => 400]);
Limits::preflight('invoice_record_transfer', ['amount' => 1.5, 'expected_balance' => 20]);
$review = Limits::preview('invoice_record_transfer', ['expected_balance' => 11]);
if ($review !== ['type' => 'payment', 'amount' => 11.0, 'currency' => 'EUR', 'limit' => 10.0, 'exceeded' => true]) {
    throw new RuntimeException('Aperçu du montant incorrect.');
}

// L’absence de montant exploitable et les actions sans engagement ne dispensent jamais d’accord.
if (Limits::supportsApprovalThreshold('contract_service') || Limits::supportsApprovalThreshold('thirdparty_delete')
    || Limits::directAmount('contract_service', ['action' => 'activate', 'expected_total_ttc' => 1], 10)
    || Limits::directAmount('proposal_close', ['decision' => 'refused', 'expected_total_ttc' => 1], 10)
    || Limits::directAmount('expense_report_status', ['action' => 'submit', 'expected_total_ttc' => 1], 10)
    || Limits::directAmount('invoice_record_transfer', [], 10)
    || !Limits::directAmount('invoice_record_transfer', ['amount' => 1, 'expected_balance' => 11], 1)
    || Limits::directAmount('invoice_record_transfer', ['amount' => 11, 'expected_balance' => 1], 10)
    || !Limits::directAmount('sales_validate', ['expected_total_ttc' => -10], 10)
    || Limits::directAmount('sales_validate', ['expected_total_ttc' => -10.01], 10)
    || !Limits::directAmount('sales_validate', ['expected_total_ttc' => 0], 0)) {
    throw new RuntimeException('Décision conditionnelle incorrecte.');
}
foreach ([NAN, INF, null, '', true, [], '2', '1e1', 1.001] as $invalid) {
    if (Limits::directAmount('sales_validate', ['expected_total_ttc' => $invalid], 10)) {
        throw new RuntimeException('Dispense d’accord fondée sur un montant invalide.');
    }
}
foreach ([NAN, INF, -1] as $invalid) {
    refused(fn () => Limits::withDirectLimit($invalid, fn () => Limits::payment(1)));
}
// Le plafond bloquant reste indépendant, même après un accord ou avec un seuil plus élevé.
refused(fn () => Limits::withDirectLimit(100, fn () => Limits::payment(10.01)));
refused(fn () => Limits::withDirectLimit(null, fn () => Limits::document(25)));
$settings->MCPSERVER_MAX_DOCUMENT = $settings->MCPSERVER_MAX_PAYMENT = '';
Limits::withDirectLimit(10, function () {
    Limits::document(-10, 'EUR');
    Limits::payment(10);
    refused(fn () => Limits::withDirectLimit(20, fn () => Limits::payment(11)));
    refused(fn () => Limits::withDirectLimit(0, fn () => Limits::payment(0.01)));
    Limits::payment(10);
});
refused(fn () => Limits::withDirectLimit(10, fn () => Limits::document(-10.01)));
refused(fn () => Limits::withDirectLimit(10, fn () => Limits::document(1, 'GBP')));
refused(fn () => Limits::withDirectLimit(10, fn () => Limits::payment(10.01)));
refused(fn () => Limits::withDirectLimit(24, fn () => Limits::contract($contract)));
// Après exception, l’appel suivant ne doit conserver aucun seuil de la précédente opération.
Limits::payment(999);
Limits::document(999);
$settings->MCPSERVER_MAX_PAYMENT = 'x';
refused(fn () => Limits::payment(1));
$settings->MAIN_MAX_DECIMALS_TOT = 3;
$settings->MCPSERVER_MAX_DOCUMENT = '0.125';
Limits::document(0.125);
refused(fn () => Limits::document(0.126));
echo "Seuils d’accord, plafonds TTC et règlements, devise, précision monétaire et aperçus vérifiés.\n";
