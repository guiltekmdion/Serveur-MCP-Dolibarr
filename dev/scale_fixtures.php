<?php
/** Remplissage synthétique MariaDB pour scale_test.py. Tables vides sur démo locale exclusivement. */
$htdocs = getenv('MCP_DEMO_HTDOCS');
if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== '--write-demo' || getenv('MCPSERVER_DEMO') !== '1'
    || !$htdocs || realpath($htdocs.'/custom/mcpserver/dev') !== __DIR__) {
    exit(1);
}
define('NOSESSION', '1');
require $htdocs.'/master.inc.php';
if (!empty($dolibarr_main_prod) || $dolibarr_main_db_host !== '127.0.0.1' || $dolibarr_main_db_type !== 'mysqli'
    || (int) $conf->entity !== 1 || !getDolGlobalInt('MAIN_DISABLE_ALL_MAILS')
    || $user->fetch(1) <= 0 || $user->api_key !== 'demo-mcp-key-123') {
    throw new RuntimeException('Démo locale jetable avec e-mails neutralisés requise.');
}
$prefix = MAIN_DB_PREFIX;
foreach (['societe', 'product', 'facture', 'facturedet'] as $table) {
    $rows = $db->query('SELECT rowid FROM '.$prefix.$table.' LIMIT 1');
    if (!$rows || $db->num_rows($rows)) {
        throw new RuntimeException('La démo doit être vierge. Table à vérifier : '.$table);
    }
    $db->free($rows);
}

// Tables de séquences MariaDB. Peuplement en un seul lot sans simuler les écritures métier.
$db->begin();
try {
    $queries = [
        "INSERT INTO {$prefix}societe (rowid, nom, code_client, client, status, town, email)
         SELECT seq, CONCAT('Atelier ', LPAD(CEIL(seq/2),5,'0'), IF(MOD(seq,2),' Nord',' Sud')),
                CONCAT('CL-',LPAD(seq,5,'0')), 1, 1, IF(MOD(seq,2),'Lille','Tours'), CONCAT('test',seq,'@example.invalid')
         FROM seq_1_to_20000",
        "INSERT INTO {$prefix}product (rowid, ref, label, fk_product_type, tosell, price_base_type, price, price_ttc, tva_tx)
         SELECT seq, CONCAT('ART-',LPAD(seq,5,'0')), CONCAT('Composant ',LPAD(CEIL(seq/2),5,'0')),
                0, 1, 'HT', 1+MOD(seq-1,100), (1+MOD(seq-1,100))*1.2, 20
         FROM seq_1_to_10000",
        "INSERT INTO {$prefix}facture (rowid, ref, fk_soc, datec, datef, date_valid, date_lim_reglement,
                fk_user_author, fk_user_valid, fk_statut, total_ht, total_tva, total_ttc, multicurrency_code)
         SELECT seq, CONCAT('FA-',LPAD(seq,5,'0')), 1+MOD(seq-1,20000), jour, jour, jour, jour+INTERVAL 30 DAY,
                1, 1, 1, ht, ht*0.2, ht*1.2, 'EUR'
         FROM (SELECT seq, ADDDATE('2025-01-01', MOD(seq-1,365)) AS jour,
                      (1+MOD(seq-1,100))*(1+MOD(seq-1,5)) AS ht FROM seq_1_to_50000) f",
        "INSERT INTO {$prefix}facturedet (fk_facture, fk_product, rang, description, subprice, qty, tva_tx, total_ht, total_tva, total_ttc)
         SELECT rowid, 1+MOD(rowid-1,10000), 1, 'Composant', 1+MOD(rowid-1,100), 1+MOD(rowid-1,5), 20,
                total_ht, total_tva, total_ttc FROM {$prefix}facture",
    ];
    foreach ($queries as $query) {
        if (!$db->query($query)) {
            throw new RuntimeException($db->lasterror());
        }
    }
    $db->commit();
} catch (Throwable $e) {
    $db->rollback();
    throw $e;
}
