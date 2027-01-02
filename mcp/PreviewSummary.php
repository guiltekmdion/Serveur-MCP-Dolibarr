<?php

namespace Dolibarr\McpServer;

use Dolibarr\McpServer\Tools\FinanceTools;

/** Résumé des paramètres déjà validés par le schéma. Aucune lecture des fiches. */
final class PreviewSummary
{
    /** @param array<string,mixed> $arguments
     * @return array<string,mixed>
     */
    public static function requested(string $operation, array $arguments): array
    {
        $summary = [];
        foreach ($arguments as $key => $value) {
            if (is_int($value) && ($key === 'id' || str_ends_with($key, '_id'))) {
                $summary[$key] = $value;
            } elseif ((is_int($value) || is_float($value)) && in_array($key, [
                'months', 'max_runs', 'expected_services_ttc', 'amount', 'amount_ttc', 'amount_ht', 'expected_balance', 'expected_credit', 'expected_total', 'expected_total_ttc',
                'quantity', 'min_quantity', 'unit_price_ht', 'vat_rate', 'price_ht', 'discount_percent', 'expected_days', 'minutes',
                'total_ht', 'expected_total_ht', 'expected_price_ht', 'price_delta_ht', 'expected_line_ttc', 'expected_difference_ttc', 'expected_seconds',
            ], true)) {
                $summary[$key] = $value;
            } elseif (is_bool($value) && in_array($key, ['confirm', 'confirm_delivery', 'second_level', 'assign', 'remove', 'linked'], true)) {
                $summary[$key] = $value;
            } elseif (is_string($value) && in_array($key, ['date', 'start_date', 'end_date', 'delivery_date', 'start', 'end', 'cycle_start', 'cycle_end', 'contract_date', 'next_date'], true)
                && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
                $summary[$key] = $value;
            }
        }
        // Ne pas recopier le texte libre, les références bancaires ni le contenu des fichiers.
        foreach ([
            'kind' => ['proposal', 'order', 'invoice'],
            'action' => ['submit', 'cancel', 'approve', 'refuse', 'reopen', 'open', 'close', 'activate', 'stop', 'add', 'remove', 'update', 'validate', 'resiliate', 'suspend', 'resume', 'reschedule'],
            'decision' => ['accepted', 'refused'],
        ] as $key => $allowed) {
            if (in_array($arguments[$key] ?? null, $allowed, true)) {
                $summary[$key] = $arguments[$key];
            }
        }
        if ($operation === 'invoice_from_services' && is_array($arguments['line_ids'] ?? null)) {
            $summary['line_ids'] = array_values(array_filter($arguments['line_ids'], 'is_int'));
        }
        if ($operation === 'invoice_record_payment') {
            /** @var array{allocations:list<array<string,mixed>|\stdClass>,expected_total:float,mode:string} $arguments */
            $rows = array_map(static fn ($row) => (array) $row, $arguments['allocations']);
            [, , $summary['allocations']] = (new FinanceTools())->paymentPlan($rows, $arguments['expected_total'], $arguments['mode']);
            $summary['mode'] = $arguments['mode'];
        } elseif (in_array($operation, ['invoice_record_transfer', 'supplier_invoice_record_transfer', 'invoice_apply_credit'], true)) {
            /** @var array{expected_balance:float,amount?:?float,expected_credit?:float} $arguments */
            $amount = $arguments['amount'] ?? $arguments['expected_credit'] ?? $arguments['expected_balance'];
            $summary['amount'] = $amount;
            $summary['projected_balance'] = (new FinanceTools())->projectedBalance($arguments['expected_balance'], $amount);
        } elseif ($operation === 'shipment_create' || $operation === 'supplier_reception_create') {
            if (is_array($arguments['lines'] ?? null)) {
                $summary['lines'] = [];
                foreach ($arguments['lines'] as $line) {
                    $summary['lines'][] = array_intersect_key((array) $line, ['line_id' => true, 'quantity' => true, 'batch_id' => true]);
                }
            } elseif ($operation === 'shipment_create') {
                $summary['all_remaining'] = true;
            }
        } elseif ($operation === 'ticket_add_message') {
            $summary['publish'] = ($arguments['publish'] ?? false) === true;
        } elseif (in_array($operation, ['proposal_reminder_send', 'contract_email_send'], true) && is_string($arguments['confirm_email'] ?? null)) {
            $address = Access::email($arguments['confirm_email']);
            $summary['recipient_masked'] = $address[0].'***@'.substr($address, (int) strrpos($address, '@') + 1, 1).'***';
        }
        return $summary;
    }
}
