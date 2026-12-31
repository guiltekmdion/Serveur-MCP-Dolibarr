<?php

namespace Dolibarr\McpServer\OAuth;

use Defuse\Crypto\Key;
use Dolibarr\McpServer\Access;
use RuntimeException;

/** Clients préenregistrés par un administrateur. Les URL publiques viennent uniquement de conf.php. */
final class Settings
{
    public static function entity(): int
    {
        global $conf;
        return (int) $conf->entity;
    }

    public static function base(): string
    {
        global $conf;
        return rtrim($conf->file->dol_main_url_root, '/').'/custom/mcpserver';
    }

    public static function issuer(): string
    {
        return self::base().'/oauth';
    }

    public static function resource(): string
    {
        return self::base().'/mcp/server.php';
    }

    public static function discovery(): string
    {
        $url = self::issuer();
        $path = (string) parse_url($url, PHP_URL_PATH);
        return substr($url, 0, -strlen($path)).'/.well-known/oauth-authorization-server'.$path;
    }

    public static function ready(): bool
    {
        $url = parse_url(self::base());
        if (!is_string($_SERVER['HTTPS'] ?? null) || !is_string($_SERVER['HTTP_HOST'] ?? null)
            || !$url || ($url['scheme'] ?? '') !== 'https' || empty($url['host'])
            || isset($url['user']) || isset($url['query']) || isset($url['fragment'])
            || !in_array(strtolower($_SERVER['HTTPS']), ['1', 'on'], true)) {
            return false;
        }
        $host = strtolower($_SERVER['HTTP_HOST']);
        $expected = strtolower($url['host']);
        $port = $url['port'] ?? 443;
        return $host === $expected.':'.$port || ($port === 443 && $host === $expected);
    }

    public static function enabled(): bool
    {
        return self::ready() && isModEnabled('mcpserver') && isModEnabled('api')
            && getDolGlobalString('MCPSERVER_ENABLED') === '1' && getDolGlobalString('MCPSERVER_OAUTH_ENABLED') === '1';
    }

    public static function execute(string $sql): void
    {
        global $db;
        if (!$db->query($sql)) {
            throw new RuntimeException('OAuth storage unavailable');
        }
    }

    /** @template T
     * @param callable():T $action
     * @return T
     */
    public static function transaction(callable $action): mixed
    {
        global $db;
        if (!$db->begin()) {
            throw new RuntimeException('OAuth transaction failed');
        }
        try {
            $result = $action();
            if (!$db->commit()) {
                throw new RuntimeException('OAuth commit failed');
            }
            return $result;
        } catch (\Throwable $e) {
            $db->rollback();
            throw $e;
        }
    }

    public static function setEnabled(bool $enabled): void
    {
        global $db;
        require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
        if ($enabled) {
            if (!self::ready() || !isModEnabled('api') || getDolGlobalString('MCPSERVER_ENABLED') !== '1') {
                throw new RuntimeException('HTTPS and an active endpoint are required');
            }
            require_once __DIR__.'/../../core/modules/modMcpServer.class.php';
            (new \modMcpServer($db))->installOAuthTables();
        }
        self::transaction(static function () use ($enabled, $db): void {
            if (dolibarr_set_const($db, 'MCPSERVER_OAUTH_ENABLED', (int) $enabled, 'chaine', 0, '', self::entity()) <= 0) {
                throw new RuntimeException('Cannot update OAuth settings');
            }
            if (!$enabled) {
                self::execute('DELETE FROM '.MAIN_DB_PREFIX.'mcpserver_token WHERE entity = '.self::entity());
            }
        });
    }

    /** @return array{client_id:string,secret:?string} */
    public static function register(string $name, string $redirect, bool $confidential): array
    {
        global $db;
        $name = Access::text($name, 100);
        $url = parse_url($redirect);
        if (!self::enabled() || !$url || !filter_var($redirect, FILTER_VALIDATE_URL) || strlen($redirect) > 1024
            || empty($url['host']) || isset($url['user']) || isset($url['fragment']) || strpbrk($redirect, "*\\") !== false
            || !(($url['scheme'] ?? '') === 'https' || (($url['scheme'] ?? '') === 'http'
                && in_array($url['host'], ['127.0.0.1', '[::1]'], true)))) {
            throw new RuntimeException('Invalid redirect URI');
        }
        parse_str($url['query'] ?? '', $query);
        if (array_intersect(['code', 'state', 'error', 'iss'], array_keys($query))) {
            throw new RuntimeException('Reserved OAuth redirect parameters');
        }
        $id = bin2hex(random_bytes(16));
        $secret = $confidential ? bin2hex(random_bytes(32)) : null;
        $hash = $secret === null ? '' : password_hash($secret, PASSWORD_DEFAULT);
        $key = Key::createNewRandomKey()->saveToAsciiSafeString();
        $encrypted = dolEncrypt($key);
        if (!$encrypted || $encrypted === $key || dolDecrypt($encrypted) !== $key) {
            throw new RuntimeException('Dolibarr secret storage unavailable');
        }
        self::execute('INSERT INTO '.MAIN_DB_PREFIX.'mcpserver_client (entity, client_id, label, redirect_uri, secret_hash, cipher_key)'
            ." VALUES (".self::entity().", '$id', '".$db->escape($name)."', '".$db->escape($redirect)."', '"
            .$db->escape($hash)."', '".$db->escape($encrypted)."')");
        return ['client_id' => $id, 'secret' => $secret];
    }

    public static function remove(string $clientId): void
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $clientId)) {
            throw new RuntimeException('Invalid client');
        }
        self::transaction(static function () use ($clientId): void {
            $where = ' WHERE entity = '.self::entity()." AND client_id = '$clientId'";
            self::execute('DELETE FROM '.MAIN_DB_PREFIX.'mcpserver_client'.$where);
            self::execute('DELETE FROM '.MAIN_DB_PREFIX.'mcpserver_token'.$where);
        });
    }

    /** @return \Generator<int, array<string,mixed>> */
    public static function clientRows(string $sql): \Generator
    {
        $offset = 0;
        do {
            $page = Access::rows($sql, 100, $offset);
            foreach ($page['rows'] as $row) {
                yield $row;
            }
            $offset += $page['count'];
        } while ($page['count'] === 100);
    }

    /** @return list<array{client_id:string,name:string,redirect_uri:string,confidential:bool}> */
    public static function clients(): array
    {
        if (!getDolGlobalInt('MCPSERVER_OAUTH_ENABLED')) {
            return [];
        }
        $clients = [];
        foreach (self::clientRows('SELECT client_id, label, redirect_uri, CASE WHEN secret_hash = \'\' THEN 0 ELSE 1 END AS confidential'
            .' FROM '.MAIN_DB_PREFIX.'mcpserver_client WHERE entity = '.self::entity().' ORDER BY label, client_id') as $row) {
            if (is_string($row['client_id']) && is_string($row['label']) && is_string($row['redirect_uri'])) {
                $clients[] = ['client_id' => $row['client_id'], 'name' => $row['label'], 'redirect_uri' => $row['redirect_uri'],
                    'confidential' => (bool) $row['confidential']];
            }
        }
        return $clients;
    }
}
