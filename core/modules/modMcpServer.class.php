<?php
/**
 * \file    core/modules/modMcpServer.class.php
 * \brief   Descripteur du module MCP Server.
 */

require_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';

/**
 * Module d'activation du serveur MCP natif Dolibarr.
 */
class modMcpServer extends DolibarrModules
{
    /**
     * @param DoliDB $db Handler base de donnees
     */
    public function __construct($db)
    {
        global $langs, $conf;
        $this->db = $db;

        $this->numero = 500100;
        $this->rights_class = 'mcpserver';
        $this->family = "interface";
        $this->module_position = '90';
        $this->name = (string) preg_replace('/^mod/i', '', get_class($this));
        $this->description = "Serveur MCP natif pour Dolibarr (SDK MCP PHP officiel)";
        $this->descriptionlong = "Expose les donnees Dolibarr aux agents IA via le Model Context Protocol, avec les droits natifs, par clé API ou OAuth optionnel.";
        $this->version = '2.13.0';
        $this->const_name = 'MAIN_MODULE_'.strtoupper($this->name);
        $this->picto = 'generic';

        $this->phpmin = array(8, 2);
        $this->need_dolibarr_version = array(24, 0);

        // Page de configuration
        $this->config_page_url = array("start.php@mcpserver");

        // Dependances : le module API REST fournit l'infra de cles api_key
        $this->depends = array('modApi');
        $this->requiredby = array();
        $this->conflictwith = array();
        $this->langfiles = array("mcpserver@mcpserver");

        // Constantes (creees a l'activation, supprimees a la desactivation)
        $this->const = array();
        $this->const[0] = array('MCPSERVER_ENABLED', 'chaine', '0', 'Active l endpoint MCP', 0, 'current', 1);
        $this->const[1] = array('MCPSERVER_READONLY', 'chaine', '1', 'Lecture seule MCP', 0, 'current', 1);
        $this->const[2] = array('MCPSERVER_ALLOW_EMAIL', 'chaine', '0', 'Envoi de relances MCP', 0, 'current', 1);
        $this->const[3] = array('MCPSERVER_ALLOW_DOWNLOAD', 'chaine', '0', 'Lecture des fichiers par MCP', 0, 'current', 1);
        $this->const[4] = array('MCPSERVER_ALLOW_UPLOAD', 'chaine', '0', 'Ajout de PDF par MCP', 0, 'current', 1);

        $this->const[5] = array('MCPSERVER_OAUTH_ENABLED', 'chaine', '0', 'OAuth optionnel', 0, 'current', 1);
        $this->const[6] = array('MCPSERVER_DOMAINS', 'chaine', 'all', 'Domaines exposés', 0, 'current', 1);
        $this->const[7] = array('MCPSERVER_COMPACT', 'chaine', '0', 'Catalogue compact', 0, 'current', 1);

        $this->const[8] = array('MCPSERVER_POLICY', 'chaine', 'observer', 'Profil maximum de l’entité', 0, 'current', 1);

        // Boxes / cronjobs : aucun
        $this->boxes = array();
        $this->cronjobs = array();

        // Permissions (creees a l'activation, supprimees a la desactivation)
        $this->rights = array();
        $r = 0;
        $this->rights[$r][0] = 500101;
        $this->rights[$r][1] = 'Acceder au serveur MCP (utiliser l API MCP)';
        $this->rights[$r][2] = 'w';
        $this->rights[$r][3] = 0;          // non accorde par defaut : l'admin coche par utilisateur
        $this->rights[$r][4] = 'use';
        $this->rights[$r][5] = '';
        $r++;

        // Menus / onglets : aucun (acces via la page de config du module)
        $this->menu = array();
        $this->tabs = array();
        // Repertoire data (sessions MCP) créé à l’activation. Les sessions expirent dans le SDK.
        $this->dirs = array("/mcpserver/temp");
    }

    /**
     * Activation : insere constantes, permissions, etc. declares ci-dessus.
     *
     * @param string $options Options
     * @return int Negatif si KO, positif si OK
     */
    public function init($options = '')
    {
        if (!is_readable(__DIR__.'/../../vendor/autoload.php') || !is_readable(__DIR__.'/../../vendor/mcp/sdk/src/Server/Server.php')
            || !is_readable(__DIR__.'/../../vendor/league/oauth2-server/src/AuthorizationServer.php')) {
            $this->error = 'Installer les dépendances Composer du module avant activation.';
            return -1;
        }
        return $this->_init(array(), $options);
    }

    /**
     * Desactivation : retire tout ce que init() a cree.
     *
     * @param string $options Options
     * @return int Negatif si KO, positif si OK
     */
    public function remove($options = '')
    {
        global $conf;
        if (getDolGlobalInt('MCPSERVER_OAUTH_ENABLED')
            && !$this->db->query('DELETE FROM '.MAIN_DB_PREFIX.'mcpserver_token WHERE entity = '.((int) $conf->entity))) {
            return -1;
        }
        return $this->_remove(array(), $options);
    }

    /** Installation à la demande, y compris pour les modules déjà activés avant la 1.6. */
    public function installOAuthTables(): void
    {
        if ($this->_load_tables('/mcpserver/sql/') <= 0) {
            throw new \RuntimeException('OAuth schema installation failed');
        }
    }
}
