<?php
use Dolibarr\McpServer\OAuth\{Server, Settings};
require __DIR__.'/bootstrap.php';

Server::json([
    'resource' => Settings::resource(),
    'authorization_servers' => [Settings::issuer()],
    'bearer_methods_supported' => ['header'],
    'scopes_supported' => ['mcp.read', 'mcp.write'],
]);
