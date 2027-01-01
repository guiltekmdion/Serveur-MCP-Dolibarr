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
        if ($name === 'server_info' || $name === 'dolibarr_help') {
            return true;
        }
        $required = match ($name) {
            'invoice_from_shipment', 'shipment_billing_preview' => ['shipping', 'sales'],
            'invoice_record_transfer' => ['sales', 'finance'],
            'shipment_create', 'shipment_validate' => ['shipping', 'sales', 'inventory'],
            'sales_contacts', 'sales_contact' => ['sales', 'crm'],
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
