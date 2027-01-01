<?php

namespace Dolibarr\McpServer\OAuth;

use Defuse\Crypto\Key;
use Dolibarr\McpServer\Access;
use Dolibarr\McpServer\McpAuth;
use League\OAuth2\Server\CryptKeyInterface;
use League\OAuth2\Server\Entities\{AccessTokenEntityInterface, AuthCodeEntityInterface, ClientEntityInterface, RefreshTokenEntityInterface, ScopeEntityInterface};
use League\OAuth2\Server\Entities\Traits\{AuthCodeTrait, ClientTrait, EntityTrait, RefreshTokenTrait, ScopeTrait, TokenEntityTrait};
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\{AccessTokenRepositoryInterface, AuthCodeRepositoryInterface, ClientRepositoryInterface, RefreshTokenRepositoryInterface, ScopeRepositoryInterface};

/** Un dépôt par échange. Le client et la ressource sont fixés avant de déchiffrer un code. */
final class Repository implements ClientRepositoryInterface, ScopeRepositoryInterface, AuthCodeRepositoryInterface, AccessTokenRepositoryInterface, RefreshTokenRepositoryInterface
{
    private ClientEntityInterface $client;
    private string $secretHash;
    private Key $key;
    private string $family;
    private ?string $replayed = null;

    public function __construct(private string $clientId, bool $lock = false)
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $clientId)) {
            throw new \InvalidArgumentException('Invalid client');
        }
        $app = Access::rows('SELECT label, redirect_uri, secret_hash, cipher_key FROM '.MAIN_DB_PREFIX
            .'mcpserver_client WHERE entity = '.Settings::entity()." AND client_id = '$clientId'", 1, forUpdate: $lock)['rows'][0] ?? null;
        if (!$app || !is_string($app['label']) || !is_string($app['redirect_uri'])
            || !is_string($app['secret_hash']) || !is_string($app['cipher_key'])) {
            throw new \InvalidArgumentException('Unknown client');
        }
        $this->secretHash = $app['secret_hash'];
        $this->key = Key::loadFromAsciiSafeString(dolDecrypt($app['cipher_key']));
        $this->family = bin2hex(random_bytes(16));
        $this->client = new class($clientId, $app['label'], $app['redirect_uri'], $this->secretHash !== '') implements ClientEntityInterface {
            use EntityTrait, ClientTrait;
            public function __construct(string $id, string $label, string $uri, bool $confidential)
            {
                if ($id === '') {
                    throw new \InvalidArgumentException();
                }
                $this->identifier = $id;
                $this->name = $label;
                $this->redirectUri = $uri;
                $this->isConfidential = $confidential;
            }
        };
    }

    public function encryptionKey(): Key
    {
        return $this->key;
    }

    public function getClientEntity(string $clientIdentifier): ?ClientEntityInterface
    {
        return $clientIdentifier === $this->clientId ? $this->client : null;
    }

    public function validateClient(string $clientIdentifier, ?string $clientSecret, ?string $grantType): bool
    {
        return $clientIdentifier === $this->clientId && $clientSecret !== null
            && $this->secretHash !== '' && password_verify($clientSecret, $this->secretHash);
    }

    public function getScopeEntityByIdentifier(string $identifier): ?ScopeEntityInterface
    {
        if (!in_array($identifier, ['mcp.read', 'mcp.write'], true)) {
            return null;
        }
        $scope = new class implements ScopeEntityInterface {
            use EntityTrait, ScopeTrait;
        };
        $scope->setIdentifier($identifier);
        return $scope;
    }

    public function finalizeScopes(array $scopes, string $grantType, ClientEntityInterface $clientEntity,
        ?string $userIdentifier = null, ?string $authCodeId = null): array
    {
        if (!$userIdentifier || !McpAuth::oauthUser((int) $userIdentifier)
            || !in_array('mcp.read', self::names($scopes), true)) {
            throw OAuthServerException::invalidGrant();
        }
        return $scopes;
    }

    /** @param ScopeEntityInterface[] $scopes
     * @return list<string>
     */
    public static function names(array $scopes): array
    {
        return array_values(array_map(static fn (ScopeEntityInterface $s): string => $s->getIdentifier(), $scopes));
    }

    public function getNewAuthCode(): AuthCodeEntityInterface
    {
        return new class implements AuthCodeEntityInterface {
            use EntityTrait, TokenEntityTrait, AuthCodeTrait;
        };
    }

    public function getNewRefreshToken(): RefreshTokenEntityInterface
    {
        return new class implements RefreshTokenEntityInterface {
            use EntityTrait, RefreshTokenTrait;
        };
    }

    public function getNewToken(ClientEntityInterface $clientEntity, array $scopes, ?string $userIdentifier = null): AccessTokenEntityInterface
    {
        if (!$userIdentifier) {
            throw OAuthServerException::invalidGrant();
        }
        $token = new class implements AccessTokenEntityInterface {
            use EntityTrait, TokenEntityTrait;

            // Jeton opaque généré par League. Aucune signature JWT ni donnée utilisateur dans le jeton.
            public function setPrivateKey(CryptKeyInterface $privateKey): void {}
            public function toString(): string { return $this->getIdentifier(); }
        };
        $token->setClient($clientEntity);
        $token->setUserIdentifier($userIdentifier);
        foreach ($scopes as $scope) {
            $token->addScope($scope);
        }
        return $token;
    }

    public function persistNewAuthCode(AuthCodeEntityInterface $authCodeEntity): void
    {
        $this->save('code', $authCodeEntity->getIdentifier(), $authCodeEntity->getExpiryDateTime(), $authCodeEntity);
    }

    public function persistNewAccessToken(AccessTokenEntityInterface $accessTokenEntity): void
    {
        $this->save('access', $accessTokenEntity->getIdentifier(), $accessTokenEntity->getExpiryDateTime(), $accessTokenEntity);
    }

    public function persistNewRefreshToken(RefreshTokenEntityInterface $refreshTokenEntity): void
    {
        // Purger aussi les entrées expirées si le client se renouvelle sans nouvelle connexion.
        Settings::execute('DELETE FROM '.MAIN_DB_PREFIX.'mcpserver_token WHERE entity = '.Settings::entity()
            ." AND client_id = '$this->clientId' AND expires_at < ".time());
        $this->save('refresh', $refreshTokenEntity->getIdentifier(), $refreshTokenEntity->getExpiryDateTime(), $refreshTokenEntity->getAccessToken());
    }

    private function save(string $kind, string $id, \DateTimeImmutable $expires, AuthCodeEntityInterface|AccessTokenEntityInterface $token): void
    {
        $user = (int) $token->getUserIdentifier();
        $write = (int) in_array('mcp.write', self::names($token->getScopes()), true);
        $digest = hash('sha256', $id);
        $target = hash('sha256', Settings::resource());
        Settings::execute('INSERT INTO '.MAIN_DB_PREFIX.'mcpserver_token'
            .' (digest, entity, client_id, fk_user, family, audience, kind, can_write, expires_at) VALUES ('
            ."'$digest', ".Settings::entity().", '$this->clientId', $user, '$this->family', '$target', '$kind', $write, ".$expires->getTimestamp().')');
    }

    public function isAuthCodeRevoked(string $codeId): bool { return $this->invalid('code', $codeId); }
    public function isAccessTokenRevoked(string $tokenId): bool { return $this->invalid('access', $tokenId); }
    public function isRefreshTokenRevoked(string $tokenId): bool { return $this->invalid('refresh', $tokenId); }
    public function revokeAuthCode(string $codeId): void { $this->consume('code', $codeId); }
    public function revokeAccessToken(string $tokenId): void { $this->consume('access', $tokenId); }
    public function revokeRefreshToken(string $tokenId): void { $this->consume('refresh', $tokenId); }

    private static function condition(string $kind, string $id): string
    {
        return 'entity = '.Settings::entity()." AND kind = '$kind' AND digest = '".hash('sha256', $id)
            ."' AND audience = '".hash('sha256', Settings::resource())."'";
    }

    /** Dans la transaction d’échange, verrouiller avant contrôle puis consommation. */
    private function invalid(string $kind, string $id): bool
    {
        $row = Access::rows('SELECT family, consumed FROM '.MAIN_DB_PREFIX.'mcpserver_token WHERE '
            .self::condition($kind, $id)." AND client_id = '$this->clientId' AND expires_at > ".time(), 1, forUpdate: true)['rows'][0] ?? null;
        if (!$row || !is_string($row['family']) || !preg_match('/^[0-9a-f]{32}$/D', $row['family'])) {
            return true;
        }
        if ($row['consumed']) {
            $this->replayed = $row['family'];
            return true;
        }
        $this->family = $row['family'];
        return false;
    }

    private function consume(string $kind, string $id): void
    {
        Settings::execute('UPDATE '.MAIN_DB_PREFIX.'mcpserver_token SET consumed = 1 WHERE '.self::condition($kind, $id)
            ." AND client_id = '$this->clientId' AND family = '$this->family'");
    }

    /** Sous verrou et dans la même transaction, invalider aussi le successeur d’un jeton rejoué. */
    public function invalidateReplay(): bool
    {
        if ($this->replayed !== null) {
            Settings::execute('DELETE FROM '.MAIN_DB_PREFIX.'mcpserver_token WHERE entity = '.Settings::entity()
                ." AND client_id = '$this->clientId' AND family = '$this->replayed'");
            return true;
        }
        return false;
    }

    /** @return array{user:int,write:bool,family:string,client:string}|null */
    public static function resolve(string $bearer): ?array
    {
        $row = Access::rows('SELECT fk_user, can_write, family, client_id FROM '.MAIN_DB_PREFIX.'mcpserver_token WHERE '
            .self::condition('access', $bearer).' AND consumed = 0 AND expires_at > '.time()
            .' AND EXISTS (SELECT 1 FROM '.MAIN_DB_PREFIX.'mcpserver_client c WHERE c.entity = '.Settings::entity()
            .' AND c.client_id = '.MAIN_DB_PREFIX.'mcpserver_token.client_id)', 1)['rows'][0] ?? null;
        if (!$row || !is_string($row['client_id']) || !preg_match('/^[a-f0-9]{32}$/D', $row['client_id'])
            || !is_numeric($row['fk_user']) || !is_string($row['family']) || !preg_match('/^[a-f0-9]{32}$/D', $row['family'])) {
            return null;
        }
        return ['user' => (int) $row['fk_user'], 'write' => (bool) $row['can_write'], 'family' => $row['family'], 'client' => $row['client_id']];
    }
}
