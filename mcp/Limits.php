<?php

namespace Dolibarr\McpServer;

use Mcp\Server\Exception\ToolCallException;

/** Montants par opération, en devise société. Les brouillons et les refus restent possibles. */
final class Limits
{
    /** Seules les opérations dont le montant est revérifié sous verrou avant écriture sont éligibles. */
    private const AMOUNT_FIELDS = [
        'sales_validate' => 'expected_total_ttc',
        'supplier_validate' => 'expected_total_ttc',
        'supplier_order_approve' => 'expected_total_ttc',
        'supplier_order_place' => 'expected_total_ttc',
        'invoice_template_create' => 'expected_total_ttc',
        'invoice_template_price' => 'expected_total_ttc',
        'invoice_template_service' => 'expected_total_ttc',
        'contract_add_service' => 'expected_total_ttc',
        'contract_amend_service' => 'expected_total_ttc',
        'contract_from_sale' => 'expected_total_ttc',
        'invoice_from_services' => 'expected_total_ttc',
        'contract_validate' => 'expected_total_ttc',
        'proposal_close' => 'expected_total_ttc',
        'expense_report_status' => 'expected_total_ttc',
        'invoice_record_transfer' => 'amount',
        'supplier_invoice_record_transfer' => 'amount',
        'subscription_create' => 'amount',
        'invoice_record_payment' => 'expected_total',
        'invoice_apply_credit' => 'expected_credit',
    ];

    private static ?float $directLimit = null;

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

    public static function supportsApprovalThreshold(string $name): bool
    {
        return isset(self::AMOUNT_FIELDS[$name]);
    }

    /** @param array<string,mixed> $arguments */
    private static function amountField(string $name, array $arguments): ?string
    {
        if (($name === 'proposal_close' && ($arguments['decision'] ?? '') !== 'accepted')
            || ($name === 'expense_report_status' && ($arguments['action'] ?? '') !== 'approve')) {
            return null;
        }
        if ($name === 'invoice_record_transfer' && !isset($arguments['amount'])) {
            return 'expected_balance';
        }
        return self::AMOUNT_FIELDS[$name] ?? null;
    }

    /** @param array<string,mixed> $arguments */
    public static function directAmount(string $name, array $arguments, float $threshold): bool
    {
        return self::thresholdBasis($name, $arguments, $threshold) === 'within_threshold';
    }

    /**
     * @param array<string,mixed> $arguments
     * @return 'amount_unavailable'|'within_threshold'|'above_threshold'
     */
    public static function thresholdBasis(string $name, array $arguments, float $threshold): string
    {
        $field = self::amountField($name, $arguments);
        $value = $field === null ? null : ($arguments[$field] ?? null);
        if ((!is_int($value) && !is_float($value)) || !is_finite($value) || !is_finite($threshold)
            || (float) price2num($value, 'MT') !== (float) $value) {
            return 'amount_unavailable';
        }
        return abs($value) <= $threshold ? 'within_threshold' : 'above_threshold';
    }

    /**
     * Ne conserver le seuil que pendant le traitement de l'appel autorisé sans accord.
     * @template T
     * @param callable():T $execute
     * @return T
     */
    public static function withDirectLimit(?float $limit, callable $execute): mixed
    {
        if ($limit === null) {
            return $execute();
        }
        if (!is_finite($limit) || $limit < 0) {
            throw new ToolCallException('Seuil d’accord invalide.');
        }
        $previous = self::$directLimit;
        self::$directLimit = $previous === null ? $limit : min($previous, $limit);
        try {
            return $execute();
        } finally {
            self::$directLimit = $previous;
        }
    }

    /**
     * Aperçu des valeurs demandées. Le TTC d'une activation de service est connu
     * après chargement du contrat et sera contrôlé à ce moment.
     * @param array<string,mixed> $arguments
     * @return array{type:string,amount:?float,currency:string,limit:?float,exceeded:?bool}|null
     */
    public static function preview(string $name, array $arguments): ?array
    {
        $field = $name === 'contract_service' && ($arguments['action'] ?? '') === 'activate'
            ? 'expected_total_ttc' : self::amountField($name, $arguments);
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
        if (self::$directLimit === null && self::threshold('document') === null) {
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
        if (self::$directLimit !== null || self::threshold('document') !== null) {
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
        if ($limit === null && self::$directLimit === null) {
            return;
        }
        $company = getDolCurrency();
        if (!preg_match('/^[A-Z]{3}$/D', $company) || ($currency !== null && $currency !== '' && $currency !== $company)
            || !is_numeric($amount) || !is_finite((float) $amount)
            || (float) price2num($amount, 'MT') !== (float) $amount) {
            throw new ToolCallException('Montant non vérifiable en devise société. Opération refusée.');
        }
        if ($limit !== null && abs((float) $amount) > $limit) {
            throw new ToolCallException('Plafond dépassé. Vérifier le montant avec le responsable dans Dolibarr.');
        }
        if (self::$directLimit !== null && abs((float) $amount) > self::$directLimit) {
            throw new ToolCallException('Montant réel au-dessus du seuil d’accord. Relire la pièce avant de présenter une nouvelle demande.');
        }
    }
}
