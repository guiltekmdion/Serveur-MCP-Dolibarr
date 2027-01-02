<?php

namespace Dolibarr\McpServer;

use Dolibarr\McpServer\Tools\SalesTools;
use Mcp\Server\Exception\ToolCallException;

/** Ne jamais déduire une identité d’une page de recherche tronquée. */
final class Selection
{
    /**
     * Le SQL et le nom du champ sont fixes et fournis par les deux catalogues.
     * Une seule ligne supplémentaire suffit, même avec une limite de 100.
     * @return array{count:int,rows:list<array<string,mixed>>,selection?:array{status:string,has_more:bool,hint:string}}
     */
    public static function page(string $sql, int $limit, int $offset, ?string $field): array
    {
        global $db;
        if ($field === null) {
            return Access::rows($sql, $limit, $offset);
        }
        if ($limit < 1 || $limit > 100 || $offset < 0) {
            throw new ToolCallException('Limite de 1 à 100 et décalage positif ou nul requis.');
        }
        $result = $db->query($sql.$db->plimit($limit + 1, $offset));
        if (!$result || $result === true) {
            throw new ToolCallException('Lecture impossible. Consulter le journal Dolibarr.');
        }
        $rows = [];
        while ($record = $db->fetch_object($result)) {
            $rows[] = get_object_vars($record);
        }
        $db->free($result);
        $more = count($rows) > $limit;
        if ($more) {
            array_pop($rows);
        }
        $count = count($rows);
        [$status, $hint] = match (true) {
            !$count && $offset > 0 => ['incomplete', 'Reprendre la recherche à offset=0 avant de conclure.'],
            !$count => ['none', 'Vérifier la recherche avec l’utilisateur. Ne pas créer de fiche automatiquement.'],
            $count > 1 || $more || $offset > 0 => ['ambiguous', 'Plusieurs résultats. Demander à l’utilisateur de préciser '.$field.' avant de choisir.'],
            default => ['single', 'Vérifier '.$field.' avec la demande avant toute écriture.'],
        };
        return ['count' => $count, 'rows' => $rows, 'selection' => ['status' => $status, 'has_more' => $more, 'hint' => $hint]];
    }

    /** Produits et services peuvent avoir des modules et des droits distincts. */
    public static function productScope(bool $withPrice = false): string
    {
        $types = [];
        foreach (['product', 'service'] as $type => $module) {
            if (Access::can($module, 'lire') && (!$withPrice || !getDolGlobalString('MAIN_USE_ADVANCED_PERMS')
                || Access::can($module, $module.'_advance', 'read_prices'))) {
                $types[] = $type;
            }
        }
        if (!$types) {
            throw new ToolCallException('Catalogue inaccessible.');
        }
        return "p.entity IN (".getEntity('product').") AND p.fk_product_type IN (".implode(',', $types).")";
    }

    /** @var array<string,string>|null Identité relue et approuvée pour cet appel seulement. */
    private static ?array $approved = null;

    /**
     * @template T
     * @param array<string,string>|null $identity
     * @param callable():T $execute
     * @return T
     */
    public static function withApproval(?array $identity, callable $execute): mixed
    {
        $previous = self::$approved;
        self::$approved = $identity;
        try {
            return $execute();
        } finally {
            self::$approved = $previous;
        }
    }

    /**
     * Contrôle indépendant de la recherche de l’assistant, même avec un ID et un code valides.
     * @param array<string,mixed> $args
     * @return array<string,string>|null
     */
    public static function review(string $operation, array $args): ?array
    {
        if (getDolGlobalString('MCPSERVER_STRICT_SALES') !== '1') {
            return null;
        }
        if (in_array($operation, ['contract_create', 'contract_save_line', 'contract_add_service'], true) && isset($args['product_id'])) {
            if (!is_int($args['product_id']) || !is_string($args['expected_product_ref'] ?? null)) {
                throw new ToolCallException('Vérifier le service et fournir expected_product_ref.');
            }
            return self::contractIdentity($args['product_id'], $args['expected_product_ref'], false);
        }
        if (in_array($operation, ['proposal_create', 'order_create', 'invoice_create'], true)) {
            if (!is_int($args['thirdparty_id'] ?? null) || !is_string($args['expected_customer'] ?? null)) {
                throw new ToolCallException('Fournir le client vérifié dans expected_customer.');
            }
            return self::customerIdentity($args['thirdparty_id'], $args['expected_customer'], false);
        }
        if (in_array($operation, ['proposal_add_line', 'order_add_line', 'invoice_add_line'], true)) {
            if (!is_int($args['id'] ?? null)) {
                throw new ToolCallException('Relire le brouillon demandé et confirmer son identifiant.');
            }
            if (isset($args['product_id']) && (!is_int($args['product_id']) || !is_string($args['expected_product_ref'] ?? null))) {
                throw new ToolCallException('Vérifier la référence et fournir expected_product_ref.');
            }
            $product = isset($args['product_id'])
                ? self::productIdentity($args['product_id'], $args['expected_product_ref'], false)['identity'] : null;
            return self::lineIdentity(explode('_', $operation)[0], $args['id'], $product, false);
        }
        return null;
    }

    /** @param array<string,string>|null $actual */
    private static function recheck(?array $actual): void
    {
        if ($actual !== self::$approved) {
            throw new ToolCallException('Sélection modifiée. Relire la fiche et vérifier le choix avec l’utilisateur.');
        }
    }

    public static function customer(int $id, ?string $expectedCustomer): void
    {
        self::recheck(self::customerIdentity($id, $expectedCustomer, true));
    }

    /** @return array<string,string>|null */
    private static function customerIdentity(int $id, ?string $expectedCustomer, bool $lock): ?array
    {
        global $db;
        Access::check('societe', 'lire');
        $from = ' FROM '.MAIN_DB_PREFIX.'societe s WHERE s.entity IN ('.getEntity('societe').')'.Access::scope('s.rowid');
        $customer = Access::one('SELECT s.nom, s.code_client, s.town, s.zip'.$from.' AND s.rowid = '.Access::id($id), $lock);
        $code = $customer['code_client'];
        $name = $customer['nom'];
        $others = $from.' AND s.rowid <> '.$id;
        $strict = getDolGlobalString('MCPSERVER_STRICT_SALES') === '1';
        if (!is_string($name) || trim($name) === '') {
            throw new ToolCallException('Nom client indisponible. Vérifier la fiche dans Dolibarr.');
        }
        if (is_string($code) && trim($code) !== '' && $code !== '-1' && $expectedCustomer === $code) {
            if (self::duplicate($others, 's.code_client', $code, $lock)) {
                throw new ToolCallException('Code client ambigu. Vérifier la fiche dans Dolibarr.');
            }
        } else {
            if ($expectedCustomer !== $name && ($strict || $expectedCustomer !== null)) {
                throw new ToolCallException('Client différent de celui attendu. Relire le tiers et vérifier expected_customer.');
            }
            if (self::duplicate($others, 's.nom', $name, $lock)) {
                throw new ToolCallException('Plusieurs tiers portent ce nom. Demander le code client exact pour expected_customer. Sans code unique, utiliser Dolibarr.');
            }
        }
        if (!$strict) {
            return null;
        }

        // Détecter notamment les variantes locales « Atelier Boréal Tours » et « Atelier Boréal Blois ».
        // Recherche par préfixe, bornée à une autre fiche du périmètre commercial.
        $words = explode(' ', trim($name), 3);
        $prefix = count($words) === 3 ? $words[0].' '.$words[1] : $words[0];
        $condition = " AND (s.nom = '".$db->escape($prefix)."' OR s.nom LIKE '".$db->escape($db->escapeforlike($prefix))." %')";
        if (!Access::rows('SELECT 1'.$others.$condition, 1, forUpdate: $lock)['count']) {
            return null;
        }
        return [
            'reason' => 'Noms de clients proches. Confirmer la fiche et la ville avant création.',
            'name' => $name, 'code' => is_string($code) ? $code : '',
            'town' => is_string($customer['town']) ? $customer['town'] : '',
            'zip' => is_string($customer['zip']) ? $customer['zip'] : '',
        ];
    }

    /** @param array<string,string>|null $product
     * @return array<string,string>|null
     */
    private static function lineIdentity(string $kind, int $id, ?array $product, bool $lock): ?array
    {
        if (getDolGlobalString('MCPSERVER_STRICT_SALES') !== '1') {
            return null;
        }
        $draft = (new SalesTools())->draftChoice($kind, $id, $lock);
        if ($draft === null) {
            return $product;
        }
        if ($product !== null) {
            $draft['reason'] .= ' '.$product['reason'];
            $draft += $product;
        }
        return $draft;
    }

    /** @return 0|1|null */
    public static function line(string $kind, int $id, ?int $productId, ?string $expectedProductRef): ?int
    {
        $product = $productId !== null ? self::productIdentity($productId, $expectedProductRef, true) : null;
        self::recheck(self::lineIdentity($kind, $id, $product['identity'] ?? null, true));
        return $product['type'] ?? null;
    }

    /** @return array<string,string>|null */
    private static function contractIdentity(int $id, string $ref, bool $lock): ?array
    {
        if (!ToolRegistry::available('product_get')) {
            throw new ToolCallException('Activer la consultation du catalogue avant de lier un service.');
        }
        $product = self::productIdentity($id, $ref, $lock);
        if ($product['type'] !== 1) {
            throw new ToolCallException('Seul un service en vente peut être ajouté au contrat.');
        }
        return $product['identity'];
    }

    public static function contractService(?int $id, ?string $ref): int
    {
        if ($id === null && $ref === null) {
            return 0;
        }
        if ($id === null || $ref === null) {
            throw new ToolCallException('Fournir ensemble product_id et expected_product_ref pour un service du catalogue.');
        }
        self::recheck(self::contractIdentity($id, $ref, true));
        return $id;
    }

    /** @return array{type:0|1,identity:array<string,string>|null} */
    private static function productIdentity(int $id, ?string $expectedProductRef, bool $lock): array
    {
        $from = ' FROM '.MAIN_DB_PREFIX.'product p WHERE '.self::productScope(true);
        $item = Access::one('SELECT p.fk_product_type, p.ref, p.label'.$from.' AND p.tosell = 1 AND p.rowid = '.Access::id($id), $lock);
        $others = $from.' AND p.rowid <> '.$id;
        $strict = getDolGlobalString('MCPSERVER_STRICT_SALES') === '1';
        if ($expectedProductRef !== null && ($item['ref'] !== $expectedProductRef || trim($expectedProductRef) === ''
            || self::duplicate($others, 'p.ref', $expectedProductRef, $lock))) {
            throw new ToolCallException('Référence produit différente ou ambiguë. Vérifier expected_product_ref.');
        }
        $label = is_string($item['label']) ? $item['label'] : '';
        $ambiguous = ($strict || $expectedProductRef === null)
            && (trim($label) === '' || self::duplicate($others, 'p.label', $label, $lock));
        if ($expectedProductRef === null && ($strict || $ambiguous)) {
            throw new ToolCallException('Article à préciser. Demander sa référence exacte et fournir expected_product_ref.');
        }
        $type = match ($item['fk_product_type']) {
            0, '0' => 0,
            1, '1' => 1,
            default => throw new ToolCallException('Produit ou service standard requis.'),
        };
        return ['type' => $type, 'identity' => $strict && $ambiguous ? [
            'reason' => 'Libellé absent ou partagé. Confirmer la référence exacte avant ajout.',
            'label' => $label, 'ref' => $expectedProductRef ?? '',
        ] : null];
    }

    private static function duplicate(string $others, string $column, string $value, bool $lock): bool
    {
        global $db;
        return Access::rows('SELECT 1'.$others.' AND '.$column." = '".$db->escape($value)."'", 1, forUpdate: $lock)['count'] > 0;
    }
}
