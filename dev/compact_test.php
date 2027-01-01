<?php
/** Vérifications sans base appelées par catalog_test.php, avec le SDK et le transport HTTP réels. */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function compactCall(string $name, array $arguments, bool $error = false): array
{
    $reply = json_decode(requestCatalog('tools/call', ['name' => $name, 'arguments' => (object) $arguments]), true, flags: JSON_THROW_ON_ERROR);
    $failure = ($reply['error']['code'] ?? null) === -32602 || ($reply['result']['isError'] ?? false);
    verify($failure === $error && !isset($reply['error']['data']['internal']), 'Résultat inattendu de '.$name.' '.json_encode($reply));
    if ($error) {
        return $reply;
    }
    verify(isset($reply['result']['structuredContent']), 'Résultat absent pour '.$name);
    return $reply['result']['structuredContent'];
}

function compareCompactCatalog(array $expected, string $profile): void
{
    global $settings;
    $settings['MCPSERVER_COMPACT'] = '1';
    $entries = catalog('Compact, '.$profile);
    $writes = array_filter($expected, fn ($tool) => !$tool['annotations']['readOnlyHint']);
    verify(isset($entries['dolibarr_write']) === (bool) $writes, 'Entrée écriture incohérente');
    foreach ($entries as $name => $entry) {
        $read = $name !== 'dolibarr_write';
        verify($entry['annotations']['readOnlyHint'] === $read && $entry['annotations']['destructiveHint'] !== $read,
            'Annotation incorrecte pour '.$name);
    }
    $offset = 0;
    $seen = [];
    do {
        $page = compactCall('dolibarr_search', ['limit' => 20, 'offset' => $offset]);
        verify($page['total'] === count($expected) && count($page['tools']) <= 20, 'Pagination incorrecte');
        foreach ($page['tools'] as $item) {
            $name = $item['name'];
            verify(isset($expected[$name]) && !isset($seen[$name]) && !isset($item['inputSchema']), 'Index incorrect pour '.$name);
            verify($item['readOnlyHint'] === $expected[$name]['annotations']['readOnlyHint'], 'Type incorrect pour '.$name);
            $seen[$name] = compactCall('dolibarr_describe', compact('name'));
            verify($seen[$name] === $expected[$name], 'Le schéma diffère du mode standard pour '.$name);
        }
        $offset = $page['next_offset'];
        verify($offset === null || ($offset > 0 && $offset === count($seen)), 'Décalage incorrect');
    } while ($offset !== null);
    verify(count($seen) === count($expected), 'Opération non retrouvée');
    $after = json_decode(requestCatalog('tools/list'), true, flags: JSON_THROW_ON_ERROR);
    verify($entries === array_column($after['result']['tools'], null, 'name'), 'Catalogue modifié par la recherche');
    $settings['MCPSERVER_COMPACT'] = '0';
}

function compactChecks(array $full): void
{
    global $settings, $user;
    // Le SDK doit refuser les valeurs inconnues avant tout traitement métier.
    $kinds = array_keys((new ReflectionClass(Dolibarr\McpServer\Tools\SalesTools::class))->getConstant('TYPES'));
    foreach ($full as $name => $tool) {
        if (str_starts_with($name, 'sales_') && isset($tool['inputSchema']['properties']['kind'])) {
            verify(($tool['inputSchema']['properties']['kind']['enum'] ?? []) === $kinds, 'Types de pièce incomplets pour '.$name);
        }
    }
    foreach ([
        ['sales_links', 'target_kind', $kinds],
        ['proposal_close', 'decision', ['accepted', 'refused']],
        ['sales_contact', 'role_code', ['BILLING', 'SHIPPING', 'CUSTOMER']],
        ['sales_contact', 'action', ['add', 'remove']],
        ['order_status', 'action', ['close', 'reopen']],
    ] as [$name, $field, $choices]) {
        verify(($full[$name]['inputSchema']['properties'][$field]['enum'] ?? []) === $choices, 'Choix incomplets pour '.$name.'.'.$field);
    }
    $invalid = ['name' => 'proposal_close', 'arguments' => ['id' => 1, 'decision' => 'maybe', 'expected_ref' => 'D1', 'expected_total_ttc' => 50]];
    $failure = compactCall($invalid['name'], $invalid['arguments'], true);
    verify(($failure['error']['data']['validation_errors'][0]['keyword'] ?? '') === 'enum', 'Choix invalide admis en standard');
    compareCompactCatalog($full, 'tous les domaines');
    $settings['MCPSERVER_COMPACT'] = '1';
    $missing = compactCall('dolibarr_search', ['query' => 'zzzclientintrouvable']);
    verify($missing['total'] === 0 && str_contains($missing['hint'], 'thirdparty_list') && str_contains($missing['hint'], 'product_list'), 'Recherche de données mal orientée');
    $failure = compactCall('dolibarr_write', $invalid, true);
    verify(($failure['error']['code'] ?? 0) === -32602, 'Choix invalide admis en compact');
    $read = compactCall('dolibarr_read', ['name' => 'server_info']);
    verify($read === compactCall('server_info', []) && $read['compact'], 'Contexte incohérent');
    $help = compactCall('dolibarr_help', ['query' => 'sous-totaux']);
    verify($help === compactCall('dolibarr_read', ['name' => 'dolibarr_help', 'arguments' => ['query' => 'sous-totaux']]), 'Guide incohérent');
    rejectCall('thirdparty_list');
    rejectCall('sales_validate');
    foreach (['dolibarr_search', 'dolibarr_describe', 'dolibarr_read', 'dolibarr_write', 'delete', 'ToolRegistry::handle', 'unknown'] as $name) {
        compactCall('dolibarr_describe', compact('name'), true);
        compactCall('dolibarr_read', compact('name'), true);
        compactCall('dolibarr_write', compact('name'), true);
    }
    foreach (['dolibarr_read' => 'sales_validate', 'dolibarr_write' => 'thirdparty_list'] as $entry => $name) {
        compactCall($entry, compact('name'), true);
    }
    foreach ([['limit' => 0], ['limit' => 21], ['offset' => -1], ['query' => str_repeat('a', 513)], ['other' => 1]] as $arguments) {
        compactCall('dolibarr_search', $arguments, true);
    }
    foreach ([null, [], 2, 'id', ['_request' => null], ['_session' => 1], ['extra' => 'x']] as $arguments) {
        compactCall('dolibarr_read', ['name' => 'server_info', 'arguments' => $arguments], true);
    }
    compactCall('dolibarr_read', ['name' => 'server_info', 'limit' => 1], true);
    compactCall('dolibarr_write', ['name' => 'sales_validate', 'arguments' => ['id' => 1]], true);
    compactCall('dolibarr_read', ['name' => 'thirdparty_list', 'arguments' => ['limit' => '1']], true);
    foreach (['MCPSERVER_ALLOW_EMAIL' => 'proposal_reminder_send', 'MCPSERVER_ALLOW_DOWNLOAD' => 'document_download',
        'MCPSERVER_ALLOW_UPLOAD' => 'document_attach'] as $flag => $operation) {
        $settings[$flag] = '0';
        compactCall('dolibarr_describe', ['name' => $operation], true);
        verify(compactCall('dolibarr_search', ['query' => $operation])['tools'] === [], 'Fuite dans la recherche');
        $settings[$flag] = '1';
    }
    $settings['MCPSERVER_DOMAINS'] = 'crm';
    $missing = compactCall('dolibarr_search', ['query' => 'zzzclientintrouvable']);
    verify(str_contains($missing['hint'], 'thirdparty_list') && !str_contains($missing['hint'], 'product_list'), 'Suggestion hors périmètre');
    compactCall('dolibarr_read', ['name' => 'invoice_list'], true);
    compactCall('dolibarr_write', ['name' => 'invoice_create'], true);
    $user->denied = ['societe.creer.'];
    compactCall('dolibarr_describe', ['name' => 'thirdparty_create'], true);
    $user->denied = [];
    $user->socid = 10;
    $settings['MCPSERVER_COMPACT'] = '0';
    $external = catalog('Compte externe');
    verify(count($external) === 3, 'Périmètre externe incorrect');
    compareCompactCatalog($external, 'compte externe');
    $user->socid = 0;
    $settings['MCPSERVER_DOMAINS'] = 'all';
}
