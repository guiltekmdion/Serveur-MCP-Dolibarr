<?php

use Dolibarr\McpServer\{Access, ConfirmationRules, Limits, Policy, ToolRegistry};
use Dolibarr\McpServer\OAuth\Settings;
use Mcp\Server\Exception\ToolCallException;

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
require_once __DIR__.'/../vendor/autoload.php';
$langs->loadLangs(['admin', 'mcpserver@mcpserver']);
$save = $_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['actionlogin']);
if ($save) {
    $token = $_POST['token'] ?? '';
    if (!is_string($token) || $token === '' || !hash_equals(currentToken(), $token)) {
        http_response_code(403);
        accessforbidden();
    }
}

$targets = [
    'entity' => 'Entité entière', 'user' => 'Utilisateur Dolibarr', 'API' => 'Toutes les clés API',
    'profile_drafts' => 'Profil · Assistant commercial', 'profile_sales' => 'Profil · Commercial',
    'profile_contracts' => 'Profil · Contrats',
    'profile_accounting' => 'Profil · Comptabilité', 'profile_custom' => 'Tous les profils personnalisés',
];
foreach (Settings::clients() as $client) {
    $targets['O'.strtoupper($client['client_id'])] = 'OAuth · '.$client['name'].' ('.substr($client['client_id'], 0, 8).')';
}
$data = $save ? $_POST : $_GET;
$target = $data['target'] ?? ($save ? '' : 'entity');
if (!is_string($target) || !isset($targets[$target])) {
    http_response_code(400);
    exit;
}
$scope = $target;
$title = $targets[$target];
$uid = 0;
if ($target === 'user') {
    $uid = (int) filter_var($data['uid'] ?? 0, FILTER_VALIDATE_INT);
    $account = $uid > 0 ? Access::rows('SELECT login FROM '.MAIN_DB_PREFIX.'user WHERE entity IN (0,'.((int) $conf->entity).') AND rowid = '.$uid, 1)['rows'][0] ?? null : null;
    if (!$account || !is_string($account['login'])) {
        if ($save) {
            http_response_code(400);
            exit;
        }
        setEventMessages('Sélectionnez un utilisateur valide de cette entité.', null, 'errors');
        header('Location: confirmations.php');
        exit;
    }
    $scope = 'U'.$uid;
    $title .= ' · '.$account['login'].' (#'.$uid.')';
}

// Le sélecteur n’accepte que les écritures déclarées par le registre.
$operations = [];
foreach (ToolRegistry::definitions() as $name => [, $description]) {
    if (ToolRegistry::isRead($name)) {
        continue;
    }
    foreach (ConfirmationRules::KINDS[$name] ?? ['' => ''] as $kind => $label) {
        $id = $kind === '' ? $name : $name.'.'.$kind;
        $operations[$id] = [$name, $label, (string) $description];
    }
}
ksort($operations);
$modes = ['inherit' => 'Hériter', 'block' => 'Interdit', 'web' => 'Accord web', 'direct' => 'Direct', 'limit' => 'Direct jusqu’au seuil'];
$currency = getDolCurrency();
if ($save) {
    $id = $_POST['operation'] ?? null;
    $mode = $_POST['mode'] ?? null;
    $amount = $_POST['amount'] ?? '';
    if (!is_string($id) || !isset($operations[$id]) || !is_string($mode) || !isset($modes[$mode]) || !is_string($amount)) {
        http_response_code(400);
        exit;
    }
    if ($mode === 'direct' && trim($amount) !== '') {
        http_response_code(400);
        exit('Pour un accès direct sans seuil, videz le montant. Sinon choisissez « Direct jusqu’au seuil ».');
    }
    $rule = $mode;
    if ($mode === 'limit') {
        try {
            if (!Limits::supportsApprovalThreshold($operations[$id][0]) || trim($amount) === '') {
                throw new ToolCallException('Seuil manquant ou indisponible pour cette opération.');
            }
            $rule .= ':'.Limits::normalize(trim($amount));
        } catch (ToolCallException $e) {
            http_response_code(400);
            exit(dol_escape_htmltag($e->getMessage()));
        }
    }
    $key = ConfirmationRules::key($scope, $id);
    $result = $mode === 'inherit' ? dolibarr_del_const($db, $key, $conf->entity)
        : dolibarr_set_const($db, $key, $rule, 'chaine', 0, '', $conf->entity);
    if ($result <= 0) {
        http_response_code(500);
        exit('Enregistrement impossible.');
    }
    setEventMessages($langs->trans('RecordModifiedSuccessfully'), null, 'mesgs');
    header('Location: confirmations.php?'.http_build_query(['target' => $target, 'uid' => $uid]).'#'.$id, true, 303);
    exit;
}

llxHeader('', $langs->trans('McpConfirmations'));
print dol_get_fiche_head(mcpserverAdminPrepareHead(), 'confirmations', $langs->trans('McpServerSetup'), -1, 'generic');
print '<p>Choisissez qui peut se passer de l’accord web pour une écriture déjà autorisée. Les <a href="policy.php">droits et profils</a>, la lecture seule et les <a href="setup.php">plafonds bloquants</a> restent prioritaires. En mode strict, les noms de clients proches, les articles de libellé partagé ou absent et les ajouts avec plusieurs brouillons possibles du même type pour ce client nécessitent un accord web, même en mode Direct.</p>';
print '<form method="get" action="confirmations.php"><label>Règles pour <select name="target">';
foreach ($targets as $id => $label) {
    print '<option value="'.dol_escape_htmltag($id).'"'.($id === $target ? ' selected' : '').'>'.dol_escape_htmltag($label).'</option>';
}
print '</select></label> <label>ID utilisateur si nécessaire <input type="number" name="uid" min="1" class="width75" value="'.($uid ?: '').'"></label> <button class="button">Afficher</button></form>';
print '<h3>'.dol_escape_htmltag($title).'</h3>';
if ($target === 'profile_custom') {
    print '<p class="warning">Cette règle concerne tous les utilisateurs dont l’entité, le compte ou la connexion utilise un profil personnalisé. Pour cibler un seul compte, choisissez Utilisateur Dolibarr.</p>';
}
print '<p><strong>Direct</strong> autorise l’exécution sans retour dans Dolibarr. Le client IA peut encore demander votre accord. <strong>Hériter</strong> efface la règle pour cette cible.</p>';
print '<p>Les règles explicites se cumulent. Interdit prime sur Accord web, puis le seuil le plus bas prime sur Direct. Sans règle explicite, la valeur par défaut s’applique. Un seuil inclut le montant indiqué en valeur absolue. Au-delà ou sans montant connu, un accord web est requis.</p>';
if (getDolGlobalString('MCPSERVER_READONLY', '1') !== '0') {
    print '<p class="info">Lecture seule activée. Ces règles ne peuvent pas ouvrir les écritures.</p>';
}
print '<form method="get"><input type="hidden" name="target" value="'.dol_escape_htmltag($target).'"><input type="hidden" name="uid" value="'.$uid.'">';
$search = GETPOST('q', 'alphanohtml', 1);
$search = is_string($search) ? trim($search) : '';
print '<label>Rechercher <input name="q" placeholder="devis, facture, relance…" value="'.dol_escape_htmltag($search).'"></label> <button class="button">Filtrer</button></form>';
$rules = [];
foreach ($operations as $id => $_) {
    $rules[$id] = ConfirmationRules::read($scope, $id);
}
$overrides = array_filter($rules, static fn (string $rule): bool => $rule !== 'inherit');
print '<p>'.count($overrides).' règle(s) explicite(s) pour cette cible, affichées en premier.</p>';
print '<table class="noborder centpercent"><tr class="liste_titre"><th>Écriture</th><th>Par défaut</th><th>Règle pour cette cible</th></tr>';
$shown = 0;
foreach ($overrides + $rules as $id => $current) {
    [$name, $label, $description] = $operations[$id];
    if ($search !== '' && mb_stripos($id.' '.$label.' '.$description, $search) === false) {
        continue;
    }
    $shown++;
    [$choice, $value] = array_pad(explode(':', $current, 2), 2, '');
    $supports = Limits::supportsApprovalThreshold($name);
    print '<tr class="oddeven" id="'.$id.'"><td><strong>'.dol_escape_htmltag($label).'</strong> <code>'.$id.'</code><br>'.dol_escape_htmltag($description).'</td>';
    print '<td>'.(Policy::needsApproval($name) ? 'Accord web' : 'Direct').'</td><td><form action="confirmations.php" method="post">';
    print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="operation" value="'.$id.'">';
    print '<input type="hidden" name="target" value="'.dol_escape_htmltag($target).'"><input type="hidden" name="uid" value="'.$uid.'">';
    print '<select aria-label="Règle '.$id.'" name="mode">';
    foreach ($modes as $code => $text) {
        if ($code !== 'limit' || $supports) {
            print '<option value="'.$code.'"'.($choice === $code ? ' selected' : '').'>'.$text.'</option>';
        }
    }
    print '</select> ';
    if ($supports) {
        print '<label>Seuil <input type="text" inputmode="decimal" class="width75" name="amount" value="'.dol_escape_htmltag($value).'"> '.dol_escape_htmltag($currency).'</label> ';
    }
    print '<button type="submit" class="button">'.$langs->trans('Save').'</button></form></td></tr>';
}
if (!$shown) {
    print '<tr><td colspan="3">Aucune écriture correspondante.</td></tr>';
}
print '</table>';
print dol_get_fiche_end();
llxFooter();
$db->close();
