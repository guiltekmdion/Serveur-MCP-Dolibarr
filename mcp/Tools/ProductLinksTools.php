<?php

namespace Dolibarr\McpServer\Tools;

use Dolibarr\McpServer\Access;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Exception\ToolCallException;

final class ProductLinksTools
{
    /** La fiche et les objets liés doivent appartenir à l'entité active pour une modification. */
    public static function product(int $id, ?string $expectedRef = null, bool $allowService = false): \Product
    {
        global $db, $conf;
        $write = $expectedRef !== null;
        $sql = 'SELECT fk_product_type FROM '.MAIN_DB_PREFIX.'product WHERE rowid = '.Access::id($id)
            .' AND entity IN ('.($write ? (int) $conf->entity : getEntity('product')).')';
        $row = Access::rows($sql, 1, 0, $write)['rows'][0] ?? [];
        if (!is_numeric($row['fk_product_type'] ?? null) || !in_array((int) $row['fk_product_type'], $allowService ? [0, 1] : [0], true)) {
            throw new ToolCallException('Article inaccessible.');
        }
        $module = (int) $row['fk_product_type'] === 0 ? 'product' : 'service';
        Access::check($module, 'lire');
        if ($write) {
            Access::check($module, 'creer');
        }
        require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
        $p = new \Product($db);
        if ($p->fetch($id) <= 0 || ($write && $p->ref !== $expectedRef)) {
            throw new ToolCallException('Vérifier la référence de l’article.');
        }
        return $p;
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'product_categories', description: 'Lister les catégories attribuées au produit ou service.')]
    public function categories(int $product_id, int $limit = 25, int $offset = 0): array
    {
        Access::check('categorie', 'lire');
        self::product($product_id, null, true);
        $sql = 'SELECT c.rowid AS id, c.label, c.fk_parent AS parent_id FROM '.MAIN_DB_PREFIX.'categorie c'
            .' JOIN '.MAIN_DB_PREFIX.'categorie_product l ON c.rowid = l.fk_categorie'
            .' WHERE c.type = 0 AND c.entity IN ('.getEntity('category').') AND l.fk_product = '.$product_id.Access::scope('c.fk_soc', true);
        return Access::rows($sql.' ORDER BY c.label, c.rowid', $limit, $offset);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'product_set_category', description: 'Après accord, rattacher (linked=true) ou détacher (false) une catégorie existante de type produit. Confirmer la référence produit.')]
    public function category(int $product_id, string $expected_ref, int $category_id, bool $linked): array
    {
        Access::check('categorie', 'lire');
        require_once DOL_DOCUMENT_ROOT.'/categories/class/categorie.class.php';
        Access::transaction(function () use ($product_id, $expected_ref, $category_id, $linked): int {
            global $db, $conf;
            $p = self::product($product_id, $expected_ref, true);
            $sql = 'SELECT c.rowid FROM '.MAIN_DB_PREFIX.'categorie c WHERE c.type = 0 AND c.entity = '.(int) $conf->entity
                .' AND c.rowid = '.Access::id($category_id).Access::scope('c.fk_soc', true);
            $c = new \Categorie($db);
            if (!Access::rows($sql, 1, 0, true)['count'] || $c->fetch($category_id) <= 0
                || ($linked && getDolGlobalInt('CATEGORIE_RECURSIV_ADD') && $c->fk_parent)) {
                throw new ToolCallException('Catégorie indisponible ou rattachement récursif à effectuer dans Dolibarr.');
            }
            $exists = Access::rows('SELECT fk_product FROM '.MAIN_DB_PREFIX.'categorie_product WHERE fk_product = '.$product_id
                .' AND fk_categorie = '.$category_id, 1, 0, true)['count'];
            if ((bool) $exists === $linked) {
                return 1;
            }
            return $linked ? $c->add_type($p, 'product') : $c->del_type($p, 'product');
        });
        return ['product_id' => $product_id, 'category_id' => $category_id, 'linked' => $linked];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'product_kit', description: 'Lister les composants directs d’un kit, la quantité et le lien de stock. Pour retrouver les kits parents, passer parents=true.')]
    public function kit(int $product_id, bool $parents = false, int $limit = 25, int $offset = 0): array
    {
        if (!getDolGlobalInt('PRODUIT_SOUSPRODUITS')) {
            throw new ToolCallException('Kits désactivés.');
        }
        self::product($product_id);
        $sql = 'SELECT p.rowid AS product_id, p.ref, p.label, a.qty AS quantity, a.incdec AS stock_linked'
            .' FROM '.MAIN_DB_PREFIX.'product_association a JOIN '.MAIN_DB_PREFIX.'product p ON p.rowid = a.'
            .($parents ? 'fk_product_pere' : 'fk_product_fils').' WHERE p.entity IN ('.getEntity('product').')'
            .' AND p.fk_product_type = 0 AND a.'.($parents ? 'fk_product_fils' : 'fk_product_pere').' = '.$product_id;
        return Access::rows($sql.' ORDER BY a.rang, a.rowid', $limit, $offset);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'product_kit_component', description: 'Après accord, ajouter un produit à un kit simple, ou le retirer avec remove=true. Confirmer les deux références et la quantité. stock_linked=true rend les mouvements futurs solidaires.')]
    public function component(int $product_id, string $expected_ref, int $component_id, string $component_ref, float $quantity, bool $stock_linked, bool $remove = false): array
    {
        if (!getDolGlobalInt('PRODUIT_SOUSPRODUITS') || $product_id === $component_id || $quantity <= 0
            || !is_finite($quantity) || (float) price2num($quantity, 'MS') !== $quantity) {
            throw new ToolCallException('Vérifier kit, composant et quantité.');
        }
        Access::transaction(function () use ($product_id, $expected_ref, $component_id, $component_ref, $quantity, $stock_linked, $remove): int {
            $p = self::product($product_id, $expected_ref);
            $child = self::product($component_id, $component_ref);
            $table = MAIN_DB_PREFIX.'product_association';
            $where = ' WHERE fk_product_pere = '.$product_id.' AND fk_product_fils = '.$component_id;
            $row = Access::rows('SELECT qty, incdec FROM '.$table.$where, 1, 0, true)['rows'][0] ?? null;
            if ($remove) {
                if (!$row || !is_numeric($row['qty']) || (float) $row['qty'] !== $quantity || $row['incdec'] != (int) $stock_linked) {
                    throw new ToolCallException('Relire la composition du kit.');
                }
                return $p->del_sousproduit($product_id, $component_id);
            }
            // add_sousproduit remplace sinon le lien précédent sans erreur.
            if ($row || $p->hasbatch() || $child->hasbatch()
                || Access::rows('SELECT rowid FROM '.$table.' WHERE fk_product_fils = '.$product_id.' OR fk_product_pere = '.$component_id, 1, 0, true)['count']) {
                throw new ToolCallException('Lien existant, lot ou kit imbriqué.');
            }
            return $p->add_sousproduit($product_id, $component_id, $quantity, (int) $stock_linked);
        });
        return ['product_id' => $product_id, 'component_id' => $component_id, 'linked' => !$remove];
    }

    private function lots(): string
    {
        Access::check('product', 'lire');
        Access::check('stock', 'lire');
        if (!isModEnabled('productbatch')) {
            throw new ToolCallException('Lots désactivés.');
        }
        return 'SELECT l.rowid AS lot_id, p.rowid AS product_id, p.ref, l.batch, l.eatby, l.sellby, l.manufacturing_date,'
            .' l.eol_date, l.scrapping_date FROM '.MAIN_DB_PREFIX.'product_lot l JOIN '.MAIN_DB_PREFIX.'product p ON p.rowid = l.fk_product'
            .' WHERE l.entity IN ('.getEntity('productlot').') AND p.entity IN ('.getEntity('product').') AND p.fk_product_type = 0 AND p.tobatch > 0';
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'stock_lot_list', description: 'Retrouver les fiches de lot ou série et leurs dates, même avant mise en stock. lot_id identifie la fiche. batch_id dans stock_list identifie son stock par entrepôt.')]
    public function lotList(?int $product_id = null, ?string $query = null, int $limit = 25, int $offset = 0): array
    {
        $sql = $this->lots();
        if ($product_id !== null) {
            $sql .= ' AND p.rowid = '.Access::id($product_id);
        }
        if ($query !== null) {
            $sql .= ' AND l.batch LIKE '.Access::like($query);
        }
        return Access::rows($sql.' ORDER BY l.batch, l.rowid', $limit, $offset);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'stock_lot_get', description: 'Lire la fiche d’un lot par lot_id avec sa référence produit et les dates enregistrées.')]
    public function lot(int $lot_id): array
    {
        return Access::one($this->lots().' AND l.rowid = '.Access::id($lot_id));
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'stock_lot_create', description: 'Créer la fiche d’un lot pour un produit suivi par lot, hors série unique. Dates AAAA-MM-JJ. Cette action seule ne modifie aucune quantité.')]
    public function newLot(int $product_id, string $expected_ref, string $batch, ?string $eatby = null, ?string $sellby = null): array
    {
        $this->lots();
        require_once DOL_DOCUMENT_ROOT.'/product/stock/class/productlot.class.php';
        $batch = Access::text($batch, 128);
        $id = Access::transaction(function () use ($product_id, $expected_ref, $batch, $eatby, $sellby): int {
            global $db, $conf, $user;
            $p = self::product($product_id, $expected_ref);
            if ((int) $p->status_batch !== 1 || !$p->isStockManaged()
                || Access::rows($this->lots().' AND p.rowid = '.$product_id." AND l.batch = '".$db->escape($batch)."'", 1, 0, true)['count']) {
                throw new ToolCallException('Lot existant ou suivi incompatible.');
            }
            $lot = new \Productlot($db);
            $lot->entity = (int) $conf->entity;
            $lot->fk_product = $product_id;
            $lot->fk_user_creat = (int) $user->id;
            $lot->batch = $batch;
            $lot->eatby = $eatby === null ? null : Access::date($eatby);
            $lot->sellby = $sellby === null ? null : Access::date($sellby);
            return $lot->create($user);
        });
        return $this->lot($id);
    }
}
