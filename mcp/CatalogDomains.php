<?php

namespace Dolibarr\McpServer;

/** Sélection des outils proposés par l’entité. Les permissions Dolibarr restent obligatoires. */
final class CatalogDomains
{
    public const LABELS = [
        'crm' => 'McpDomainCrm',
        'sales' => 'McpDomainSales',
        'inventory' => 'McpDomainInventory',
        'shipping' => 'McpDomainShipping',
        'purchases' => 'McpDomainPurchases',
        'finance' => 'McpDomainFinance',
        'projects' => 'McpDomainProjects',
        'support' => 'McpDomainSupport',
        'people' => 'McpDomainPeople',
        'reference' => 'McpDomainReference',
    ];

    /** @return list<string> */
    public static function selected(): array
    {
        $setting = getDolGlobalString('MCPSERVER_DOMAINS', 'all');
        $known = array_keys(self::LABELS);
        return $setting === 'all' ? $known : array_values(array_intersect($known, explode(',', $setting)));
    }

    /** Les opérations qui relient deux domaines nécessitent les deux sélections. */
    public static function allows(string $name): bool
    {
        if (in_array($name, ['server_info', 'dolibarr_help', 'dolibarr_preview'], true)) {
            return true;
        }
        $required = match ($name) {
            'invoice_from_shipment', 'shipment_billing_preview' => ['shipping', 'sales'],
            'invoice_record_transfer', 'invoice_record_payment', 'invoice_payment_list',
            'invoice_credit_list', 'invoice_apply_credit' => ['sales', 'finance'],
            'shipment_create', 'shipment_validate', 'shipment_close' => ['shipping', 'sales', 'inventory'],
            'sales_contacts', 'sales_contact' => ['sales', 'crm'],
            'supplier_price_list', 'supplier_price_history', 'supplier_price_save',
            'supplier_reception_list', 'supplier_reception_get', 'supplier_reception_create',
            'supplier_reception_validate', 'supplier_reception_close' => ['purchases', 'inventory'],
            'supplier_invoice_payments', 'supplier_invoice_record_transfer' => ['purchases', 'finance'],
            'thirdparty_outstanding' => ['crm', 'sales'],
            'thirdparty_categories', 'thirdparty_category_set' => ['crm', 'reference'],
            'thirdparty_representatives', 'thirdparty_representative_set' => ['crm', 'people'],
            'ticket_contacts', 'ticket_contact', 'intervention_contacts', 'intervention_contact' => ['support', 'crm'],
            'product_customer_prices', 'product_sell_price' => ['inventory', 'crm'],
            'product_categories', 'product_set_category' => ['inventory', 'reference'],
            'dictionary_list' => ['reference'],
            'knowledge_list', 'knowledge_get' => ['support'],
            'sales_extrafields', 'sales_set_extrafield' => ['sales', 'reference'],
            'customer_brief' => ['crm', 'sales', 'support'],
            'payment_calendar' => ['sales', 'purchases'],
            default => match (explode('_', $name, 2)[0]) {
                'thirdparty', 'contact' => ['crm'],
                'proposal', 'order', 'invoice', 'sales', 'document', 'contract' => ['sales'],
                'product', 'stock', 'warehouse' => ['inventory'],
                'shipment' => ['shipping'],
                'supplier' => ['purchases'],
                'bank', 'accounting' => ['finance'],
                'project', 'task' => ['projects'],
                'ticket', 'intervention', 'agenda' => ['support'],
                'expense', 'holiday', 'user', 'member', 'subscription' => ['people'],
                'category', 'currency' => ['reference'],
                default => null,
            },
        };
        return $required !== null && !array_diff($required, self::selected());
    }
}
