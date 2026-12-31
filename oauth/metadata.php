<?php
use Dolibarr\McpServer\OAuth\{Server, Settings};
require __DIR__.'/bootstrap.php';

Server::json([
    'issuer' => Settings::issuer(),
    'authorization_endpoint' => Settings::issuer().'/authorize.php',
    'token_endpoint' => Settings::issuer().'/token.php',
    'response_types_supported' => ['code'],
    'grant_types_supported' => ['authorization_code', 'refresh_token'],
    'token_endpoint_auth_methods_supported' => ['none', 'client_secret_basic', 'client_secret_post'],
    'code_challenge_methods_supported' => ['S256'],
    'authorization_response_iss_parameter_supported' => true,
    'scopes_supported' => ['mcp.read', 'mcp.write'],
]);
