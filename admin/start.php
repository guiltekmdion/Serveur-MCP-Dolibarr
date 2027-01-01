<?php
use Dolibarr\McpServer\{Access, CatalogDomains, Policy};
use Dolibarr\McpServer\OAuth\Settings;

if (!defined('CSRFCHECK_WITH_TOKEN')) {
    define('CSRFCHECK_WITH_TOKEN', '1');
}
require is_file(__DIR__.'/../../main.inc.php') ? __DIR__.'/../../main.inc.php' : __DIR__.'/../../../main.inc.php';
global $user, $langs, $db, $conf;
if (empty($user->admin) || !empty($user->socid) || !isModEnabled('mcpserver')) {
    http_response_code(403);
    accessforbidden();
}
header('Cache-Control: no-store, private, max-age=0');
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once __DIR__.'/../lib/mcpserver.lib.php';
$langs->loadLangs(['admin', 'mcpserver@mcpserver']);
$vendor = __DIR__.'/../vendor';
if (!is_readable($vendor.'/autoload.php') || !is_readable($vendor.'/mcp/sdk/src/Server/Server.php')
    || !is_readable($vendor.'/league/oauth2-server/src/AuthorizationServer.php')) {
    http_response_code(503);
    exit('PHP 8.2 et les dépendances Composer sont requis. Redéployez le ZIP complet du module.');
}
require_once $vendor.'/autoload.php';

$enabled = getDolGlobalString('MCPSERVER_ENABLED') === '1';
$readonly = getDolGlobalString('MCPSERVER_READONLY', '1') === '1';
$profile = Policy::profiles()['entity'];
$domains = CatalogDomains::selected();
$store = DOL_DATA_ROOT.'/mcpserver';
$checks = [
    'Dolibarr 24.0 ou ultérieur' => version_compare(DOL_VERSION, '24.0.0', '>='),
    'API REST activée' => isModEnabled('api'),
    'URL publique HTTPS conforme à cette session (vérifier le proxy)' => Settings::ready(),
    'Répertoire de données accessible en écriture' => is_writable(is_dir($store) ? $store : DOL_DATA_ROOT),
];
$ready = !in_array(false, $checks, true);
$canStart = $ready && $profile === 'observer' && in_array('crm', $domains, true) && isModEnabled('societe');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['actionlogin'])) {
    $token = GETPOST('token', 'none', 2);
    if (!is_string($token) || $token === '' || !hash_equals(currentToken(), $token)) {
        http_response_code(403);
        accessforbidden();
    }
    $action = GETPOST('action', 'aZ09', 2);
    if ($action === 'pause') {
        $values = ['ENABLED' => '0'];
    } elseif ($action === 'start' && $canStart && in_array($_POST['mode'] ?? null, ['compact', 'standard'], true)) {
        $values = ['READONLY' => '1', 'ALLOW_DOWNLOAD' => '0', 'ALLOW_UPLOAD' => '0', 'ALLOW_EMAIL' => '0',
            'DOMAINS' => 'crm', 'COMPACT' => $_POST['mode'] === 'compact' ? '1' : '0', 'ENABLED' => '1'];
    } else {
        http_response_code(400);
        exit;
    }
    $db->begin();
    foreach ($values as $key => $value) {
        if (dolibarr_set_const($db, 'MCPSERVER_'.$key, $value, 'chaine', 0, '', $conf->entity) <= 0) {
            $db->rollback();
            http_response_code(500);
            exit('Impossible de modifier les réglages MCP.');
        }
    }
    $db->commit();
    header('Location: start.php', true, 303);
    exit;
}

llxHeader('', $langs->trans('McpStart'));
print dol_get_fiche_head(mcpserverAdminPrepareHead(), 'start', $langs->trans('McpServerSetup'), -1, 'generic');
print '<h2>Entité '.((int) $conf->entity).' · MCP '.dol_escape_htmltag(Access::VERSION).' · '.($enabled ? 'Point d’accès ouvert' : 'Point d’accès fermé').'</h2>';
print '<p>Profil de l’entité <strong>'.dol_escape_htmltag(Policy::label($profile)).'</strong> · '.count($domains).' domaines sélectionnés · ';
print getDolGlobalInt('MCPSERVER_COMPACT') ? 'Mode compact' : 'Mode standard';
print $readonly ? ' · Lecture seule imposée' : ' · Écritures selon les autorisations';
print Settings::enabled() ? ' · OAuth actif</p>' : ' · OAuth inactif</p>';
if ($enabled) {
    print '<form method="post"><input type="hidden" name="token" value="'.newToken().'">';
    print '<button type="submit" class="button" name="action" value="pause">Fermer le point d’accès MCP</button> Les réglages sont conservés.</form>';
}
print '<h3>1. Vérifier les prérequis</h3><p>Dolibarr '.dol_escape_htmltag(DOL_VERSION).' · PHP '.dol_escape_htmltag(PHP_VERSION).'</p><ul>';
foreach ($checks as $label => $ok) {
    print '<li>'.($ok ? 'OK' : '<strong>À vérifier</strong>').' · '.$label.'</li>';
}
print '</ul>';
if (getDolGlobalInt('MCPSERVER_OAUTH_ENABLED')) {
    try {
        $count = count(Settings::clients());
        print $count ? '<p>Applications OAuth enregistrées dans cette entité · '.$count.'</p>' : '<p>Enregistrez une application dans <a href="oauth.php">OAuth</a> avant de vous connecter.</p>';
    } catch (Throwable) {
        print '<p>Registre OAuth inaccessible. Vérifiez la configuration du module.</p>';
    }
}
print '<p>Diagnostic local uniquement. Testez la connexion depuis votre client pour vérifier le certificat, le réseau et les droits du compte.</p>';
print '<h3>2. Commencer en lecture seule</h3>';
if ($canStart) {
    print '<form method="post"><input type="hidden" name="token" value="'.newToken().'">';
    print '<p>Ce réglage ouvre le serveur pour cette entité, limite le catalogue à <strong>Tiers et contacts</strong> et coupe les écritures, l’envoi de courriels et les transferts de fichiers. Les restrictions par compte et application restent en place.</p>';
    print '<label>Catalogue <select name="mode"><option value="compact">Compact · outils à la demande</option><option value="standard">Standard · un outil par opération</option></select></label> ';
    print '<button type="submit" class="button" name="action" value="start">Activer la lecture des tiers</button></form>';
} else {
    print '<p>Le démarrage guidé exige les prérequis ci-dessus, le module Tiers, le domaine Tiers et contacts et le profil Observateur. Pour une configuration existante, consultez <a href="setup.php">Réglages</a> et <a href="policy.php">Autorisations</a>.</p>';
}
print '<h3>3. Tester le compte</h3><p>Utilisez un compte interne distinct avec le droit d’accès MCP et la lecture des tiers. Configurez la clé utilisateur dans le client ou choisissez <a href="oauth.php">OAuth</a> en lecture seule. Gardez les secrets hors du chat.</p>';
if ($ready && $enabled) {
    print '<p>URL Streamable HTTP · <code>'.dol_escape_htmltag(Settings::resource()).'</code></p>';
}
print '<p>Demandez à l’assistant de lire <code>server_info</code>. Vérifiez le compte, l’entité et <code>read_only</code> avant de demander trois tiers. Contrôlez ensuite le <a href="audit.php">journal</a>.</p>';
print dol_get_fiche_end();
llxFooter();
$db->close();
