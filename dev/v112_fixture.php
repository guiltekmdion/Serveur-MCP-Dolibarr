<?php
/** Démo jetable locale. Ajouter un temps de collègue et relier une saisie et une fiche à une facture de cette recette. */
if (PHP_SAPI !== 'cli' || ($argv[1] ?? null) !== '--write-demo' || !getenv('MCP_DEMO_HTDOCS')) {
    http_response_code(404);
    exit(1);
}
define('NOSESSION', '1');
require getenv('MCP_DEMO_HTDOCS').'/master.inc.php';
require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/projet/class/task.class.php';
require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
require_once DOL_DOCUMENT_ROOT.'/fichinter/class/fichinter.class.php';

$task = new Task($db);
$time = new TimeSpent($db);
$project = new Project($db);
$invoice = new Facture($db);
$intervention = new Fichinter($db);
$colleague = new User($db);
if (!empty($dolibarr_main_prod) || $dolibarr_main_db_host !== '127.0.0.1' || !getDolGlobalInt('MAIN_DISABLE_ALL_MAILS')
    || $user->fetch(1) <= 0 || $user->api_key !== 'demo-mcp-key-123' || $invoice->fetch((int) $argv[2]) <= 0
    || $invoice->fetch_thirdparty() <= 0 || $invoice->thirdparty->name !== 'Assistance MCP '.$argv[3]
    || $task->fetch((int) $argv[4]) <= 0 || $project->fetch($task->fk_project) <= 0 || $project->socid != $invoice->socid
    || $time->fetch((int) $argv[5]) <= 0 || $time->fk_element != $task->id || $time->elementtype !== 'task'
    || $time->fk_user != $user->id || !empty($time->invoice_id) || $intervention->fetch((int) $argv[6]) <= 0
    || $intervention->socid != $invoice->socid || $colleague->fetch((int) $argv[7]) <= 0 || $colleague->login !== 'limited') {
    throw new RuntimeException('Démo locale requise avec les pièces de cette recette.');
}
$user->getrights();
$time->invoice_id = $invoice->id;
$task->timespent_date = $time->element_date;
$task->timespent_duration = 1200;
$task->timespent_fk_user = $colleague->id;
$task->timespent_withhour = 0;
$task->timespent_note = 'Temps collègue';
if ($time->update($user) <= 0 || $task->addTimeSpent($user) <= 0 || $invoice->add_object_linked('fichinter', $intervention->id) <= 0) {
    throw new RuntimeException('Création de la fixture refusée.');
}
