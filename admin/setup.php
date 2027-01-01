<?php
/**
 * \file    admin/setup.php
 * \brief   Page de configuration du module mcpserver.
 */

use Dolibarr\McpServer\Limits;
use Mcp\Server\Exception\ToolCallException;

if (!defined('CSRFCHECK_WITH_TOKEN')) {
    define('CSRFCHECK_WITH_TOKEN', '1');
}
// Charger l'environnement Dolibarr (page HTML d'admin -> main.inc.php)
$res = 0;
if (file_exists(dirname(__FILE__)."/../../main.inc.php")) {
    $res = include dirname(__FILE__)."/../../main.inc.php";
}
if (!$res && file_exists(dirname(__FILE__)."/../../../main.inc.php")) {
    $res = include dirname(__FILE__)."/../../../main.inc.php";
}
if (!$res) {
    die("Include of main fails");
}

global $conf, $db, $langs, $user;

require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
dol_include_once('/mcpserver/lib/mcpserver.lib.php');

$langs->loadLangs(array("admin", "mcpserver@mcpserver"));

if (empty($user->admin) || !empty($user->socid) || !isModEnabled('mcpserver')) {
    accessforbidden();
}

$action = GETPOST('action', 'aZ09', 2);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = GETPOST('token', 'none', 2);
    if (!is_string($postedToken) || $postedToken === '' || !hash_equals(currentToken(), $postedToken)) {
        http_response_code(403);
        accessforbidden();
    }
}

$switches = [
    'setenabled' => ['MCPSERVER_ENABLED', 'McpServerEnabled'],
    'setcompact' => ['MCPSERVER_COMPACT', 'McpServerCompact'],
    'setreadonly' => ['MCPSERVER_READONLY', 'McpServerReadOnly'],
    'setdownload' => ['MCPSERVER_ALLOW_DOWNLOAD', 'McpServerAllowDownload'],
    'setupload' => ['MCPSERVER_ALLOW_UPLOAD', 'McpServerAllowUpload'],
    'setemail' => ['MCPSERVER_ALLOW_EMAIL', 'McpServerAllowEmail'],
];
if (isset($switches[$action]) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $value = GETPOST('value', 'none', 2);
    if (!in_array($value, ['0', '1'], true)) {
        http_response_code(400);
        exit;
    }
    $ok = dolibarr_set_const($db, $switches[$action][0], $value, 'chaine', 0, '', $conf->entity);
    if ($ok > 0) {
        setEventMessages($langs->trans("RecordModifiedSuccessfully"), null, 'mesgs');
    } else {
        setEventMessages($langs->trans("Error"), null, 'errors');
    }
}

$caps = ['MCPSERVER_MAX_DOCUMENT' => 'Engagement par document TTC', 'MCPSERVER_MAX_PAYMENT' => 'Règlement ou imputation par opération'];
if ($action === 'setlimits' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    require_once __DIR__.'/../vendor/autoload.php';
    try {
        $values = [];
        foreach ($caps as $key => $label) {
            if (!is_string($_POST[$key] ?? null)) {
                throw new ToolCallException('Renseigner les deux champs ou les laisser vides.');
            }
            $values[$key] = Limits::normalize(trim($_POST[$key]));
        }
        $db->begin();
        foreach ($values as $key => $amount) {
            if (dolibarr_set_const($db, $key, $amount, 'chaine', 0, '', $conf->entity) <= 0) {
                $db->rollback();
                throw new ToolCallException('Enregistrement des plafonds impossible.');
            }
        }
        $db->commit();
        setEventMessages($langs->trans('RecordModifiedSuccessfully'), null, 'mesgs');
    } catch (ToolCallException $e) {
        setEventMessages($e->getMessage(), null, 'errors');
    }
}

require_once __DIR__.'/../mcp/CatalogDomains.php';
$domainLabels = \Dolibarr\McpServer\CatalogDomains::LABELS;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && GETPOST('action', 'aZ09', 2) === 'setdomains') {
    $domains = [];
    foreach ($domainLabels as $code => $label) {
        if (GETPOSTINT('domain_'.$code, 2, 1) === 1) {
            $domains[] = $code;
        }
    }
    $selection = count($domains) === count($domainLabels) ? 'all' : ($domains ? implode(',', $domains) : 'none');
    $ok = dolibarr_set_const($db, 'MCPSERVER_DOMAINS', $selection, 'chaine', 0, '', $conf->entity);
    if ($ok > 0) {
        setEventMessages($langs->trans('RecordModifiedSuccessfully'), null, 'mesgs');
    } else {
        setEventMessages($langs->trans('Error'), null, 'errors');
    }
}

$endpoint = rtrim($conf->file->dol_main_url_root, '/').'/custom/mcpserver/mcp/server.php';
llxHeader('', $langs->trans("McpServerSetup"));

$head = mcpserverAdminPrepareHead();
print dol_get_fiche_head($head, 'settings', $langs->trans("McpServerSetup"), -1, 'generic');

print '<p class="info"><a href="start.php">Démarrage guidé en lecture seule et diagnostic</a>. Définissez ensuite le profil dans <a href="policy.php">Autorisations</a> avant d’ouvrir les écritures. Sans profil, le serveur reste en observation.</p>';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td>'.$langs->trans("Parameter").'</td><td>'.$langs->trans("Value").'</td></tr>';

foreach ($switches as $command => [$constant, $label]) {
    $enabled = !empty(getDolGlobalString($constant, $constant === 'MCPSERVER_READONLY' ? '1' : '0'));
    print '<tr class="oddeven"><td>'.$langs->trans($label).'</td><td>';
    print '<form method="post"><input type="hidden" name="token" value="'.newToken().'">';
    print '<input type="hidden" name="action" value="'.$command.'">';
    print '<button type="submit" class="button" name="value" value="'.($enabled ? '0' : '1').'">';
    print $enabled ? img_picto($langs->trans('Enabled'), 'switch_on') : img_picto($langs->trans('Disabled'), 'switch_off');
    print '</button></form>';
    if ($command === 'setcompact') {
        print '<p class="opacitymedium">'.$langs->trans('McpServerCompactHint').'</p>';
    }
    print '</td></tr>';
}

$selectedDomains = \Dolibarr\McpServer\CatalogDomains::selected();
print '<tr class="oddeven"><td class="valigntop">'.$langs->trans('McpDomains').'</td><td>';
print '<form method="post"><input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="setdomains">';
print '<p class="opacitymedium">'.$langs->trans('McpDomainsHint').'</p>';
foreach ($domainLabels as $code => $label) {
    print '<label class="inline-block marginrightonly paddingbottomonly">';
    print '<input type="checkbox" name="domain_'.$code.'" value="1"'.(in_array($code, $selectedDomains, true) ? ' checked' : '').'> ';
    print $langs->trans($label).'</label> ';
}
print '<p class="opacitymedium">'.$langs->trans('McpDomainsLinks').'</p>';
print '<button type="submit" class="button">'.$langs->trans('Save').'</button></form></td></tr>';

print '<tr class="oddeven"><td class="valigntop">Plafonds de l’entité ('.dol_escape_htmltag(getDolCurrency()).')</td><td>';
print '<form method="post"><input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="setlimits">';
foreach ($caps as $key => $label) {
    print '<p><label>'.$label.' <input inputmode="decimal" name="'.$key.'" value="'.dol_escape_htmltag(getDolGlobalString($key)).'"></label></p>';
}
print '<p>Vide pour aucun plafond, 0 pour bloquer tout montant positif. Aucun cumul par jour. En cas de plafond, une devise différente ou un montant invérifiable bloque l’opération concernée.</p>';
print '<p>Les plafonds bloquent le dépassement même avec un accord web. Pour autoriser certaines actions sans retour dans Dolibarr, ouvrez <a href="confirmations.php">Confirmations</a>.</p>';
print '<button type="submit" class="button">'.$langs->trans('Save').'</button></form></td></tr>';

// URL endpoint
print '<tr class="oddeven"><td>'.$langs->trans("McpServerEndpoint").'</td><td><code>'.dol_escape_htmltag($endpoint).'</code></td></tr>';

print '</table>';

print '<br><div class="info">'.$langs->trans("McpServerApiKeyHint").'</div>';

print dol_get_fiche_end();

llxFooter();
$db->close();
