<?php

namespace Dolibarr\McpServer;

use Dolibarr\McpServer\OAuth\{Repository, Settings};

/**
 * Authentification des appels MCP par clé API ou jeton OAuth délégué.
 * Reproduit la logique de DolibarrApiAccess du module REST natif.
 */
class McpAuth
{
    /**
     * Résout l’utilisateur Dolibarr par clé API ou jeton Bearer du module.
     * Termine la requete (401/403) si l'authentification ou le droit echoue.
     *
     * @param \DoliDB $db Handler base
     * @return \User Utilisateur authentifie et autorise
     */
    public static function authenticate($db): \User
    {
        global $conf;

        if (!function_exists('dolEncrypt')) {
            require_once DOL_DOCUMENT_ROOT.'/blockedlog/lib/securitycore.lib.php';
        }

        $headers = function_exists('getallheaders') ? array_change_key_case(getallheaders(), CASE_UPPER) : array();
        $apikey = $_SERVER['HTTP_DOLAPIKEY'] ?? ($headers['DOLAPIKEY'] ?? '');

        $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? $headers['AUTHORIZATION'] ?? '';
        if ($apikey !== '' && preg_match('/^Bearer\s/i', $authorization)) {
            self::fail(400, 'Only one authentication method is allowed');
        }
        if ($apikey === '' && Settings::enabled()) {
            $challenge = 'WWW-Authenticate: Bearer resource_metadata="'.Settings::issuer().'/resource.php", scope="mcp.read"';
            if (!preg_match('/^Bearer ([a-f0-9]{80})$/iD', $authorization, $matches)) {
                header($challenge);
                self::fail(401, 'OAuth authorization required');
            }
            $grant = Repository::resolve($matches[1]);
            if (!$grant) {
                header($challenge.', error="invalid_token"');
                self::fail(401, 'Invalid or expired token');
            }
            $account = self::oauthUser($grant['user']);
            if (!$account) {
                self::fail(403, 'MCP access denied');
            }
            define('MCPSERVER_OAUTH_READONLY', !$grant['write']);
            define('MCPSERVER_OAUTH_FAMILY', $grant['family']);
            define('MCPSERVER_OAUTH_CLIENT', $grant['client']);
            return $account;
        }
        if (empty($apikey)) {
            self::fail(401, 'Missing DOLAPIKEY header');
        }

        if (stripos($apikey, 'dolcrypt:') === 0) {
            self::fail(403, 'Invalid API key');
        }

        // Dolibarr 24 permet de conserver plusieurs clés REST par utilisateur.
        $tokens = getDolGlobalString('API_IN_TOKEN_TABLE');
        $field = $tokens ? 't.tokenstring' : 'u.api_key';
        $sql = "SELECT u.rowid, ".($tokens ? "t.restricted_ips, " : "").$field." AS stored_key FROM ".MAIN_DB_PREFIX."user u";
        if ($tokens) {
            $sql .= " JOIN ".MAIN_DB_PREFIX."oauth_token t ON t.fk_user = u.rowid";
            $sql .= " AND t.service = 'dolibarr_rest_api' AND t.entity = ".((int) $conf->entity);
        }
        $encrypted = dolEncrypt($apikey, '', '', 'dolibarr');
        $sql .= " WHERE ".$field." IN ('".$db->escape($apikey)."', '".$db->escape($encrypted)."')";
        $entity = (int) $conf->entity;
        // Une clé classique de l’utilisateur global (entité 0) vise uniquement l’entité 1.
        $sql .= " AND u.statut = 1 AND u.entity IN (".($tokens || $entity === 1 ? "0, " : "").$entity.")";
        if (isModEnabled('multicompany') && getDolGlobalString('MULTICOMPANY_TRANSVERSE_MODE')) {
            $sql .= " AND EXISTS (SELECT 1 FROM ".MAIN_DB_PREFIX."usergroup_user gu"
                ." WHERE gu.fk_user = u.rowid AND gu.entity = ".$entity.")";
        }

        if ($tokens) {
            $sql .= " AND (t.expire_at IS NULL OR t.expire_at > '".$db->idate(dol_now())."')";
        }
        $resql = $db->query($sql);
        if (!$resql || $resql === true || $db->num_rows($resql) !== 1) {
            self::fail(403, 'Invalid API key');
        }
        $obj = $db->fetch_object($resql);
        if (!$obj || !isset($obj->stored_key, $obj->rowid) || !hash_equals((string) dolDecrypt($obj->stored_key), $apikey)) {
            self::fail(403, 'Invalid API key');
        }

        if ($tokens && isset($obj->restricted_ips) && trim($obj->restricted_ips) !== '' && !self::allowedIp($obj->restricted_ips)) {
            self::fail(403, 'Invalid API key');
        }

        $user = new \User($db);
        if ($user->fetch($obj->rowid) <= 0) {
            self::fail(403, 'Cannot load user');
        }
        if ($user->isNotIntoValidityDateRange()) {
            self::fail(403, 'Invalid API key');
        }
        $user->loadRights();

        if (empty($user->hasRight('mcpserver', 'use'))) {
            self::fail(403, 'User not allowed to access the MCP server');
        }

        return $user;
    }

    /** Recharger le compte et ses droits pour chaque appel et chaque renouvellement. */
    public static function oauthUser(int $id): ?\User
    {
        global $db;
        $entity = Settings::entity();
        $sql = 'SELECT u.rowid FROM '.MAIN_DB_PREFIX.'user u WHERE u.rowid = '.$id
            .' AND u.statut = 1 AND u.entity IN ('.($entity === 1 ? '0, ' : '').$entity.')';
        if (isModEnabled('multicompany') && getDolGlobalString('MULTICOMPANY_TRANSVERSE_MODE')) {
            $sql .= ' AND EXISTS (SELECT 1 FROM '.MAIN_DB_PREFIX.'usergroup_user gu WHERE gu.fk_user = u.rowid AND gu.entity = '.$entity.')';
        }
        $account = new \User($db);
        if ($id < 1 || !Access::rows($sql, 1)['count'] || $account->fetch($id) <= 0 || $account->isNotIntoValidityDateRange()) {
            return null;
        }
        $account->loadRights();
        return $account->hasRight('mcpserver', 'use') ? $account : null;
    }

    /** Utiliser la source réseau validée par le serveur web, jamais un en-tête client. */
    private static function allowedIp(string $restrictions): bool
    {
        require_once DOL_DOCUMENT_ROOT.'/core/lib/security.lib.php';
        $ip = getUserRemoteIP(1);
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        foreach (preg_split('/[,;\s]+/', trim($restrictions)) ?: [] as $rule) {
            if ($ip === $rule) {
                return true;
            }
            if (preg_match('~^([^/]+)/(\d{1,3})$~D', $rule, $matches)
                && (int) $matches[2] <= (str_contains($matches[1], ':') ? 128 : 32)
                && function_exists('checkIPInCidr') && checkIPInCidr($ip, $rule) === 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * Emet une erreur HTTP JSON et termine la requete.
     *
     * @param int    $code    Code HTTP
     * @param string $message Message
     * @return never
     */
    private static function fail(int $code, string $message): never
    {
        http_response_code($code);
        header('Content-Type: application/json');
        echo json_encode(array('error' => array('code' => $code, 'message' => $message)));
        exit;
    }
}
