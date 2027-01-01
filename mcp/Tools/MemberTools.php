<?php

namespace Dolibarr\McpServer\Tools;

use Dolibarr\McpServer\Access;
use Dolibarr\McpServer\Limits;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Exception\ToolCallException;

final class MemberTools
{
    /** @return array{count:int,rows:list<array<string,mixed>>} */
    #[McpTool(name: 'member_type_list', description: 'Lister les types d’adhésion actifs, nature (phy personne, mor organisme, vide les deux), durée et conditions de cotisation.')]
    public function types(int $limit = 25, int $offset = 0, ?int $id = null): array
    {
        Access::check('adherent', 'lire');
        $sql = 'SELECT rowid AS id, libelle AS label, morphy AS nature, duration, subscription, amount, minimumamount, caneditamount'
            .' FROM '.MAIN_DB_PREFIX.'adherent_type WHERE statut = 1 AND entity IN ('.getEntity('member_type').')'
            .($id === null ? '' : ' AND rowid = '.Access::id($id)).' ORDER BY rowid';
        return Access::rows($sql, $limit, $offset);
    }

    /** @return array<string,mixed> */
    private function type(int $id): array
    {
        return $this->types(id: $id)['rows'][0] ?? throw new ToolCallException('Type d’adhésion indisponible.');
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'member_create', description: 'Créer un adhérent brouillon sans créer d’utilisateur. Indiquer un type actif, un courriel unique et soit prénom et nom, soit société. Si Dolibarr exige des identifiants, utiliser sa fiche.')]
    public function create(int $member_type_id, string $email, ?string $firstname = null, ?string $lastname = null, ?string $company = null): array
    {
        global $db, $user;
        Access::check('adherent', 'creer');
        $type = $this->type($member_type_id);
        $nature = $company === null ? 'phy' : 'mor';
        if ((!empty($type['nature']) && $type['nature'] !== $nature)
            || ($company === null ? ($firstname === null || $lastname === null) : ($firstname !== null || $lastname !== null))
            || !getDolGlobalString('ADHERENT_LOGIN_NOT_REQUIRED')) {
            throw new ToolCallException('Vérifier le type, les champs d’identité et les règles de connexion dans Dolibarr.');
        }
        require_once DOL_DOCUMENT_ROOT.'/adherents/class/adherent.class.php';
        $member = new \Adherent($db);
        $member->typeid = $member_type_id;
        $member->morphy = $nature;
        $member->email = Access::email(Access::text($email, 128));
        $member->firstname = $firstname === null ? '' : Access::text($firstname, 50);
        $member->lastname = $lastname === null ? '' : Access::text($lastname, 50);
        $member->societe = $company === null ? '' : Access::text($company, 100);
        $id = Access::transaction(function () use ($member, $db, $user): int {
            $sql = 'SELECT rowid FROM '.MAIN_DB_PREFIX.'adherent WHERE entity IN ('.getEntity('adherent').')'
                ." AND LOWER(email) = LOWER('".$db->escape($member->email)."')";
            if (Access::rows($sql, 1, forUpdate: true)['count'] || $member->create($user) <= 0
                || $member->fetch((int) $member->id) <= 0 || (int) $member->status !== \Adherent::STATUS_DRAFT) {
                throw new ToolCallException('Création refusée. Vérifier les doublons et le paramétrage des adhérents.');
            }
            return (int) $member->id;
        });
        return (new ReferenceTools())->member($id);
    }

    private function lock(int $id, string $expectedRef, int $status): \Adherent
    {
        global $db, $conf;
        Access::check('adherent', 'lire');
        require_once DOL_DOCUMENT_ROOT.'/adherents/class/adherent.class.php';
        $member = new \Adherent($db);
        $sql = 'SELECT rowid FROM '.MAIN_DB_PREFIX.'adherent WHERE rowid = '.Access::id($id)
            .' AND entity = '.(int) $conf->entity.Access::scope('fk_soc', true);
        if (!Access::rows($sql, 1, forUpdate: true)['count'] || $member->fetch($id) <= 0 || !$expectedRef
            || $member->ref !== $expectedRef || (int) $member->status !== $status) {
            throw new ToolCallException('Relire la référence et le statut de l’adhérent.');
        }
        return $member;
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'member_status', description: 'Après accord explicite, valider un adhérent brouillon (validate) ou résilier une adhésion validée sans compte utilisateur lié (resiliate). Confirmer la référence exacte.')]
    public function status(int $id, string $expected_ref, string $action): array
    {
        if (!in_array($action, ['validate', 'resiliate'], true)) {
            throw new ToolCallException('Action inconnue.');
        }
        $validate = $action === 'validate';
        Access::check('adherent', $validate ? 'creer' : 'supprimer');
        Access::transaction(function () use ($id, $expected_ref, $validate): int {
            global $user;
            require_once DOL_DOCUMENT_ROOT.'/adherents/class/adherent.class.php';
            $member = $this->lock($id, $expected_ref, $validate ? \Adherent::STATUS_DRAFT : \Adherent::STATUS_VALIDATED);
            if ($validate) {
                $this->type((int) $member->typeid);
            }
            $target = $validate ? \Adherent::STATUS_VALIDATED : \Adherent::STATUS_RESILIATED;
            if ($member->user_id || ($validate ? $member->validate($user) : $member->resiliate($user)) <= 0
                || $member->fetch($id) <= 0 || (int) $member->status !== $target) {
                throw new ToolCallException('Changement refusé. Vérifier les comptes liés dans Dolibarr.');
            }
            return $id;
        });
        return (new ReferenceTools())->member($id);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'subscription_create', description: 'Enregistrer la cotisation d’un adhérent validé sans mouvement bancaire ni facture. Confirmer référence, montant et période incluse AAAA-MM-JJ. Ne pas répéter l’encaissement.')]
    public function subscribe(int $member_id, string $expected_ref, string $start_date, string $end_date, float $amount): array
    {
        Access::check('adherent', 'cotisation', 'lire');
        Access::check('adherent', 'cotisation', 'creer');
        require_once DOL_DOCUMENT_ROOT.'/adherents/class/subscription.class.php';
        require_once DOL_DOCUMENT_ROOT.'/adherents/class/adherent.class.php';
        require_once DOL_DOCUMENT_ROOT.'/core/lib/date.lib.php';
        $start = dol_get_first_hour(Access::date($start_date));
        $end = dol_get_first_hour(Access::date($end_date));
        if ($end <= $start || !is_finite($amount) || $amount <= 0 || (float) price2num($amount, 'MT') !== $amount) {
            throw new ToolCallException('Vérifier la période et le montant positif en devise de la société.');
        }
        $id = Access::transaction(function () use ($member_id, $expected_ref, $start_date, $end_date, $start, $end, $amount): int {
            global $db, $user;
            $member = $this->lock($member_id, $expected_ref, \Adherent::STATUS_VALIDATED);
            $type = $this->type((int) $member->typeid);
            $duration = $type['duration'] ?: '1y';
            if (!$type['subscription'] || (!empty($type['amount']) && !$type['caneditamount'] && $type['amount'] != $amount)
                || (is_numeric($type['minimumamount']) && $amount < (float) $type['minimumamount'])
                || !is_string($duration) || !preg_match('/^([1-9][0-9]*)([dmy])$/D', $duration, $period)
                || $end < dol_time_plus_duree(dol_time_plus_duree($start, (int) $period[1], $period[2]), -1, 'd')
                || Access::rows('SELECT rowid FROM '.MAIN_DB_PREFIX.'subscription WHERE fk_adherent = '.$member_id
                    ." AND (datef IS NULL OR datef >= '".$start_date."')", 1, forUpdate: true)['count']) {
                throw new ToolCallException('Vérifier les cotisations existantes, le tarif et la durée du type d’adhésion.');
            }
            Limits::payment($amount);
            $sub = new \Subscription($db);
            $sub->fk_adherent = $member_id;
            $sub->dateh = $start;
            $sub->datef = $end;
            $sub->amount = $amount;
            $id = $sub->create($user);
            if ($id <= 0 || $member->fetch($member_id) <= 0 || dol_print_date($member->datefin, '%Y-%m-%d') !== $end_date
                || $sub->fetch($id) <= 0 || (float) $sub->amount !== $amount) {
                throw new ToolCallException('Enregistrement de la cotisation non confirmé.');
            }
            return $id;
        });
        return ['id' => $id, 'member_id' => $member_id, 'amount' => $amount, 'valid_until' => $end_date];
    }
}
