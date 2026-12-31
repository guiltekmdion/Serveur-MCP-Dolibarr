<?php
/**
 * \file    admin/oauth.php
 * \brief   Administration des clients OAuth du serveur MCP.
 */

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

global $db, $langs, $user;

if (empty($user->admin) || !isModEnabled('mcpserver')) {
    http_response_code(403);
    accessforbidden();
}

$post = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($post) {
    // main.inc.php peut retirer les champs POST en cas de jeton périmé.
    $token = GETPOST('token', 'none', 2);
    if (!is_string($token) || $token === '' || !hash_equals(currentToken(), $token)) {
        http_response_code(403);
        accessforbidden();
    }
}
header('Cache-Control: no-store, private, max-age=0');
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once __DIR__.'/../lib/mcpserver.lib.php';
$langs->loadLangs(['admin', 'mcpserver@mcpserver', 'mcpoauth@mcpserver']);

$created = null;
$configured = null;
$enabled = false;
$ready = false;
$urls = [];
$endpointActive = isModEnabled('api') && getDolGlobalInt('MCPSERVER_ENABLED') === 1;
$error = $langs->trans('McpOAuthUnavailable');
try {
    if (!is_readable(__DIR__.'/../vendor/autoload.php')) {
        throw new RuntimeException();
    }
    require_once __DIR__.'/../vendor/autoload.php';
    if ($post) {
        $error = $langs->trans('McpOAuthActionFailed');
        $flag = static fn (string $field): bool => match (GETPOST($field, 'none', 2)) {
            '0' => false,
            '1' => true,
            default => throw new InvalidArgumentException(),
        };
        switch (GETPOST('action', 'aZ09', 2)) {
            case 'oauthenable':
                $enable = $flag('value');
                if ($enable && (!$endpointActive || !Settings::ready())) {
                    throw new RuntimeException();
                }
                Settings::setEnabled($enable);
                break;
            case 'oauthadd':
                // L'URI doit parvenir sans réécriture au validateur de Settings.
                $redirect = GETPOST('redirect_uri', 'none', 2);
                $name = GETPOST('name', 'alphanohtml', 2);
                if (!is_string($redirect) || $redirect === '' || $name === '' || !Settings::enabled()) {
                    throw new InvalidArgumentException();
                }
                $created = Settings::register($name, $redirect, $flag('confidential'));
                break;
            case 'oauthremove':
                $clientId = GETPOST('client_id', 'aZ09', 2);
                if ($clientId === '') {
                    throw new InvalidArgumentException();
                }
                Settings::remove($clientId);
                break;
            default:
                throw new InvalidArgumentException();
        }
        setEventMessages($langs->trans('RecordModifiedSuccessfully'), null, 'mesgs');
    }
} catch (Throwable) {
    setEventMessages($error, null, 'errors');
}

try {
    $ready = Settings::ready();
    $enabled = Settings::enabled();
    $urls = $ready ? [
        'McpServerEndpoint' => Settings::resource(),
        'McpOAuthIssuer' => Settings::issuer(),
        'McpOAuthDiscovery' => Settings::discovery(),
        'McpOAuthDestination' => Settings::issuer().'/metadata.php',
    ] : [];
    // Garder le bouton de désactivation si HTTPS ou le serveur MCP devient indisponible.
    $configured = getDolGlobalInt('MCPSERVER_OAUTH_ENABLED') === 1;
    $clients = Settings::clients();
} catch (Throwable) {
    $clients = null;
    setEventMessages($langs->trans('McpOAuthUnavailable'), null, 'errors', '', 1);
}

llxHeader('', $langs->trans('McpServerSetup'));
print dol_get_fiche_head(mcpserverAdminPrepareHead(), 'oauth', $langs->trans('McpServerSetup'), -1, 'generic');

// Le secret n'est affiché que dans cette réponse, jamais en session ou dans un message différé.
if ($created !== null) {
    print '<div class="info" role="status"><p>'.$langs->trans('McpOAuthClientId').' ';
    print '<code id="mcp-oauth-client-id">'.dol_escape_htmltag($created['client_id']).'</code></p>';
    if ($created['secret'] !== null) {
        print '<p><strong>'.$langs->trans('McpOAuthSecretOnce').'</strong></p>';
        print '<p>'.$langs->trans('McpOAuthSecret').' <code id="mcp-oauth-secret">'.dol_escape_htmltag($created['secret']).'</code></p>';
    }
    print '</div>';
}

if ($configured !== null) {
    $openForm = '<form method="post" action="'.dol_escape_htmltag(dol_buildpath('/mcpserver/admin/oauth.php', 1)).'">'
        .'<input type="hidden" name="token" value="'.dol_escape_htmltag(newToken()).'">';
    print '<p>'.$langs->trans('McpOAuthIntro').'</p>';
    if (!$ready) {
        print '<div class="warning">'.$langs->trans('McpOAuthRequiresHttps').'</div>';
    } else {
        print '<p>'.$langs->trans('McpOAuthRouting').'</p>';
    }
    if (!$endpointActive) {
        print '<div class="warning">'.$langs->trans('McpOAuthRequiresMcp').'</div>';
    }
    print '<table class="noborder centpercent">';
    foreach ($urls as $label => $url) {
        print '<tr class="oddeven"><td>'.$langs->trans($label).'</td><td class="wordbreak"><code>'.dol_escape_htmltag($url).'</code></td></tr>';
    }
    print '<tr class="oddeven"><td>'.$langs->trans('McpOAuthTab').'</td><td>';
    print $openForm.'<input type="hidden" name="action" value="oauthenable">';
    print $langs->trans($enabled ? 'Enabled' : 'Disabled').' ';
    print '<button type="submit" class="button" name="value" value="'.($configured ? '0' : '1').'"'
        .(!$configured && (!$ready || !$endpointActive) ? ' disabled' : '').'>'
        .$langs->trans($configured ? 'McpOAuthDisable' : 'McpOAuthEnable').'</button>';
    if ($configured) {
        print '<p class="opacitymedium">'.$langs->trans('McpOAuthDisableHint').'</p>';
    }
    print '</form></td></tr></table>';

    if ($configured && $clients !== null) {
        print '<h3>'.$langs->trans('McpOAuthClients').'</h3>';
    }
    if ($configured && $clients === []) {
        print '<p class="opacitymedium">'.$langs->trans('McpOAuthNoClients').'</p>';
    } elseif ($clients) {
        print '<div class="div-table-responsive"><table class="noborder centpercent"><tr class="liste_titre">';
        foreach (['McpOAuthName', 'McpOAuthClientId', 'McpOAuthRedirect', 'McpOAuthType', 'Action'] as $label) {
            print '<th>'.$langs->trans($label).'</th>';
        }
        print '</tr>';
        foreach ($clients as $client) {
            $id = dol_escape_htmltag($client['client_id']);
            print '<tr class="oddeven"><td>'.dol_escape_htmltag($client['name']).'</td><td><code>'.$id.'</code></td>';
            print '<td class="wordbreak"><code>'.htmlspecialchars($client['redirect_uri'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</code></td>';
            print '<td>'.$langs->trans($client['confidential'] ? 'McpOAuthConfidential' : 'McpOAuthPublic').'</td>';
            print '<td><details><summary>'.$langs->trans('Delete').'</summary><p>'.$langs->trans('McpOAuthRemoveWarning').'</p>';
            print $openForm.'<input type="hidden" name="action" value="oauthremove">';
            print '<input type="hidden" name="client_id" value="'.$id.'">';
            print '<button type="submit" class="button button-delete">'.$langs->trans('McpOAuthRemove').'</button></form></details></td></tr>';
        }
        print '</table></div>';
    }

    if ($enabled) {
        print '<h3>'.$langs->trans('McpOAuthAdd').'</h3>';
        print '<p>'.$langs->trans('McpOAuthAddHint').'</p>';
        print $openForm.'<input type="hidden" name="action" value="oauthadd">';
        print '<p><label for="mcp-name">'.$langs->trans('McpOAuthName').'</label><br>';
        print '<input class="minwidth300" id="mcp-name" type="text" name="name" maxlength="100" required></p>';
        print '<p><label for="mcp-redirect">'.$langs->trans('McpOAuthRedirect').'</label><br>';
        print '<input class="quatrevingtpercent" id="mcp-redirect" type="url" name="redirect_uri" maxlength="1024" required></p>';
        print '<p><label for="mcp-type">'.$langs->trans('McpOAuthType').'</label><br>';
        print '<select id="mcp-type" name="confidential"><option value="0">'.$langs->trans('McpOAuthPublic').'</option>';
        print '<option value="1">'.$langs->trans('McpOAuthConfidential').'</option></select></p>';
        print '<button type="submit" class="button">'.$langs->trans('McpOAuthAdd').'</button></form>';
    }
}
if ($enabled) {
    print '<p><a href="'.dol_escape_htmltag(dol_buildpath('/mcpserver/oauth/connections.php', 1)).'">'.$langs->trans('McpOAuthConnections').'</a></p>';
}
print dol_get_fiche_end();
llxFooter();
$db->close();
