<?php

namespace Dolibarr\McpServer\Tools;

use Mcp\Server\Exception\ToolCallException;
use Dolibarr\McpServer\Access;
use Mcp\Server\Capability\Attribute\McpTool;

final class ReferenceTools
{
    /** @return array<string,mixed> */
    #[McpTool(name: 'category_list', description: 'Lister les catégories et leur parent. Types usuels 0 produit, 1 fournisseur, 2 client, 3 adhérent.')]
    public function categories(?int $type = null, ?string $query = null, int $limit = 25, int $offset = 0): array
    {
        Access::check('categorie', 'lire');
        $sql = 'SELECT c.rowid AS id, c.label, c.type, c.fk_parent AS parent_id, c.color'
            .' FROM '.MAIN_DB_PREFIX.'categorie c WHERE c.entity IN ('.getEntity('category').')'.Access::scope('c.fk_soc', true);
        if ($type !== null) {
            $sql .= ' AND c.type = '.$type;
        }
        if ($query !== null) {
            $sql .= ' AND c.label LIKE '.Access::like($query);
        }
        return Access::rows($sql.' ORDER BY c.type, c.label, c.rowid', $limit, $offset);
    }

    private function memberScope(): string
    {
        Access::check('adherent', 'lire');
        return ' FROM '.MAIN_DB_PREFIX.'adherent m WHERE m.entity IN ('.getEntity('adherent').')'.Access::scope('m.fk_soc', true);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'member_list', description: 'Rechercher des adhérents par référence, nom, société ou courriel exact (email). Statut 1 validé, 0 résilié, -1 brouillon, -2 exclu.')]
    public function members(?string $query = null, ?int $status = null, int $limit = 25, int $offset = 0, ?string $email = null): array
    {
        global $db;
        $sql = 'SELECT m.rowid AS id, m.ref, m.firstname, m.lastname, m.societe AS company,'
            .' m.statut AS status, m.datefin AS valid_until'.$this->memberScope();
        if ($email !== null) {
            $sql .= " AND LOWER(m.email) = LOWER('".$db->escape(Access::email($email))."')";
        }
        if ($status !== null) {
            $sql .= ' AND m.statut = '.$status;
        }
        if ($query !== null) {
            $like = Access::like($query);
            $sql .= ' AND (m.ref LIKE '.$like.' OR m.firstname LIKE '.$like.' OR m.lastname LIKE '.$like.' OR m.societe LIKE '.$like.')';
        }
        return Access::rows($sql.' ORDER BY m.rowid DESC', $limit, $offset);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'member_get', description: 'Fiche adhérent, statut et fin de validité. Dernière cotisation si le droit de lecture des cotisations est accordé.')]
    public function member(int $id): array
    {
        global $user;
        $member = Access::one('SELECT m.rowid AS id, m.ref, m.firstname, m.lastname, m.societe AS company,'
            .' m.fk_soc AS thirdparty_id, m.fk_adherent_type AS member_type_id, m.email, m.statut AS status, m.datefin AS valid_until'
            .$this->memberScope().' AND m.rowid = '.Access::id($id));
        if ($user->hasRight('adherent', 'cotisation', 'lire')) {
            $member['latest_subscription'] = $this->subscriptions($id, 1)['rows'][0] ?? null;
        }
        return $member;
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'subscription_get', description: 'Lire une cotisation par identifiant, avec son adhérent, la période incluse et son montant.')]
    public function subscription(int $id): array
    {
        Access::check('adherent', 'cotisation', 'lire');
        return Access::one('SELECT s.rowid AS id, s.fk_adherent AS member_id, s.fk_type AS member_type_id,'
            .' s.dateadh AS starts_at, s.datef AS ends_at, s.subscription AS amount FROM '.MAIN_DB_PREFIX.'subscription s'
            .' WHERE s.rowid = '.Access::id($id).' AND EXISTS (SELECT 1'.$this->memberScope().' AND m.rowid = s.fk_adherent)');
    }

    /** @return array{count:int,rows:list<array<string,mixed>>} */
    #[McpTool(name: 'subscription_list', description: 'Consulter les cotisations d’un adhérent par date de début décroissante.')]
    public function subscriptions(int $member_id, int $limit = 25, int $offset = 0): array
    {
        Access::check('adherent', 'cotisation', 'lire');
        $sql = 'SELECT s.rowid AS id, s.dateadh AS starts_at, s.datef AS ends_at, s.subscription AS amount'
            .' FROM '.MAIN_DB_PREFIX.'subscription s WHERE s.fk_adherent = '.Access::id($member_id)
            .' AND EXISTS (SELECT 1'.$this->memberScope().' AND m.rowid = s.fk_adherent)'
            .' ORDER BY s.dateadh DESC, s.rowid DESC';
        return Access::rows($sql, $limit, $offset);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'holiday_list', description: 'Mes demandes de congés ou celles en attente de ma décision avec to_approve=true. Période inclusive AAAA-MM-JJ. Utiliser holiday_get pour le décompte actualisé.')]
    public function holidays(?string $from = null, ?string $to = null, int $limit = 25, int $offset = 0, bool $to_approve = false): array
    {
        $sql = 'SELECT h.rowid AS id, h.ref, h.date_debut AS start_date, h.date_fin AS end_date, h.halfday,'
            .' h.fk_user AS user_id, h.fk_validator AS approver_id, h.fk_type AS type_id, h.nb_open_day AS days, h.statut AS status FROM '.MAIN_DB_PREFIX.'holiday h'
            .' WHERE h.entity IN ('.getEntity('holiday').')'.PeopleTools::scope(true, $to_approve);
        if ($from !== null && $to !== null && $from > $to) {
            throw new ToolCallException('Période inversée.');
        }
        if ($from !== null) {
            Access::date($from);
            $sql .= " AND h.date_fin >= '".$from."'";
        }
        if ($to !== null) {
            Access::date($to);
            $sql .= " AND h.date_debut <= '".$to."'";
        }
        return Access::rows($sql.' ORDER BY h.date_debut DESC, h.rowid DESC', $limit, $offset);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'currency_list', description: 'Lister les devises configurées et le dernier taux enregistré dans Dolibarr avec sa date de synchronisation.')]
    public function currencies(int $limit = 25, int $offset = 0): array
    {
        $prefix = MAIN_DB_PREFIX;
        Access::check('multicurrency', 'currency', 'read');
        $sql = 'SELECT c.rowid AS id, c.code, c.name, r.rate, r.rate_direct, r.date_sync'
            .' FROM '.$prefix.'multicurrency c LEFT JOIN '.$prefix.'multicurrency_rate r ON r.rowid = ('
            .'SELECT mr.rowid FROM '.$prefix.'multicurrency_rate mr WHERE mr.fk_multicurrency = c.rowid'
            .' AND mr.entity = c.entity AND mr.date_sync IS NOT NULL ORDER BY mr.date_sync DESC, mr.rowid DESC LIMIT 1)'
            .' WHERE c.entity IN ('.getEntity('multicurrency').') ORDER BY c.code, c.rowid';
        return Access::rows($sql, $limit, $offset);
    }
}
