<?php

namespace Dolibarr\McpServer\Tools;

use Dolibarr\McpServer\Access;
use Dolibarr\McpServer\Limits;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Exception\ToolCallException;

final class PeopleTools
{
    /** Deux périmètres séparés, même pour les administrateurs. */
    public static function scope(bool $holiday, bool $pending): string
    {
        global $user;
        $module = $holiday ? 'holiday' : 'expensereport';
        Access::check($module, $holiday ? ($user->hasRight('holiday', 'read') ? 'read' : 'readall') : 'lire');
        $me = Access::id((int) $user->id);
        $owner = $holiday ? 'fk_user' : 'fk_user_author';
        if (!$pending) {
            return ' AND '.$owner.' = '.$me;
        }
        if (!Access::can($module, 'approve')) {
            throw new ToolCallException('Accès aux demandes en attente refusé.');
        }
        $sql = $holiday ? ' AND statut = 2 AND fk_validator = ' : ' AND fk_statut = 2 AND fk_user_validator = ';
        $sql .= $me.' AND '.$owner.' <> '.$me.' AND COALESCE(fk_user_valid,0) <> '.$me
            .' AND COALESCE('.($holiday ? 'fk_user_create' : 'fk_user_creat').',0) <> '.$me;
        if ($holiday && getDolGlobalString('HOLIDAY_CAN_APPROVE_ONLY_THE_SUBORDINATES')) {
            $children = array_map('intval', $user->getAllChildIds());
            $sql .= ' AND fk_user IN ('.implode(',', $children ?: [0]).')';
        }
        return $sql;
    }

    private function approver(\Holiday|\ExpenseReport $doc, int $id): void
    {
        global $db, $user, $conf;
        $leave = $doc instanceof \Holiday;
        $module = $leave ? 'holiday' : 'expensereport';
        $allowed = $leave ? $doc->fetch_users_approver_holiday() : $doc->fetch_users_approver_expensereport();
        $reviewer = new \User($db);
        if ($id === (int) $user->id || !is_array($allowed) || !in_array(Access::id($id), $allowed)
            || $reviewer->fetch($id) <= 0 || !$reviewer->status || $reviewer->socid
            || !in_array((int) $reviewer->entity, [0, (int) $conf->entity], true)) {
            throw new ToolCallException('Désigner un autre utilisateur interne actif habilité à approuver.');
        }
        $reviewer->loadRights($module);
        if (!$reviewer->hasRight($module, 'approve') || ($leave && getDolGlobalString('HOLIDAY_CAN_APPROVE_ONLY_THE_SUBORDINATES')
            && !in_array($user->id, $reviewer->getAllChildIds()))) {
            throw new ToolCallException('Cet approbateur ne peut pas traiter la demande.');
        }
        if (!$leave && getDolGlobalString('EXPENSEREPORT_DEFAULT_VALIDATOR_UNCHANGEABLE')) {
            $fixed = getDolGlobalInt('EXPENSEREPORT_DEFAULT_VALIDATOR') ?: ($user->fk_user_expense_validator ?: $user->fk_user);
            if ($fixed && $id !== (int) $fixed) {
                throw new ToolCallException('Respecter l’approbateur imposé par Dolibarr.');
            }
        }
    }

    private function lock(bool $leave, int $id, bool $pending): void
    {
        global $conf;
        $table = $leave ? 'holiday' : 'expensereport';
        $sql = 'SELECT rowid FROM '.MAIN_DB_PREFIX.$table.' WHERE rowid = '.Access::id($id)
            .' AND entity = '.(int) $conf->entity.self::scope($leave, $pending);
        if (!Access::rows($sql, 1, forUpdate: true)['count']) {
            throw new ToolCallException('Demande introuvable ou action refusée.');
        }
    }

    private function holiday(): \Holiday
    {
        global $db;
        if (!function_exists('easter_days')) {
            throw new ToolCallException('Le calcul des jours ouvrés requiert l’extension PHP calendar.');
        }
        require_once DOL_DOCUMENT_ROOT.'/holiday/class/holiday.class.php';
        require_once DOL_DOCUMENT_ROOT.'/core/lib/date.lib.php';
        return new \Holiday($db);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'holiday_type_list', description: 'Consulter les types de congés actifs et mon solde par type. Un solde nul ou absent ne vaut pas autorisation.')]
    public function types(int $limit = 25, int $offset = 0): array
    {
        global $user, $mysoc;
        Access::check('holiday', $user->hasRight('holiday', 'read') ? 'read' : 'readall');
        $sql = 'SELECT t.rowid AS id, t.code, t.label, t.affect, t.block_if_negative, t.delay, s.nb_holiday AS balance'
            .' FROM '.MAIN_DB_PREFIX.'c_holiday_types t LEFT JOIN '.MAIN_DB_PREFIX.'holiday_users s'
            .' ON s.fk_type = t.rowid AND s.fk_user = '.(int) $user->id
            .' WHERE t.active = 1 AND t.entity IN (0,'.getEntity('c_holiday_types').')'
            .' AND (t.fk_country IS NULL OR t.fk_country = '.(int) $mysoc->country_id.') ORDER BY t.sortorder, t.rowid';
        return Access::rows($sql, $limit, $offset);
    }

    private function days(\Holiday $leave): float
    {
        global $db;
        $owner = new \User($db);
        if ($owner->fetch((int) $leave->fk_user) <= 0) {
            throw new ToolCallException('Demandeur introuvable.');
        }
        $days = num_open_day((int) $leave->date_debut_gmt, (int) $leave->date_fin_gmt, 0, 1, (int) $leave->halfday,
            (int) $owner->country_id, (int) $owner->id);
        if (!is_numeric($days) || (float) $days < 0.5) {
            throw new ToolCallException('La période doit inclure au moins une demi-journée ouvrée.');
        }
        return (float) $days;
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'holiday_get', description: 'Lire ma demande de congés avec jours ouvrés recalculés, ou une demande en attente de ma décision avec to_approve=true. Statut 1 brouillon, 2 soumis, 3 approuvé, 4 annulé, 5 refusé.')]
    public function get(int $id, bool $to_approve = false): array
    {
        $row = Access::one('SELECT rowid AS id, ref, fk_type AS type_id, fk_user AS user_id, fk_validator AS approver_id,'
            .' date_debut AS start_date, date_fin AS end_date, halfday, statut AS status, description, detail_refuse AS refusal_reason'
            .' FROM '.MAIN_DB_PREFIX.'holiday WHERE rowid = '.Access::id($id)
            .' AND entity IN ('.getEntity('holiday').')'.self::scope(true, $to_approve));
        $leave = $this->holiday();
        if ($leave->fetch($id) <= 0) {
            throw new ToolCallException('Demande indisponible.');
        }
        return $row + ['days' => $this->days($leave)];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'holiday_create', description: 'Créer ma demande de congés brouillon. Dates incluses AAAA-MM-JJ, type_id actif, approbateur distinct. halfday vaut 0 (jours entiers), -1 (début après-midi), 1 (fin matin), 2 (les deux).')]
    public function create(int $type_id, int $approver_id, string $start_date, string $end_date, int $halfday = 0, ?string $description = null): array
    {
        global $user;
        Access::check('holiday', 'write');
        $leave = $this->holiday();
        $begin = dol_get_first_hour(Access::date($start_date));
        $end = dol_get_first_hour(Access::date($end_date));
        if ($end < $begin || ($end === $begin && $halfday === 2) || $halfday < -1 || $halfday > 2) {
            throw new ToolCallException('Dates ou demi-journées incohérentes.');
        }
        $this->approver($leave, $approver_id);
        $id = Access::transaction(function () use ($user, $leave, $approver_id, $type_id, $begin, $end, $halfday, $description): int {
            if (!isset($leave->getTypes(1)[$type_id])) {
                throw new ToolCallException('Type de congé indisponible pour la société.');
            }
            Access::rows('SELECT rowid FROM '.MAIN_DB_PREFIX.'user WHERE rowid = '.(int) $user->id, 1, forUpdate: true);
            if (!$leave->verifDateHolidayCP((int) $user->id, $begin, $end, $halfday)) {
                throw new ToolCallException('Chevauchement avec des congés existants.');
            }
            $leave->fk_user = (int) $user->id;
            $leave->fk_validator = $approver_id;
            $leave->fk_type = $type_id;
            $leave->date_debut = $begin;
            $leave->date_fin = $end;
            $leave->halfday = $halfday;
            $leave->description = $description === null ? '' : Access::text($description, 500);
            $result = $leave->create($user);
            if ($result <= 0 || $leave->fetch((int) $leave->id) <= 0 || (int) $leave->status !== \Holiday::STATUS_DRAFT) {
                throw new ToolCallException('Création de la demande refusée.');
            }
            $this->days($leave);
            return (int) $leave->id;
        });
        return $this->get($id);
    }

    private function decision(string $action, ?string $reason): bool
    {
        if (!in_array($action, ['submit', 'cancel', 'approve', 'refuse', 'reopen'], true)
            || (($action === 'refuse') !== ($reason !== null))) {
            throw new ToolCallException('Vérifier l’action. Le motif est obligatoire et réservé au refus.');
        }
        return $action === 'approve' || $action === 'refuse';
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'holiday_status', description: 'Après accord explicite, soumettre (submit) mon brouillon de congés, annuler (cancel) ma demande en attente ou remettre une demande annulée en attente (reopen). L’approbateur désigné peut approuver (approve) ou refuser (refuse avec reason). Confirmer la référence et les jours relus avec holiday_get.')]
    public function leaveStatus(int $id, string $action, string $expected_ref, float $expected_days, ?string $reason = null): array
    {
        $pending = $this->decision($action, $reason);
        Access::check('holiday', $pending ? 'approve' : 'write');
        $leave = $this->holiday();
        Access::transaction(function () use ($id, $action, $pending, $leave, $expected_ref, $expected_days, $reason): int {
            global $user;
            $this->lock(true, $id, $pending);
            $before = match ($action) {
                'submit' => \Holiday::STATUS_DRAFT,
                'reopen' => \Holiday::STATUS_CANCELED,
                default => \Holiday::STATUS_VALIDATED,
            };
            if ($leave->fetch($id) <= 0 || $leave->ref !== $expected_ref || !$expected_ref
                || (int) $leave->status !== $before || $expected_days !== $this->days($leave)) {
                throw new ToolCallException('Vérifier la référence, le statut et les jours ouvrés.');
            }
            if ($action === 'submit' || $action === 'reopen') {
                $halfday = (int) $leave->halfday;
                if ($halfday < -1 || $halfday > 2 || !isset($leave->getTypes(1)[$leave->fk_type]) || ($action === 'reopen' && ($leave->fk_user_approve
                    || !$leave->verifDateHolidayCP((int) $leave->fk_user, (int) $leave->date_debut, (int) $leave->date_fin, $halfday)))) {
                    throw new ToolCallException('Vérifier le type, les chevauchements et les approbations antérieures.');
                }
                $this->approver($leave, (int) $leave->fk_validator);
                $target = \Holiday::STATUS_VALIDATED;
                $leave->status = $target;
                $result = $leave->validate($user);
            } elseif ($action === 'approve') {
                $target = \Holiday::STATUS_APPROVED;
                $result = $this->approveLeave($leave, $expected_days);
            } else {
                if ($action === 'refuse') {
                    $target = \Holiday::STATUS_REFUSED;
                    $leave->date_refuse = dol_now();
                    $leave->fk_user_refuse = (int) $user->id;
                    $leave->detail_refuse = Access::text((string) $reason, 255);
                } else {
                    $target = \Holiday::STATUS_CANCELED;
                    $leave->date_cancel = dol_now();
                    $leave->fk_user_cancel = (int) $user->id;
                }
                $leave->status = $target;
                $result = $leave->update($user);
            }
            if ($result <= 0 || $leave->fetch($id) <= 0 || !$leave->ref || (int) $leave->status !== $target) {
                throw new ToolCallException('Changement de statut des congés non confirmé.');
            }
            return $id;
        });
        return ['id' => $id, 'ref' => $leave->ref, 'status' => (int) $leave->status, 'days' => $expected_days];
    }

    /** Comme la fiche congés, l’approbation et le journal des soldes sont deux actions distinctes. */
    private function approveLeave(\Holiday $leave, float $days): int
    {
        global $user, $langs;
        $langs->load('holiday');
        $owner = (int) $leave->fk_user;
        $type = (int) $leave->fk_type;
        Access::rows('SELECT rowid FROM '.MAIN_DB_PREFIX.'user WHERE rowid = '.$owner, 1, forUpdate: true);
        $balance = Access::rows('SELECT nb_holiday FROM '.MAIN_DB_PREFIX.'holiday_users WHERE fk_user = '.$owner
            .' AND fk_type = '.$type, 1, forUpdate: true)['rows'][0]['nb_holiday'] ?? 0;
        $leave->date_approval = dol_now();
        $leave->fk_user_approve = (int) $user->id;
        $leave->status = \Holiday::STATUS_APPROVED;
        if (!isset($leave->getTypes(1)[$type]) || !is_numeric($balance) || $leave->approve($user) <= 0) {
            throw new ToolCallException('Approbation refusée. Vérifier le solde de congés.');
        }
        if (!getDolGlobalInt('HOLIDAY_DECREASE_AT_END_OF_MONTH')) {
            $new = (float) $balance - $days;
            $label = $leave->ref.' - '.$langs->transnoentitiesnoconv('HolidayConsumption');
            if ($leave->addLogCP((int) $user->id, $owner, $label, $new, $type) < 0 || $leave->updateSoldeCP($owner, $new, $type) < 0
                || $leave->getCPforUser($owner, $type) != $new) {
                throw new ToolCallException('Décompte des congés non confirmé.');
            }
        }
        return 1;
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'expense_report_status', description: 'Après accord explicite, soumettre (submit avec approver_id) ma note de frais, annuler (cancel) ma note en attente ou reprendre en brouillon une note refusée (reopen). L’approbateur désigné peut approuver (approve) ou refuser (refuse avec reason). Confirmer référence et TTC, sans paiement.')]
    public function expenseStatus(int $id, string $action, string $expected_ref, float $expected_total_ttc, ?int $approver_id = null, ?string $reason = null): array
    {
        global $db;
        $pending = $this->decision($action, $reason);
        Access::check('expensereport', $pending ? 'approve' : 'creer');
        require_once DOL_DOCUMENT_ROOT.'/expensereport/class/expensereport.class.php';
        $report = new \ExpenseReport($db);
        Access::transaction(function () use ($report, $pending, $id, $action, $expected_ref, $expected_total_ttc, $approver_id, $reason): int {
            global $user;
            $this->lock(false, $id, $pending);
            $submit = $action === 'submit';
            $before = match ($action) {
                'submit' => \ExpenseReport::STATUS_DRAFT,
                'reopen' => \ExpenseReport::STATUS_REFUSED,
                default => \ExpenseReport::STATUS_VALIDATED,
            };
            if ($report->fetch($id) <= 0 || $report->ref !== $expected_ref || !$expected_ref || $report->paid
                || (int) $report->status !== $before || ($submit !== ($approver_id !== null))
                || (float) $report->total_ttc !== $expected_total_ttc || $expected_total_ttc <= 0) {
                throw new ToolCallException('Vérifier la référence, l’approbateur, le statut et le TTC de la note.');
            }
            if ($submit) {
                if (Access::rows('SELECT rowid FROM '.MAIN_DB_PREFIX.'expensereport_det WHERE fk_expensereport = '.$id, 1, forUpdate: true)['count'] !== 1
                    || (getDolGlobalString('EXPENSEREPORT_FILE_IS_REQUIRED') && Access::rows('SELECT rowid FROM '.MAIN_DB_PREFIX
                        .'expensereport_det WHERE fk_expensereport = '.$id.' AND COALESCE(fk_ecm_files,0) = 0', 1)['count'])
                    || (isModEnabled('project') && getDolGlobalString('EXPENSEREPORT_PROJECT_IS_REQUIRED') && Access::rows('SELECT rowid FROM '
                        .MAIN_DB_PREFIX.'expensereport_det WHERE fk_expensereport = '.$id.' AND COALESCE(fk_projet,0) = 0', 1)['count'])) {
                    throw new ToolCallException('Vérifier les dépenses, les projets et les justificatifs obligatoires.');
                }
                $this->approver($report, (int) $approver_id);
                if ($report->fk_user_validator && (int) $report->fk_user_validator !== $approver_id) {
                    throw new ToolCallException('Respecter l’approbateur de la note.');
                }
                $report->fk_user_validator = (int) $approver_id;
                $target = \ExpenseReport::STATUS_VALIDATED;
                $result = $report->update($user) > 0 ? $report->setValidate($user) : -1;
            } elseif ($action === 'reopen') {
                $target = \ExpenseReport::STATUS_DRAFT;
                $result = $report->setStatut($target);
            } elseif ($action === 'approve') {
                Limits::expense($id);
                $target = \ExpenseReport::STATUS_APPROVED;
                $result = $report->setApproved($user);
            } elseif ($action === 'refuse') {
                $target = \ExpenseReport::STATUS_REFUSED;
                $result = $report->setDeny($user, Access::text((string) $reason, 255));
            } else {
                $target = \ExpenseReport::STATUS_CANCELED;
                $result = $report->set_cancel($user, '');
            }
            if ($result <= 0 || $report->fetch($id) <= 0 || !$report->ref || (int) $report->status !== $target
                || (float) $report->total_ttc !== $expected_total_ttc || ($submit && (int) $report->fk_user_validator !== $approver_id)) {
                throw new ToolCallException('Changement de statut de la note non confirmé.');
            }
            return $id;
        });
        return ['id' => $id, 'ref' => $report->ref, 'status' => (int) $report->status, 'total_ttc' => $expected_total_ttc];
    }
}
