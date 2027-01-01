<?php

/** Contrôles de l’aperçu déclaratif sans instance ni base Dolibarr. */
use Dolibarr\McpServer\PreviewSummary;
use Mcp\Server\Exception\ToolCallException;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__.'/../vendor/autoload.php';
define('DOL_DOCUMENT_ROOT', $argv[1] ?? dirname(__DIR__, 3));
require_once DOL_DOCUMENT_ROOT.'/core/lib/functions.lib.php';
$conf = (object) ['global' => (object) ['MAIN_MAX_DECIMALS_TOT' => 2], 'currency' => 'EUR'];

function checkSummary(bool $ok): void
{
    if (!$ok) {
        throw new RuntimeException('Aperçu incohérent ou données confidentielles recopiées.');
    }
}

function rejectedSummary(string $name, array $arguments): void
{
    try {
        PreviewSummary::requested($name, $arguments);
    } catch (ToolCallException $e) {
        checkSummary(!str_contains($e->getMessage(), 'SECRET'));
        return;
    }
    throw new RuntimeException('Aperçu de règlement incohérent accepté.');
}

$a = ['invoice_id' => 4, 'expected_ref' => 'SECRET', 'expected_balance' => 20, 'amount' => 10];
$b = (object) ['invoice_id' => 5, 'expected_ref' => 'SECRET', 'expected_balance' => 2.50, 'amount' => 2.50];
$args = ['mode' => 'VIR', 'expected_total' => 12.50, 'allocations' => [$a, $b], 'account_id' => 8, 'bank_reference' => 'SECRET'];
$plan = PreviewSummary::requested('invoice_record_payment', $args);
checkSummary(!str_contains(json_encode($plan, JSON_THROW_ON_ERROR), 'SECRET') && $plan['account_id'] === 8);
checkSummary($plan['allocations'] === [
    ['invoice_id' => 4, 'amount' => 10.0, 'remaining_balance' => 10.0, 'paid' => false],
    ['invoice_id' => 5, 'amount' => 2.5, 'remaining_balance' => 0.0, 'paid' => true],
]);
foreach ([['allocations' => [$a, $a], 'expected_total' => 20], ['expected_total' => 12.51], ['mode' => 'SECRET']] as $bad) {
    rejectedSummary('invoice_record_payment', $bad + $args);
}
checkSummary(PreviewSummary::requested('invoice_record_transfer', ['amount' => null] + $a)['projected_balance'] === 0.0);
foreach (['invoice_record_transfer', 'supplier_invoice_record_transfer'] as $name) {
    checkSummary(PreviewSummary::requested($name, $a)['projected_balance'] === 10.0);
    rejectedSummary($name, ['amount' => 20.01] + $a);
    rejectedSummary($name, ['amount' => 0.001] + $a);
}
checkSummary(PreviewSummary::requested('invoice_apply_credit', ['expected_balance' => 20, 'expected_credit' => 15])['projected_balance'] === 5.0);
checkSummary(PreviewSummary::requested('proposal_reminder_send', ['id' => 8, 'confirm_email' => 'client@example.invalid'])
    === ['id' => 8, 'recipient_masked' => 'c***@e***']);
checkSummary(PreviewSummary::requested('ticket_add_message', ['message' => 'SECRET']) === ['publish' => false]);
checkSummary(PreviewSummary::requested('document_attach', ['id' => 1, 'pdf_base64' => 'SECRET']) === ['id' => 1]);
checkSummary(PreviewSummary::requested('stock_movement_create', ['quantity' => -5, 'label' => 'SECRET']) === ['quantity' => -5]);
checkSummary(PreviewSummary::requested('shipment_create', ['order_id' => 4])['all_remaining']);
$line = ['line_id' => 8, 'quantity' => 5, 'batch_id' => 9];
checkSummary(PreviewSummary::requested('shipment_create', ['lines' => [(object) $line]])['lines'] === [$line]);
echo "Ventilation, soldes projetés, expédition et confidentialité des aperçus vérifiés.\n";
