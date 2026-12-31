<?php

namespace Dolibarr\McpServer\OAuth;

use DateInterval;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\CryptKeyInterface;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Grant\{AuthCodeGrant, RefreshTokenGrant};
use League\OAuth2\Server\ResponseTypes\BearerTokenResponse;

final class Server
{
    /** League gère les codes, PKCE et la rotation. Les jetons opaques sont résolus en base. */
    public static function create(Repository $repo): AuthorizationServer
    {
        // Le constructeur de League exige une clé même en mode opaque. Interdire toute signature implicite.
        $noJwt = new class implements CryptKeyInterface {
            public function getKeyContents(): string { throw new \LogicException('JWT disabled'); }
            public function getKeyPath(): string { throw new \LogicException('JWT disabled'); }
            public function getPassPhrase(): ?string { return null; }
        };
        $response = new class extends BearerTokenResponse {
            protected function getExtraParams(AccessTokenEntityInterface $accessToken): array
            {
                return ['scope' => implode(' ', Repository::names($accessToken->getScopes()))];
            }
        };
        $server = new AuthorizationServer($repo, $repo, $repo, $noJwt, $repo->encryptionKey(), $response);
        $server->setDefaultScope('mcp.read');
        $code = new AuthCodeGrant($repo, $repo, new DateInterval('PT2M'));
        $refresh = new RefreshTokenGrant($repo);
        foreach ([$code, $refresh] as $grant) {
            $grant->setRefreshTokenTTL(new DateInterval('P7D'));
            $server->enableGrantType($grant, new DateInterval('PT15M'));
        }
        return $server;
    }

    /** Rejeter les paramètres dupliqués avant la normalisation silencieuse de PHP. */
    public static function checkForm(string $raw): void
    {
        if (strlen($raw) > 16384) {
            self::error('invalid_request');
        }
        $seen = [];
        foreach (explode('&', $raw) as $pair) {
            $field = urldecode(explode('=', $pair, 2)[0]);
            if (isset($seen[$field]) || !preg_match('/^[a-zA-Z0-9_-]+$/D', $field)) {
                self::error('invalid_request');
            }
            $seen[$field] = true;
        }
    }

    /** @param array<string,mixed> $data */
    public static function json(array $data, int $status = 200): never
    {
        http_response_code($status);
        header('Cache-Control: no-store');
        header('Pragma: no-cache');
        header('Content-Type: application/json;charset=UTF-8');
        echo json_encode($data, JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function error(string $error, int $status = 400): never
    {
        if ($status === 401 && $error === 'invalid_client') {
            header('WWW-Authenticate: Basic realm="Dolibarr MCP"');
        }
        self::json(['error' => $error], $status);
    }
}
