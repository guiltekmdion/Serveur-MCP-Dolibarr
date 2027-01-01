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
    refused(fn () => Limits::preflight($operation, ['expected_total_ttc' => 25, 'decision' => 'accepted', 'action' => 'approve']));
}
foreach (['invoice_record_transfer' => 'expected_balance', 'invoice_record_payment' => 'expected_total',
    'invoice_apply_credit' => 'expected_credit', 'supplier_invoice_record_transfer' => 'amount', 'subscription_create' => 'amount'] as $operation => $field) {
    refused(fn () => Limits::preflight($operation, [$field => 11]));
}
Limits::preflight('proposal_close', ['decision' => 'refused', 'expected_total_ttc' => 400]);
Limits::preflight('invoice_record_transfer', ['amount' => 1.5, 'expected_balance' => 20]);
$review = Limits::preview('invoice_record_transfer', ['expected_balance' => 11]);
if ($review !== ['type' => 'payment', 'amount' => 11.0, 'currency' => 'EUR', 'limit' => 10.0, 'exceeded' => true]) {
    throw new RuntimeException('Aperçu du montant incorrect.');
}
$settings->MCPSERVER_MAX_PAYMENT = 'x';
refused(fn () => Limits::payment(1));
$settings->MAIN_MAX_DECIMALS_TOT = 3;
$settings->MCPSERVER_MAX_DOCUMENT = '0.125';
Limits::document(0.125);
refused(fn () => Limits::document(0.126));
echo "Plafonds TTC et règlements, devise, précision monétaire et aperçus vérifiés.\n";
