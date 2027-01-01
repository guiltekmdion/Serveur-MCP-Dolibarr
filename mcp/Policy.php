<?php

namespace Dolibarr\McpServer;

/** La règle de l’entité fixe le maximum. Un compte ou un client ne peut que le réduire. */
final class Policy
{
    public const PRESETS = ['observer', 'drafts', 'sales', 'accounting'];
    private const DRAFTS = [
        'proposal_create', 'proposal_set_validity', 'proposal_add_line',
        'order_create', 'order_add_line', 'invoice_create', 'invoice_add_line',
        'sales_add_title', 'sales_add_subtotal', 'sales_update_header', 'sales_update_line', 'sales_move_line',
    ];
    private const SALES = [
        'order_from_proposal', 'invoice_from_order', 'invoice_from_shipment', 'proposal_close',
        'sales_validate', 'sales_contact', 'document_build', 'proposal_reminder_send',
    ];
    private const ACCOUNTING = [
        'invoice_create', 'invoice_add_line', 'invoice_from_order', 'invoice_from_shipment', 'invoice_from_contract',
        'invoice_record_payment', 'invoice_record_transfer', 'invoice_apply_credit', 'supplier_invoice_record_transfer',
        'supplier_invoice_create', 'sales_validate', 'document_build',
    ];

    public static function client(): string
    {
        return defined('MCPSERVER_OAUTH_CLIENT') ? 'O'.strtoupper(MCPSERVER_OAUTH_CLIENT) : 'API';
    }

    /** @return array{entity:string,user:string,client:string} */
    public static function profiles(): array
    {
        global $user;
        return [
            'entity' => getDolGlobalString('MCPSERVER_POLICY', 'observer'),
            'user' => getDolGlobalString('MCPSERVER_POLICY_U'.((int) $user->id), 'inherit'),
            'client' => getDolGlobalString('MCPSERVER_POLICY_'.self::client(), 'inherit'),
        ];
    }

    public static function allows(string $name): bool
    {
        if (in_array($name, ['server_info', 'dolibarr_help'], true)) {
            return true;
        }
        foreach (self::profiles() as $scope => $profile) {
            if ($scope !== 'entity' && $profile === 'inherit') {
                continue;
            }
            if (!self::grants($profile, $name)) {
                return false;
            }
        }
        return true;
    }

    public static function grants(string $profile, string $name): bool
    {
        if (str_starts_with($profile, 'custom:')) {
            return str_contains(','.substr($profile, 7).',', ','.$name.',');
        }
        if (!in_array($profile, self::PRESETS, true)) {
            return false;
        }
        if ($name === 'dolibarr_preview') {
            return $profile !== 'observer';
        }
        if (ToolRegistry::isRead($name)) {
            if ($profile === 'observer') {
                return true;
            }
            $family = explode('_', $name, 2)[0];
            return in_array($family, ['thirdparty', 'contact', 'proposal', 'order', 'invoice', 'document', 'sales',
                'contract', 'shipment', 'product', 'category', 'dictionary', 'currency'], true)
                || ($profile === 'accounting' && in_array($family, ['bank', 'accounting', 'supplier'], true));
        }
        return match ($profile) {
            'drafts' => in_array($name, self::DRAFTS, true),
            'sales' => in_array($name, self::DRAFTS, true) || in_array($name, self::SALES, true),
            'accounting' => in_array($name, self::ACCOUNTING, true),
            default => false,
        };
    }

    /** sales_validate est partagé entre ventes et comptabilité. Réduire également la cible. */
    public static function canValidate(string $kind): bool
    {
        $profiles = self::profiles();
        return (!in_array('sales', $profiles, true) || in_array($kind, ['proposal', 'order'], true))
            && (!in_array('accounting', $profiles, true) || $kind === 'invoice');
    }

    /** Toute nouvelle écriture exige un accord web sauf ajout explicite à cette liste. */
    public static function needsApproval(string $name): bool
    {
        return !ToolRegistry::isRead($name) && !in_array($name, self::DRAFTS, true) && !in_array($name, [
            'thirdparty_create', 'contact_create', 'order_from_proposal', 'invoice_from_order',
            'invoice_from_shipment', 'invoice_from_contract', 'contract_create', 'contract_save_line',
            'shipment_create', 'supplier_reception_create', 'supplier_order_create', 'supplier_invoice_create',
            'supplier_request_create', 'supplier_add_line', 'expense_report_create', 'expense_report_add_line',
            'expense_report_update_line', 'holiday_create', 'intervention_create', 'intervention_save_line',
            'project_create', 'task_create', 'member_create', 'document_build',
        ], true);
    }

    public static function label(string $profile): string
    {
        return str_starts_with($profile, 'custom:') ? 'custom' : $profile;
    }
}
