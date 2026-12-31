<?php
use Dolibarr\McpServer\Access;
use Dolibarr\McpServer\McpAuth;
use Dolibarr\McpServer\OAuth\{Repository, Server, Settings};
use League\OAuth2\Server\Entities\UserEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use Nyholm\Psr7\{Response, ServerRequest};

require __DIR__.'/web.php';
global $user, $langs;
$uid = (int) $user->id;
$account = McpAuth::oauthUser($uid);
if (!$account) {
    Server::error('access_denied', 403);
}
$write = !Access::readOnly() && empty($account->socid);
$decision = null;
$pending = $_SESSION['mcp_consents'] ?? [];
if (!is_array($pending)) {
    $pending = [];
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['actionlogin'])) {
    mcpCheckConsentToken();
    $id = $_POST['consent_id'] ?? '';
    $decision = $_POST['decision'] ?? '';
    if (!is_string($id) || !in_array($decision, ['approve', 'readonly', 'deny'], true) || $_GET) {
        Server::error('invalid_request');
    }
    $saved = $pending[$id] ?? null;
    unset($pending[$id]);
    $_SESSION['mcp_consents'] = $pending;
    if (!is_array($saved) || !is_int($saved['expires'] ?? null) || $saved['expires'] <= time() || $saved['user'] !== $uid || $saved['entity'] !== Settings::entity()) {
        Server::error('access_denied', 403);
    }
    $input = $saved['params'];
    $write = $write && $saved['write'];
} else {
    if (!is_string($_SERVER['QUERY_STRING'] ?? null)) {
        Server::error('invalid_request');
    }
    Server::checkForm($_SERVER['QUERY_STRING']);
    $input = $_GET;
}
if (!is_array($input)) {
    Server::error('invalid_request');
}
$params = [];
foreach ($input as $key => $value) {
    if (!is_string($key) || !is_string($value)) {
        Server::error('invalid_request');
    }
    $params[$key] = $value;
}

// À la confirmation, revérifier la demande mémorisée et les droits en vigueur.
if (($params['response_type'] ?? '') !== 'code' || ($params['resource'] ?? '') !== Settings::resource()
    || ($params['code_challenge_method'] ?? '') !== 'S256'
    || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $params['code_challenge'] ?? '')
    || !preg_match('/^[\x21-\x7e]{1,1024}$/D', $params['state'] ?? '')) {
    Server::error('invalid_request');
}
try {
    $id = $params['client_id'] ?? '';
    $repo = new Repository($id);
    $client = $repo->getClientEntity($id);
    if (!$client || $client->getRedirectUri() !== ($params['redirect_uri'] ?? '')) {
        Server::error('invalid_request');
    }
    $server = Server::create($repo);
    $request = new ServerRequest('GET', Settings::issuer().'/authorize.php');
    $grant = $server->validateAuthorizationRequest($request->withQueryParams($params));
    $scopes = Repository::names($grant->getScopes());
    if (!in_array('mcp.read', $scopes, true)) {
        Server::error('invalid_scope');
    }
    $write = $write && in_array('mcp.write', $scopes, true);
    if ($decision !== null) {
        if ($decision === 'deny') {
            $location = $params['redirect_uri'].(str_contains($params['redirect_uri'], '?') ? '&' : '?')
                .'error=access_denied&state='.rawurlencode($params['state']);
        } else {
            if (!$write || $decision === 'readonly') {
                $grant->setScopes(array_values(array_filter($grant->getScopes(), static fn ($s) => $s->getIdentifier() === 'mcp.read')));
            }
            $grant->setUser(new class($uid) implements UserEntityInterface {
                public function __construct(private int $id) {}
                public function getIdentifier(): string { return (string) $this->id; }
            });
            $grant->setAuthorizationApproved(true);
            $result = Settings::transaction(static fn () => $server->completeAuthorizationRequest($grant, new Response()));
            $location = $result->getHeaderLine('Location');
        }
        header('Location: '.$location.'&iss='.rawurlencode(Settings::issuer()), true, 302);
        exit;
    }
} catch (OAuthServerException | InvalidArgumentException $e) {
    Server::error('invalid_request');
} catch (Throwable $e) {
    dol_syslog('MCP OAuth consent failed: '.get_class($e), LOG_ERR);
    Server::error('server_error', 500);
}

$nonce = bin2hex(random_bytes(24));
$_SESSION['mcp_consents'] = array_slice($pending, -4, null, true);
$_SESSION['mcp_consents'][$nonce] = ['params' => $params, 'write' => $write, 'user' => $uid,
    'entity' => Settings::entity(), 'expires' => time() + 300];
mcpOAuthPage('McpOAuthAuthorize');
echo '<strong>'.dol_escape_htmltag($client->getName()).'</strong><p>'.$langs->trans('McpOAuthRedirect')
    .'<br><code>'.dol_escape_htmltag($params['redirect_uri']).'</code></p><p>'.$langs->trans('McpOAuthReadHint').'</p>';
if ($write) {
    echo '<p><strong>'.$langs->trans('McpOAuthWriteHint').'</strong></p>';
}
echo '<p>'.$langs->trans('McpOAuthTrust').'</p><form method="post" action="authorize.php">'
    .'<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="consent_id" value="'.$nonce.'">'
    .'<button name="decision" value="readonly">'.$langs->trans('McpOAuthReadOnly').'</button>';
if ($write) {
    echo '<button name="decision" value="approve">'.$langs->trans('McpOAuthAcceptWrite').'</button>';
}
echo '<button name="decision" value="deny">'.$langs->trans('McpOAuthDeny').'</button></form>'
    .'<p><a href="connections.php">'.$langs->trans('McpOAuthConnections').'</a></p></main></body></html>';
