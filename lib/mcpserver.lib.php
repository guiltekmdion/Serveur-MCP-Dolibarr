<?php
/**
 * \file    lib/mcpserver.lib.php
 * \brief   Fonctions utilitaires d'administration du module mcpserver.
 */

/**
 * Prepare l'entete des onglets de configuration.
 *
 * @return array<int, array<int<0, 5>, string>> Tableau d'onglets
 */
function mcpserverAdminPrepareHead()
{
    global $langs, $conf;

    $langs->loadLangs(array("mcpserver@mcpserver", "mcpoauth@mcpserver"));

    $h = 0;
    $head = array();
    $head[$h++] = [dol_buildpath("/mcpserver/admin/start.php", 1), $langs->trans("McpStart"), "start"];

    $head[$h][0] = dol_buildpath("/mcpserver/admin/setup.php", 1);
    $head[$h][1] = $langs->trans("Settings");
    $head[$h][2] = 'settings';
    $h++;

    $head[$h++] = [dol_buildpath('/mcpserver/admin/policy.php', 1), $langs->trans('McpPermissions'), 'policy'];
    $head[$h++] = [dol_buildpath('/mcpserver/admin/confirmations.php', 1), $langs->trans('McpConfirmations'), 'confirmations'];

    $head[$h][0] = dol_buildpath("/mcpserver/admin/oauth.php", 1);
    $head[$h][1] = $langs->trans("McpOAuthTab");
    $head[$h][2] = 'oauth';
    $h++;

    $head[$h++] = [dol_buildpath('/mcpserver/admin/audit.php', 1), $langs->trans('McpAudit'), 'audit'];

    complete_head_from_modules($conf, $langs, null, $head, $h, 'mcpserver@mcpserver');
    complete_head_from_modules($conf, $langs, null, $head, $h, 'mcpserver@mcpserver', 'remove');

    return $head;
}
