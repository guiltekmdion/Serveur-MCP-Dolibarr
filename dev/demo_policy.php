<?php
/** Profil de recette exhaustive. Ne jamais utiliser sur une instance réelle. */
if (PHP_SAPI !== 'cli' || getenv('MCPSERVER_DEMO') !== '1') {
    exit(1);
}
define('DOL_DOCUMENT_ROOT', getenv('MCP_DEMO_HTDOCS') ?: realpath(__DIR__.'/../../..'));
require_once __DIR__.'/../vendor/autoload.php';
$names = array_keys(iterator_to_array(\Dolibarr\McpServer\ToolRegistry::definitions()));
echo 'custom:'.implode(',', $names);
