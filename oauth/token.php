<?php
use Dolibarr\McpServer\OAuth\{Repository, Server, Settings};
use Http\Discovery\Psr17Factory;
use League\OAuth2\Server\Exception\OAuthServerException;
use Laminas\HttpHandlerRunner\Emitter\SapiEmitter;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;

require __DIR__.'/bootstrap.php';
require_once DOL_DOCUMENT_ROOT.'/blockedlog/lib/securitycore.lib.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    Server::error('invalid_request', 405);
}
if (!empty($_GET) || !is_string($_SERVER['CONTENT_TYPE'] ?? null)
    || strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'])[0])) !== 'application/x-www-form-urlencoded') {
    Server::error('invalid_request');
}
Server::checkForm((string) file_get_contents('php://input'));
if (($_POST['resource'] ?? null) !== Settings::resource()) {
    Server::error('invalid_target');
}
if (!in_array($_POST['grant_type'] ?? '', ['authorization_code', 'refresh_token'], true)) {
    Server::error('unsupported_grant_type');
}
try {
    $request = (new Psr17Factory())->createServerRequestFromGlobals()->withParsedBody($_POST);
    $client = $_POST['client_id'] ?? '';
    $auth = $request->getHeaderLine('Authorization');
    if ($auth === '' && isset($_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'])) {
        $auth = 'Basic '.base64_encode($_SERVER['PHP_AUTH_USER'].':'.$_SERVER['PHP_AUTH_PW']);
        $request = $request->withHeader('Authorization', $auth);
    }
    if ($auth !== '') {
        if (strncasecmp($auth, 'Basic ', 6) !== 0 || isset($_POST['client_secret'])) {
            Server::error('invalid_client', 401);
        }
        $basic = explode(':', (string) base64_decode(substr($auth, 6), true), 2);
        if (count($basic) !== 2 || ($client !== '' && $client !== $basic[0])) {
            Server::error('invalid_client', 401);
        }
        $client = $basic[0];
    }
    if (!is_string($client) || $client === '') {
        Server::error('invalid_client', 401);
    }
    $result = Settings::transaction(static function () use ($client, $request): ResponseInterface|OAuthServerException {
        $repo = new Repository($client, true);
        try {
            return Server::create($repo)->respondToAccessTokenRequest($request, new Response());
        } catch (OAuthServerException $e) {
            if (!$repo->invalidateReplay()) {
                throw $e;
            }
            // Valider la révocation de la famille avant de répondre au rejeu.
            return $e;
        }
    });
    if ($result instanceof OAuthServerException) {
        throw $result;
    }
    (new SapiEmitter())->emit($result);
} catch (OAuthServerException $e) {
    Server::error($e->getErrorType(), $e->getHttpStatusCode());
} catch (\InvalidArgumentException $e) {
    Server::error('invalid_client', 401);
} catch (\Throwable $e) {
    dol_syslog('MCP OAuth exchange failed: '.get_class($e), LOG_ERR);
    Server::error('server_error', 500);
}
