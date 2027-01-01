<?php
/** Journal local hors démo, sans identifiant réel ni accès HTTP. */
use Dolibarr\McpServer\Audit;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__.'/../vendor/autoload.php';

function getDolGlobalInt($key, $default = 0)
{
    return $GLOBALS['retention'] ?? $default;
}

function dol_syslog(string $message, int $level): void
{
    $GLOBALS['warnings'][] = [$message, $level];
}

function checkAudit(bool $ok): void
{
    if (!$ok) {
        throw new RuntimeException('Journal inattendu, ligne '.debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['line']);
    }
}

$conf = (object) ['entity' => 1];
$user = (object) ['id' => 3];
$root = sys_get_temp_dir().'/mcp-audit-'.bin2hex(random_bytes(12));
if (!mkdir($root, 0700)) {
    throw new RuntimeException('Création du répertoire temporaire impossible.');
}
define('DOL_DATA_ROOT', $root);
$day = gmdate('Y-m-d');
$dir = $root.'/mcpserver/audit/1';
$file = $dir.'/'.$day.'.log';
$warnings = [];
try {
    $_SERVER['HTTP_DOLAPIKEY'] = 'SENSIBLE';
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer SENSIBLE';
    Audit::record('thirdparty_create', ['name' => 'SENSIBLE'], ['id' => 42, 'info' => 'SENSIBLE'], 'ok');
    define('MCPSERVER_OAUTH_CLIENT', bin2hex(random_bytes(16)));
    Audit::record('thirdparty_delete', ['id' => 42, 'confirm_name' => 'SENSIBLE'], null, 'pending');
    Audit::record('invoice_get', ['id' => 123], null, 'blocked');
    Audit::record('invoice_get', ['id' => 'SENSIBLE'], 'SENSIBLE', 'error');
    $list = iterator_to_array(Audit::entries($day));
    checkAudit(count($list) === 4 && !str_contains(file_get_contents($file), 'SENSIBLE'));
    checkAudit(array_slice($list[3], 1) === ['3', 'api', 'thirdparty_create', 'id=42', 'ok']);
    checkAudit(array_slice($list[2], 1) === ['3', MCPSERVER_OAUTH_CLIENT, 'thirdparty_delete', 'id=42', 'pending']);
    checkAudit($list[1][5] === 'blocked' && $list[0][5] === 'error');
    $conf->entity = 2;
    checkAudit(!iterator_to_array(Audit::entries($day)) && !iterator_to_array(Audit::entries('../1/'.$day)));
    $conf->entity = 1;
    $retention = 360;
    checkAudit(Audit::days() === 7);
    $retention = 1;
    $old = $dir.'/'.gmdate('Y-m-d', time() - 86400).'.log.1';
    touch($old);
    file_put_contents($file, str_repeat('x', 1048576));
    Audit::record('server_info', [], [], 'ok');
    checkAudit(!file_exists($old) && is_file($file.'.1') && count(iterator_to_array(Audit::entries($day))) === 1);
    checkAudit(!$warnings);
    $conf->entity = 0;
    Audit::record('server_info', [], [], 'ok');
    checkAudit(count($warnings) === 1 && $warnings[0][1] === LOG_ERR);
    echo "Journal MCP — anonymisation des paramètres, statut, entité, rotation et rétention vérifiés.\n";
} finally {
    $files = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
    foreach (new RecursiveIteratorIterator($files, RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($root);
}
