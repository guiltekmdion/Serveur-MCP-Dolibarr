<?php
/**
 * \file    admin/setup.php
 * \brief   Page de configuration du module mcpserver.
 */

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

if (empty($user->admin)) {
    accessforbidden();
}

$action = GETPOST('action', 'aZ09');

$switches = [
    'setenabled' => ['MCPSERVER_ENABLED', 'McpServerEnabled'],
    'setreadonly' => ['MCPSERVER_READONLY', 'McpServerReadOnly'],
    'setdownload' => ['MCPSERVER_ALLOW_DOWNLOAD', 'McpServerAllowDownload'],
    'setupload' => ['MCPSERVER_ALLOW_UPLOAD', 'McpServerAllowUpload'],
    'setemail' => ['MCPSERVER_ALLOW_EMAIL', 'McpServerAllowEmail'],
];
if (isset($switches[$action]) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $value = GETPOSTINT('value') === 1 ? 1 : 0;
    $ok = dolibarr_set_const($db, $switches[$action][0], $value, 'chaine', 0, '', $conf->entity);
    if ($ok > 0) {
        setEventMessages($langs->trans("RecordModifiedSuccessfully"), null, 'mesgs');
    } else {
        setEventMessages($langs->trans("Error"), null, 'errors');
    }
}

$endpoint = DOL_MAIN_URL_ROOT.'/custom/mcpserver/mcp/server.php';
llxHeader('', $langs->trans("McpServerSetup"));

$head = mcpserverAdminPrepareHead();
print dol_get_fiche_head($head, 'settings', $langs->trans("McpServerSetup"), -1, 'generic');

print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td>'.$langs->trans("Parameter").'</td><td>'.$langs->trans("Value").'</td></tr>';

foreach ($switches as $command => [$constant, $label]) {
    $enabled = !empty(getDolGlobalString($constant, $constant === 'MCPSERVER_READONLY' ? '1' : '0'));
    print '<tr class="oddeven"><td>'.$langs->trans($label).'</td><td>';
    print '<form method="post"><input type="hidden" name="token" value="'.newToken().'">';
    print '<input type="hidden" name="action" value="'.$command.'">';
    print '<button type="submit" class="button" name="value" value="'.($enabled ? '0' : '1').'">';
    print $enabled ? img_picto($langs->trans('Enabled'), 'switch_on') : img_picto($langs->trans('Disabled'), 'switch_off');
    print '</button></form></td></tr>';
}

// URL endpoint
print '<tr class="oddeven"><td>'.$langs->trans("McpServerEndpoint").'</td><td><code>'.dol_escape_htmltag($endpoint).'</code></td></tr>';

print '</table>';

print '<br><div class="info">'.$langs->trans("McpServerApiKeyHint").'</div>';

print dol_get_fiche_end();

llxFooter();
$db->close();
