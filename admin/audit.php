<?php

use Dolibarr\McpServer\Access;
use Dolibarr\McpServer\Audit;
use Dolibarr\McpServer\OAuth\Settings;

if (!defined('CSRFCHECK_WITH_TOKEN')) {
    define('CSRFCHECK_WITH_TOKEN', '1');
}
$res = 0;
foreach (['/../../main.inc.php', '/../../../main.inc.php'] as $path) {
    if (is_file(__DIR__.$path)) {
        $res = include __DIR__.$path;
        break;
    }
}
if (!$res) {
    http_response_code(500);
    exit;
}

global $conf, $db, $langs, $user;
if (empty($user->admin) || !empty($user->socid) || !isModEnabled('mcpserver')) {
    http_response_code(403);
    accessforbidden();
}
header('Cache-Control: no-store, private, max-age=0');
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once __DIR__.'/../lib/mcpserver.lib.php';
require_once __DIR__.'/../vendor/autoload.php';
$langs->loadLangs(['admin', 'mcpserver@mcpserver', 'mcpoauth@mcpserver']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['actionlogin'])) {
    $token = GETPOST('token', 'none', 2);
    if (!is_string($token) || $token === '' || !hash_equals(currentToken(), $token)) {
        http_response_code(403);
        accessforbidden();
    }
    $days = $_POST['audit_days'] ?? '';
    if (!is_string($days) || !in_array($days, array_map('strval', Audit::RETENTION), true)) {
        http_response_code(400);
        exit;
    }
    if (dolibarr_set_const($db, 'MCPSERVER_AUDIT_DAYS', $days, 'chaine', 0, '', $conf->entity) > 0) {
        setEventMessages($langs->trans('RecordModifiedSuccessfully'), null, 'mesgs');
    } else {
        setEventMessages($langs->trans('Error'), null, 'errors');
    }
    header('Location: audit.php');
    exit;
}

$day = GETPOST('audit_day', 'alphanohtml', 1) ?: gmdate('Y-m-d');
$account = GETPOSTINT('audit_user', 1, 1);
$tool = GETPOST('audit_tool', 'alphanohtml', 1);
$status = GETPOST('audit_status', 'aZ09', 1);
$app = GETPOST('audit_app', 'aZ09', 1);
$clients = ['api' => 'Clé API', 'oauth' => 'Toutes les applications OAuth'];
try {
    foreach (Settings::clients() as $client) {
        $clients[$client['client_id']] = $client['name'].' · '.substr($client['client_id'], 0, 8);
    }
} catch (Throwable) {
    setEventMessages($langs->trans('McpOAuthUnavailable'), null, 'warnings');
}
$rows = [];
try {
    foreach (Audit::entries($day) as [$time, $uid, $client, $name, $target, $state]) {
        if (($account > 0 && $uid !== (string) $account) || ($tool !== '' && !str_contains($name, $tool))
            || ($status !== '' && $status !== $state)
            || ($app !== '' && $client !== $app && !($app === 'oauth' && $client !== 'api'))) {
            continue;
        }
        $rows[] = [$time, $uid, $clients[$client] ?? 'OAuth · '.substr($client, 0, 8), $name, $target ?: '—', Audit::STATES[$state]];
        if (count($rows) === 100) {
            break;
        }
    }
} catch (Throwable) {
    setEventMessages('Journal inaccessible. Vérifiez le répertoire de données de cette entité.', null, 'errors');
}

// Résoudre les identifiants à l’affichage uniquement, dans l’entité de l’administrateur.
$logins = [];
if ($rows) {
    $uids = array_unique(array_map('intval', array_column($rows, 1)));
    try {
        $users = Access::rows('SELECT rowid, login FROM '.MAIN_DB_PREFIX.'user WHERE entity IN (0,'.((int) $conf->entity).')'
            .' AND rowid IN ('.implode(',', $uids).')', 100);
        foreach ($users['rows'] as $actor) {
            if (is_numeric($actor['rowid']) && is_string($actor['login'])) {
                $logins[(int) $actor['rowid']] = $actor['login'];
            }
        }
    } catch (Throwable) {
        setEventMessages('Les comptes sont affichés par numéro uniquement.', null, 'warnings');
    }
}

llxHeader('', 'Journal MCP');
print dol_get_fiche_head(mcpserverAdminPrepareHead(), 'audit', $langs->trans('McpServerSetup'), -1, 'generic');
print '<p>Entité '.((int) $conf->entity).' · 100 derniers appels métier correspondant aux filtres. Heures UTC.</p>';
print '<form method="get" action="audit.php"><label>Jour UTC <input type="date" name="audit_day" value="'.dol_escape_htmltag($day).'"></label> ';
print '<label>Utilisateur n° <input type="number" name="audit_user" min="1" class="width75" value="'.($account > 0 ? $account : '').'"></label> ';
print '<label>Opération <input type="text" name="audit_tool" placeholder="proposal" value="'.dol_escape_htmltag($tool).'"></label> ';
foreach ([['audit_app', $app, 'Application', $clients], ['audit_status', $status, 'État', Audit::STATES]] as [$field, $chosen, $title, $choices]) {
    print '<label>'.$title.' <select name="'.$field.'"><option value="">Tous</option>';
    foreach ($choices as $key => $label) {
        print '<option value="'.dol_escape_htmltag($key).'"'.($chosen === $key ? ' selected' : '').'>'.dol_escape_htmltag($label).'</option>';
    }
    print '</select></label> ';
}
print '<button class="button" type="submit">Filtrer</button> <a href="audit.php">Réinitialiser</a></form>';
print '<div class="div-table-responsive"><table class="noborder centpercent"><tr class="liste_titre">';
foreach (['Heure UTC', 'Utilisateur n°', 'Application', 'Opération', 'Identifiant principal', 'État'] as $column) {
    print '<th>'.$column.'</th>';
}
print '</tr>';
foreach ($rows as $row) {
    print '<tr class="oddeven">';
    $row[1] .= isset($logins[$row[1]]) ? ' · '.$logins[$row[1]] : '';
    foreach ($row as $value) {
        print '<td>'.dol_escape_htmltag($value).'</td>';
    }
    print '</tr>';
}
if (!$rows) {
    print '<tr><td colspan="6">Aucun appel à afficher.</td></tr>';
}
print '</table></div><p>Le journal local conserve au maximum deux segments de 1 Mio par jour. Les plus anciens événements peuvent disparaître plus tôt en cas de forte activité. Les refus précédant la sélection d’une opération, comme une authentification invalide, sont hors périmètre.</p>';
print '<form method="post" action="audit.php"><input type="hidden" name="token" value="'.newToken().'">';
print '<label>Conservation <select name="audit_days">';
foreach (Audit::RETENTION as $duration) {
    print '<option value="'.$duration.'"'.(Audit::days() === $duration ? ' selected' : '').'>'.$duration.' jour'.($duration > 1 ? 's' : '').'</option>';
}
print '</select></label> <button class="button" type="submit">'.$langs->trans('Save').'</button>';
print '<p class="opacitymedium">Réduire la durée supprime définitivement les journées expirées à la prochaine consultation ou écriture.</p></form>';
print dol_get_fiche_end();
llxFooter();
$db->close();
