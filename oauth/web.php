<?php
/** Pages interactives servies uniquement sous la session Dolibarr. */
use Dolibarr\McpServer\OAuth\Settings;

define('CSRFCHECK_WITH_TOKEN', '1');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
if (!(include __DIR__.'/../../../main.inc.php') || !is_readable(__DIR__.'/../vendor/autoload.php')) {
    http_response_code(503);
    exit;
}
require_once __DIR__.'/../vendor/autoload.php';
require_once DOL_DOCUMENT_ROOT.'/blockedlog/lib/securitycore.lib.php';
global $user, $langs;
if (empty($user->id) || !Settings::enabled()) {
    http_response_code(404);
    exit;
}
$langs->load('mcpoauth@mcpserver');
header('Cache-Control: no-store, private');
header('Content-Security-Policy: default-src \'none\'; frame-ancestors \'none\'; base-uri \'none\'; style-src \'unsafe-inline\'');
header('Content-Type: text/html; charset=UTF-8');
if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit;
}
function mcpCheckConsentToken(): void
{
    $token = $_POST['token'] ?? null;
    if (!is_string($token) || $token === '' || !hash_equals(currentToken(), $token)) {
        http_response_code(403);
        exit;
    }
}

function mcpOAuthPage(string $title): void
{
    global $langs, $user;
    $label = $langs->trans($title);
    echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        .'<title>'.$label.'</title><style>body{margin:0;background:#f2f5f8;font:1rem/1.5 system-ui;color:#162a42}'
        .'main{max-width:38rem;margin:5vh auto;padding:2rem;background:white;border-radius:12px;overflow-wrap:anywhere}'
        .'h1{font-size:1.55rem}button{padding:.75rem 1rem;margin:0 .5rem .5rem 0;background:#164477;color:white;'
        .'font:inherit;border:0;border-radius:.4rem;cursor:pointer}button:last-child{background:#edf1f5;color:#142942}'
        .'button:focus,button:hover{outline:2px solid #148477}a{color:#164477}small{color:#476381}</style></head>'
        .'<body><main><small>Dolibarr · '.dol_escape_htmltag($user->login).' · '.$langs->trans('McpOAuthEntity').' '.Settings::entity()
        .'</small><h1>'.$label.'</h1>';
}
