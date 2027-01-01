<?php

namespace Dolibarr\McpServer\Tools;

use Mcp\Server\Exception\ToolCallException;
use Dolibarr\McpServer\Access;
use Mcp\Server\Capability\Attribute\McpTool;

final class ProjectTools
{
    /** La visibilité du projet parent s'applique également à toutes ses tâches. */
    private function scope(): string
    {
        global $user;
        $sql = 'p.entity IN ('.getEntity('project').')'.Access::scope('p.fk_soc');
        if (!$user->hasRight('projet', 'all', 'lire')) {
            $sql .= ' AND (p.public = 1 OR '.$this->assigned('p.rowid', 'project').')';
        }
        return $sql;
    }

    private function assigned(string $idColumn, string $element): string
    {
        global $user;
        return 'EXISTS (SELECT 1 FROM '.MAIN_DB_PREFIX.'element_contact ec'
            .' JOIN '.MAIN_DB_PREFIX.'c_type_contact tc ON tc.rowid = ec.fk_c_type_contact'
            ." WHERE tc.source = 'internal' AND tc.element = '".$element."'"
            .' AND ec.statut = 4 AND ec.element_id = '.$idColumn.' AND ec.fk_socpeople = '.((int) $user->id).')';
    }

    private function project(int $id, bool $write = false): \Project
    {
        global $db, $user, $conf;
        Access::check('projet', 'lire');
        if ($write) {
            Access::check('projet', 'creer');
        }
        require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
        $project = new \Project($db);
        if ($project->fetch(Access::id($id)) <= 0
            || !in_array((int) $project->entity, array_map('intval', explode(',', getEntity('project'))), true)
            || ($write && (int) $project->entity !== (int) $conf->entity)
            || $project->restrictedProjectArea($user, 'read') <= 0
            || ($write && $project->restrictedProjectArea($user, 'write') <= 0)) {
            throw new ToolCallException('Projet inaccessible.');
        }
        if ($project->socid > 0) {
            Access::party((int) $project->socid);
        } elseif (!$user->hasRight('societe', 'client', 'voir')) {
            throw new ToolCallException('Projet inaccessible.');
        }
        return $project;
    }

    private function task(int $id, bool $timeOnly = false): \Task
    {
        global $db, $conf;
        Access::check('projet', 'lire');
        Access::check('projet', $timeOnly ? 'time' : 'creer');
        require_once DOL_DOCUMENT_ROOT.'/projet/class/task.class.php';
        $task = new \Task($db);
        if ($task->fetch(Access::id($id)) <= 0 || (int) $task->entity !== (int) $conf->entity) {
            throw new ToolCallException('Tâche inaccessible.');
        }
        $project = $this->project((int) $task->fk_project, !$timeOnly);
        if ((int) $project->entity !== (int) $task->entity || (int) $project->status !== \Project::STATUS_VALIDATED) {
            throw new ToolCallException('Le projet doit être ouvert.');
        }
        return $task;
    }

    /** Utiliser le modèle de numérotation configuré par Dolibarr. */
    private function reference(\Project|\Task $object): string
    {
        $project = $object instanceof \Project;
        $name = $project ? getDolGlobalString('PROJECT_ADDON', 'mod_project_simple')
            : getDolGlobalString('PROJECT_TASK_ADDON', 'mod_task_simple');
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $name)) {
            dol_include_once('/core/modules/project/'.($project ? '' : 'task/').$name.'.php');
            if (class_exists($name)) {
                $model = new $name();
                if ($object instanceof \Project && $model instanceof \ModeleNumRefProjects) {
                    $ref = $model->getNextValue(null, $object);
                } elseif ($object instanceof \Task && $model instanceof \ModeleNumRefTask) {
                    $ref = $model->getNextValue(null, $object);
                }
                if (!empty($ref) && is_string($ref)) {
                    return $ref;
                }
            }
        }
        throw new ToolCallException('Vérifier le modèle de numérotation Dolibarr.');
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'project_list', description: 'Lister les projets accessibles. Statut 0 brouillon, 1 ouvert, 2 clôturé.')]
    public function projects(?int $thirdparty_id = null, ?int $status = null, int $limit = 25, int $offset = 0): array
    {
        Access::check('projet', 'lire');
        $sql = 'SELECT p.rowid AS id, p.ref, p.title, p.fk_soc AS thirdparty_id, p.fk_statut AS status,'
            .(getDolGlobalInt('PROJECT_USE_OPPORTUNITIES') ? ' p.usage_opportunity, p.fk_opp_status AS stage_id, p.opp_percent AS probability, p.opp_amount AS opportunity_amount,' : '')
            .' p.dateo AS start_date, p.datee AS end_date FROM '.MAIN_DB_PREFIX.'projet p WHERE '.$this->scope();
        if ($thirdparty_id !== null) {
            $sql .= ' AND p.fk_soc = '.Access::id($thirdparty_id);
        }
        if ($status !== null) {
            $sql .= ' AND p.fk_statut = '.$status;
        }
        return Access::rows($sql.' ORDER BY p.rowid DESC', $limit, $offset);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'project_get', description: 'Lire un projet, ses dates et son opportunité commerciale si activée.')]
    public function get(int $id): array
    {
        $p = $this->project($id);
        return ['id' => $id, 'ref' => $p->ref, 'title' => $p->title, 'description' => $p->description,
            'thirdparty_id' => $p->socid, 'status' => (int) $p->status,
            'opportunity' => getDolGlobalInt('PROJECT_USE_OPPORTUNITIES') && $p->usage_opportunity
                ? ['stage_id' => (int) $p->opp_status, 'amount' => (float) $p->opp_amount, 'probability' => (float) $p->opp_percent] : null,
            'start_date' => $p->date_start ? dol_print_date($p->date_start, '%Y-%m-%d') : null,
            'end_date' => $p->date_end ? dol_print_date($p->date_end, '%Y-%m-%d') : null];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'project_create', description: 'Créer un projet privé en brouillon, avec le demandeur comme chef de projet. Dates AAAA-MM-JJ.')]
    public function create(string $title, int $thirdparty_id, string $description = '', ?string $start_date = null, ?string $end_date = null): array
    {
        global $db, $user;
        Access::check('projet', 'creer');
        Access::party($thirdparty_id);
        require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
        $p = new \Project($db);
        $p->title = Access::text($title);
        $p->description = $description === '' ? '' : Access::text($description, 16000);
        $p->socid = $thirdparty_id;
        $p->public = 0;
        $p->usage_task = 1;
        if ($start_date !== null) {
            $p->date_start = Access::date($start_date);
        }
        if ($end_date !== null) {
            $p->date_end = Access::date($end_date);
        }
        if ($p->date_start && $p->date_end && $p->date_end < $p->date_start) {
            throw new ToolCallException('Vérifier le titre et les dates du projet.');
        }
        $p->ref = $this->reference($p);
        Access::transaction(static function () use ($p, $user): int {
            if ($p->create($user) <= 0 || $p->add_contact($user->id, 'PROJECTLEADER', 'internal') <= 0) {
                throw new ToolCallException('Création ou affectation du projet impossible.');
            }
            return (int) $p->id;
        });
        return ['id' => (int) $p->id, 'ref' => $p->ref];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'project_update', description: 'Modifier la description d’un projet non clôturé.')]
    public function update(int $id, string $description): array
    {
        global $user;
        $p = $this->project($id, true);
        $p->description = $description === '' ? '' : Access::text($description, 16000);
        if ((int) $p->status === \Project::STATUS_CLOSED || $p->update($user) <= 0) {
            throw new ToolCallException('Modification du projet impossible.');
        }
        return ['id' => $id, 'updated' => true];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'project_status', description: 'Valider un projet en brouillon (action open) ou clôturer un projet ouvert (action close).')]
    public function status(int $id, string $action): array
    {
        global $user;
        $p = $this->project($id, true);
        if ($action === 'open' && (int) $p->status === \Project::STATUS_DRAFT) {
            $result = $p->setValid($user);
        } elseif ($action === 'close' && (int) $p->status === \Project::STATUS_VALIDATED) {
            $result = $p->setClose($user);
        } else {
            throw new ToolCallException('Transition de statut impossible.');
        }
        if ($result <= 0) {
            throw new ToolCallException('Échec du changement de statut.');
        }
        return ['id' => $id, 'status' => $action === 'open' ? 1 : 2];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'project_assign', description: 'Ajouter un utilisateur interne actif comme contributeur du projet. Donne accès au projet privé.')]
    public function assign(int $id, int $user_id): array
    {
        global $user;
        $p = $this->project($id, true);
        if (!$user->hasRight('user', 'user', 'lire') && !$user->admin) {
            throw new ToolCallException('Lecture des utilisateurs refusée.');
        }
        $sql = 'SELECT rowid FROM '.MAIN_DB_PREFIX.'user WHERE rowid = '.Access::id($user_id)
            .' AND statut = 1 AND COALESCE(fk_soc,0) = 0 AND entity IN ('.getEntity('user').')';
        Access::one($sql);
        if ($p->add_contact($user_id, 'PROJECTCONTRIBUTOR', 'internal') <= 0) {
            throw new ToolCallException('Affectation impossible, vérifier l’utilisateur et les rôles existants.');
        }
        return ['id' => $id, 'user_id' => $user_id];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'task_list', description: 'Lister les tâches des projets accessibles. mine_only limite aux tâches qui me sont affectées. Durées en secondes.')]
    public function tasks(?int $project_id = null, bool $mine_only = false, int $limit = 25, int $offset = 0): array
    {
        Access::check('projet', 'lire');
        $sql = 'SELECT t.rowid AS id, t.ref, t.fk_projet AS project_id, t.label, t.progress, t.dateo AS start_date, t.datee AS end_date,'
            .' t.planned_workload, t.duration_effective FROM '.MAIN_DB_PREFIX.'projet_task t'
            .' JOIN '.MAIN_DB_PREFIX.'projet p ON p.rowid = t.fk_projet AND p.entity = t.entity WHERE '.$this->scope();
        if ($project_id !== null) {
            $sql .= ' AND p.rowid = '.Access::id($project_id);
        }
        if ($mine_only) {
            $sql .= ' AND '.$this->assigned('t.rowid', 'project_task');
        }
        return Access::rows($sql.' ORDER BY t.rowid DESC', $limit, $offset);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'task_create', description: 'Créer une tâche dans un projet ouvert et me l’affecter.')]
    public function addTask(int $project_id, string $label, string $description = ''): array
    {
        global $db, $user;
        $p = $this->project($project_id, true);
        require_once DOL_DOCUMENT_ROOT.'/projet/class/task.class.php';
        $t = new \Task($db);
        $t->label = Access::text($label);
        if ((int) $p->status !== \Project::STATUS_VALIDATED || !$p->usage_task) {
            throw new ToolCallException('Projet ouvert avec gestion des tâches et libellé requis.');
        }
        $t->fk_project = $project_id;
        $t->description = $description === '' ? '' : Access::text($description, 16000);
        $t->progress = 0;
        $t->ref = $this->reference($t);
        Access::transaction(static function () use ($t, $user): int {
            if ($t->create($user) <= 0 || $t->add_contact($user->id, 'TASKEXECUTIVE', 'internal') <= 0) {
                throw new ToolCallException('Création ou affectation de la tâche impossible.');
            }
            return (int) $t->id;
        });
        return ['id' => (int) $t->id, 'ref' => $t->ref];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'task_progress', description: 'Mettre à jour la progression d’une tâche de 0 à 100 %.')]
    public function progress(int $id, int $progress): array
    {
        global $user;
        $t = $this->task($id);
        if ($progress < 0 || $progress > 100) {
            throw new ToolCallException('Progression attendue entre 0 et 100.');
        }
        $t->progress = $progress;
        if ($t->update($user) <= 0) {
            throw new ToolCallException('Modification de la tâche impossible.');
        }
        return ['id' => $id, 'progress' => $progress];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'task_log_time', description: 'Saisir mon temps en minutes sur une tâche affectée à mon compte. Date AAAA-MM-JJ.')]
    public function logTime(int $id, string $date, int $minutes, string $note = ''): array
    {
        global $user;
        $t = $this->task($id, true);
        if ($minutes < 1 || $minutes > 1440) {
            throw new ToolCallException('Durée attendue entre 1 et 1440 minutes.');
        }
        $sql = 'SELECT t.rowid FROM '.MAIN_DB_PREFIX.'projet_task t WHERE t.rowid = '.$id
            .' AND '.$this->assigned('t.rowid', 'project_task');
        Access::one($sql);
        $t->timespent_date = Access::date($date);
        $t->timespent_duration = $minutes * 60;
        $t->timespent_fk_user = $user->id;
        $t->timespent_withhour = 0;
        $t->timespent_note = $note === '' ? '' : Access::text($note, 16000);
        $timeId = $t->addTimeSpent($user);
        if ($timeId <= 0) {
            throw new ToolCallException('Saisie de temps refusée.');
        }
        return ['task_id' => $id, 'time_id' => (int) $timeId, 'minutes' => $minutes];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'project_opportunity_stages', description: 'Lister les étapes commerciales actives et probabilités de référence des opportunités.')]
    public function stages(int $limit = 25, int $offset = 0): array
    {
        Access::check('projet', 'lire');
        return Access::rows('SELECT rowid AS id, code, label, percent FROM '.MAIN_DB_PREFIX.'c_lead_status WHERE active = 1 ORDER BY position, rowid', $limit, $offset);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'project_opportunity_update', description: 'Renseigner une opportunité sur un projet non clôturé. Confirmer sa référence et indiquer étape, montant HT en devise société et probabilité de 0 à 100.')]
    public function opportunity(int $id, string $expected_ref, int $stage_id, float $amount, float $probability): array
    {
        global $user;
        $p = $this->project($id, true);
        if (!getDolGlobalInt('PROJECT_USE_OPPORTUNITIES') || $expected_ref !== $p->ref || (int) $p->status === \Project::STATUS_CLOSED
            || !is_finite($amount) || $amount < 0 || !is_finite($probability) || $probability < 0 || $probability > 100) {
            throw new ToolCallException('Vérifier la référence, l’état du projet, le montant et la probabilité.');
        }
        Access::one('SELECT rowid FROM '.MAIN_DB_PREFIX.'c_lead_status WHERE active = 1 AND rowid = '.Access::id($stage_id));
        $p->usage_opportunity = 1;
        $p->opp_status = $stage_id;
        $p->opp_amount = $amount;
        $p->opp_percent = $probability;
        Access::transaction(fn (): int => $p->update($user));
        return $this->get($id);
    }
}
