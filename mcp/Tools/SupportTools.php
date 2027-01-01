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
        global $user;
        Access::transaction(function () use ($id, $severity, $user): int {
            $ticket = $this->editableTicket($id, true);
            $ticket->severity_code = $this->code('severity', $severity);
            return $ticket->update($user);
        });
        return ['id' => $id, 'severity' => $severity];
    }

    private function editableTicket(int $id, bool $manage): \Ticket
    {
        global $db, $conf;
        Access::check('ticket', 'write');
        if ($manage && getDolGlobalString('MAIN_USE_ADVANCED_PERMS')) {
            Access::check('ticket', 'manage_advance');
        }
        $sql = 'SELECT t.rowid'.$this->ticketScope().' AND t.rowid = '.Access::id($id);
        if (!Access::rows($sql, 1, 0, true)['count']) {
            throw new ToolCallException('Ticket inaccessible.');
        }
        require_once DOL_DOCUMENT_ROOT.'/ticket/class/ticket.class.php';
        $ticket = new \Ticket($db);
        if ($ticket->fetch($id) <= 0 || (int) $ticket->entity !== (int) $conf->entity
            || (int) $ticket->status >= \Ticket::STATUS_CLOSED) {
            throw new ToolCallException('Ticket inaccessible.');
        }
        if ($ticket->fk_soc > 0) {
            Access::party((int) $ticket->fk_soc);
        }
        return $ticket;
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'ticket_messages', description: 'Lire les réponses du ticket, hors message initial (ticket_get). Les notes privées exigent include_private=true et les droits de gestion.')]
    public function messages(int $id, bool $include_private = false, int $limit = 25, int $offset = 0): array
    {
        $this->ticket($id);
        $codes = "'TICKET_MSG', 'TICKET_MSG_SENTBYMAIL'";
        if ($include_private) {
            if (!Access::can('ticket', 'write') || (getDolGlobalString('MAIN_USE_ADVANCED_PERMS') && !Access::can('ticket', 'manage_advance'))) {
                throw new ToolCallException('Lecture des notes internes refusée.');
            }
            $codes .= ", 'TICKET_MSG_PRIVATE', 'TICKET_MSG_PRIVATE_SENTBYMAIL'";
        }
        $sql = 'SELECT a.id, a.datep AS created_at, a.fk_user_author AS user_id, a.note AS message,'
            ." CASE WHEN a.code IN ('TICKET_MSG_PRIVATE','TICKET_MSG_PRIVATE_SENTBYMAIL') THEN 1 ELSE 0 END AS is_private"
            .' FROM '.MAIN_DB_PREFIX."actioncomm a WHERE a.elementtype = 'ticket' AND a.fk_element = ".$id
            .' AND a.entity IN ('.getEntity('agenda').') AND a.code IN ('.$codes.') ORDER BY a.datep DESC, a.id DESC';
        return Access::rows($sql, $limit, $offset);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'ticket_add_message', description: 'Ajouter une note privée au ticket ouvert. publish=true publie le message visible par le client. Confirmer la référence. Aucun envoi de mail demandé.')]
    public function addMessage(int $id, string $expected_ref, string $message, bool $publish = false): array
    {
        global $user;
        $messageId = Access::transaction(function () use ($id, $expected_ref, $message, $publish, $user): int {
            $ticket = $this->editableTicket($id, false);
            if ($ticket->ref !== $expected_ref) {
                throw new ToolCallException('Référence du ticket à vérifier.');
            }
            $ticket->private = $publish ? '0' : '1';
            $ticket->message = Access::text($message, 64000);
            return $ticket->createTicketMessage($user);
        });
        return ['id' => $id, 'message_id' => $messageId, 'published' => $publish];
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
        $header = Access::one('SELECT f.rowid AS id, f.ref, f.fk_soc AS thirdparty_id, f.description, f.fk_statut AS status, f.duree AS seconds, f.signed_status'
            .$this->interventionScope().' AND f.rowid = '.Access::id($id));
        $sql = 'SELECT rowid AS id, description, date AS starts_at, duree AS seconds, product_type, special_code FROM '.MAIN_DB_PREFIX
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

    private function editableIntervention(int $id, string $ref, bool $closing = false): \Fichinter
    {
        global $db, $conf;
        Access::check('ficheinter', 'creer');
        require_once DOL_DOCUMENT_ROOT.'/fichinter/class/fichinter.class.php';
        $sql = 'SELECT f.rowid'.$this->interventionScope().' AND f.rowid = '.Access::id($id).' AND f.entity = '.((int) $conf->entity);
        $f = new \Fichinter($db);
        if (!Access::rows($sql, 1, 0, true)['count'] || $f->fetch($id) <= 0 || $f->ref !== $ref
            || (int) $f->status !== ($closing ? \Fichinter::STATUS_VALIDATED : \Fichinter::STATUS_DRAFT)
            || (!$closing && (int) $f->signed_status !== 0)) {
            throw new ToolCallException('Fiche inaccessible, signée, de mauvaise référence ou de statut incompatible.');
        }
        Access::party((int) $f->socid);
        $links = 'SELECT rowid FROM '.MAIN_DB_PREFIX.'element_element'
            ." WHERE (sourcetype IN ('fichinter','intervention') AND fk_source = ".$id." AND targettype = 'facture')"
            ." OR (targettype IN ('fichinter','intervention') AND fk_target = ".$id." AND sourcetype = 'facture')";
        if (Access::rows($links, 1)['count'] > 0) {
            throw new ToolCallException('Cette fiche est déjà liée à une facture.');
        }
        return $f;
    }

    private function interventionLine(int $id, int $lineId, int $seconds): \FichinterLigne
    {
        global $db;
        $line = new \FichinterLigne($db);
        $sql = 'SELECT l.rowid FROM '.MAIN_DB_PREFIX.'fichinterdet l WHERE l.fk_fichinter = '.$id
            .' AND l.rowid = '.Access::id($lineId).' AND l.duree = '.Access::id($seconds)
            .' AND COALESCE(l.product_type,0) = 0 AND COALESCE(l.special_code,0) = 0'
            .' AND NOT EXISTS (SELECT 1 FROM '.MAIN_DB_PREFIX.'element_time e WHERE e.intervention_line_id = l.rowid)';
        if (!Access::rows($sql, 1, 0, true)['count'] || $line->fetch($lineId) <= 0 || (int) $line->fk_fichinter !== $id) {
            throw new ToolCallException('Ligne absente, modifiée, spéciale ou liée à du temps saisi.');
        }
        return $line;
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'intervention_save_line', description: 'Ajouter une ligne datée au brouillon (action add) ou la corriger (update avec line_id et expected_seconds). Date AAAA-MM-JJ, heure locale HH:MM.')]
    public function saveLine(int $id, string $expected_ref, string $action, string $description, string $date, string $time, int $minutes, ?int $line_id = null, ?int $expected_seconds = null): array
    {
        global $user;
        $start = $this->startTime($date, $time, $minutes);
        $description = Access::text($description, 16000);
        $saved = Access::transaction(function () use ($id, $expected_ref, $action, $line_id, $expected_seconds, $description, $start, $minutes, $user): int {
            $f = $this->editableIntervention($id, $expected_ref);
            if ($action === 'add' && $line_id === null && $expected_seconds === null) {
                return $f->addline($user, $id, $description, $start, $minutes * 60);
            }
            if ($action !== 'update' || $line_id === null || $expected_seconds === null) {
                throw new ToolCallException('Préciser add sans identifiant ou update avec ligne et durée à confirmer.');
            }
            $line = $this->interventionLine($id, $line_id, $expected_seconds);
            $line->date = $start;
            $line->desc = $description;
            $line->duration = $minutes * 60;
            return $line->update($user) < 0 ? -1 : $line_id;
        });
        return ['id' => $id, 'line_id' => $saved, 'seconds' => $minutes * 60];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'intervention_remove_line', description: 'Retirer une ligne ordinaire du brouillon après confirmation de la référence et de la durée de ligne en secondes.')]
    public function removeLine(int $id, string $expected_ref, int $line_id, int $expected_seconds): array
    {
        global $user;
        Access::transaction(function () use ($id, $expected_ref, $line_id, $expected_seconds, $user): int {
            $this->editableIntervention($id, $expected_ref);
            $line = $this->interventionLine($id, $line_id, $expected_seconds);
            return $line->deleteLine($user) < 0 ? -1 : $line_id;
        });
        return ['id' => $id, 'line_id' => $line_id, 'deleted' => true];
    }

    /** @return array<string,mixed> */
    private function transition(int $id, string $ref, int $seconds, bool $closing): array
    {
        global $user;
        if (!$closing && getDolGlobalString('MAIN_USE_ADVANCED_PERMS')) {
            Access::check('ficheinter', 'ficheinter_advance', 'validate');
        }
        Access::transaction(function () use ($id, $ref, $seconds, $closing, $user): int {
            $f = $this->editableIntervention($id, $ref, $closing);
            if ((int) $f->duration !== Access::id($seconds)) {
                throw new ToolCallException('Durée de la fiche à vérifier.');
            }
            Access::one('SELECT fk_fichinter FROM '.MAIN_DB_PREFIX.'fichinterdet WHERE fk_fichinter = '.$id
                .' GROUP BY fk_fichinter HAVING SUM(duree) = '.$seconds);
            return $closing ? $f->setClose($user) : $f->setValid($user);
        });
        return $this->intervention($id);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'intervention_validate', description: 'Valider le brouillon de fiche après confirmation de sa référence et de la durée totale en secondes. Relire le numéro définitif.')]
    public function validateIntervention(int $id, string $expected_ref, int $expected_seconds): array
    {
        return $this->transition($id, $expected_ref, $expected_seconds, false);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'intervention_close', description: 'Clôturer la fiche validée après confirmation de la référence définitive et de la durée totale en secondes. Ne génère pas de facture.')]
    public function closeIntervention(int $id, string $expected_ref, int $expected_seconds): array
    {
        return $this->transition($id, $expected_ref, $expected_seconds, true);
    }

    private function externalContacts(string $element, int $id, int $party): string
    {
        Access::check('societe', 'contact', 'lire');
        Access::party($party);
        return 'SELECT ec.rowid AS link_id, c.rowid AS contact_id, tc.code AS role_code'
            .' FROM '.MAIN_DB_PREFIX.'element_contact ec JOIN '.MAIN_DB_PREFIX.'c_type_contact tc ON tc.rowid = ec.fk_c_type_contact'
            .' JOIN '.MAIN_DB_PREFIX.'socpeople c ON c.rowid = ec.fk_socpeople AND c.entity IN ('.getEntity('contact').')'
            ." WHERE tc.source = 'external' AND tc.element = '".$element."' AND ec.statut = 4"
            .' AND c.priv = 0 AND c.fk_soc = '.$party.' AND ec.element_id = '.$id;
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'ticket_contacts', description: 'Lister les contacts externes non privés du tiers associés au ticket avec leurs rôles et identifiants de lien.')]
    public function ticketContacts(int $id, int $limit = 25, int $offset = 0): array
    {
        $party = $this->ticket($id)['thirdparty_id'];
        if (!is_numeric($party)) {
            throw new ToolCallException('Ticket sans tiers.');
        }
        return Access::rows($this->externalContacts('ticket', $id, (int) $party).' ORDER BY ec.rowid', $limit, $offset);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'intervention_contacts', description: 'Lister les contacts externes non privés du tiers associés à la fiche avec rôles et identifiants de lien.')]
    public function interventionContacts(int $id, int $limit = 25, int $offset = 0): array
    {
        $party = $this->intervention($id, 1)['thirdparty_id'];
        if (!is_numeric($party)) {
            throw new ToolCallException('Fiche sans tiers.');
        }
        return Access::rows($this->externalContacts('fichinter', $id, (int) $party).' ORDER BY ec.rowid', $limit, $offset);
    }

    private function changeContact(\Ticket|\Fichinter $object, int $contactId, string $role, ?int $removeId): int
    {
        $ticket = $object instanceof \Ticket;
        $element = $ticket ? 'ticket' : 'fichinter';
        if (!in_array($role, $ticket ? ['SUPPORTCLI', 'CONTRIBUTOR'] : ['CUSTOMER', 'BILLING'], true)) {
            throw new ToolCallException('Rôle externe invalide.');
        }
        $party = (int) $object->socid;
        $existing = $this->externalContacts($element, (int) $object->id, $party)
            ." AND tc.code = '".$role."' AND c.rowid = ".Access::id($contactId);
        if ($removeId !== null) {
            Access::one($existing.' AND ec.rowid = '.Access::id($removeId));
            return $object->delete_contact($removeId);
        }
        $contact = 'SELECT rowid FROM '.MAIN_DB_PREFIX.'socpeople WHERE rowid = '.$contactId.' AND fk_soc = '.$party
            .' AND statut = 1 AND priv = 0 AND entity IN ('.getEntity('contact').')';
        if (!Access::rows($contact, 1, 0, true)['count']) {
            throw new ToolCallException('Contact actif et non privé du même tiers requis.');
        }
        Access::one('SELECT rowid FROM '.MAIN_DB_PREFIX."c_type_contact WHERE source = 'external' AND element = '".$element."'"
            ." AND code = '".$role."' AND active = 1");
        return $object->add_contact($contactId, $role, 'external');
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'ticket_contact', description: 'Lier un contact du tiers au ticket ouvert (SUPPORTCLI ou CONTRIBUTOR). Peut modifier les futurs destinataires. Pour retirer, préciser remove_link_id obtenu via ticket_contacts.')]
    public function ticketContact(int $id, string $expected_ref, int $contact_id, string $role, ?int $remove_link_id = null): array
    {
        Access::transaction(function () use ($id, $expected_ref, $contact_id, $role, $remove_link_id): int {
            $ticket = $this->editableTicket($id, true);
            if ($ticket->ref !== $expected_ref) {
                throw new ToolCallException('Vérifier la référence du ticket.');
            }
            return $this->changeContact($ticket, $contact_id, $role, $remove_link_id);
        });
        return ['id' => $id, 'contact_id' => $contact_id, 'role' => $role, 'linked' => $remove_link_id === null];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'intervention_contact', description: 'Lier un contact du tiers à la fiche en brouillon (CUSTOMER ou BILLING). Pour retirer, préciser remove_link_id obtenu via intervention_contacts.')]
    public function interventionContact(int $id, string $expected_ref, int $contact_id, string $role, ?int $remove_link_id = null): array
    {
        Access::transaction(function () use ($id, $expected_ref, $contact_id, $role, $remove_link_id): int {
            $f = $this->editableIntervention($id, $expected_ref);
            return $this->changeContact($f, $contact_id, $role, $remove_link_id);
        });
        return ['id' => $id, 'contact_id' => $contact_id, 'role' => $role, 'linked' => $remove_link_id === null];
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
