<?php

namespace Dolibarr\McpServer;

use Mcp\Server\Exception\ToolCallException;

/** Garde commune. Les noms de colonnes et requêtes viennent exclusivement du module. */
final class Access
{
    public const VERSION = "1.19.0";

    public static function can(string $module, string $right, ?string $subright = null): bool
    {
        global $user;
        $enabled = match ($module) {
            'produit' => isModEnabled('product'),
            'user' => true, // module système
            'fournisseur' => isModEnabled(in_array($right, ['commande', 'supplier_order_advance'], true) ? 'supplier_order' : 'supplier_invoice'),
            default => isModEnabled($module),
        };
        return $enabled && empty($user->socid) && $user->hasRight($module, $right, $subright ?? '');
    }

    public static function check(string $module, string $right, ?string $subright = null): void
    {
        if (!self::can($module, $right, $subright)) {
            throw new ToolCallException('Module indisponible ou permission refusée.');
        }
        if (!in_array($subright ?? $right, ['lire', 'read', 'readall', 'voir', 'show'], true)) {
            self::write();
        }
    }

    public static function readOnly(): bool
    {
        return getDolGlobalString('MCPSERVER_READONLY', '1') !== '0'
            || (defined('MCPSERVER_OAUTH_READONLY') && MCPSERVER_OAUTH_READONLY);
    }

    public static function write(): void
    {
        if (self::readOnly()) {
            throw new ToolCallException('Serveur MCP en lecture seule.');
        }
    }

    public static function id(int $id): int
    {
        if ($id < 1) {
            throw new ToolCallException('Identifiant positif requis.');
        }
        return $id;
    }

    public static function date(string $iso): int
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $iso, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new ToolCallException('Date attendue au format AAAA-MM-JJ.');
        }
        $stamp = dol_mktime(12, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1]);
        if (!is_int($stamp)) {
            throw new ToolCallException('Date hors limites.');
        }
        return $stamp;
    }

    public static function text(string $value, int $max = 255): string
    {
        $value = trim($value);
        if ($value === '' || strlen($value) > $max || str_contains($value, "\0") || strip_tags($value) !== $value) {
            throw new ToolCallException('Texte vide, trop long ou contenant des balises.');
        }
        return $value;
    }

    public static function email(string $value): string
    {
        if (!filter_var($value, FILTER_VALIDATE_EMAIL)) {
            throw new ToolCallException('Adresse électronique invalide.');
        }
        return $value;
    }

    public static function like(string $query): string
    {
        global $db;
        return "'%".$db->escape($db->escapeforlike(self::text($query, 128)))."%'";
    }

    /** Le périmètre commercial est vérifié même sur une lecture par identifiant. */
    public static function scope(string $column, bool $allowUnlinked = false): string
    {
        global $user;
        if (!empty($user->socid)) {
            return " AND ".$column." = ".self::id((int) $user->socid);
        }
        if ($user->hasRight('societe', 'client', 'voir')) {
            return '';
        }
        return " AND (".($allowUnlinked ? $column." IS NULL OR " : "").$column." IN (SELECT sc.fk_soc FROM ".MAIN_DB_PREFIX
            ."societe_commerciaux sc WHERE sc.fk_user = ".self::id((int) $user->id)."))";
    }

    public static function party(int $id, bool $forUpdate = false): void
    {
        global $user;
        if (!isModEnabled('societe') || !$user->hasRight('societe', 'lire')) {
            throw new ToolCallException('Lecture des tiers refusée.');
        }
        self::one("SELECT s.rowid FROM ".MAIN_DB_PREFIX."societe s WHERE s.rowid = ".self::id($id)
            ." AND s.entity IN (".getEntity('societe').")".self::scope('s.rowid'), $forUpdate);
    }

    /** @return array{count:int,rows:list<array<string,mixed>>} */
    public static function rows(string $sql, int $limit = 25, int $offset = 0, bool $forUpdate = false): array
    {
        global $db;
        if ($limit < 1 || $limit > 100 || $offset < 0) {
            throw new ToolCallException('Limite de 1 à 100 et décalage positif ou nul requis.');
        }
        $result = $db->query($sql.$db->plimit($limit, $offset).($forUpdate ? ' FOR UPDATE' : ''));
        if (!$result || $result === true) {
            throw new ToolCallException('Lecture impossible. Consulter le journal Dolibarr.');
        }
        $rows = [];
        while ($record = $db->fetch_object($result)) {
            $rows[] = get_object_vars($record);
        }
        $db->free($result);
        return ['count' => count($rows), 'rows' => $rows];
    }

    /** @return array<string,mixed> */
    public static function one(string $sql, bool $forUpdate = false): array
    {
        return self::rows($sql, 1, forUpdate: $forUpdate)['rows'][0] ?? throw new ToolCallException('Objet introuvable ou accès refusé.');
    }

    /** Appeler après verrouillage et contrôle du bon, avant sa clôture native. */
    public static function checkStockBeforeClose(string $origin, int $id): void
    {
        $atValidation = match ($origin) {
            'reception' => getDolGlobalInt('STOCK_CALCULATE_ON_RECEPTION'),
            'shipping' => getDolGlobalInt('STOCK_CALCULATE_ON_SHIPMENT'),
            default => throw new ToolCallException('Origine de mouvement inconnue.'),
        };
        $movements = 'SELECT fk_product, fk_entrepot, value AS qty FROM '.MAIN_DB_PREFIX.'stock_mouvement'
            ." WHERE origintype = '$origin' AND fk_origin = ".self::id($id);
        if (!$atValidation) {
            if (self::rows($movements, 1)['count']) {
                throw new ToolCallException('Mouvement de stock déjà enregistré. Contrôler le paramétrage et le bon avant clôture.');
            }
            return;
        }

        // Dolibarr signe les sorties en négatif et peut répartir un article sur plusieurs lots.
        // Soustraire les quantités attendues par produit et entrepôt, sans compenser deux articles différents.
        $receipt = $origin === 'reception';
        $lines = 'SELECT d.fk_product, d.fk_entrepot, '.($receipt ? '-d.qty' : 'd.qty').' AS qty'
            .' FROM '.MAIN_DB_PREFIX.($receipt ? 'receptiondet_batch' : 'expeditiondet').' d'
            .' JOIN '.MAIN_DB_PREFIX.'product p ON p.rowid = d.fk_product AND p.stockable_product = 1'
            .' WHERE d.'.($receipt ? 'fk_reception' : 'fk_expedition').' = '.$id
            .' AND p.fk_product_type IN ('.(getDolGlobalString('STOCK_SUPPORTS_SERVICES') ? '0,1' : '0').')';
        $gap = 'SELECT fk_product FROM ('.$lines.' UNION ALL '.$movements.') balance'
            .' GROUP BY fk_product, fk_entrepot HAVING COUNT(qty) <> COUNT(*) OR SUM(CAST(qty AS DECIMAL(32,8))) <> 0';
        if (self::rows($gap, 1)['count']) {
            throw new ToolCallException('Quantités de stock incohérentes avec le bon. Vérifier les mouvements par produit et entrepôt avant clôture.');
        }
    }

    /** @param callable():int $operation */
    public static function transaction(callable $operation): int
    {
        global $db;
        self::write();
        if (!$db->begin()) {
            throw new ToolCallException('Transaction indisponible.');
        }
        try {
            $id = $operation();
            if ($id <= 0 || !$db->commit()) {
                throw new ToolCallException('Enregistrement impossible.');
            }
            return $id;
        } catch (\Throwable $e) {
            $db->rollback();
            throw $e;
        }
    }
}
