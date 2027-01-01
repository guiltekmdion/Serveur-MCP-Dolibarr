<?php
/** Démo jetable locale. Champs supplémentaires et articles de test. */
if (PHP_SAPI !== 'cli' || ($argv[1] ?? null) !== '--write-demo' || !getenv('MCP_DEMO_HTDOCS')) {
    http_response_code(404);
    exit(1);
}
define('NOSESSION', '1');
require getenv('MCP_DEMO_HTDOCS').'/master.inc.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
if (!empty($dolibarr_main_prod) || $dolibarr_main_db_host !== '127.0.0.1' || !getDolGlobalInt('MAIN_DISABLE_ALL_MAILS')
    || $user->fetch(1) <= 0 || $user->api_key !== 'demo-mcp-key-123' || !preg_match('/^[0-9a-f]{10}$/D', $argv[2] ?? '')) {
    throw new RuntimeException('Démo locale requise.');
}
$user->getrights();
if (isset($argv[3])) {
    require_once DOL_DOCUMENT_ROOT.'/contrat/class/contrat.class.php';
    require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';
    $contract = new Contrat($db);
    if ($contract->fetch((int) $argv[3]) <= 0 || $contract->fetch_thirdparty() <= 0
        || $contract->thirdparty->name !== 'Documentation '.$argv[2]) {
        throw new RuntimeException('Contrat de test requis.');
    }
    $dir = getMultidirOutput($contract, '', 1);
    if (!$dir || basename($dir) !== $contract->ref || dol_mkdir($dir) < 0
        || !file_put_contents($dir.'/recette.pdf', "%PDF-1.4\n%%EOF\n")) {
        throw new RuntimeException('Pièce de test indisponible.');
    }
    exit(0);
}
$extra = new ExtraFields($db);
foreach (['propal', 'commande', 'facture'] as $table) {
    $labels = $extra->fetch_name_optionals_label($table);
    foreach (['mcptext' => '1', 'mcphidden' => '0'] as $name => $list) {
        if (!isset($labels[$name]) && $extra->addExtraField($name, $name, 'varchar', 1, '32', $table, list: $list) <= 0) {
            throw new RuntimeException('Échec de préparation des champs de recette.');
        }
    }
}
foreach ([0, 1, 9] as $status) {
    $ref = 'MCP'.$argv[2].$status;
    if (!$db->query('INSERT INTO '.MAIN_DB_PREFIX.'knowledgemanagement_knowledgerecord'
        ." (ref, date_creation, fk_user_creat, question, answer, status) VALUES ('$ref', NOW(), 1, '$ref', '<b>Exemple</b>', $status)")) {
        throw new RuntimeException('Échec de préparation de la base de connaissances.');
    }
}
