<?php

namespace Dolibarr\McpServer;

use Mcp\Server\Exception\ToolCallException;

/** Montants par opération, en devise société. Les brouillons et les refus restent possibles. */
final class Limits
{
    /** La chaîne vide désactive le plafond. Un zéro explicite reste une limite. */
    public static function normalize(string $value): string
    {
        if ($value === '') {
            return '';
        }
        $value = str_replace(',', '.', $value);
        $precision = getDolGlobalInt('MAIN_MAX_DECIMALS_TOT', 2);
        // Les montants Dolibarr 24 sont stockés en DOUBLE(24,8). Refuser les seuils
        // nécessitant plus de chiffres significatifs que la précision disponible.
        if (!preg_match('/^([0-9]+)(?:\.([0-9]{1,8}))?$/D', $value, $parts)
            || strlen($parts[2] ?? '') > $precision || strlen($parts[1]) + $precision > 14) {
            throw new ToolCallException('Plafond invalide. Saisir un montant positif ou nul sans séparateur de milliers, dans la précision monétaire Dolibarr.');
        }
        return $value;
    }

    private static function threshold(string $type): ?float
    {
        $key = $type === 'document' ? 'MCPSERVER_MAX_DOCUMENT' : 'MCPSERVER_MAX_PAYMENT';
        $value = self::normalize(getDolGlobalString($key));
        return $value === '' ? null : (float) $value;
    }

    /**
     * Aperçu des valeurs demandées. Le TTC d'une activation de service est connu
     * après chargement du contrat et sera contrôlé à ce moment.
     * @param array<string,mixed> $arguments
     * @return array{type:string,amount:?float,currency:string,limit:?float,exceeded:?bool}|null
     */
    public static function preview(string $name, array $arguments): ?array
    {
        $field = match ($name) {
            'sales_validate', 'supplier_validate', 'supplier_order_approve', 'supplier_order_place', 'contract_validate' => 'expected_total_ttc',
            'proposal_close' => ($arguments['decision'] ?? '') === 'accepted' ? 'expected_total_ttc' : null,
            'expense_report_status' => ($arguments['action'] ?? '') === 'approve' ? 'expected_total_ttc' : null,
            'contract_service' => ($arguments['action'] ?? '') === 'activate' ? 'expected_total_ttc' : null,
            'invoice_record_transfer' => isset($arguments['amount']) ? 'amount' : 'expected_balance',
            'supplier_invoice_record_transfer', 'subscription_create' => 'amount',
            'invoice_record_payment' => 'expected_total',
            'invoice_apply_credit' => 'expected_credit',
            default => null,
        };
        if ($field === null) {
            return null;
        }
        $type = $field === 'expected_total_ttc' ? 'document' : 'payment';
        $limit = self::threshold($type);
        $value = $arguments[$field] ?? null;
        $amount = is_numeric($value) && is_finite((float) $value) ? (float) $value : null;
        $currency = getDolCurrency();
        $exceeded = $limit !== null && $amount !== null ? abs($amount) > $limit : null;
        return compact('type', 'amount', 'currency', 'limit', 'exceeded');
    }

    /** @param array<string,mixed> $arguments */
    public static function preflight(string $name, array $arguments): void
    {
        $review = self::preview($name, $arguments);
        if ($review && $review['exceeded']) {
            throw new ToolCallException('Plafond dépassé. Vérifier le montant avec le responsable dans Dolibarr.');
        }
    }

    /** Toujours contrôler la pièce relue sous verrou, indépendamment de l’aperçu. */
    public static function document(mixed $amount, mixed $currency = null): void
    {
        self::check('document', $amount, $currency);
    }

    /** @param array<\ContratLigne> $lines */
    public static function contract(array $lines): void
    {
        if (self::threshold('document') === null) {
            return;
        }
        $totals = array_column($lines, 'total_ttc');
        if (!$lines || count(array_filter($totals, 'is_numeric')) !== count($lines)) {
            throw new ToolCallException('Montant du contrat indisponible.');
        }
        $sum = array_sum($totals);
        if (!is_finite($sum)) {
            throw new ToolCallException('Montant du contrat indisponible.');
        }
        self::document(price2num($sum, 'MT'));
    }

    /** ExpenseReport::fetch de Dolibarr 24 ne charge pas la devise. La note est déjà verrouillée. */
    public static function expense(int $id): void
    {
        global $conf;
        if (self::threshold('document') !== null) {
            $row = Access::one('SELECT total_ttc, multicurrency_code FROM '.MAIN_DB_PREFIX.'expensereport WHERE rowid = '
                .Access::id($id).' AND entity = '.(int) $conf->entity);
            self::document($row['total_ttc'], $row['multicurrency_code']);
        }
    }

    /** Le règlement ventilé est contrôlé une seule fois sur la somme de toutes ses parts. */
    public static function payment(mixed $amount): void
    {
        self::check('payment', $amount, null);
    }

    private static function check(string $type, mixed $amount, mixed $currency): void
    {
        $limit = self::threshold($type);
        if ($limit === null) {
            return;
        }
        $company = getDolCurrency();
        if (!preg_match('/^[A-Z]{3}$/D', $company) || ($currency !== null && $currency !== '' && $currency !== $company)
            || !is_numeric($amount) || !is_finite((float) $amount)
            || (float) price2num($amount, 'MT') !== (float) $amount) {
            throw new ToolCallException('Montant non vérifiable en devise société. Opération refusée.');
        }
        if (abs((float) $amount) > $limit) {
            throw new ToolCallException('Plafond dépassé. Vérifier le montant avec le responsable dans Dolibarr.');
        }
    }
}
