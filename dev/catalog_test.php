<?php

/** php dev/catalog_test.php [chemin/htdocs] — SDK réel, droits et configuration simulés en mémoire. Aucune base. */
use Dolibarr\McpServer\Access;
use Dolibarr\McpServer\CatalogDomains;
use Dolibarr\McpServer\ToolRegistry;
use Dolibarr\McpServer\ConfirmationRules;
use Dolibarr\McpServer\Limits;
use Mcp\Server\Server;
use Mcp\Server\Transport\StreamableHttpTransport;
use Nyholm\Psr7\ServerRequest;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__.'/../vendor/autoload.php';
if (isset($argv[1])) {
    define('DOL_DOCUMENT_ROOT', $argv[1]);
}
require_once __DIR__.'/phpstan-bootstrap.php';
if (!is_file(DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php')) {
    throw new RuntimeException('Hors de custom/mcpserver, passer le dossier htdocs de Dolibarr en argument.');
}

final class User
{
    public int $admin = 1;
    public int $id = 1;
    public int $socid = 0;
    public array $denied = [];
    public function hasRight(string $module, string ...$rights): bool
    {
        return !in_array($module, $this->denied, true) && !in_array(implode('.', [$module, ...$rights]), $this->denied, true);
    }
}

$user = new User();
$conf = (object) ['entity' => 1];
$settings = ['PROJECT_USE_OPPORTUNITIES' => '1', 'MCPSERVER_READONLY' => '0', 'MCPSERVER_ALLOW_EMAIL' => '1',
    'ADHERENT_LOGIN_NOT_REQUIRED' => '1',
    'BARCODE_USE_ON_PRODUCT' => '1', 'PRODUIT_CUSTOMER_PRICES' => '1', 'PRODUIT_SOUSPRODUITS' => '1',
    'MCPSERVER_ALLOW_UPLOAD' => '1', 'MCPSERVER_ALLOW_DOWNLOAD' => '1',
    'SUBTOTAL_TITLE_PROPAL' => '1', 'SUBTOTAL_PROPAL' => '1'];

function getDolGlobalString($key, $default = '') { return (string) ($GLOBALS['settings'][$key] ?? $default); }
function getDolGlobalInt($key, $default = 0) { return (int) getDolGlobalString($key, $default); }
function isModEnabled($module) { return true; }
function dol_string_unaccent($text) { return strtr($text, ['É'=>'E','È'=>'E','é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','à'=>'a','â'=>'a','ô'=>'o','î'=>'i','ç'=>'c','û'=>'u']); }
function getDolCurrency() { return 'EUR'; }
function dol_syslog(...$args) {}

function verify(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

/** Réponse JSON-RPC brute hors en-têtes HTTP, protocole sans session. */
function requestCatalog(string $method, array $params = []): string
{
    $builder = Server::builder()->setServerInfo('Dolibarr MCP', Access::VERSION, 'Acces MCP natif aux donnees Dolibarr')
        ->setPaginationLimit(256);
    (new ToolRegistry())->register($builder);
    $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream',
        'Mcp-Method' => $method, 'MCP-Protocol-Version' => '2026-07-28'];
    if (isset($params['name']) || isset($params['uri'])) {
        $headers['Mcp-Name'] = $params['name'] ?? $params['uri'];
    }
    $params['_meta'] = ['io.modelcontextprotocol/protocolVersion' => '2026-07-28',
        'io.modelcontextprotocol/clientCapabilities' => (object) []];
    $body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], JSON_THROW_ON_ERROR);
    $request = new ServerRequest('POST', 'http://localhost/mcp/server.php', $headers, $body);
    $response = $builder->build()->run(new StreamableHttpTransport($request));
    return (string) $response->getBody();
}

function catalog(string $label): array
{
    $json = requestCatalog('tools/list');
    $result = json_decode($json, true, flags: JSON_THROW_ON_ERROR)['result'] ?? [];
    verify(isset($result['tools']) && !isset($result['nextCursor']), 'Catalogue absent ou tronqué');
    $tools = array_column($result['tools'], null, 'name');
    printf("%s — %d outils, %d octets\n", $label, count($tools), strlen($json));
    return $tools;
}

function rejectCall(string $name): void
{
    $reply = json_decode(requestCatalog('tools/call', ['name' => $name, 'arguments' => (object) []]), true, flags: JSON_THROW_ON_ERROR);
    verify(isset($reply['error']), 'Appel non bloqué : '.$name);
}

$existing = array_keys(iterator_to_array(ToolRegistry::definitions()));
$settings['MCPSERVER_POLICY'] = 'custom:'.implode(',', $existing);
$full = catalog('Tous les domaines');
// Le catalogue distribué doit rester en phase avec le SDK et le mode de chaque opération.
$catalogue = file_get_contents(__DIR__.'/../docs/CATALOGUE.md');
verify(str_starts_with($catalogue, '# Catalogue MCP '.Access::VERSION."\n"), 'Version du catalogue périmée');
preg_match_all('/^\| `([a-z0-9_]+)` \| (Lecture|Écriture) \| ([^|]*)\|/mu', $catalogue, $rows, PREG_SET_ORDER);
verify(count($rows) === count($full) && count(array_unique(array_column($rows, 1))) === count($full), 'Catalogue incomplet ou doublon');
foreach ($rows as [, $name, $access, $parameters]) {
    verify(isset($full[$name]) && $full[$name]['annotations']['readOnlyHint'] === ($access === 'Lecture'), 'Accès incohérent pour '.$name);
    preg_match_all('/`([a-z0-9_]+)`/', $parameters, $matches);
    $schema = $full[$name]['inputSchema'];
    verify($matches[1] === array_keys($schema['properties'] ?? []), 'Paramètres incohérents pour '.$name);
    preg_match_all('/\*\*`([a-z0-9_]+)`\*\*/', $parameters, $matches);
    verify($matches[1] === ($schema['required'] ?? []), 'Paramètres obligatoires incohérents pour '.$name);
}
require_once __DIR__.'/search_test.php';
verifyCompactSearch(array_map(\Mcp\Schema\Tool::fromArray(...), $full));
require_once __DIR__.'/compact_test.php';
compactChecks($full);

// La migration conserve les confirmations existantes. Vérifier également l'intersection
// des règles sur les différentes pièces qui partagent la même opération.
$beforeRules = $settings;
$defaults = [];
$thresholds = 0;
foreach ($full as $op => $_) {
    if (ToolRegistry::isRead($op)) {
        continue;
    }
    $defaults[] = ConfirmationRules::resolve($op);
    $thresholds += (int) Limits::supportsApprovalThreshold($op);
}
verify(count($defaults) === 116 && count(array_keys($defaults, 'web', true)) === 80 && $thresholds === 19, 'Règles par défaut à réexaminer');
$proposal = 'sales_validate.proposal';
$settings[ConfirmationRules::key('U1', $proposal)] = 'direct';
verify(ConfirmationRules::resolve($proposal) === 'direct' && ConfirmationRules::resolve('sales_validate.invoice') === 'web', 'Exception étendue aux autres pièces');
$settings[ConfirmationRules::key('entity', $proposal)] = 'limit:5000';
$settings[ConfirmationRules::key('API', $proposal)] = 'limit:500';
verify(ConfirmationRules::resolve($proposal) === 'limit:500', 'Priorité du seuil le plus bas');
$settings[ConfirmationRules::key('profile_custom', $proposal)] = 'web';
verify(ConfirmationRules::resolve($proposal) === 'web', 'Accord du profil ignoré');
$settings[ConfirmationRules::key('API', $proposal)] = 'block';
verify(ConfirmationRules::resolve($proposal) === 'block' && ToolRegistry::available('sales_validate'), 'Interdiction partielle mal appliquée');
$settings[ConfirmationRules::key('entity', 'sales_validate.order')] = 'block';
$settings['MCPSERVER_POLICY'] = 'sales';
verify(!ToolRegistry::available('sales_validate'), 'Validation montrée sans pièce autorisée');
$settings['MCPSERVER_POLICY'] = 'accounting';
verify(ToolRegistry::available('sales_validate'), 'Facture rendue indisponible par une règle de devis');
$settings = $beforeRules;
foreach (['limit:', 'limit:15', 'x', ''] as $badRule) {
    $settings[ConfirmationRules::key('entity', 'thirdparty_delete')] = $badRule;
    verify(!ToolRegistry::available('thirdparty_delete'), 'Une règle de suppression invalide doit bloquer');
}
$settings[ConfirmationRules::key('entity', 'thirdparty_delete')] = 'direct';
$user->denied = ['societe.supprimer.'];
verify(!ToolRegistry::available('thirdparty_delete'), 'Le mode direct a étendu les droits natifs');
$user->denied = [];
$settings['MCPSERVER_READONLY'] = '1';
verify(!ToolRegistry::available('thirdparty_delete'), 'Le mode direct a levé la lecture seule');
$settings = $beforeRules;
echo "Confirmations par entité, profil, compte, connexion et type de pièce vérifiées.\n";

$all = $settings['MCPSERVER_POLICY'];
unset($settings['MCPSERVER_POLICY']);
$observers = catalog('Migration sans profil');
verify(count($observers) === 97 && !ToolRegistry::writable(), 'Des écritures sont ouvertes par défaut');
$settings['MCPSERVER_POLICY'] = 'contracts';
foreach (['contract_billing_preview', 'contract_validate', 'invoice_from_services', 'invoice_template_schedule', 'contract_alerts'] as $name) {
    verify(ToolRegistry::available($name), 'Profil contrats incomplet '.$name);
}
foreach (['sales_validate', 'contract_email_send', 'invoice_record_payment', 'proposal_reminder_send', 'thirdparty_create'] as $name) {
    verify(!ToolRegistry::available($name), 'Profil contrats trop large '.$name);
}
$user->denied = ['facture.creer.'];
verify(!ToolRegistry::available('invoice_from_services') && !ToolRegistry::available('invoice_template_price')
    && ToolRegistry::available('contract_billing_preview'), 'Contrôle des droits facture');
$user->denied = ['contrat.lire.'];
verify(!ToolRegistry::available('contract_billing_preview') && !ToolRegistry::available('contract_alerts')
    && !ToolRegistry::available('invoice_template_schedule'), 'Contrôle des droits contrat');
$user->denied = [];
$settings['MCPSERVER_POLICY'] = 'drafts';
verify(ToolRegistry::available('proposal_add_line') && ToolRegistry::available('sales_add_subtotal'), 'Préparation interdite');
foreach (['sales_validate', 'sales_to_draft', 'proposal_close', 'thirdparty_delete', 'invoice_record_payment', 'proposal_reminder_send'] as $name) {
    verify(!ToolRegistry::available($name), 'Droit hors brouillon : '.$name);
}
$settings['MCPSERVER_POLICY_U1'] = 'custom:proposal_create,proposal_close';
verify(ToolRegistry::available('proposal_create') && !ToolRegistry::available('proposal_close') && !ToolRegistry::available('proposal_get'), 'Profil étendu par le compte');
$settings['MCPSERVER_POLICY_API'] = 'observer';
verify(!ToolRegistry::writable(), 'Restriction par clé ignorée');
unset($settings['MCPSERVER_POLICY_U1'], $settings['MCPSERVER_POLICY_API']);
$settings['MCPSERVER_POLICY'] = 'inconnu';
verify(!ToolRegistry::available('thirdparty_list') && !ToolRegistry::writable(), 'Profil inconnu permissif');
$settings['MCPSERVER_POLICY'] = $all;
foreach (glob(__DIR__.'/../mcp/Tools/*Tools.php') as $path) {
    $class = new ReflectionClass('Dolibarr\\McpServer\\Tools\\'.basename($path, '.php'));
    foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        foreach ($method->getAttributes(Mcp\Server\Capability\Attribute\McpTool::class) as $attr) {
            $name = $attr->newInstance()->name ?? $method->name;
            verify(isset($full[$name]), 'Outil manquant dans le profil complet : '.$name);
        }
    }
}
verify(isset($full['sales_add_title'], $full['proposal_reminder_send'], $full['document_attach'],
    $full['invoice_from_shipment'], $full['invoice_record_transfer']), 'Configuration de test incomplète');
$settings['MCPSERVER_DOMAINS'] = 'all';
verify(CatalogDomains::selected() === array_keys(CatalogDomains::LABELS), 'Sélection complète incorrecte');
$settings['MCPSERVER_DOMAINS'] = 'crm';
$crm = catalog('Tiers et contacts');
verify(count($crm) === 14 && isset($crm['dolibarr_preview'], $crm['thirdparty_get'], $crm['contact_create'], $crm['server_info'], $crm['dolibarr_help']), 'Profil CRM incorrect');
rejectCall('invoice_list');
$user->denied = ['societe.creer.', 'societe.supprimer.', 'societe.contact.creer', 'societe.contact.supprimer'];
verify(count(catalog('Tiers et contacts sans droit de modification')) === 6, 'Droits de modification ignorés');
rejectCall('thirdparty_create');
$user->denied = [];
$prompts = json_decode(requestCatalog('prompts/list'), true, flags: JSON_THROW_ON_ERROR);
verify(($prompts['result']['prompts'] ?? null) === [], 'Modèle transverse encore disponible');
$missing = json_decode(requestCatalog('prompts/get', ['name' => 'customer_brief',
    'arguments' => ['thirdparty_id' => '1']]), true, flags: JSON_THROW_ON_ERROR);
verify(isset($missing['error']), 'Le modèle masqué reste accessible par son nom');
$guide = json_decode(requestCatalog('resources/read', ['uri' => 'dolibarr://help']), true, flags: JSON_THROW_ON_ERROR);
$articles = json_decode($guide['result']['contents'][0]['text'], true, flags: JSON_THROW_ON_ERROR)['articles'];
verify(array_column($articles, 'id') === ['acces', 'tiers', 'contacts'], 'Aide hors domaine');
foreach ($articles as $article) {
    verify(!array_diff($article['tools'], array_keys($crm)), 'Outil masqué proposé dans l’aide');
}
$settings['MCPSERVER_DOMAINS'] = 'sales';
foreach (['invoice_from_shipment', 'shipment_billing_preview', 'invoice_record_transfer'] as $name) {
    verify(!ToolRegistry::available($name), 'Domaine complémentaire ignoré : '.$name);
}
$settings['MCPSERVER_DOMAINS'] = 'crm,sales';
catalog('Tiers et ventes');
foreach (['support' => 'customer_brief', 'purchases' => 'payment_calendar'] as $domain => $prompt) {
    $settings['MCPSERVER_DOMAINS'] = 'crm,sales,'.$domain;
    $available = json_decode(requestCatalog('prompts/list'), true, flags: JSON_THROW_ON_ERROR);
    verify(array_column($available['result']['prompts'], 'name') === [$prompt], 'Sélection des modèles incorrecte');
}
$settings['MCPSERVER_DOMAINS'] = 'sales,shipping';
verify(ToolRegistry::available('shipment_billing_preview') && !ToolRegistry::available('shipment_create'), 'Stock absent ignoré');
$settings['MCPSERVER_DOMAINS'] = 'crm,sales,inventory,shipping';
verify(ToolRegistry::available('shipment_validate') && ToolRegistry::available('invoice_from_shipment'), 'Domaines combinés incorrects');
$settings['MAIN_USE_ADVANCED_PERMS'] = '1';
$user->denied = ['commande.order_advance.close'];
verify(!ToolRegistry::available('shipment_close') && ToolRegistry::available('shipment_validate'), 'Clôture de commande non autorisée');
$user->denied = ['propal.propal_advance.validate', 'commande.order_advance.validate', 'facture.invoice_advance.validate'];
verify(!ToolRegistry::available('sales_validate') && ToolRegistry::available('order_create'), 'Validation avancée ignorée');
$user->denied = [];
$settings['MAIN_USE_ADVANCED_PERMS'] = '0';
$settings['MCPSERVER_READONLY'] = '1';
$readonly = catalog('Tiers, ventes, stocks et expéditions en lecture seule');
compareCompactCatalog($readonly, 'lecture seule et domaines restreints');
verify(isset($readonly['shipment_billing_preview']) && !isset($readonly['sales_validate']), 'Lecture seule incomplète');
foreach ($readonly as $tool) {
    verify($tool['annotations']['readOnlyHint'] === true, 'Écriture dans le catalogue en lecture seule');
}
rejectCall('sales_validate');
$user->denied = ['societe'];
verify(!ToolRegistry::available('thirdparty_list'), 'Permission Dolibarr ignorée');
$settings['MCPSERVER_DOMAINS'] = 'none';
verify(count(catalog('Socle seul')) === 2, 'Désélection incomplète');
$settings['MCPSERVER_DOMAINS'] = 'inconnu';
verify(CatalogDomains::selected() === [], 'Configuration inconnue trop permissive');
$settings['MCPSERVER_DOMAINS'] = 'all';
$settings['MCPSERVER_READONLY'] = '0';
$user->denied = [];
define('MCPSERVER_OAUTH_CLIENT', str_repeat('a', 32));
$clientKey = 'MCPSERVER_POLICY_O'.strtoupper(MCPSERVER_OAUTH_CLIENT);
$settings[$clientKey] = 'custom:invoice_get';
verify(!ToolRegistry::writable() && ToolRegistry::available('invoice_get') && !ToolRegistry::available('invoice_list'), 'Restriction OAuth ignorée');
unset($settings[$clientKey]);
$oauthRule = ConfirmationRules::key('O'.strtoupper(MCPSERVER_OAUTH_CLIENT), 'proposal_reminder_send');
$settings[$oauthRule] = 'direct';
$settings[ConfirmationRules::key('API', 'proposal_reminder_send')] = 'block';
verify(ConfirmationRules::resolve('proposal_reminder_send') === 'direct', 'Règle API appliquée à OAuth');
define('MCPSERVER_OAUTH_READONLY', true);
verify(!ToolRegistry::available('proposal_reminder_send'), 'Portée OAuth de lecture ignorée');
$oauth = catalog('Tous les domaines, OAuth en lecture seule');
$readOnly = array_filter($full, fn ($tool) => $tool['annotations']['readOnlyHint']);
unset($readOnly['dolibarr_preview']);
verify($oauth === $readOnly, 'Périmètre OAuth incorrect');
rejectCall('proposal_reminder_send');

compareCompactCatalog($oauth, 'OAuth lecture seule');
$settings['MCPSERVER_COMPACT'] = '1';
rejectCall('dolibarr_write');
compactCall('dolibarr_read', ['name' => 'proposal_reminder_send'], true);
compactCall('dolibarr_describe', ['name' => 'thirdparty_create'], true);
