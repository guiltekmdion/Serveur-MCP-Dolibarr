<?php

namespace Dolibarr\McpServer\Tools;

use Dolibarr\McpServer\Access;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Exception\ToolCallException;

final class CrmTools
{
    private function company(int $id, bool $write = false): \Societe
    {
        global $db, $conf;
        Access::party($id);
        if ($write) {
            Access::check('societe', 'creer');
        }
        $soc = new \Societe($db);
        if ($soc->fetch($id) <= 0 || (int) $soc->entity !== (int) $conf->entity) {
            throw new ToolCallException('Tiers de l’entité active requis.');
        }
        return $soc;
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'thirdparty_outstanding', description: 'Lire les encours TTC client du tiers. Devis, commandes et factures sont séparés et ne doivent pas être additionnés.')]
    public function outstanding(int $id): array
    {
        Access::check('propal', 'lire');
        Access::check('commande', 'lire');
        Access::check('facture', 'lire');
        $soc = $this->company($id);
        return ['id' => $id, 'currency' => getDolCurrency(),
            'proposals' => $soc->getOutstandingProposals()['opened'] ?? null,
            'orders' => $soc->getOutstandingOrders()['opened'] ?? null,
            'invoices' => $soc->getOutstandingBills()['opened'] ?? null];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'thirdparty_representatives', description: 'Lister les commerciaux internes affectés à un tiers.')]
    public function representatives(int $id, int $limit = 25, int $offset = 0): array
    {
        Access::check('user', 'user', 'lire');
        Access::party($id);
        return Access::rows('SELECT u.rowid AS id, u.firstname, u.lastname FROM '.MAIN_DB_PREFIX.'societe_commerciaux sc JOIN '
            .MAIN_DB_PREFIX.'user u ON u.rowid=sc.fk_user WHERE sc.fk_soc='.$id.' AND u.entity IN ('.getEntity('user').') ORDER BY u.rowid', $limit, $offset);
    }

    /** @return array<string,int> */
    #[McpTool(name: 'thirdparty_representative_set', description: 'Affecter ou retirer un commercial après accord sur le changement d’accès. Confirmer le nom du tiers et le login du commercial.')]
    public function representative(int $id, int $user_id, string $expected_name, string $expected_login, bool $assign): array
    {
        global $conf, $user;
        Access::check('societe', 'client', 'voir');
        Access::check('user', 'user', 'lire');
        $soc = $this->company($id, true);
        $agent = Access::one('SELECT login FROM '.MAIN_DB_PREFIX.'user WHERE entity='.(int) $conf->entity.' AND statut=1 AND fk_soc IS NULL AND rowid='.Access::id($user_id));
        if ($soc->name !== $expected_name || $expected_login !== $agent['login']) {
            throw new ToolCallException('Relire le tiers et le commercial.');
        }
        if (!$assign) {
            Access::check('societe', 'supprimer');
        }
        Access::transaction(fn (): int => $assign ? $soc->add_commercial($user, $user_id) : $soc->del_commercial($user, $user_id));
        return ['id' => $id, 'user_id' => $user_id];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'thirdparty_categories', description: 'Lire les catégories du tiers côté client ou fournisseur (supplier=true).')]
    public function categories(int $id, bool $supplier = false, int $limit = 25, int $offset = 0): array
    {
        Access::check('categorie', 'lire');
        Access::party($id);
        return Access::rows('SELECT c.rowid AS id, c.label FROM '.MAIN_DB_PREFIX.'categorie c JOIN '.MAIN_DB_PREFIX
            .($supplier ? 'categorie_fournisseur' : 'categorie_societe').' l ON l.fk_categorie=c.rowid WHERE l.fk_soc='.$id
            .' AND c.entity IN ('.getEntity('category').')'.Access::scope('c.fk_soc', true).' ORDER BY c.rowid', $limit, $offset);
    }

    /** @return array<string,int> */
    #[McpTool(name: 'thirdparty_category_set', description: 'Ajouter ou retirer une catégorie client ou fournisseur. Confirmer le nom du tiers et le libellé de la catégorie.')]
    public function category(int $id, int $category_id, bool $assign, string $expected_name, string $expected_label): array
    {
        global $db, $conf;
        Access::check('categorie', 'lire');
        Access::check('categorie', 'creer');
        $soc = $this->company($id, true);
        $row = Access::one('SELECT c.type FROM '.MAIN_DB_PREFIX.'categorie c WHERE c.rowid='.Access::id($category_id)
            .' AND c.entity='.(int) $conf->entity.Access::scope('c.fk_soc', true));
        require_once DOL_DOCUMENT_ROOT.'/categories/class/categorie.class.php';
        $cat = new \Categorie($db);
        $type = match ($row['type']) {
            1, '1' => 'supplier', 2, '2' => 'customer', default => throw new ToolCallException('Catégorie de tiers requise.'),
        };
        if ($cat->fetch($category_id) <= 0 || $cat->label !== $expected_label || $soc->name !== $expected_name
            || ($type === 'supplier' ? !$soc->fournisseur : !$soc->client)) {
            throw new ToolCallException('Vérifier le tiers, son type et la catégorie.');
        }
        Access::transaction(fn (): int => $assign ? $cat->add_type($soc, $type) : $cat->del_type($soc, $type));
        return ['id' => $id, 'category_id' => $category_id];
    }

    /** @return array<string,int> */
    #[McpTool(name: 'thirdparty_merge', description: 'Fusion irréversible de deux tiers par un administrateur. Confirmer explicitement les deux noms et identifiants. Le tiers remove_id sera supprimé avec transfert de ses liens.')]
    public function merge(int $keep_id, int $remove_id, string $keep_name, string $remove_name, bool $confirm = false): array
    {
        global $user;
        Access::check('societe', 'supprimer');
        Access::check('societe', 'client', 'voir');
        if (!$user->admin || !$confirm || $keep_id === $remove_id) {
            throw new ToolCallException('Confirmation explicite d’un administrateur et deux tiers distincts requises.');
        }
        $keep = $this->company($keep_id, true);
        $remove = $this->company($remove_id, true);
        if ($keep->name !== $keep_name || $remove->name !== $remove_name || $keep->mergeCompany($remove_id) < 0) {
            throw new ToolCallException('Fusion refusée. Vérifier les deux fiches avant toute nouvelle tentative.');
        }
        return ['id' => $keep_id, 'removed_id' => $remove_id];
    }
}
