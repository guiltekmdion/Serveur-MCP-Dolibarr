<?php

namespace Dolibarr\McpServer;

use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Builder;
use Mcp\Server\Exception\ToolCallException;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Capability\Registry\ElementReference;
use Mcp\Server\Capability\Registry\ReferenceHandler;
use Mcp\Server\Capability\Registry\ReferenceHandlerInterface;
use Mcp\Server\Capability\Registry\ToolReference;

/** Catalogue reconstruit après authentification, y compris pour les sessions existantes. */
final class ToolRegistry implements ReferenceHandlerInterface
{
    /** Seules ces opérations sont exposées en lecture seule. Tout ajout est une écriture par défaut. */
    private const READS = [
        'contract_email_preview', 'contract_billing_preview', 'contract_alerts', 'invoice_template_analysis',
        'dolibarr_help', 'dolibarr_preview', 'shipment_billing_preview', 'sales_contacts',
        'supplier_price_list', 'supplier_price_history', 'supplier_request_list', 'supplier_request_get',
        'supplier_reception_list', 'supplier_reception_get', 'supplier_invoice_payments', 'supplier_order_methods',
        'invoice_credit_list', 'invoice_payment_list', 'invoice_template_list', 'bank_entry_list',
        'project_opportunity_stages', 'thirdparty_outstanding', 'thirdparty_categories', 'thirdparty_representatives',
        'dictionary_list', 'knowledge_list', 'knowledge_get', 'sales_links', 'sales_extrafields',
        'holiday_type_list', 'holiday_get', 'member_type_list', 'subscription_get',
        'product_sell_price', 'supplier_get', 'document_download', 'accounting_entry_list',
        'server_info', 'user_list', 'thirdparty_list', 'thirdparty_get', 'contact_list', 'contact_get',
        'product_stock', 'product_categories', 'product_price_grid', 'product_customer_prices', 'product_barcode_types',
        'product_attributes', 'product_variants', 'product_kit', 'stock_lot_list', 'stock_lot_get',
        'product_list', 'product_get', 'warehouse_list', 'warehouse_get', 'stock_list', 'stock_movement_list',
        'proposal_list', 'proposal_get', 'order_list', 'order_get', 'invoice_list', 'invoice_get',
        'invoice_totals', 'document_list', 'proposal_reminder_preview', 'contract_get', 'contract_list',
        'shipment_list', 'shipment_get', 'bank_account_list', 'supplier_invoice_list', 'supplier_order_list',
        'expense_type_list', 'expense_report_list', 'expense_report_get', 'project_list', 'project_get',
        'task_roles', 'task_time_list', 'ticket_messages', 'ticket_contacts', 'intervention_contacts',
        'task_list', 'ticket_list', 'ticket_get', 'intervention_list', 'intervention_get', 'agenda_list',
        'agenda_get', 'category_list', 'member_list', 'member_get', 'subscription_list', 'currency_list', 'holiday_list',
    ];

    /** Filtrer les domaines indisponibles. L’autorisation fine dépend ensuite des paramètres et de la pièce. */
    public static function available(string $name): bool
    {
        global $user;
        if (!Policy::allows($name) || !CatalogDomains::allows($name) || (!in_array($name, self::READS, true) && Access::readOnly())) {
            return false;
        }
        if (!self::isRead($name) && !isset(ConfirmationRules::KINDS[$name]) && ConfirmationRules::resolve($name) === 'block') {
            return false;
        }
        if ($name === 'server_info') {
            return true;
        }
        if (!empty($user->socid)) {
            return in_array($name, ['thirdparty_list', 'thirdparty_get'], true)
                && $user instanceof \User && isModEnabled('societe') && $user->hasRight('societe', 'lire');
        }
        if (($name === 'document_download' && !getDolGlobalString('MCPSERVER_ALLOW_DOWNLOAD'))
            || ($name === 'document_attach' && !getDolGlobalString('MCPSERVER_ALLOW_UPLOAD'))) {
            return false;
        }
        if (in_array($name, ['proposal_reminder_send', 'contract_email_send'], true) && (!getDolGlobalString('MCPSERVER_ALLOW_EMAIL') || getDolGlobalString('MAIN_DISABLE_ALL_MAILS'))) {
            return false;
        }
        if ($name === 'dolibarr_help') {
            return true;
        }
        if ($name === 'dolibarr_preview') {
            return self::writable();
        }
        if (str_starts_with($name, 'project_opportunity_') && !getDolGlobalInt('PROJECT_USE_OPPORTUNITIES')) {
            return false;
        }
        if ($name === 'thirdparty_outstanding') {
            return Access::can('societe', 'lire') && Access::can('propal', 'lire') && Access::can('commande', 'lire') && Access::can('facture', 'lire');
        }
        if (in_array($name, ['thirdparty_representatives', 'thirdparty_representative_set'], true) && !Access::can('user', 'user', 'lire')) {
            return false;
        }
        if (in_array($name, ['thirdparty_categories', 'thirdparty_category_set'], true) && !Access::can('categorie', 'lire')) {
            return false;
        }
        if (in_array($name, ['product_attributes', 'product_variants', 'product_attribute_create', 'product_variant_create'], true)) {
            return isModEnabled('variants') && Access::can('product', 'lire')
                && (in_array($name, self::READS, true) || Access::can('product', 'creer'))
                && ($name !== 'product_variant_create' || !getDolGlobalInt('MAIN_USE_ADVANCED_PERMS') || Access::can('product', 'product_advance', 'read_prices'));
        }
        if ($name === 'product_kit' || $name === 'product_kit_component') {
            return getDolGlobalInt('PRODUIT_SOUSPRODUITS') && Access::can('product', 'lire')
                && ($name === 'product_kit' || Access::can('product', 'creer'));
        }
        if ($name === 'product_stock' || str_starts_with($name, 'stock_lot_')) {
            return Access::can('product', 'lire') && Access::can('stock', 'lire')
                && ($name === 'product_stock' || isModEnabled('productbatch'))
                && ($name !== 'stock_lot_create' || Access::can('product', 'creer'));
        }
        if (in_array($name, ['product_categories', 'product_set_category'], true) && !Access::can('categorie', 'lire')) {
            return false;
        }
        if ($name === 'product_barcode_types' && !Tools\InventoryTools::barcodeAllowed()) {
            return false;
        }
        if (in_array($name, ['product_customer_prices', 'product_sell_price'], true) && !Access::can('societe', 'lire')) {
            return false;
        }
        if ($name === 'product_customer_prices' && !getDolGlobalInt('PRODUIT_CUSTOMER_PRICES') && !getDolGlobalInt('PRODUIT_CUSTOMER_PRICES_AND_MULTIPRICES')) {
            return false;
        }
        if ($name === 'document_list' || $name === 'document_download') {
            if (Access::can('contrat', 'lire') && Access::can('societe', 'lire')) {
                return true;
            }
        }
        if ($name === 'dictionary_list') {
            return Access::can('societe', 'lire');
        }
        if ($name === 'knowledge_list' || $name === 'knowledge_get') {
            return Access::can('knowledgemanagement', 'knowledgerecord', 'read');
        }
        if ($name === 'sales_set_extrafield') {
            return Access::can('societe', 'lire') && self::canModifySale(false);
        }
        if ($name === 'shipment_billing_preview' || $name === 'invoice_from_shipment') {
            return getDolGlobalString('WORKFLOW_BILL_ON_SHIPMENT') !== '0'
                && Access::can('expedition', 'lire') && Access::can('commande', 'lire')
                && Access::can('societe', 'lire') && Access::can('facture', 'lire')
                && ($name === 'shipment_billing_preview' || Access::can('facture', 'creer'));
        }
        if ($name === 'invoice_from_order' && getDolGlobalInt('WORKFLOW_DISABLE_CREATE_INVOICE_FROM_ORDER')) {
            return false;
        }
        if ($name === 'shipment_close') {
            return Access::can('expedition', 'lire') && Access::can('expedition', 'creer')
                && Access::can('commande', 'lire') && Access::can('societe', 'lire')
                && Access::can('stock', 'lire') && Access::can('product', 'lire')
                && (!getDolGlobalString('STOCK_CALCULATE_ON_SHIPMENT_CLOSE') || Access::can('stock', 'mouvement', 'creer'))
                && (getDolGlobalString('MAIN_USE_ADVANCED_PERMS')
                    ? Access::can('commande', 'order_advance', 'close') : Access::can('commande', 'creer'));
        }
        if ($name === 'shipment_validate') {
            return Access::can('expedition', 'lire') && Access::can('commande', 'lire')
                && Access::can('societe', 'lire') && Access::can('stock', 'lire') && Access::can('product', 'lire')
                && (!getDolGlobalString('STOCK_CALCULATE_ON_SHIPMENT') || Access::can('stock', 'mouvement', 'creer'))
                && (getDolGlobalString('MAIN_USE_ADVANCED_PERMS')
                    ? Access::can('expedition', 'shipping_advance', 'validate') : Access::can('expedition', 'creer'));
        }
        if (str_starts_with($name, 'invoice_template_') && !self::isRead($name)
            && (!self::available('invoice_template_list') || !self::available('contract_get')
                || ($name === 'invoice_template_create' && !self::available('invoice_get')))) {
            return false;
        }
        if ($name === 'invoice_from_services' && !self::available('contract_billing_preview')) {
            return false;
        }
        if ($name === 'contract_email_send' && !self::available('contract_email_preview')) {
            return false;
        }
        if ($name === 'contract_from_sale') {
            return Access::can('contrat', 'lire') && Access::can('contrat', 'creer') && Access::can('societe', 'lire')
                && (Access::can('propal', 'lire') || Access::can('commande', 'lire'));
        }
        if ($name === 'contract_billing_preview' || $name === 'contract_alerts') {
            return Access::can('contrat', 'lire') && Access::can('societe', 'lire') && Access::can('facture', 'lire');
        }
        if (in_array($name, ['invoice_from_contract', 'invoice_from_services', 'invoice_template_create',
            'invoice_template_schedule', 'invoice_template_service', 'invoice_template_price'], true)) {
            return Access::can('contrat', 'lire') && Access::can('societe', 'lire')
                && Access::can('facture', 'lire') && Access::can('facture', 'creer');
        }
        if ($name === 'invoice_record_transfer' || $name === 'invoice_record_payment') {
            return Access::can('societe', 'lire') && Access::can('facture', 'lire') && Access::can('facture', 'paiement')
                && Access::can('banque', 'lire') && Access::can('banque', 'modifier');
        }
        if (in_array($name, ['supplier_price_list', 'supplier_price_history', 'supplier_price_save'], true)) {
            return Tools\SupplierCatalogTools::allowsPrice($name === 'supplier_price_save');
        }
        if (in_array($name, ['supplier_request_list', 'supplier_request_get', 'supplier_request_create'], true)) {
            return Access::can('societe', 'lire') && Access::can('supplier_proposal', 'lire')
                && ($name !== 'supplier_request_create' || Access::can('supplier_proposal', 'creer'));
        }
        if (str_starts_with($name, 'supplier_reception_')) {
            return Tools\ReceptionTools::allowed($name);
        }
        if (in_array($name, ['supplier_invoice_payments', 'supplier_invoice_record_transfer'], true)) {
            return Access::can('societe', 'lire') && Access::can('fournisseur', 'facture', 'lire') && Access::can('banque', 'lire')
                && ($name === 'supplier_invoice_payments' || (Access::can('fournisseur', 'facture', 'creer') && Access::can('banque', 'modifier')));
        }
        if ($name === 'supplier_order_approve' || $name === 'supplier_order_refuse') {
            return Access::can('societe', 'lire') && Access::can('fournisseur', 'commande', 'lire') && Access::can('fournisseur', 'commande', 'approuver');
        }
        if ($name === 'sales_contacts' && !Access::can('societe', 'contact', 'lire')) {
            return false;
        }
        if ($name === 'sales_add_title' || $name === 'sales_add_subtotal') {
            return Subtotals::available($name === 'sales_add_title');
        }
        if ($name === 'proposal_close') {
            return Access::can('propal', 'lire') && Access::can('societe', 'lire')
                && (getDolGlobalString('MAIN_USE_ADVANCED_PERMS')
                    ? Access::can('propal', 'propal_advance', 'close') : Access::can('propal', 'creer'));
        }
        if ($name === 'proposal_set_validity') {
            return Access::can('propal', 'lire') && Access::can('propal', 'creer') && Access::can('societe', 'lire');
        }
        if ($name === 'task_roles' && !Access::can('user', 'user', 'lire')) {
            return false;
        }
        if (in_array($name, ['ticket_contacts', 'intervention_contacts', 'ticket_contact', 'intervention_contact'], true)
            && (!Access::can('societe', 'contact', 'lire') || !Access::can('societe', 'lire'))) {
            return false;
        }
        if (!in_array($name, self::READS, true) && !self::canModify($name)) {
            return false;
        }
        $family = explode('_', $name, 2)[0];
        if (in_array($family, ['proposal', 'order', 'invoice', 'supplier', 'shipment', 'contract', 'document', 'sales'], true)
            && !Access::can('societe', 'lire')) {
            return false;
        }
        return match ($family) {
            'user' => Access::can('user', 'user', 'lire'),
            'thirdparty' => Access::can('societe', 'lire'),
            'contact' => Access::can('societe', 'contact', 'lire'),
            'proposal' => Access::can('propal', 'lire'),
            'invoice' => Access::can('facture', 'lire'),
            'order' => Access::can('commande', 'lire'),
            'sales', 'document' => Access::can('propal', 'lire') || Access::can('commande', 'lire') || Access::can('facture', 'lire'),
            'product' => Access::can('product', 'lire') || Access::can('service', 'lire'),
            'warehouse', 'stock' => Access::can('stock', 'lire'),
            'project', 'task' => Access::can('projet', 'lire'),
            'ticket' => Access::can('ticket', 'read'),
            'intervention' => Access::can('ficheinter', 'lire'),
            'agenda' => Access::can('agenda', 'myactions', 'read'),
            'contract' => Access::can('contrat', 'lire'),
            'shipment' => Access::can('expedition', 'lire'),
            'bank' => Access::can('banque', 'lire'),
            'expense' => Access::can('expensereport', 'lire'),
            'supplier' => (!str_starts_with($name, 'supplier_invoice_') && Access::can('fournisseur', 'commande', 'lire'))
                || (!str_starts_with($name, 'supplier_order_') && Access::can('fournisseur', 'facture', 'lire')),
            'accounting' => Access::can('accounting', 'mouvements', 'lire'),
            'category' => Access::can('categorie', 'lire'),
            'member' => Access::can('adherent', 'lire'),
            'subscription' => Access::can('adherent', 'lire') && Access::can('adherent', 'cotisation', 'lire'),
            'holiday' => Access::can('holiday', 'read') || Access::can('holiday', 'readall'),
            'currency' => Access::can('multicurrency', 'currency', 'read'),
            default => false,
        };
    }

    /** Filtre les droits d’écriture déjà connus sans ouvrir la pièce. Les contrôles métier restent obligatoires. */
    private static function canModify(string $name): bool
    {
        global $user;
        $advanced = (bool) getDolGlobalString('MAIN_USE_ADVANCED_PERMS');
        return match ($name) {
            'thirdparty_merge' => !empty($user->admin) && Access::can('societe', 'creer') && Access::can('societe', 'supprimer') && Access::can('societe', 'client', 'voir'),
            'thirdparty_representative_set' => Access::can('societe', 'creer') && Access::can('societe', 'client', 'voir'),
            'thirdparty_category_set' => Access::can('societe', 'creer') && Access::can('categorie', 'creer'),
            'project_opportunity_update' => Access::can('projet', 'creer'),
            'agenda_delete' => Access::can('agenda', 'myactions', 'delete'),
            'agenda_update' => Access::can('agenda', 'myactions', 'create'),
            'thirdparty_create', 'thirdparty_update' => Access::can('societe', 'creer'),
            'thirdparty_delete' => Access::can('societe', 'supprimer'),
            'contact_create', 'contact_update' => Access::can('societe', 'contact', 'creer'),
            'contact_delete' => Access::can('societe', 'contact', 'supprimer'),
            'proposal_create', 'proposal_add_line' => Access::can('propal', 'creer'),
            'proposal_reminder_send' => Access::can('propal', 'creer') && (!$advanced || Access::can('propal', 'propal_advance', 'send')),
            'sales_contact' => Access::can('societe', 'contact', 'lire') && self::canModifySale(false),
            'order_status' => Access::can('commande', 'creer') || ($advanced && Access::can('commande', 'order_advance', 'close')),
            'order_create', 'order_add_line' => Access::can('commande', 'creer'),
            'order_from_proposal' => Access::can('commande', 'creer') && Access::can('propal', 'lire'),
            'invoice_create', 'invoice_add_line' => Access::can('facture', 'creer'),
            'invoice_from_order' => Access::can('facture', 'creer') && Access::can('commande', 'lire'),
            'sales_validate', 'sales_remove_line', 'sales_update_line', 'sales_move_line', 'sales_update_header', 'sales_to_draft', 'document_build', 'document_attach' => self::canModifySale($name === 'sales_validate'),
            'supplier_order_place' => Access::can('fournisseur', 'commande', 'commander'),
            'supplier_order_create' => Access::can('fournisseur', 'commande', 'creer'),
            'supplier_invoice_create' => Access::can('fournisseur', 'facture', 'creer'),
            'supplier_add_line', 'supplier_validate' => self::canModifyPurchase($name === 'supplier_validate'),
            'shipment_create' => Access::can('expedition', 'creer') && Access::can('commande', 'lire')
                && Access::can('stock', 'lire') && Access::can('product', 'lire'),
            'product_create', 'product_update_price', 'product_update', 'product_set_category' => Access::can('product', 'creer') || Access::can('service', 'creer'),
            'product_delete' => Access::can('product', 'supprimer') || Access::can('service', 'supprimer'),
            'warehouse_create', 'warehouse_update' => Access::can('stock', 'creer'),
            'stock_movement_create' => Access::can('stock', 'mouvement', 'creer'),
            'contract_add_service', 'contract_amend_service', 'contract_update_header', 'contract_email_send', 'contract_pdf_build',
            'contract_create', 'contract_save_line', 'contract_remove_line', 'contract_validate' => Access::can('contrat', 'creer'),
            'contract_service' => Access::can('contrat', 'activer') || Access::can('contrat', 'desactiver'),
            'contract_close' => Access::can('contrat', 'creer') && Access::can('contrat', 'desactiver'),
            'invoice_apply_credit' => Access::can('facture', 'creer') && Access::can('facture', 'paiement'),
            'member_create' => Access::can('adherent', 'creer') && getDolGlobalString('ADHERENT_LOGIN_NOT_REQUIRED'),
            'member_status' => Access::can('adherent', 'creer') || Access::can('adherent', 'supprimer'),
            'subscription_create' => Access::can('adherent', 'cotisation', 'creer'),
            'holiday_create' => Access::can('holiday', 'write'),
            'holiday_status' => Access::can('holiday', 'write') || Access::can('holiday', 'approve'),
            'expense_report_status' => Access::can('expensereport', 'creer') || Access::can('expensereport', 'approve'),
            'expense_report_create', 'expense_report_add_line', 'expense_report_update_line' => Access::can('expensereport', 'creer'),
            'project_create', 'project_update', 'project_status', 'project_assign', 'task_create', 'task_progress' => Access::can('projet', 'creer'),
            'task_assign' => Access::can('projet', 'creer') && Access::can('user', 'user', 'lire'),
            'task_time_update', 'task_time_delete' => Access::can('projet', 'time') && Access::can('projet', 'creer')
                && ($name !== 'task_time_delete' || Access::can('projet', 'supprimer')),
            'task_log_time' => Access::can('projet', 'time'),
            'ticket_create', 'ticket_add_message' => Access::can('ticket', 'write'),
            'ticket_priority', 'ticket_contact' => Access::can('ticket', 'write')
                && (!$advanced || Access::can('ticket', 'manage_advance')),
            'intervention_validate' => Access::can('ficheinter', 'creer')
                && (!$advanced || Access::can('ficheinter', 'ficheinter_advance', 'validate')),
            'intervention_create', 'intervention_contact', 'intervention_save_line', 'intervention_remove_line',
            'intervention_close' => Access::can('ficheinter', 'creer'),
            'agenda_create' => Access::can('agenda', 'myactions', 'create'),
            default => false,
        };
    }

    /** Au catalogue, une pièce accessible suffit. À l'appel, contrôler le type demandé avant tout accord. */
    public static function allowsKind(string $name, string $kind): bool
    {
        if ($name === 'supplier_validate' || $name === 'supplier_add_line') {
            return self::canModifyPurchase($name === 'supplier_validate', $kind);
        }
        if ($name === 'sales_add_title' || $name === 'sales_add_subtotal') {
            $module = ['proposal' => 'propal', 'order' => 'commande', 'invoice' => 'facture'][$kind] ?? null;
            return $module !== null && Subtotals::available($name === 'sales_add_title', $module);
        }
        return self::canModifySale($name === 'sales_validate', $kind);
    }

    private static function canModifySale(bool $validate, ?string $target = null): bool
    {
        $advanced = $validate && getDolGlobalString('MAIN_USE_ADVANCED_PERMS');
        foreach (['proposal' => ['propal', 'propal_advance'], 'order' => ['commande', 'order_advance'], 'invoice' => ['facture', 'invoice_advance']] as $kind => [$module, $right]) {
            if ($target !== null && $target !== $kind) {
                continue;
            }
            if ($validate && (!Policy::canValidate($kind) || ConfirmationRules::resolve('sales_validate.'.$kind) === 'block')) {
                continue;
            }
            if (Access::can($module, 'lire') && ($advanced ? Access::can($module, $right, 'validate') : Access::can($module, 'creer'))) {
                return true;
            }
        }
        return false;
    }

    private static function canModifyPurchase(bool $validate, ?string $target = null): bool
    {
        $advanced = $validate && getDolGlobalString('MAIN_USE_ADVANCED_PERMS');
        foreach (['order' => ['commande', 'supplier_order_advance'], 'invoice' => ['facture', 'supplier_invoice_advance']] as $kind => [$type, $right]) {
            if ($target !== null && $target !== $kind) {
                continue;
            }
            if ($validate && ConfirmationRules::resolve('supplier_validate.'.$kind) === 'block') {
                continue;
            }
            if (Access::can('fournisseur', $type, 'lire') && ($advanced ? Access::can('fournisseur', $right, 'validate')
                : Access::can('fournisseur', $type, 'creer'))) {
                return true;
            }
        }
        return false;
    }

    public static function isRead(string $name): bool
    {
        return in_array($name, self::READS, true);
    }

    /** @return \Generator<string, array{\ReflectionMethod, string}> */
    public static function definitions(): \Generator
    {
        $files = glob(__DIR__.'/Tools/*Tools.php');
        if (!$files) {
            throw new \LogicException('Outils MCP absents.');
        }
        foreach ($files as $file) {
            $class = __NAMESPACE__.'\\Tools\\'.basename($file, '.php');
            if (!class_exists($class)) {
                throw new \LogicException('Classe d’outils absente.');
            }
            foreach ((new \ReflectionClass($class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                foreach ($method->getAttributes(McpTool::class) as $attr) {
                    $tool = $attr->newInstance();
                    $name = $tool->name ?? $method->name;
                    yield $name => [$method, $tool->description ?? ''];
                }
            }
        }
    }

    public static function writable(): bool
    {
        if (!Access::readOnly()) {
            foreach (self::definitions() as $name => $_) {
                if (!self::isRead($name) && self::available($name)) {
                    return true;
                }
            }
        }
        return false;
    }

    public static function compact(): bool
    {
        return getDolGlobalString('MCPSERVER_COMPACT') === '1';
    }

    public function register(Builder $builder): void
    {
        $builder->setReferenceHandler($this);
        $builder->addResource([Tools\WorkspaceTools::class, 'info'], 'dolibarr://server/info',
            name: 'dolibarr_context', description: 'Version, entité et politique du serveur courant.', mimeType: 'application/json');
        if (self::available('dolibarr_help')) {
            $builder->addResource([Tools\HelpTools::class, 'guide'], 'dolibarr://help',
                name: 'dolibarr_guide', description: 'Guide pratique de Dolibarr pour les domaines accessibles.', mimeType: 'application/json');
        }
        if (CatalogDomains::allows('customer_brief') && self::available('thirdparty_get')) {
            $builder->addPrompt([Workflows::class, 'customer'], name: 'customer_brief', description: 'Préparer un rendez-vous client par identifiant de tiers.');
        }
        if (CatalogDomains::allows('payment_calendar') && self::available('invoice_list')) {
            $builder->addPrompt([Workflows::class, 'cash'], name: 'payment_calendar', description: 'Analyser les échéances entre deux dates AAAA-MM-JJ.');
        }
        $compact = self::compact() ? new CompactCatalog($this) : null;
        foreach (self::definitions() as $name => [$method, $description]) {
            $read = in_array($name, self::READS, true);
            if (!self::available($name)) {
                continue;
            }
            $annotations = new ToolAnnotations(readOnlyHint: $read, destructiveHint: !$read,
                idempotentHint: $read, openWorldHint: !$read);
            if ($compact) {
                $compact->add($method, $name, $description, $annotations);
                if (!in_array($name, ['server_info', 'dolibarr_help'], true)) {
                    continue;
                }
            }
            $builder->addTool([$method->getDeclaringClass()->getName(), $method->name], name: $name, description: $description, annotations: $annotations);
        }
        $compact?->register($builder);
    }

    /** @param array<string,mixed> $arguments */
    public function handle(ElementReference $reference, array $arguments): mixed
    {
        global $user, $conf;
        $status = 'blocked';
        // Les entrées compactes sont enregistrées par le serveur. Seul leur gestionnaire
        // peut déléguer une opération à ce même registre, où ses droits sont revérifiés.
        $entry = is_array($reference->handler) && $reference->handler[0] instanceof CompactCatalog;
        try {
            if ($reference instanceof ToolReference && !$entry && !self::available($reference->tool->name)) {
                throw new ToolCallException('Outil indisponible pour cette entité ou cet utilisateur.');
            }
            // Un paramètre de livraison partielle mal orthographié ne doit jamais déclencher une livraison complète.
            if ($reference instanceof ToolReference && array_diff_key($arguments, ['_request' => true, '_session' => true], (array) ($reference->tool->inputSchema['properties'] ?? []))) {
                $guide = self::compact() && !$entry ? 'dolibarr_describe' : 'tools/list';
                throw new ToolCallException('Argument inconnu. Vérifier les paramètres avec '.$guide.'.');
            }
            if ($reference instanceof ToolReference && !$entry && !$reference->tool->annotations?->readOnlyHint) {
                $request = $arguments['_request'] ?? null;
                if (!$request instanceof CallToolRequest || $request->name !== $reference->tool->name) {
                    throw new ToolCallException('Contexte d’écriture absent ou incohérent.');
                }
                $params = array_diff_key($arguments, ['_request' => true, '_session' => true]);
                $plan = ConfirmationRules::check($request->name, $params);
                WriteGuard::reserve($request->getMeta());
            }
            $status = 'error';
            $invoke = static fn () => (new ReferenceHandler())->handle($reference, $arguments);
            $result = isset($plan['selection']) ? Selection::withApproval($plan['selection'], $invoke)
                : Limits::withDirectLimit($plan['direct_limit'] ?? null, $invoke);
            $status = $result instanceof \Mcp\Schema\Result\CallToolResult && $result->isError ? 'error' : 'ok';
            return $result;
        } catch (ToolCallException $e) {
            $status = str_starts_with($e->getMessage(), 'MCP_APPROVAL_REQUIRED') ? 'pending' : 'blocked';
            throw $e;
        } finally {
            // Ne pas journaliser les arguments, résultats, en-têtes ou clés API.
            if ($reference instanceof ToolReference) {
                if (!$entry) {
                    Audit::record($reference->tool->name, $arguments, $result ?? null, $status);
                }
                dol_syslog(sprintf('MCP entity=%d user=%d tool=%s result=%s', $conf->entity, $user->id,
                    $reference->tool->name, $status), in_array($status, ['ok', 'pending'], true) ? LOG_INFO : LOG_WARNING);
            }
        }
    }
}
