<?php

namespace Dolibarr\McpServer;

/**
 * Authentification des appels MCP via la cle API Dolibarr (DOLAPIKEY).
 * Reproduit la logique de DolibarrApiAccess du module REST natif.
 */
class McpAuth
{
    /**
     * Resout l'utilisateur Dolibarr a partir de l'en-tete DOLAPIKEY.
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
