<?php

namespace Dolibarr\McpServer;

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

    /** Appeler dans la transaction de création. Un homonyme exige le code client exact. */
    public static function customer(int $id, ?string $expectedCustomer): void
    {
        Access::check('societe', 'lire');
        $from = ' FROM '.MAIN_DB_PREFIX.'societe s WHERE s.entity IN ('.getEntity('societe').')'.Access::scope('s.rowid');
        $customer = Access::one('SELECT s.nom, s.code_client'.$from.' AND s.rowid = '.Access::id($id), true);
        $code = $customer['code_client'];
        $name = $customer['nom'];
        $others = $from.' AND s.rowid <> '.$id;
        if (is_string($code) && trim($code) !== '' && $code !== '-1' && $expectedCustomer === $code) {
            if (self::duplicate($others, 's.code_client', $code)) {
                throw new ToolCallException('Code client ambigu. Vérifier la fiche dans Dolibarr.');
            }
            return;
        }
        if (!is_string($name) || trim($name) === '' || ($expectedCustomer !== null && $expectedCustomer !== $name)) {
            throw new ToolCallException('Client différent de celui attendu. Relire le tiers et vérifier expected_customer.');
        }
        if (self::duplicate($others, 's.nom', $name)) {
            throw new ToolCallException('Plusieurs tiers portent ce nom. Demander le code client exact pour expected_customer. Sans code unique, utiliser Dolibarr.');
        }
        if ($expectedCustomer === null && getDolGlobalString('MCPSERVER_STRICT_SALES') === '1') {
            throw new ToolCallException('Fournir le code client ou le nom exact vérifié dans expected_customer.');
        }
    }

    /** Appeler sous transaction juste avant l’ajout d’un produit ou d’un service.
     * @return 0|1
     */
    public static function product(int $id, ?string $expectedProductRef): int
    {
        $from = ' FROM '.MAIN_DB_PREFIX.'product p WHERE '.self::productScope(true);
        $item = Access::one('SELECT p.fk_product_type, p.ref, p.label'.$from.' AND p.tosell = 1 AND p.rowid = '.Access::id($id), true);
        $others = $from.' AND p.rowid <> '.$id;
        if ($expectedProductRef !== null) {
            if ($item['ref'] !== $expectedProductRef || trim($expectedProductRef) === ''
                || self::duplicate($others, 'p.ref', $expectedProductRef)) {
                throw new ToolCallException('Référence produit différente ou ambiguë. Vérifier expected_product_ref.');
            }
        } elseif (getDolGlobalString('MCPSERVER_STRICT_SALES') === '1' || !is_string($item['label'])
            || trim($item['label']) === '' || self::duplicate($others, 'p.label', $item['label'])) {
            throw new ToolCallException('Article à préciser. Demander sa référence exacte et fournir expected_product_ref.');
        }
        return match ($item['fk_product_type']) {
            0, '0' => 0,
            1, '1' => 1,
            default => throw new ToolCallException('Produit ou service standard requis.'),
        };
    }

    /** Une seule autre fiche visible suffit. Les colonnes d’identité sont indexées. */
    private static function duplicate(string $others, string $column, string $value): bool
    {
        global $db;
        return Access::rows('SELECT 1'.$others.' AND '.$column." = '".$db->escape($value)."'", 1, forUpdate: true)['count'] > 0;
    }
}
