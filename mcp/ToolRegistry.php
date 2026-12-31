<?php

namespace Dolibarr\McpServer;

use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Builder;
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
        'server_info', 'user_list', 'thirdparty_list', 'thirdparty_get', 'contact_list', 'contact_get',
        'product_list', 'product_get', 'warehouse_list', 'warehouse_get', 'stock_list', 'stock_movement_list',
        'proposal_list', 'proposal_get', 'order_list', 'order_get', 'invoice_list', 'invoice_get',
        'invoice_totals', 'document_list', 'proposal_reminder_preview', 'contract_get', 'contract_list',
        'shipment_list', 'shipment_get', 'bank_account_list', 'supplier_invoice_list', 'supplier_order_list',
        'expense_type_list', 'expense_report_list', 'expense_report_get', 'project_list', 'project_get',
        'task_list', 'ticket_list', 'ticket_get', 'intervention_list', 'intervention_get', 'agenda_list',
        'agenda_get', 'category_list', 'member_list', 'member_get', 'subscription_list', 'currency_list', 'holiday_list',
    ];

    public function register(Builder $builder): void
    {
        global $user;
        $builder->setReferenceHandler($this);
        $builder->addResource([Tools\WorkspaceTools::class, 'info'], 'dolibarr://server/info',
            name: 'dolibarr_context', description: 'Version, entité et politique du serveur courant.', mimeType: 'application/json');
        if (empty($user->socid)) {
            $builder->addPrompt([Workflows::class, 'customer'], name: 'customer_brief', description: 'Préparer un rendez-vous client par identifiant de tiers.');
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
                    if (!$read && getDolGlobalString('MCPSERVER_READONLY', '1')) {
                        continue;
                    }
                    if (!empty($user->socid) && !in_array($name, ['server_info', 'thirdparty_list', 'thirdparty_get'], true)) {
                        continue;
                    }
                    if ($name === 'proposal_reminder_send' && (!getDolGlobalString('MCPSERVER_ALLOW_EMAIL') || getDolGlobalString('MAIN_DISABLE_ALL_MAILS'))) {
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
