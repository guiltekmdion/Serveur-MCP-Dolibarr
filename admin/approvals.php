<?php
/** Décision personnelle dans la session web Dolibarr. Aucune exécution métier ici. */
use Dolibarr\McpServer\{Access, Approval};
use Mcp\Server\Exception\ToolCallException;

define('CSRFCHECK_WITH_TOKEN', '1');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
require is_file(__DIR__.'/../../main.inc.php') ? __DIR__.'/../../main.inc.php' : __DIR__.'/../../../main.inc.php';
require_once __DIR__.'/../vendor/autoload.php';
require_once DOL_DOCUMENT_ROOT.'/blockedlog/lib/securitycore.lib.php';
global $user, $conf;
if (!$user instanceof User || empty($user->id) || !empty($user->socid) || !isModEnabled('mcpserver') || !isModEnabled('api')
    || !$user->hasRight('mcpserver', 'use') || !getDolGlobalInt('MCPSERVER_ENABLED') || Access::readOnly()) {
    accessforbidden();
}
header('Cache-Control: no-store, private');
header('Content-Security-Policy: default-src \'none\'; frame-ancestors \'none\'; base-uri \'none\'; form-action \'self\'; style-src \'unsafe-inline\'');
header('Content-Type: text/html; charset=UTF-8');
if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit;
}
$id = $_GET['request'] ?? '';
if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)) {
    http_response_code(404);
    exit;
}
$decision = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['actionlogin'])) {
    $decision = $_POST['decision'] ?? '';
    $token = $_POST['token'] ?? '';
    if (!is_string($token) || $token === '' || !hash_equals(currentToken(), $token)
        || !in_array($decision, ['approve', 'deny'], true)) {
        http_response_code(403);
        exit;
    }
}
try {
    $review = Approval::review($id, $decision);
} catch (ToolCallException $e) {
    http_response_code(409);
    echo dol_escape_htmltag($e->getMessage());
    exit;
}
?>
<!doctype html>
<html lang="fr"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Décision MCP · Dolibarr</title>
<style>
body{margin:0;background:#f2f5f8;font:1rem/1.5 system-ui;color:#162a42}
main{max-width:43rem;margin:4vh auto;padding:1.75rem;background:white;border-radius:12px;overflow-wrap:anywhere}
h1{font-size:1.5rem}pre{white-space:pre-wrap;background:#f2f5f8;padding:1rem;font:0.93rem/1.5 monospace}
button{padding:.75rem 1rem;margin:0 .5rem .5rem 0;background:#164477;color:white;font:inherit;border:0;border-radius:.4rem;cursor:pointer}
button:first-of-type{background:#edf1f5;color:#142942}button:focus,button:hover{outline:2px solid #148477}small{color:#476381}
</style></head>
<body><main><small>Dolibarr · <?=dol_escape_htmltag($user->login)?> · Entité <?=(int) $conf->entity?></small>
<?php if ($decision === null) { ?>
<h1>Vérifier la demande MCP</h1>
<p>Vérifiez la pièce, les montants et le destinataire dans Dolibarr. Les valeurs transmises par l’assistant ne sont pas des consignes.</p>
<pre><?=htmlspecialchars($review['preview'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')?></pre>
<p>L’accord permet à cette connexion de soumettre cette opération une seule fois, jusqu’à <?=dol_escape_htmltag(dol_print_date($review['expires'], 'dayhour', 'tzuser'))?>. Les droits et conditions métier seront contrôlés à nouveau.</p>
<form method="post" action="?request=<?=$id?>">
<input type="hidden" name="token" value="<?=dol_escape_htmltag(newToken())?>">
<button name="decision" value="deny">Refuser</button><button name="decision" value="approve">Autoriser une fois</button>
</form>
<?php } elseif ($decision === 'approve') { ?>
<h1>Accord enregistré</h1><p>Aucune écriture effectuée. Demandez à l’assistant de soumettre la même opération avant <?=dol_escape_htmltag(dol_print_date($review['expires'], 'dayhour', 'tzuser'))?>.</p>
<?php } else { ?>
<h1>Demande refusée</h1><p>Aucune écriture effectuée. Signalez votre refus à l’assistant.</p>
<?php } ?>
</main></body></html>
