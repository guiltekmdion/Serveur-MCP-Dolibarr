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
        $sql = "SELECT u.rowid, ".$field." AS stored_key FROM ".MAIN_DB_PREFIX."user u";
        if ($tokens) {
            $sql .= " JOIN ".MAIN_DB_PREFIX."oauth_token t ON t.fk_user = u.rowid";
            $sql .= " AND t.service = 'dolibarr_rest_api' AND t.entity = ".((int) $conf->entity);
        }
        $encrypted = dolEncrypt($apikey, '', '', 'dolibarr');
        $sql .= " WHERE ".$field." IN ('".$db->escape($apikey)."', '".$db->escape($encrypted)."')";
        $sql .= " AND u.statut = 1 AND u.entity IN (0, ".((int) $conf->entity).")";

        $resql = $db->query($sql);
        if (!$resql || $resql === true || $db->num_rows($resql) !== 1) {
            self::fail(403, 'Invalid API key');
        }
        $obj = $db->fetch_object($resql);
        if (!$obj || !isset($obj->stored_key, $obj->rowid) || !hash_equals((string) dolDecrypt($obj->stored_key), $apikey)) {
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
