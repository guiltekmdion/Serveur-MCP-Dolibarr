<?php
/** Registre temporaire isolé, sans Dolibarr, clé réelle ni requête réseau. */
use Dolibarr\McpServer\WriteGuard;
use Mcp\Server\Exception\ToolCallException;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__.'/../vendor/autoload.php';

function dol_mkdir(string $dir): void
{
    if (!mkdir($dir, 0700, true)) {
        throw new RuntimeException('Création du répertoire temporaire impossible.');
    }
}

function expectDuplicate(callable $attempt): void
{
    try {
        $attempt();
    } catch (ToolCallException $e) {
        if (str_contains($e->getMessage(), 'déjà demandée')) {
            return;
        }
        throw $e;
    }
    throw new RuntimeException('Doublon accepté.');
}

$root = sys_get_temp_dir().'/mcp-write-'.bin2hex(random_bytes(12));
define('DOL_DATA_ROOT', $root);
$conf = (object) ['entity' => 1];
$user = (object) ['id' => 1];
$key = ['guiltek.fr/idempotencyKey' => bin2hex(random_bytes(16))];
unset($_SERVER['HTTP_IDEMPOTENCY_KEY']);
try {
    WriteGuard::reserve($key);
    expectDuplicate(fn () => WriteGuard::reserve($key));
    WriteGuard::reminder(123);
    $user->id = 2;
    WriteGuard::reserve($key);
    expectDuplicate(fn () => WriteGuard::reminder(123));
    $conf->entity = 2;
    WriteGuard::reserve($key);
    WriteGuard::reminder(123);
    // Simuler l’expiration sans modifier l’horloge.
    foreach (glob($root.'/mcpserver/requests/2/*/*') as $marker) {
        if (filesize($marker) !== 0 || !touch($marker, time() - 86401)) {
            throw new RuntimeException('Marqueur inattendu.');
        }
    }
    WriteGuard::reserve($key);
    WriteGuard::reminder(123);
    echo "Registre d’écriture — isolement des utilisateurs et entités, relances et expiration vérifiés.\n";
} finally {
    if (is_dir($root)) {
        $files = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
        foreach (new RecursiveIteratorIterator($files, RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($root);
    }
}
