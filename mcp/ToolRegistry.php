<?php

namespace Dolibarr\McpServer;

use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Builder;
use Mcp\Server\Exception\ToolCallException;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Capability\Registry\ElementReference;
use Mcp\Server\Capability\Registry\ReferenceHandler;
use Mcp\Server\Capability\Registry\ReferenceHandlerInterface;
use Mcp\Server\Capability\Registry\ToolReference;
use Symfony\Component\Finder\Finder;

/** Catalogue reconstruit après authentification, y compris pour les sessions existantes. */
final class ToolRegistry implements ReferenceHandlerInterface
{
    /** Seules ces opérations sont exposées en lecture seule. Tout ajout est une écriture par défaut. */
    private const READS = [
        'dolibarr_help', 'shipment_billing_preview',
        'product_sell_price', 'supplier_get', 'document_download', 'accounting_entry_list',
        'server_info', 'user_list', 'thirdparty_list', 'thirdparty_get', 'contact_list', 'contact_get',
        'product_list', 'product_get', 'warehouse_list', 'warehouse_get', 'stock_list', 'stock_movement_list',
        'proposal_list', 'proposal_get', 'order_list', 'order_get', 'invoice_list', 'invoice_get',
        'invoice_totals', 'document_list', 'proposal_reminder_preview', 'contract_get', 'contract_list',
        'shipment_list', 'shipment_get', 'bank_account_list', 'supplier_invoice_list', 'supplier_order_list',
        'expense_type_list', 'expense_report_list', 'expense_report_get', 'project_list', 'project_get',
        'task_list', 'ticket_list', 'ticket_get', 'intervention_list', 'intervention_get', 'agenda_list',
        'agenda_get', 'category_list', 'member_list', 'member_get', 'subscription_list', 'currency_list', 'holiday_list',
    ];

    /** Filtrer les domaines indisponibles. L’autorisation fine dépend ensuite des paramètres et de la pièce. */
    public static function available(string $name): bool
    {
        global $user;
        if (!in_array($name, self::READS, true) && getDolGlobalString('MCPSERVER_READONLY', '1')) {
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
        if ($name === 'proposal_reminder_send' && (!getDolGlobalString('MCPSERVER_ALLOW_EMAIL') || getDolGlobalString('MAIN_DISABLE_ALL_MAILS'))) {
            return false;
        }
        if ($name === 'dolibarr_help') {
            return true;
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
        if ($name === 'shipment_validate') {
            return Access::can('expedition', 'lire') && Access::can('commande', 'lire')
                && Access::can('societe', 'lire') && Access::can('stock', 'lire') && Access::can('product', 'lire')
                && (!getDolGlobalString('STOCK_CALCULATE_ON_SHIPMENT') || Access::can('stock', 'mouvement', 'creer'))
                && (getDolGlobalString('MAIN_USE_ADVANCED_PERMS')
                    ? Access::can('expedition', 'shipping_advance', 'validate') : Access::can('expedition', 'creer'));
        }
        if ($name === 'invoice_record_transfer') {
            return Access::can('facture', 'lire') && Access::can('facture', 'paiement')
                && Access::can('banque', 'lire') && Access::can('banque', 'modifier');
        }
        if ($name === 'supplier_order_approve' || $name === 'supplier_order_refuse') {
            return Access::can('fournisseur', 'commande', 'lire') && Access::can('fournisseur', 'commande', 'approuver');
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
        $family = explode('_', $name, 2)[0];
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
            'subscription' => Access::can('adherent', 'cotisation', 'lire'),
            'holiday' => Access::can('holiday', 'read') || Access::can('holiday', 'readall'),
            'currency' => Access::can('multicurrency', 'currency', 'read'),
            default => false,
        };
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
        if (Access::can('societe', 'lire')) {
            $builder->addPrompt([Workflows::class, 'customer'], name: 'customer_brief', description: 'Préparer un rendez-vous client par identifiant de tiers.');
        }
        if (Access::can('facture', 'lire') && Access::can('societe', 'lire')) {
            $builder->addPrompt([Workflows::class, 'cash'], name: 'payment_calendar', description: 'Analyser les échéances entre deux dates AAAA-MM-JJ.');
        }
        $files = (new Finder())->files()->in(__DIR__.'/Tools')->depth(0)->name('*Tools.php')->sortByName();
        foreach ($files as $file) {
            $class = __NAMESPACE__.'\\Tools\\'.$file->getBasename('.php');
            if (!class_exists($class)) {
                throw new \LogicException('Classe d’outils absente.');
            }
            foreach ((new \ReflectionClass($class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                foreach ($method->getAttributes(McpTool::class) as $attr) {
                    $tool = $attr->newInstance();
                    $name = $tool->name ?? $method->name;
                    $read = in_array($name, self::READS, true);
                    if (!self::available($name)) {
                        continue;
                    }
                    $builder->addTool([$class, $method->name], name: $name, description: $tool->description,
                        annotations: new ToolAnnotations(readOnlyHint: $read, destructiveHint: !$read,
                            idempotentHint: $read, openWorldHint: !$read));
                }
            }
        }
    }

    /** @param array<string,mixed> $arguments */
    public function handle(ElementReference $reference, array $arguments): mixed
    {
        global $user, $conf;
        $ok = false;
        try {
            // Un paramètre de livraison partielle mal orthographié ne doit jamais déclencher une livraison complète.
            if ($reference instanceof ToolReference && array_diff_key($arguments, ['_request' => true, '_session' => true], (array) ($reference->tool->inputSchema['properties'] ?? []))) {
                throw new ToolCallException('Argument inconnu. Vérifier les paramètres avec tools/list.');
            }
            $result = (new ReferenceHandler())->handle($reference, $arguments);
            $ok = true;
            return $result;
        } finally {
            // Ne pas journaliser les arguments, résultats, en-têtes ou clés API.
            if ($reference instanceof ToolReference) {
                dol_syslog(sprintf('MCP entity=%d user=%d tool=%s result=%s', $conf->entity, $user->id,
                    $reference->tool->name, $ok ? 'ok' : 'error'), $ok ? LOG_INFO : LOG_WARNING);
            }
        }
    }
}
