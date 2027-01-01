<?php
use Dolibarr\McpServer\OAuth\{Server, Settings};

require __DIR__.'/web.php';
global $user, $langs;
$where = 'entity = '.Settings::entity().' AND fk_user = '.((int) $user->id);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['actionlogin'])) {
    mcpCheckConsentToken();
    $id = $_POST['client_id'] ?? '';
    if (($_POST['action'] ?? '') !== 'revoke' || !is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)) {
        Server::error('invalid_request');
    }
    Settings::execute('DELETE FROM '.MAIN_DB_PREFIX.'mcpserver_token WHERE '.$where." AND client_id = '$id'");
}
$clients = Settings::clientRows('SELECT c.client_id, c.label, MAX(t.can_write) AS can_write FROM '.MAIN_DB_PREFIX.'mcpserver_client c'
    .' JOIN '.MAIN_DB_PREFIX.'mcpserver_token t ON t.client_id = c.client_id AND t.entity = c.entity WHERE t.'.$where
    .' AND t.consumed = 0 AND t.expires_at > '.time().' GROUP BY c.client_id, c.label ORDER BY c.label, c.client_id');
mcpOAuthPage('McpOAuthConnections');
$hasClients = false;
foreach ($clients as $app) {
    if (is_string($app['label']) && is_string($app['client_id'])) {
        $hasClients = true;
        echo '<form method="post" action="connections.php"><input type="hidden" name="token" value="'.newToken().'">'
            .'<input type="hidden" name="client_id" value="'.dol_escape_htmltag($app['client_id']).'">'
            .'<p><strong>'.dol_escape_htmltag($app['label']).'</strong> · '.($app['can_write'] ? 'mcp.read mcp.write' : 'mcp.read')
            .'</p><button name="action" value="revoke">'.$langs->trans('McpOAuthRevoke').'</button></form>';
    }
}
if (!$hasClients) {
    echo '<p>'.$langs->trans('McpOAuthNone').'</p>';
}
echo '</main></body></html>';
