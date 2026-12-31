<?php

namespace Dolibarr\McpServer\Tools;

use Mcp\Server\Exception\ToolCallException;
use Dolibarr\McpServer\Access;
use Mcp\Server\Capability\Attribute\McpTool;

final class InventoryTools
{
    /** Filter products and services independently, including mixed catalogs. */
    private function types(bool $withPrice = false): string
    {
        global $user;
        $types = [];
        foreach (['product', 'service'] as $type => $module) {
            if (isModEnabled($module) && empty($user->socid) && $user->hasRight($module, 'lire')
                && (!$withPrice || !getDolGlobalString('MAIN_USE_ADVANCED_PERMS') || $user->hasRight($module, $module.'_advance', 'read_prices'))) {
                $types[] = $type;
            }
        }
        if (!$types) {
            throw new ToolCallException('Catalogue inaccessible.');
        }
        return "p.entity IN (".getEntity('product').") AND p.fk_product_type IN (".implode(',', $types).")";
    }

    private function catalog(): string
    {
        return "SELECT p.rowid AS id, p.ref, p.label, p.fk_product_type AS product_type, p.price AS price_ht,"
            ." p.price_ttc, p.tva_tx AS vat_rate, p.tosell, p.tobuy FROM ".MAIN_DB_PREFIX."product p WHERE ".$this->types(true);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'product_list', description: 'Chercher par référence ou libellé, type 0 produit ou 1 service. Tarifs de base.')]
    public function products(?string $query = null, ?int $type = null, int $limit = 25, int $offset = 0): array
    {
        $sql = $this->catalog();
        if ($query !== null) {
            $like = Access::like($query);
            $sql .= " AND (p.ref LIKE $like OR p.label LIKE $like)";
        }
        if ($type !== null) {
            $sql .= " AND p.fk_product_type = ".$type;
        }
        return Access::rows($sql." ORDER BY p.ref, p.rowid", $limit, $offset);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'product_get', description: 'Consulter le prix standard HT, TTC et le taux de TVA d’un produit ou service.')]
    public function get(int $id): array
    {
        return Access::one($this->catalog()." AND p.rowid = ".Access::id($id));
    }

    private function editable(int $id, string $right): \Product
    {
        global $db;
        $this->get($id);
        require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
        $product = new \Product($db);
        if ($product->fetch($id) <= 0) {
            throw new ToolCallException('Produit introuvable.');
        }
        Access::check($product->type == 1 ? 'service' : 'product', $right);
        return $product;
    }

    private function price(float $price, float $vat): void
    {
        if (!is_finite($price) || $price < 0 || !is_finite($vat) || $vat < 0 || $vat > 100 || getDolGlobalString('PRODUIT_MULTIPRICES')) {
            throw new ToolCallException('Prix HT ou TVA invalide, ou tarification multi-niveaux active.');
        }
    }

    /** @return array<string,int> */
    #[McpTool(name: 'product_create', description: 'Créer un produit ou service en vente avec tarif HT simple et TVA en %.')]
    public function create(string $ref, string $label, float $price_ht, float $vat_rate, bool $service = false): array
    {
        global $db, $user;
        Access::check($service ? 'service' : 'product', 'creer');
        $this->price($price_ht, $vat_rate);
        require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
        $p = new \Product($db);
        $p->ref = Access::text($ref, 128);
        $p->label = Access::text($label);
        $p->type = $service ? 1 : 0;
        $p->status = 1;
        $p->status_buy = 1;
        $p->price_base_type = 'HT';
        $p->price = $price_ht;
        $p->tva_tx = $vat_rate;
        return ['id' => Access::transaction(fn (): int => $p->create($user))];
    }

    /** @return array<string,int> */
    #[McpTool(name: 'product_update_price', description: 'Modifier le tarif de base HT à TVA constante. Refuse les tarifs complexes.')]
    public function priceUpdate(int $id, float $price_ht): array
    {
        global $user;
        $p = $this->editable($id, 'creer');
        $this->price($price_ht, (float) $p->tva_tx);
        if (!empty($p->price_by_qty) || !empty($p->fk_price_expression) || $p->price_base_type !== 'HT'
            || $price_ht < $p->price_min || !empty($p->default_vat_code) || (float) $p->localtax1_tx != 0 || (float) $p->localtax2_tx != 0) {
            throw new ToolCallException('Vérifier le tarif dans Dolibarr.');
        }
        if ($p->updatePrice($price_ht, 'HT', $user, (float) $p->tva_tx, $p->price_min, 0, $p->tva_npr) < 0) {
            throw new ToolCallException('Mise à jour du prix refusée.');
        }
        return ['id' => $id];
    }

    /** @return array<string,int> */
    #[McpTool(name: 'product_delete', description: 'Supprimer un produit inutilisé après confirmation de sa référence exacte.')]
    public function delete(int $id, string $confirm_ref): array
    {
        global $user;
        $p = $this->editable($id, 'supprimer');
        if ($p->ref !== $confirm_ref || $p->delete($user) <= 0) {
            throw new ToolCallException('Suppression refusée.');
        }
        return ['deleted_id' => $id];
    }

    private function warehouses(): string
    {
        Access::check('stock', 'lire');
        return "SELECT rowid AS id, ref, town, statut AS status FROM ".MAIN_DB_PREFIX."entrepot WHERE entity IN (".getEntity('stock').")";
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'warehouse_list', description: 'Lister les entrepôts et leur statut.')]
    public function locations(int $limit = 25, int $offset = 0): array
    {
        return Access::rows($this->warehouses()." ORDER BY ref, rowid", $limit, $offset);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'warehouse_get', description: 'Consulter un entrepôt.')]
    public function warehouse(int $id): array
    {
        return Access::one($this->warehouses()." AND rowid = ".Access::id($id));
    }

    /** @return array<string,int> */
    #[McpTool(name: 'warehouse_create', description: 'Créer un entrepôt ouvert.')]
    public function open(string $ref, ?string $town = null): array
    {
        global $db, $user;
        Access::check('stock', 'creer');
        require_once DOL_DOCUMENT_ROOT.'/product/stock/class/entrepot.class.php';
        $warehouse = new \Entrepot($db);
        $warehouse->label = Access::text($ref);
        $warehouse->town = $town === null ? '' : Access::text($town, 50);
        $warehouse->statut = 1;
        return ['id' => Access::transaction(fn (): int => $warehouse->create($user))];
    }

    private function stockQuery(string $table, ?int $product, ?int $warehouse): string
    {
        Access::check('stock', 'lire');
        $sql = " FROM ".MAIN_DB_PREFIX.$table." m JOIN ".MAIN_DB_PREFIX."product p ON p.rowid = m.fk_product"
            ." JOIN ".MAIN_DB_PREFIX."entrepot e ON e.rowid = m.fk_entrepot"
            ." WHERE e.entity IN (".getEntity('stock').") AND ".$this->types();
        if ($product !== null) {
            $sql .= " AND p.rowid = ".Access::id($product);
        }
        if ($warehouse !== null) {
            $sql .= " AND e.rowid = ".Access::id($warehouse);
        }
        return $sql;
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'stock_list', description: 'Quantités physiques par produit et entrepôt, y compris les emplacements fermés.')]
    public function stock(?int $product_id = null, ?int $warehouse_id = null, int $limit = 25, int $offset = 0): array
    {
        return Access::rows("SELECT p.rowid AS product_id, p.ref, e.rowid AS warehouse_id, e.ref AS warehouse, m.reel AS quantity"
            .$this->stockQuery('product_stock', $product_id, $warehouse_id)." ORDER BY p.rowid, e.rowid", $limit, $offset);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'stock_movement_list', description: 'Historique des mouvements avec auteur, dates AAAA-MM-JJ incluses.')]
    public function movements(?int $product_id = null, ?int $warehouse_id = null, ?string $from = null, ?string $until = null, int $limit = 25, int $offset = 0): array
    {
        Access::check('stock', 'mouvement', 'lire');
        $sql = "SELECT m.rowid AS id, m.datem, m.fk_product, m.fk_entrepot, m.value, m.label, m.fk_user_author"
            .$this->stockQuery('stock_mouvement', $product_id, $warehouse_id);
        if ($from !== null) {
            Access::date($from);
            $sql .= " AND m.datem >= '$from 00:00:00'";
        }
        if ($until !== null) {
            Access::date($until);
            $sql .= " AND m.datem <= '$until 23:59:59'";
        }
        return Access::rows($sql." ORDER BY m.datem DESC, m.rowid DESC", $limit, $offset);
    }

    /** @return array<string,int> */
    #[McpTool(name: 'stock_movement_create', description: 'Correction manuelle hors lot, quantité signée (+ entrée, − sortie). Confirmer la référence produit.')]
    public function move(int $product_id, int $warehouse_id, float $quantity, string $label, string $confirm_ref): array
    {
        global $db, $user;
        Access::check('stock', 'mouvement', 'creer');
        $product = $this->editable($product_id, 'lire');
        $warehouse = $this->warehouse($warehouse_id);
        if ($product->ref !== $confirm_ref || $product->type != 0 || $product->status_batch || $warehouse['status'] != 1
            || !is_finite($quantity) || $quantity == 0) {
            throw new ToolCallException('Produit, entrepôt ou quantité incompatible.');
        }
        require_once DOL_DOCUMENT_ROOT.'/product/stock/class/mouvementstock.class.php';
        $m = new \MouvementStock($db);
        $id = $m->_create($user, $product_id, $warehouse_id, $quantity, $quantity > 0 ? 0 : 1, 0, Access::text($label));
        if ($id <= 0) {
            throw new ToolCallException('Mouvement refusé.');
        }
        return ['id' => $id];
    }
}
