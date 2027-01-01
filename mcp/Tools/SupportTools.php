<?php

namespace Dolibarr\McpServer\Tools;

use Mcp\Server\Exception\ToolCallException;
use Dolibarr\McpServer\Access;
use Mcp\Server\Capability\Attribute\McpTool;

final class SupportTools
{
    /** Plage de jours inclusive, sans dépendance au dialecte SQL. */
    private function range(string $column, ?string $from, ?string $to): string
    {
        if ($from !== null && $to !== null && $from > $to) {
            throw new ToolCallException('Période inversée.');
        }
        $sql = '';
        if ($from !== null) {
            Access::date($from);
            $sql .= " AND ".$column." >= '".$from." 00:00:00'";
        }
        if ($to !== null) {
            Access::date($to);
            $sql .= " AND ".$column." <= '".$to." 23:59:59'";
        }
        return $sql;
    }

    private function startTime(string $date, string $time, int $minutes): int
    {
        Access::date($date);
        if (!preg_match('/^([01][0-9]|2[0-3]):([0-5][0-9])$/D', $time, $m) || $minutes < 1 || $minutes > 1440) {
            throw new ToolCallException('Heure HH:MM et durée de 1 à 1440 minutes requises.');
        }
        [$y, $month, $day] = explode('-', $date);
        $stamp = dol_mktime((int) $m[1], (int) $m[2], 0, (int) $month, (int) $day, (int) $y);
        if (!is_int($stamp) || dol_print_date($stamp, '%Y-%m-%d %H:%M') !== $date.' '.$time) {
            throw new ToolCallException('Horaire invalide.');
        }
        return $stamp;
    }

    private function ticketScope(): string
    {
        global $user;
        Access::check('ticket', 'read');
        $scope = ' FROM '.MAIN_DB_PREFIX.'ticket t WHERE t.entity IN ('.getEntity('ticket').')'.Access::scope('t.fk_soc');
        if (!$user->admin && getDolGlobalString('TICKET_LIMIT_VIEW_ASSIGNED_ONLY')) {
            $scope .= ' AND t.fk_user_assign = '.((int) $user->id);
        }
        return $scope;
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'ticket_list', description: 'Tickets par client, statut et période de création inclusive AAAA-MM-JJ. total compte tous les résultats.')]
    public function tickets(?int $thirdparty_id = null, ?int $status = null, ?string $from = null, ?string $to = null, int $limit = 25, int $offset = 0): array
    {
        $filter = $this->ticketScope().$this->range('t.datec', $from, $to);
        if ($thirdparty_id !== null) {
            $filter .= ' AND t.fk_soc = '.Access::id($thirdparty_id);
        }
        if ($status !== null) {
            $filter .= ' AND t.fk_statut = '.$status;
        }
        $sql = 'SELECT t.rowid AS id, t.ref, t.fk_soc AS thirdparty_id, t.fk_statut AS status, t.subject,'
            .' t.severity_code, t.type_code, t.datec AS created_at'.$filter.' ORDER BY t.rowid DESC';
        return Access::rows($sql, $limit, $offset) + Access::one('SELECT COUNT(*) AS total'.$filter);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'ticket_get', description: 'Consulter le statut, la priorité et le message initial d’un ticket.')]
    public function ticket(int $id): array
    {
        return Access::one('SELECT t.rowid AS id, t.ref, t.fk_soc AS thirdparty_id, t.fk_statut AS status, t.subject,'
            .' t.message, t.severity_code, t.type_code, t.datec AS created_at, t.date_close, t.fk_user_assign AS assigned_to'
            .$this->ticketScope().' AND t.rowid = '.Access::id($id));
    }

    private function code(string $dictionary, string $value): string
    {
        global $db, $conf;
        $value = Access::text($value, 32);
        Access::one('SELECT code FROM '.MAIN_DB_PREFIX.'c_ticket_'.$dictionary.' WHERE active = 1'
            .' AND entity = '.((int) $conf->entity)." AND code = '".$db->escape($value)."'");
        return $value;
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'ticket_create', description: 'Ouvrir un ticket client sans demander de notification au tiers. Priorités usuelles LOW, NORMAL, HIGH, BLOCKING.')]
    public function createTicket(int $thirdparty_id, string $subject, string $message, string $severity = 'NORMAL', string $type = 'ISSUE'): array
    {
        global $db, $user;
        Access::check('ticket', 'write');
        Access::party($thirdparty_id);
        require_once DOL_DOCUMENT_ROOT.'/ticket/class/ticket.class.php';
        $ticket = new \Ticket($db);
        $ticket->fk_soc = $thirdparty_id;
        $ticket->subject = Access::text($subject);
        $ticket->message = Access::text($message, 64000);
        $ticket->severity_code = $this->code('severity', $severity);
        $ticket->type_code = $this->code('type', $type);
        $ticket->notify_tiers_at_create = 0;
        $ticket->ref = $ticket->getDefaultRef();
        if ($ticket->create($user) <= 0) {
            throw new ToolCallException('Ouverture du ticket impossible.');
        }
        return ['id' => (int) $ticket->id, 'ref' => $ticket->ref];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'ticket_priority', description: 'Modifier la priorité d’un ticket avec un code actif, par exemple HIGH.')]
    public function priority(int $id, string $severity): array
    {
        global $db, $user, $conf;
        Access::check('ticket', 'write');
        if (getDolGlobalString('MAIN_USE_ADVANCED_PERMS')) {
            Access::check('ticket', 'manage_advance');
        }
        Access::one('SELECT t.rowid'.$this->ticketScope().' AND t.rowid = '.Access::id($id));
        require_once DOL_DOCUMENT_ROOT.'/ticket/class/ticket.class.php';
        $ticket = new \Ticket($db);
        if ($ticket->fetch($id) <= 0 || (int) $ticket->entity !== (int) $conf->entity
            || (int) $ticket->status >= \Ticket::STATUS_CLOSED) {
            throw new ToolCallException('Ticket inaccessible.');
        }
        if ($ticket->fk_soc > 0) {
            Access::party((int) $ticket->fk_soc);
        }
        $ticket->severity_code = $this->code('severity', $severity);
        if ($ticket->update($user) <= 0) {
            throw new ToolCallException('Priorité non modifiée.');
        }
        return ['id' => $id, 'severity' => $severity];
    }

    private function interventionScope(): string
    {
        Access::check('ficheinter', 'lire');
        return ' FROM '.MAIN_DB_PREFIX.'fichinter f WHERE f.entity IN ('.getEntity('intervention').')'.Access::scope('f.fk_soc');
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'intervention_list', description: 'Lister les fiches par client et date des lignes d’intervention. Période inclusive AAAA-MM-JJ.')]
    public function interventions(?int $thirdparty_id = null, ?string $from = null, ?string $to = null, int $limit = 25, int $offset = 0): array
    {
        $sql = 'SELECT f.rowid AS id, f.ref, f.fk_soc AS thirdparty_id, f.description, f.fk_statut AS status, f.duree AS seconds'
            .$this->interventionScope();
        if ($thirdparty_id !== null) {
            $sql .= ' AND f.fk_soc = '.Access::id($thirdparty_id);
        }
        if ($from !== null || $to !== null) {
            $sql .= ' AND EXISTS (SELECT 1 FROM '.MAIN_DB_PREFIX.'fichinterdet l WHERE l.fk_fichinter = f.rowid'
                .$this->range('l.date', $from, $to).')';
        }
        return Access::rows($sql.' ORDER BY f.rowid DESC', $limit, $offset);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'intervention_get', description: 'Consulter une fiche et ses lignes paginées, avec les horaires et les durées en secondes.')]
    public function intervention(int $id, int $limit = 25, int $offset = 0): array
    {
        $header = Access::one('SELECT f.rowid AS id, f.ref, f.fk_soc AS thirdparty_id, f.description, f.fk_statut AS status'
            .$this->interventionScope().' AND f.rowid = '.Access::id($id));
        $sql = 'SELECT rowid AS id, description, date AS starts_at, duree AS seconds FROM '.MAIN_DB_PREFIX
            .'fichinterdet WHERE fk_fichinter = '.$id.' ORDER BY rang, rowid';
        return $header + ['lines' => Access::rows($sql, $limit, $offset)['rows']];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'intervention_create', description: 'Créer une fiche brouillon avec une ligne datée, sans rendez-vous agenda. Date AAAA-MM-JJ et heure locale HH:MM.')]
    public function createIntervention(int $thirdparty_id, string $description, string $date, string $time, int $minutes): array
    {
        global $db, $user;
        Access::check('ficheinter', 'creer');
        Access::party($thirdparty_id);
        $start = $this->startTime($date, $time, $minutes);
        require_once DOL_DOCUMENT_ROOT.'/fichinter/class/fichinter.class.php';
        $f = new \Fichinter($db);
        $f->socid = $thirdparty_id;
        $f->description = Access::text($description, 16000);
        $f->status = \Fichinter::STATUS_DRAFT;
        $id = Access::transaction(static function () use ($f, $user, $start, $minutes): int {
            if ($f->create($user) <= 0 || $f->addline($user, $f->id, $f->description, $start, $minutes * 60) <= 0) {
                throw new ToolCallException('Échec de la création de la fiche ou de sa ligne.');
            }
            return (int) $f->id;
        });
        return ['id' => $id, 'ref' => $f->ref];
    }

    private function agendaScope(): string
    {
        global $user;
        Access::check('agenda', 'myactions', 'read');
        return ' FROM '.MAIN_DB_PREFIX.'actioncomm a WHERE a.entity IN ('.getEntity('agenda').')'
            .' AND a.fk_user_action = '.((int) $user->id).Access::scope('a.fk_soc', true);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'agenda_get', description: 'Consulter le lieu et l’horaire d’un événement de mon agenda.')]
    public function event(int $id): array
    {
        return Access::one('SELECT a.id, a.label, a.location, a.datep AS starts_at, a.datep2 AS ends_at,'
            .' a.fk_soc AS thirdparty_id, a.percent, a.fulldayevent AS full_day'
            .$this->agendaScope().' AND a.id = '.Access::id($id));
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'agenda_list', description: 'Lister mes événements par date de début inclusive AAAA-MM-JJ et client.')]
    public function agenda(?string $from = null, ?string $to = null, ?int $thirdparty_id = null, int $limit = 25, int $offset = 0): array
    {
        $sql = 'SELECT a.id, a.label, a.datep AS starts_at, a.datep2 AS ends_at, a.fk_soc AS thirdparty_id, a.percent'
            .$this->agendaScope().$this->range('a.datep', $from, $to);
        if ($thirdparty_id !== null) {
            $sql .= ' AND a.fk_soc = '.Access::id($thirdparty_id);
        }
        return Access::rows($sql.' ORDER BY a.datep, a.id', $limit, $offset);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'agenda_create', description: 'Ajouter un rendez-vous à mon agenda. Date AAAA-MM-JJ et heure locale HH:MM.')]
    public function appointment(string $label, string $date, string $time, int $minutes, ?int $thirdparty_id = null): array
    {
        global $db, $user;
        Access::check('agenda', 'myactions', 'create');
        require_once DOL_DOCUMENT_ROOT.'/comm/action/class/actioncomm.class.php';
        $event = new \ActionComm($db);
        if ($thirdparty_id !== null) {
            Access::party($thirdparty_id);
            $event->socid = $thirdparty_id;
        }
        $event->userownerid = $user->id;
        $event->type_code = 'AC_RDV';
        $event->label = Access::text($label);
        $event->datep = $this->startTime($date, $time, $minutes);
        $event->datef = $event->datep + $minutes * 60;
        $id = $event->create($user);
        if ($id <= 0) {
            throw new ToolCallException('Création du rendez-vous impossible.');
        }
        return ['id' => (int) $id];
    }

    private function appointmentForChange(int $id, string $expected, bool $delete): \ActionComm
    {
        global $db, $conf, $user;
        Access::check('agenda', 'myactions', $delete ? 'delete' : 'create');
        $this->event($id);
        require_once DOL_DOCUMENT_ROOT.'/comm/action/class/actioncomm.class.php';
        $event = new \ActionComm($db);
        if ($event->fetch($id) <= 0 || (int) $event->entity !== (int) $conf->entity || (int) $event->userownerid !== (int) $user->id
            || $event->type_code !== 'AC_RDV' || $event->label !== $expected || $event->fulldayevent || $event->fk_element) {
            throw new ToolCallException('Rendez-vous personnel simple et libellé exact requis.');
        }
        $event->fetch_userassigned();
        if (count($event->userassigned) > 1 || $event->socpeopleassigned || $event->otherassigned) {
            throw new ToolCallException('Gérer les rendez-vous collectifs dans Dolibarr.');
        }
        return $event;
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'agenda_update', description: 'Replanifier mon rendez-vous individuel. Confirmer le libellé actuel, la date, l’heure locale HH:MM et la durée en minutes.')]
    public function reschedule(int $id, string $expected_label, string $date, string $time, int $minutes, ?string $label = null, ?string $location = null): array
    {
        global $user;
        $event = $this->appointmentForChange($id, $expected_label, false);
        $event->datep = $this->startTime($date, $time, $minutes);
        $event->datef = $event->datep + $minutes * 60;
        if ($label !== null) {
            $event->label = Access::text($label);
        }
        if ($location !== null) {
            $event->location = Access::text($location, 128);
        }
        Access::transaction(fn (): int => $event->update($user));
        return $this->event($id);
    }

    /** @return array<string,int> */
    #[McpTool(name: 'agenda_delete', description: 'Supprimer mon rendez-vous individuel après accord explicite et confirmation du libellé exact.')]
    public function cancel(int $id, string $expected_label): array
    {
        global $user;
        $event = $this->appointmentForChange($id, $expected_label, true);
        Access::transaction(fn (): int => $event->delete($user));
        return ['deleted_id' => $id];
    }
}
