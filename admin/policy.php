<?php
use Dolibarr\McpServer\{Access, Policy, ToolRegistry};
use Dolibarr\McpServer\OAuth\Settings;

if (!defined('CSRFCHECK_WITH_TOKEN')) {
    define('CSRFCHECK_WITH_TOKEN', '1');
}
require is_file(__DIR__.'/../../main.inc.php') ? __DIR__.'/../../main.inc.php' : __DIR__.'/../../../main.inc.php';
global $user, $langs, $db, $conf;
if (empty($user->admin) || !empty($user->socid) || !isModEnabled('mcpserver')) {
    accessforbidden();
}
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once __DIR__.'/../lib/mcpserver.lib.php';
require_once __DIR__.'/../vendor/autoload.php';
$langs->loadLangs(['admin', 'mcpserver@mcpserver']);
$targets = ['entity' => 'Entité entière', 'API' => 'Connexions par clé API', 'user' => 'Utilisateur Dolibarr'];
foreach (Settings::clients() as $client) {
    $targets['O'.strtoupper($client['client_id'])] = 'OAuth · '.$client['name'].' ('.substr($client['client_id'], 0, 8).')';
}
$save = $_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['actionlogin']);
$data = $save ? $_POST : $_GET;
$target = $data['target'] ?? ($save ? '' : 'entity');
if (!is_string($target) || !isset($targets[$target])) {
    accessforbidden();
}
$label = $targets[$target];
$key = 'MCPSERVER_POLICY';
$uid = 0;
if ($target === 'user') {
    $uid = (int) filter_var($data['uid'] ?? 0, FILTER_VALIDATE_INT);
    $account = $uid > 0 ? Access::rows('SELECT login FROM '.MAIN_DB_PREFIX.'user WHERE entity IN (0,'.((int) $conf->entity).') AND rowid = '.$uid, 1)['rows'][0] ?? null : null;
    if (!$account || !is_string($account['login'])) {
        setEventMessages('Sélectionnez un utilisateur valide de cette entité.', null, 'errors');
        header('Location: policy.php');
        exit;
    }
    $key .= '_U'.$uid;
    $label .= ' · '.$account['login'].' (#'.$uid.')';
} elseif ($target !== 'entity') {
    $key .= '_'.$target;
}
$choices = [
    'observer' => 'Observateur — lectures uniquement',
    'drafts' => 'Assistant commercial — consultation commerciale et préparation de brouillons clients',
    'sales' => 'Commercial — brouillons, conversions, décisions et validation de devis ou commandes, relances si activées',
    'contracts' => 'Contrats — prestations, PDF, factures brouillons et récurrence, aucun envoi',
    'accounting' => 'Comptabilité — factures, validation de factures clients, règlements et avoirs',
    'custom' => 'Personnalisé — uniquement les opérations cochées ci-dessous',
];
if ($target !== 'entity') {
    $choices = ['inherit' => 'Hériter du profil de l’entité sans restriction supplémentaire'] + $choices;
}
$profile = getDolGlobalString($key, $target === 'entity' ? 'observer' : 'inherit');
$definitions = iterator_to_array(ToolRegistry::definitions());
unset($definitions['server_info'], $definitions['dolibarr_help']);
ksort($definitions);
if ($save) {
    $token = $_POST['token'] ?? '';
    $choice = $_POST['profile'] ?? '';
    $names = $_POST['allow'] ?? [];
    if (!is_string($token) || $token === '' || !hash_equals(currentToken(), $token)) {
        accessforbidden();
    }
    if (!is_string($choice) || !isset($choices[$choice]) || !is_array($names)
        || array_filter($names, 'is_string') !== $names || array_diff($names, array_keys($definitions))) {
        http_response_code(400);
        exit;
    }
    $value = $choice === 'custom' ? 'custom:'.implode(',', array_unique($names)) : $choice;
    if (dolibarr_set_const($db, $key, $value, 'chaine', 0, '', $conf->entity) > 0) {
        setEventMessages($langs->trans('RecordModifiedSuccessfully'), null, 'mesgs');
    } else {
        setEventMessages($langs->trans('Error'), null, 'errors');
    }
    header('Location: policy.php?target='.rawurlencode($target).'&uid='.$uid);
    exit;
}
llxHeader('', $langs->trans('McpPermissions'));
print dol_get_fiche_head(mcpserverAdminPrepareHead(), 'policy', $langs->trans('McpServerSetup'), -1, 'generic');
print '<p>Choisissez le profil maximum de l’entité. Les règles par utilisateur et par connexion peuvent seulement restreindre ce profil. Les modules, domaines et droits natifs restent obligatoires.</p>';
print '<form method="get" action="policy.php"><label>Règle à consulter <select name="target">';
foreach ($targets as $id => $text) {
    print '<option value="'.dol_escape_htmltag($id).'"'.($id === $target ? ' selected' : '').'>'.dol_escape_htmltag($text).'</option>';
}
print '</select></label> <label>ID utilisateur si nécessaire <input type="number" class="width75" name="uid" min="1" value="'.($uid ?: '').'"></label> <button class="button">Afficher</button></form>';
print '<h3>'.dol_escape_htmltag($label).'</h3>';
if (getDolGlobalString('MCPSERVER_READONLY', '1') !== '0') {
    print '<p class="info">Lecture seule activée dans Réglages. Aucune écriture ne sera possible.</p>';
}
print '<form action="policy.php" method="post"><input type="hidden" name="token" value="'.newToken().'">'
    .'<input type="hidden" name="target" value="'.dol_escape_htmltag($target).'"><input type="hidden" name="uid" value="'.$uid.'">';
foreach ($choices as $value => $title) {
    print '<p><label><input type="radio" name="profile" required value="'.$value.'"'
        .(Policy::label($profile) === $value ? ' checked' : '').'> '.dol_escape_htmltag($title).'</label></p>';
}
print '<details'.(Policy::label($profile) === 'custom' ? ' open' : '').'><summary>Personnaliser les opérations</summary>';
print '<p>Les cases reprennent le profil enregistré. Choisissez « Personnalisé » pour appliquer vos modifications. Les informations serveur et l’aide filtrée restent disponibles. Une opération autorisée peut renvoyer des données liées.</p>';
foreach ([true, false] as $read) {
    print '<details><summary>'.($read ? 'Consultations' : 'Écritures').'</summary>';
    foreach ($definitions as $name => [, $description]) {
        if (ToolRegistry::isRead($name) !== $read) {
            continue;
        }
        $selected = Policy::grants($profile === 'inherit' ? getDolGlobalString('MCPSERVER_POLICY', 'observer') : $profile, $name);
        print '<p><label><input type="checkbox" name="allow[]" value="'.$name.'"'.($selected ? ' checked' : '').'> <code>'.$name.'</code>'.(Policy::needsApproval($name) ? ' · <a href="confirmations.php?q='.$name.'">Accord web par défaut</a>' : '').' · '.dol_escape_htmltag($description).'</label></p>';
    }
    print '</details>';
}
print '</details><p><button class="button" type="submit">'.$langs->trans('Save').'</button></p></form>';
print dol_get_fiche_end();
llxFooter();
$db->close();
