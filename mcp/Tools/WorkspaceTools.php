<?php

namespace Dolibarr\McpServer\Tools;

use Mcp\Server\Exception\ToolCallException;
use Dolibarr\McpServer\Access;
use Dolibarr\McpServer\ToolRegistry;
use Dolibarr\McpServer\Policy;
use Dolibarr\McpServer\WriteGuard;
use Mcp\Server\Capability\Attribute\McpTool;

final class WorkspaceTools
{
    /** @return array<string,mixed> */
    #[McpTool(name: 'server_info', description: 'Identifier Dolibarr, l’entité, mon utilisateur et la politique d’écriture du module.')]
    public function info(): array
    {
        global $user, $conf;
        return [
            'dolibarr' => DOL_VERSION,
            'module' => Access::VERSION,
            'entity' => (int) $conf->entity,
            'user_id' => (int) $user->id,
            'currency' => getDolCurrency(),
            'sales_strict' => getDolGlobalString('MCPSERVER_STRICT_SALES') === '1',
            'compact' => ToolRegistry::compact(),
            'read_only' => !ToolRegistry::writable(),
            'profiles' => array_map(Policy::label(...), Policy::profiles()),
            'download_enabled' => ToolRegistry::available('document_download'),
            'upload_enabled' => ToolRegistry::available('document_attach'),
            'email_enabled' => ToolRegistry::available('proposal_reminder_send') || ToolRegistry::available('contract_email_send'),
            'contract_email_enabled' => ToolRegistry::available('contract_email_send'),
        ];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'user_list', description: 'Rechercher des utilisateurs internes actifs par nom ou identifiant de connexion.')]
    public function users(?string $query = null, int $limit = 25, int $offset = 0): array
    {
        Access::check('user', 'user', 'lire');
        $sql = "SELECT rowid AS id, login, firstname, lastname FROM ".MAIN_DB_PREFIX."user"
            ." WHERE entity IN (".getEntity('user').") AND statut = 1 AND (fk_soc IS NULL OR fk_soc = 0)";
        if ($query !== null) {
            $like = Access::like($query);
            $sql .= " AND (login LIKE $like OR firstname LIKE $like OR lastname LIKE $like)";
        }
        return Access::rows($sql." ORDER BY lastname, rowid", $limit, $offset);
    }

    /** @return array{count:int,rows:list<array<string,mixed>>} */
    #[McpTool(name: 'accounting_entry_list', description: 'Consulter les lignes du grand livre de l’entité active par période incluse AAAA-MM-JJ, journal, compte ou pièce. Aucun marquage d’export.')]
    public function ledger(string $from, string $to, ?string $journal = null, ?string $account = null, ?int $piece = null, int $limit = 25, int $offset = 0): array
    {
        global $db, $conf;
        Access::check('accounting', 'mouvements', 'lire');
        if (Access::date($from) > Access::date($to)) {
            throw new ToolCallException('Période inversée.');
        }
        $sql = 'SELECT rowid AS id, piece_num, doc_date, doc_type, doc_ref, code_journal, numero_compte,'
            .' label_operation, debit, credit, lettering_code, date_validated, date_export'
            .' FROM '.MAIN_DB_PREFIX.'accounting_bookkeeping WHERE entity = '.(int) $conf->entity
            ." AND doc_date BETWEEN '$from' AND '$to'";
        if ($journal !== null) {
            $sql .= " AND code_journal = '".$db->escape(Access::text($journal, 32))."'";
        }
        if ($account !== null) {
            $sql .= " AND numero_compte = '".$db->escape(Access::text($account, 32))."'";
        }
        if ($piece !== null) {
            $sql .= ' AND piece_num = '.Access::id($piece);
        }
        return Access::rows($sql.' ORDER BY doc_date, piece_num, rowid', $limit, $offset);
    }

    /** @return array{ref:string,to:string,subject:string,body:string} */
    #[McpTool(name: 'proposal_reminder_preview', description: 'Préparer une relance sans envoi pour un devis validé en attente de réponse.')]
    public function preview(int $id): array
    {
        Access::check('propal', 'lire');
        $row = Access::one("SELECT p.ref, p.fk_soc, p.fin_validite, s.email FROM ".MAIN_DB_PREFIX."propal p"
            ." JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = p.fk_soc"
            ." WHERE p.rowid = ".Access::id($id)." AND p.fk_statut = 1 AND p.entity IN (".getEntity('propal').")"
            .Access::scope('p.fk_soc'));
        if (!is_string($row['ref']) || !is_numeric($row['fk_soc']) || !is_string($row['email'])) {
            throw new ToolCallException('Vérifier le devis et l’adresse du tiers.');
        }
        Access::party((int) $row['fk_soc']);
        if (is_string($row['fin_validite']) && substr($row['fin_validite'], 0, 10) < dol_print_date(dol_now(), '%Y-%m-%d')) {
            throw new ToolCallException('Devis expiré. Vérifier la validité de l’offre avant de relancer le client.');
        }
        $ref = Access::text($row['ref']);
        if (preg_match('/[\r\n]/', $ref)) {
            throw new ToolCallException('Référence invalide.');
        }
        return ['ref' => $ref, 'to' => Access::email($row['email']), 'subject' => 'Suivi du devis '.$ref,
            'body' => "Bonjour,\n\nAvez-vous pu prendre connaissance de notre devis ".$ref." ?\nNous restons à votre disposition pour répondre à vos questions.\n\nCordialement,"];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'proposal_reminder_send', description: 'Envoyer le texte de la prévisualisation uniquement après accord humain explicite sur le devis et le destinataire. Ne pas réessayer automatiquement.')]
    public function send(int $id, string $confirm_ref, string $confirm_email): array
    {
        global $user;
        Access::check('propal', 'creer');
        if (getDolGlobalString('MAIN_USE_ADVANCED_PERMS')) {
            Access::check('propal', 'propal_advance', 'send');
        }
        if (!getDolGlobalString('MCPSERVER_ALLOW_EMAIL') || getDolGlobalString('MAIN_DISABLE_ALL_MAILS')) {
            throw new ToolCallException('Envoi par MCP désactivé.');
        }
        $preview = $this->preview($id);
        if ($preview['ref'] !== $confirm_ref || $preview['to'] !== $confirm_email) {
            throw new ToolCallException('Le devis ou son destinataire a changé.');
        }
        require_once DOL_DOCUMENT_ROOT.'/core/class/CMailFile.class.php';
        $mail = new \CMailFile($preview['subject'], $preview['to'], Access::email($user->email), $preview['body']);
        if ($mail->error) {
            throw new ToolCallException('Préparation de la relance impossible.');
        }
        WriteGuard::reminder($id);
        if ($mail->sendfile() !== true) {
            throw new ToolCallException('Envoi non confirmé. Vérifier le journal avant toute nouvelle tentative.');
        }
        dol_syslog('MCP proposal_reminder_send user='.(int) $user->id.' proposal='.$id, LOG_INFO);
        return ['id' => $id, 'sent' => true];
    }
}
