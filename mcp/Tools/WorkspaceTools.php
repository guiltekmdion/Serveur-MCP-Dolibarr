<?php

namespace Dolibarr\McpServer\Tools;

use Mcp\Server\Exception\ToolCallException;
use Dolibarr\McpServer\Access;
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
            'read_only' => !empty($user->socid) || (bool) getDolGlobalString('MCPSERVER_READONLY', '1'),
            'email_enabled' => empty($user->socid) && !getDolGlobalString('MCPSERVER_READONLY', '1') && (bool) getDolGlobalString('MCPSERVER_ALLOW_EMAIL') && !getDolGlobalString('MAIN_DISABLE_ALL_MAILS'),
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

    /** @return array<string,mixed> */
    #[McpTool(name: 'document_list', description: 'Lister les fichiers associés à une vente (kind = proposal, order ou invoice). Métadonnées uniquement.')]
    public function documents(string $kind, int $id, int $limit = 25, int $offset = 0): array
    {
        global $user;
        $module = match ($kind) {
            'proposal' => 'propal',
            'order' => 'commande',
            'invoice' => 'facture',
            default => throw new ToolCallException('Type de vente inconnu.'),
        };
        Access::check($module, 'lire');
        if ($limit < 1 || $limit > 100 || $offset < 0) {
            throw new ToolCallException('Pagination invalide.');
        }
        require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';
        require_once DOL_DOCUMENT_ROOT.'/core/lib/security.lib.php';
        $object = fetchObjectByElement(Access::id($id), $module);
        if (!($object instanceof \Facture || $object instanceof \Commande || $object instanceof \Propal) || (int) $object->id !== $id ||
            !in_array((int) $object->entity, array_map('intval', explode(',', getEntity($module))), true) ||
            !checkUserAccessToObject($user, [$module], $object, $object->table_element)) {
            throw new ToolCallException('Document inaccessible.');
        }
        Access::party((int) $object->socid);
        $root = getMultidirOutput($object);
        $dir = getMultidirOutput($object, '', 1);
        if (!$root || !$dir || str_starts_with($root, 'error-') || $dir === $root || is_link($dir)) {
            throw new ToolCallException('Répertoire indisponible.');
        }
        $rows = [];
        if (is_dir($dir)) {
            if (!realpath($root) || dirname((string) realpath($dir)) !== realpath($root)) {
                throw new ToolCallException('Répertoire inaccessible.');
            }
            foreach (scandir($dir) ?: [] as $name) {
                $path = $dir.'/'.$name;
                if ($name[0] === '.' || is_link($path) || !is_file($path) || preg_match('/(\.meta|\.noexe|\.tmp|~)$/i', $name)) {
                    continue;
                }
                if ($offset-- > 0) {
                    continue;
                }
                $rows[] = ['name' => $name, 'bytes' => filesize($path), 'modified_at' => filemtime($path)];
                if (count($rows) === $limit) {
                    break;
                }
            }
        }
        return ['count' => count($rows), 'rows' => $rows];
    }

    /** @return array{ref:string,to:string,subject:string,body:string} */
    #[McpTool(name: 'proposal_reminder_preview', description: 'Préparer une relance sans envoi pour un devis validé en attente de réponse.')]
    public function preview(int $id): array
    {
        Access::check('propal', 'lire');
        $row = Access::one("SELECT p.ref, p.fk_soc, s.email FROM ".MAIN_DB_PREFIX."propal p"
            ." JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = p.fk_soc"
            ." WHERE p.rowid = ".Access::id($id)." AND p.fk_statut = 1 AND p.entity IN (".getEntity('propal').")"
            .Access::scope('p.fk_soc'));
        if (!is_string($row['ref']) || !is_numeric($row['fk_soc']) || !is_string($row['email'])) {
            throw new ToolCallException('Vérifier le devis et l’adresse du tiers.');
        }
        Access::party((int) $row['fk_soc']);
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
        if ($mail->error || $mail->sendfile() !== true) {
            throw new ToolCallException('Envoi non confirmé. Vérifier le journal avant toute nouvelle tentative.');
        }
        dol_syslog('MCP proposal_reminder_send user='.(int) $user->id.' proposal='.$id, LOG_INFO);
        return ['id' => $id, 'sent' => true];
    }
}
