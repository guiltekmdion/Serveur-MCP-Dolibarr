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

    public static function barcodeAllowed(bool $write = false): bool
    {
        return isModEnabled('barcode') && getDolGlobalInt('BARCODE_USE_ON_PRODUCT') && (!getDolGlobalInt('MAIN_USE_ADVANCED_PERMS')
            || (Access::can('barcode', 'lire_advance') && (!$write || Access::can('barcode', 'creer_advance'))));
    }

    private function catalog(bool $detail = false): string
    {
        return "SELECT p.rowid AS id, p.ref, p.label, p.fk_product_type AS product_type, p.price AS price_ht,"
            ." p.price_ttc, p.tva_tx AS vat_rate, p.tosell, p.tobuy, p.ref_ext"
            .(self::barcodeAllowed() ? ", p.barcode, p.fk_barcode_type AS barcode_type_id" : "")
            .($detail ? ", p.description, p.partnumber, p.tobatch AS batch_mode, p.price_base_type, p.weight, p.weight_units" : "")
            ." FROM ".MAIN_DB_PREFIX."product p WHERE ".$this->types(true);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'product_list', description: 'Chercher par référence, référence externe ou libellé. Filtre barcode exact si le module est actif. Type 0 produit ou 1 service.')]
    public function products(?string $query = null, ?int $type = null, int $limit = 25, int $offset = 0, ?string $barcode = null): array
    {
        global $db;
        $sql = $this->catalog();
        if ($barcode !== null) {
            if (!self::barcodeAllowed()) {
                throw new ToolCallException('Lecture des codes-barres indisponible.');
            }
            $sql .= " AND p.barcode = '".$db->escape(Access::text($barcode))."'";
        }
        if ($query !== null) {
            $like = Access::like($query);
            $sql .= " AND (p.ref LIKE $like OR p.ref_ext LIKE $like OR p.label LIKE $like)";
        }
        if ($type !== null) {
            $sql .= " AND p.fk_product_type = ".$type;
        }
        return Access::rows($sql." ORDER BY p.ref, p.rowid", $limit, $offset);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'product_get', description: 'Consulter la fiche, le suivi par lot, le prix standard HT, TTC et la TVA d’un produit ou service.')]
    public function get(int $id): array
    {
        return Access::one($this->catalog(true)." AND p.rowid = ".Access::id($id));
    }

    private function loadProduct(int $id, string $right): \Product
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

    private function multilevel(): bool
    {
        return getDolGlobalString('PRODUIT_MULTIPRICES')
            || getDolGlobalString('PRODUIT_CUSTOMER_PRICES_AND_MULTIPRICES')
            || getDolGlobalString('PRODUIT_CUSTOMER_PRICES_BY_QTY_MULTIPRICES');
    }

    /** Comme dans product/ajax/products.php, une remise spécifique remplace la remise générale du client. */
    private function customerDiscount(int $product, int $buyer, float $default): float
    {
        global $db;
        if (!getDolGlobalString('PRODUIT_CUSTOMER_PRICES') && !getDolGlobalString('PRODUIT_CUSTOMER_PRICES_AND_MULTIPRICES')) {
            return $default;
        }
        require_once DOL_DOCUMENT_ROOT.'/product/class/productcustomerprice.class.php';
        $prices = new \ProductCustomerPrice($db);
        if ($prices->fetchAll('', '', 0, 0, ['t.fk_product' => (string) $product, 't.fk_soc' => (string) $buyer]) < 0) {
            throw new ToolCallException('Lecture de la remise client impossible.');
        }
        $today = (int) floor(dol_now() / 86400) * 86400;
        foreach ($prices->lines as $line) {
            if ($line->date_begin <= $today && (empty($line->date_end) || $today <= $line->date_end)) {
                return (float) $line->discount_percent;
            }
        }
        return $default;
    }

    /**
     * Le troisième argument de getSellPrice est un identifiant de tarif, pas une quantité.
     * Retenir le plus grand seuil atteint dans la grille chargée par Product::fetch.
     * @return array{int,float,?string}
     */
    private function tier(\Product $product, int $level, float $quantity, float $discount): array
    {
        if (empty($product->prices_by_qty[$level])) {
            return [0, $discount, null];
        }
        $sql = 'SELECT q.rowid, q.quantity, q.remise_percent, q.price_base_type FROM '.MAIN_DB_PREFIX.'product_price_by_qty q'
            .' JOIN '.MAIN_DB_PREFIX.'product_price p ON p.rowid = q.fk_product_price'
            .' WHERE p.rowid = '.Access::id((int) $product->prices_by_qty_id[$level]).' AND p.fk_product = '.((int) $product->id)
            .' AND p.entity IN ('.getEntity('productprice').') AND q.quantity > 0 AND q.quantity <= '.$quantity
            .' ORDER BY q.quantity DESC, q.rowid DESC';
        $tiers = Access::rows($sql, 2)['rows'];
        $first = $tiers[0] ?? null;
        if (!$first || !is_numeric($first['rowid']) || !is_numeric($first['remise_percent']) || !is_string($first['price_base_type'])
            || (isset($tiers[1]) && $first['quantity'] == $tiers[1]['quantity'])) {
            throw new ToolCallException('Aucun palier applicable ou seuil ambigu pour cette quantité.');
        }
        return [(int) $first['rowid'], (float) $first['remise_percent'], $first['price_base_type']];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'product_sell_price', description: 'Estimer le prix de vente pour un client et une quantité en devise société. Le plus grand seuil atteint et sa remise remplacent la remise client. Aucun devis créé.')]
    public function quote(int $product_id, int $thirdparty_id, float $quantity = 1): array
    {
        global $db, $mysoc;
        Access::party($thirdparty_id);
        $p = $this->loadProduct($product_id, 'lire');
        require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
        require_once DOL_DOCUMENT_ROOT.'/core/lib/price.lib.php';
        $buyer = new \Societe($db);
        if (!is_finite($quantity) || $quantity <= 0 || !$p->status || $buyer->fetch($thirdparty_id) <= 0
            || !$buyer->client || !$buyer->status) {
            throw new ToolCallException('Produit en vente, client ou prospect actif et quantité positive requis.');
        }
        $level = $this->multilevel() ? (int) $buyer->price_level : 0;
        if ($level && empty($p->multiprices_base_type[$level]) && !getDolGlobalString('PRODUIT_CUSTOMER_PRICES_AND_MULTIPRICES')) {
            throw new ToolCallException('Tarif manquant pour le niveau de ce client.');
        }
        $discount = $this->customerDiscount($product_id, $thirdparty_id, (float) $buyer->remise_percent);
        [$tierId, $discount, $tierBase] = $this->tier($p, $level, $quantity, $discount);
        $price = $p->getSellPrice($mysoc, $buyer, $tierId);
        $base = $tierBase ?? $price['price_base_type'];
        $unit = price2num($base === 'HT' ? $price['pu_ht'] : $price['pu_ttc']);
        $vat = trim(explode('(', (string) $price['tva_tx'])[0]);
        if (!in_array($base, ['HT', 'TTC'], true) || !is_numeric($unit) || $unit < 0 || !is_numeric($vat)
            || $discount < 0 || $discount > 100 || ($level && !isset($p->multiprices[$level]) && (float) $unit == 0)) {
            throw new ToolCallException('Vérifier le tarif client, la remise et la TVA dans Dolibarr.');
        }
        $taxes = getLocalTaxesFromRate((string) $price['tva_tx'], 0, $buyer, $mysoc);
        $totals = calcul_price_total($quantity, (float) $unit, $discount, (float) $vat, -1, -1, 0,
            $base, (int) $price['tva_npr'], $p->type == 1 ? 1 : 0, $mysoc, $taxes);
        if (!isset($totals[0], $totals[1], $totals[2], $totals[3])) {
            throw new ToolCallException('Calcul du tarif impossible.');
        }
        return ['product_id' => $product_id, 'thirdparty_id' => $thirdparty_id, 'quantity' => $quantity,
            'currency' => getDolCurrency(), 'price_level' => $level, 'quantity_price_id' => $tierId ?: null,
            'unit_price_ht_before_discount' => (float) $totals[3], 'discount_percent' => $discount,
            'vat_rate' => (float) $vat, 'total_ht' => (float) $totals[0], 'total_vat' => (float) $totals[1],
            'total_ttc' => (float) $totals[2]];
    }

    private function price(float $price, float $vat): void
    {
        if (!is_finite($price) || $price < 0 || !is_finite($vat) || $vat < 0 || $vat > 100 || $this->multilevel()) {
            throw new ToolCallException('Prix HT ou TVA invalide, ou tarification multi-niveaux active.');
        }
    }

    /** @return array<string,int> */
    #[McpTool(name: 'product_create', description: 'Créer un produit ou service avec tarif HT simple et TVA en %. track_batches active le suivi par lot à la création du produit.')]
    public function create(string $ref, string $label, float $price_ht, float $vat_rate, bool $service = false, bool $track_batches = false): array
    {
        global $db, $user;
        Access::check($service ? 'service' : 'product', 'creer');
        $this->price($price_ht, $vat_rate);
        if ($track_batches && ($service || !isModEnabled('productbatch') || !Access::can('stock', 'lire'))) {
            throw new ToolCallException('Suivi par lot indisponible.');
        }
        require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
        $p = new \Product($db);
        $p->ref = Access::text($ref, 128);
        $p->label = Access::text($label);
        $p->type = $service ? 1 : 0;
        $p->status = 1;
        $p->status_batch = (int) $track_batches;
        $p->status_buy = 1;
        $p->price_base_type = 'HT';
        $p->price = $price_ht;
        $p->tva_tx = $vat_rate;
        return ['id' => Access::transaction(fn (): int => $p->create($user))];
    }

    /** @return array<string,int> */
    #[McpTool(name: 'product_update_price', description: 'Modifier un tarif HT à TVA constante. En multi-tarifs, préciser price_level (niveau existant). Refuse grilles par quantité et tarifs automatiques.')]
    public function priceUpdate(int $id, float $price_ht, ?int $price_level = null): array
    {
        global $user, $conf;
        $p = $this->loadProduct($id, 'creer');
        $level = $price_level ?? 0;
        $vat = (float) $p->tva_tx;
        $min = (float) $p->price_min;
        $label = (string) $p->price_label;
        if ($this->multilevel()) {
            if ($level < 1 || $level > getDolGlobalInt('PRODUIT_MULTIPRICES_LIMIT') || !isset($p->multiprices[$level])
                || ($p->multiprices_base_type[$level] ?? '') !== 'HT' || $p->price_autogen
                || getDolGlobalString('PRODUIT_MULTIPRICES_USE_VAT_PER_LEVEL')) {
                throw new ToolCallException('Indiquer un niveau existant, manuel, en HT et à TVA commune.');
            }
            $min = (float) $p->multiprices_min[$level];
            $row = Access::one('SELECT entity, price_label, price_by_qty, fk_price_expression FROM '.MAIN_DB_PREFIX.'product_price WHERE fk_product = '.$id
                .' AND entity IN ('.getEntity('productprice').') AND price_level = '.$level.' ORDER BY date_price DESC, rowid DESC');
            if ($row['entity'] != $conf->entity || $row['price_by_qty'] || $row['fk_price_expression']) {
                throw new ToolCallException('Niveau partagé ou calculé. Vérifier le tarif dans Dolibarr.');
            }
            $label = is_string($row['price_label']) ? $row['price_label'] : '';
        } elseif ($level !== 0 || $p->price_base_type !== 'HT') {
            throw new ToolCallException('Un tarif de base HT sans niveau est requis.');
        }
        if (!is_finite($price_ht) || $price_ht < 0 || $price_ht < $min || (int) $p->entity !== (int) $conf->entity
            || !empty($p->price_by_qty) || !empty($p->fk_price_expression) || getDolGlobalString('PRODUIT_CUSTOMER_PRICES_BY_QTY')
            || getDolGlobalString('PRODUIT_CUSTOMER_PRICES_BY_QTY_MULTIPRICES') || !empty($p->default_vat_code)
            || (float) $p->localtax1_tx != 0 || (float) $p->localtax2_tx != 0) {
            throw new ToolCallException('Vérifier le tarif dans Dolibarr.');
        }
        Access::transaction(function () use ($p, $price_ht, $user, $vat, $min, $level, $label, $id): int {
            if ($p->updatePrice($price_ht, 'HT', $user, $vat, $min, $level, $p->tva_npr, price_label: $label) <= 0) {
                throw new ToolCallException('Mise à jour du prix refusée.');
            }
            // Le prix effectif peut rester inchangé en présence d'un tarif daté dans le futur.
            $saved = $this->loadProduct($id, 'lire');
            $effective = $level ? $saved->multiprices[$level] ?? null : $saved->price;
            if ($effective === null || (float) $effective !== (float) price2num($price_ht, 'MU')) {
                throw new ToolCallException('Tarif non appliqué. Vérifier les dates et le niveau.');
            }
            return $id;
        });
        return ['id' => $id, 'price_level' => $level];
    }

    /** @return array<string,int> */
    #[McpTool(name: 'product_delete', description: 'Supprimer un produit inutilisé après confirmation de sa référence exacte.')]
    public function delete(int $id, string $confirm_ref): array
    {
        global $user;
        $p = $this->loadProduct($id, 'supprimer');
        if ($p->ref !== $confirm_ref || $p->delete($user) <= 0) {
            throw new ToolCallException('Suppression refusée.');
        }
        return ['deleted_id' => $id];
    }

    private function warehouses(): string
    {
        Access::check('stock', 'lire');
        return "SELECT rowid AS id, ref, description, address, zip, town, statut AS status FROM ".MAIN_DB_PREFIX."entrepot WHERE entity IN (".getEntity('stock').")";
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

    private function stockQuery(string $table, ?int $product, ?int $warehouse, bool $byBatch = false): string
    {
        Access::check('stock', 'lire');
        $sql = " FROM ".MAIN_DB_PREFIX.$table." m JOIN ".MAIN_DB_PREFIX."product p ON p.rowid = m.fk_product"
            ." JOIN ".MAIN_DB_PREFIX."entrepot e ON e.rowid = m.fk_entrepot";
        if ($byBatch) {
            if (!isModEnabled('productbatch')) {
                throw new ToolCallException('Gestion des lots non activée.');
            }
            $sql .= " JOIN ".MAIN_DB_PREFIX."product_batch b ON b.fk_product_stock = m.rowid"
                ." JOIN ".MAIN_DB_PREFIX."product_lot l ON l.fk_product = p.rowid AND l.batch = b.batch"
                ." AND l.entity IN (".getEntity('productlot').") AND p.tobatch > 0";
        }
        $sql .= " WHERE e.entity IN (".getEntity('stock').") AND ".$this->types();
        if ($product !== null) {
            $sql .= " AND p.rowid = ".Access::id($product);
        }
        if ($warehouse !== null) {
            $sql .= " AND e.rowid = ".Access::id($warehouse);
        }
        return $sql;
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'stock_list', description: 'Quantités physiques par produit et entrepôt. by_batch=true ne liste que les lots avec identifiants et dates de péremption, y compris les lots expirés.')]
    public function stock(?int $product_id = null, ?int $warehouse_id = null, int $limit = 25, int $offset = 0, bool $by_batch = false): array
    {
        $fields = $by_batch ? 'b.qty AS quantity, b.rowid AS batch_id, l.rowid AS lot_id, b.batch, l.eatby, l.sellby, l.eol_date, l.scrapping_date'
            : 'm.reel AS quantity';
        return Access::rows("SELECT p.rowid AS product_id, p.ref, e.rowid AS warehouse_id, e.ref AS warehouse, ".$fields
            .$this->stockQuery('product_stock', $product_id, $warehouse_id, $by_batch)
            ." ORDER BY p.rowid, e.rowid".($by_batch ? ', b.rowid' : ''), $limit, $offset);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'stock_movement_list', description: 'Historique des mouvements avec auteur, dates AAAA-MM-JJ incluses.')]
    public function movements(?int $product_id = null, ?int $warehouse_id = null, ?string $from = null, ?string $until = null, int $limit = 25, int $offset = 0): array
    {
        Access::check('stock', 'mouvement', 'lire');
        $sql = "SELECT m.rowid AS id, m.datem, m.fk_product, m.fk_entrepot, m.value, m.label, m.batch, m.fk_user_author"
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

    /**
     * Le solde et le lot doivent toujours appartenir au même produit et au même entrepôt.
     * Le verrou est conservé jusqu'à la fin du mouvement natif.
     */
    private function lockBalance(int $product, int $warehouse, float $quantity, ?int $batchId): string
    {
        global $db, $conf;
        if ($batchId === null && $quantity > 0) {
            return '';
        }
        $sql = 'SELECT m.reel'.($batchId === null ? '' : ', b.batch, b.qty')
            .$this->stockQuery('product_stock', $product, $warehouse, $batchId !== null);
        if ($batchId !== null) {
            $today = dol_print_date(dol_now(), '%Y-%m-%d');
            $sql .= ' AND b.rowid = '.Access::id($batchId).' AND l.entity = '.((int) $conf->entity)
                ." AND (l.sellby IS NULL OR l.sellby >= '$today') AND (l.eatby IS NULL OR l.eatby >= '$today')"
                ." AND (l.eol_date IS NULL OR l.eol_date >= '".$db->idate(dol_now())."') AND l.scrapping_date IS NULL";
        }
        $result = $db->query($sql.' FOR UPDATE');
        if (!$result || $result === true || $db->num_rows($result) !== 1) {
            throw new ToolCallException('Stock indisponible ou lot inaccessible, expiré ou réformé.');
        }
        $row = $db->fetch_object($result);
        $db->free($result);
        if (!$row || !isset($row->reel) || (float) $row->reel + $quantity < 0) {
            throw new ToolCallException('Stock insuffisant dans cet entrepôt.');
        }
        if ($batchId === null) {
            return '';
        }
        if (!isset($row->batch, $row->qty) || trim($row->batch) === '' || (float) $row->qty + $quantity < 0) {
            throw new ToolCallException('Lot absent ou quantité insuffisante.');
        }
        return $row->batch;
    }

    private function initialLot(int $product, int $warehouse, int $lot): string
    {
        global $db, $conf;
        Access::check('stock', 'lire');
        $today = dol_print_date(dol_now(), '%Y-%m-%d');
        $sql = 'SELECT batch FROM '.MAIN_DB_PREFIX.'product_lot WHERE rowid = '.Access::id($lot)
            .' AND fk_product = '.$product.' AND entity = '.(int) $conf->entity
            ." AND (sellby IS NULL OR sellby >= '$today') AND (eatby IS NULL OR eatby >= '$today')"
            ." AND (eol_date IS NULL OR eol_date >= '".$db->idate(dol_now())."') AND scrapping_date IS NULL";
        $batch = Access::rows($sql, 1, 0, true)['rows'][0]['batch'] ?? null;
        if (!is_string($batch) || !$batch || Access::rows('SELECT b.rowid'.$this->stockQuery('product_stock', $product, $warehouse, true)
            .' AND l.rowid = '.$lot, 1, 0, true)['count']) {
            throw new ToolCallException('Lot absent, expiré, réformé ou déjà stocké dans cet entrepôt.');
        }
        return $batch;
    }

    /** @return array<string,int> */
    #[McpTool(name: 'stock_movement_create', description: 'Correction manuelle par quantité signée (+ entrée, − sortie). Confirmer la référence produit. Pour un lot déjà stocké, préciser batch_id via stock_list avec by_batch=true. Pour la première entrée par entrepôt, utiliser lot_id. Séries uniques exclues.')]
    public function move(int $product_id, int $warehouse_id, float $quantity, string $label, string $confirm_ref, ?int $batch_id = null, ?int $lot_id = null): array
    {
        global $db, $user;
        Access::check('stock', 'mouvement', 'creer');
        $product = $this->loadProduct($product_id, 'lire');
        $warehouse = $this->warehouse($warehouse_id);
        if ($product->ref !== $confirm_ref || $product->type != 0 || !$product->isStockManaged() || $warehouse['status'] != 1
            || !is_finite($quantity) || $quantity == 0 || ($batch_id !== null || $lot_id !== null) !== $product->hasbatch()
            || ($lot_id !== null && ($batch_id !== null || $quantity <= 0))
            || ($product->hasbatch() && ((int) $product->status_batch !== 1 || !isModEnabled('productbatch')))
            || (getDolGlobalInt('PRODUIT_SOUSPRODUITS') && $product->hasFatherOrChild(1))) {
            throw new ToolCallException('Produit, entrepôt, lot ou quantité incompatible.');
        }
        require_once DOL_DOCUMENT_ROOT.'/product/stock/class/mouvementstock.class.php';
        $id = Access::transaction(function () use ($db, $user, $product_id, $warehouse_id, $quantity, $label, $batch_id, $lot_id): int {
            $batch = $lot_id === null ? $this->lockBalance($product_id, $warehouse_id, $quantity, $batch_id)
                : $this->initialLot($product_id, $warehouse_id, $lot_id);
            $m = new \MouvementStock($db);
            return $m->_create($user, $product_id, $warehouse_id, $quantity, $quantity > 0 ? 0 : 1, 0,
                Access::text($label), batch: $batch, id_product_batch: $batch_id ?? 0);
        });
        return ['id' => $id];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'product_customer_prices', description: 'Lire les tarifs spécifiques par client, périodes et remises comprises. Pour le montant applicable à une quantité, utiliser product_sell_price.')]
    public function customerPrices(int $product_id, ?int $thirdparty_id = null, int $limit = 25, int $offset = 0): array
    {
        Access::check('societe', 'lire');
        $this->get($product_id);
        if (!getDolGlobalInt('PRODUIT_CUSTOMER_PRICES') && !getDolGlobalInt('PRODUIT_CUSTOMER_PRICES_AND_MULTIPRICES')) {
            throw new ToolCallException('Tarifs spécifiques par client désactivés.');
        }
        $sql = 'SELECT t.rowid AS id, t.fk_soc AS thirdparty_id, s.nom AS customer, t.ref_customer, t.date_begin, t.date_end,'
            .' t.price AS price_ht, t.price_ttc, t.price_base_type, t.tva_tx AS vat_rate, t.discount_percent'
            .' FROM '.MAIN_DB_PREFIX.'product_customer_price t JOIN '.MAIN_DB_PREFIX.'societe s ON s.rowid = t.fk_soc'
            .' WHERE t.entity IN ('.getEntity('productprice').') AND s.entity IN ('.getEntity('societe').')'
            .' AND t.fk_product = '.$product_id.Access::scope('t.fk_soc');
        if ($thirdparty_id !== null) {
            Access::party($thirdparty_id);
            $sql .= ' AND t.fk_soc = '.$thirdparty_id;
        }
        return Access::rows($sql.' ORDER BY t.fk_soc, t.date_begin DESC, t.rowid DESC', $limit, $offset);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'product_price_grid', description: 'Lire les niveaux de vente actifs et les paliers de quantité pour price_level. Le niveau simple est 0, les niveaux multiples commencent à 1.')]
    public function grid(int $product_id, ?int $price_level = null, int $limit = 25, int $offset = 0): array
    {
        $p = $this->loadProduct($product_id, 'lire');
        $multi = $this->multilevel();
        $level = $price_level ?? ($multi ? 1 : 0);
        if ($multi ? ($level < 1 || !isset($p->multiprices[$level])) : $level !== 0) {
            throw new ToolCallException('Niveau tarifaire indisponible.');
        }
        $sql = 'SELECT q.rowid AS id, q.quantity AS min_quantity, q.price_base_type, q.price, q.unitprice AS unit_price,'
            .' q.remise_percent AS discount_percent FROM '.MAIN_DB_PREFIX.'product_price_by_qty q'
            .' JOIN '.MAIN_DB_PREFIX.'product_price t ON t.rowid = q.fk_product_price'
            .' WHERE t.entity IN ('.getEntity('productprice').') AND t.fk_product = '.$product_id
            .' AND t.rowid = '.(empty($p->prices_by_qty[$level]) ? 0 : (int) $p->prices_by_qty_id[$level]);
        return [
            'product_id' => $product_id, 'currency' => getDolCurrency(), 'price_level' => $level,
            'levels_ht' => $multi ? $p->multiprices : [(float) $p->price],
            'levels_ttc' => $multi ? $p->multiprices_ttc : [(float) $p->price_ttc],
            'tiers' => Access::rows($sql.' ORDER BY q.quantity, q.rowid', $limit, $offset),
        ];
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'product_barcode_types', description: 'Lister les types de codes-barres configurés pour renseigner barcode_type_id sur une fiche.')]
    public function barcodeTypes(int $limit = 25, int $offset = 0): array
    {
        global $conf;
        if (!self::barcodeAllowed() || (!Access::can('product', 'lire') && !Access::can('service', 'lire'))) {
            throw new ToolCallException('Codes-barres indisponibles.');
        }
        return Access::rows('SELECT rowid AS id, code, libelle AS label, example FROM '.MAIN_DB_PREFIX.'c_barcode_type'
            .' WHERE entity IN (0,'.(int) $conf->entity.') ORDER BY rowid', $limit, $offset);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'product_update', description: 'Modifier après accord une fiche simple, sans toucher au stock ni au tarif. Confirmer la référence actuelle. Renseigner seulement les champs à changer. Pour un code-barres, fournir aussi son type.')]
    public function edit(int $id, string $expected_ref, ?string $label = null, ?string $description = null, ?string $ref_ext = null, ?bool $sell = null, ?bool $buy = null, ?string $barcode = null, ?int $barcode_type_id = null): array
    {
        Access::transaction(function () use ($id, $expected_ref, $label, $description, $ref_ext, $sell, $buy, $barcode, $barcode_type_id): int {
            global $db, $user, $conf;
            $sql = 'SELECT p.rowid FROM '.MAIN_DB_PREFIX.'product p WHERE '.$this->types(true)
                .' AND p.entity = '.(int) $conf->entity.' AND p.rowid = '.Access::id($id);
            if (!Access::rows($sql, 1, 0, true)['count'] || ($label ?? $description ?? $ref_ext ?? $sell ?? $buy ?? $barcode) === null
                || ($barcode !== null) !== ($barcode_type_id !== null)) {
                throw new ToolCallException('Vérifier la fiche et les champs à modifier.');
            }
            $p = $this->loadProduct($id, 'creer');
            // Product::update répercute aussi des changements sur les variantes.
            if ($p->ref !== $expected_ref || (isModEnabled('variants') && Access::rows('SELECT rowid FROM '.MAIN_DB_PREFIX
                .'product_attribute_combination WHERE fk_product_parent = '.$id.' OR fk_product_child = '.$id, 1)['count'])) {
                throw new ToolCallException('Confirmer la référence ou modifier les variantes dans Dolibarr.');
            }
            $p->oldcopy = clone $p;
            if ($label !== null) {
                $p->label = Access::text($label);
            }
            if ($description !== null) {
                $p->description = Access::text($description, 4000);
            }
            if ($ref_ext !== null) {
                $p->ref_ext = Access::text($ref_ext, 128);
            }
            if ($sell !== null) {
                $p->status = (int) $sell;
            }
            if ($buy !== null) {
                $p->status_buy = (int) $buy;
            }
            if ($barcode !== null && $barcode_type_id !== null) {
                $barcode = Access::text($barcode, 128);
                if (!self::barcodeAllowed(true) || in_array(strtolower($barcode), ['auto', '-1', '0'], true)
                    || Access::rows('SELECT rowid FROM '.MAIN_DB_PREFIX.'product WHERE entity IN ('.getEntity('product').')'
                        ." AND barcode = '".$db->escape($barcode)."' AND rowid <> ".$id, 1, 0, true)['count']) {
                    throw new ToolCallException('Code-barres indisponible.');
                }
                $type = Access::one('SELECT code FROM '.MAIN_DB_PREFIX.'c_barcode_type WHERE entity IN (0,'.(int) $conf->entity.') AND rowid = '.Access::id($barcode_type_id));
                if (!is_string($type['code'])) {
                    throw new ToolCallException('Type de code-barres invalide.');
                }
                $p->barcode = $barcode;
                $p->barcode_type = $barcode_type_id;
                $p->barcode_type_code = $type['code'];
            }
            if ($p->verify() < 0 || $p->update($id, $user) <= 0 || $this->get($id)['ref'] !== $expected_ref) {
                throw new ToolCallException('Modification de la fiche refusée.');
            }
            return $id;
        });
        return $this->get($id);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'warehouse_update', description: 'Modifier la description ou l’adresse d’un entrepôt après confirmation de sa référence.')]
    public function editWarehouse(int $id, string $expected_ref, ?string $description = null, ?string $address = null, ?string $zip = null, ?string $town = null): array
    {
        Access::check('stock', 'lire');
        Access::check('stock', 'creer');
        require_once DOL_DOCUMENT_ROOT.'/product/stock/class/entrepot.class.php';
        Access::transaction(function () use ($id, $expected_ref, $description, $address, $zip, $town): int {
            global $db, $user, $conf;
            $sql = 'SELECT rowid FROM '.MAIN_DB_PREFIX.'entrepot WHERE entity = '.(int) $conf->entity.' AND rowid = '.Access::id($id);
            $w = new \Entrepot($db);
            if (!Access::rows($sql, 1, 0, true)['count'] || $w->fetch($id) <= 0 || $w->ref !== $expected_ref
                || ($description ?? $address ?? $zip ?? $town) === null) {
                throw new ToolCallException('Vérifier entrepôt, référence et champs à modifier.');
            }
            $w->oldcopy = clone $w;
            if ($description !== null) {
                $w->description = Access::text($description, 1000);
            }
            if ($address !== null) {
                $w->address = Access::text($address);
            }
            if ($zip !== null) {
                $w->zip = Access::text($zip, 10);
            }
            if ($town !== null) {
                $w->town = Access::text($town, 50);
            }
            return $w->update($id, $user);
        });
        return $this->warehouse($id);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'product_stock', description: 'Calcul Dolibarr du stock physique et théorique global d’un produit. Pour le détail par entrepôt ou lot, appeler stock_list.')]
    public function balance(int $product_id): array
    {
        Access::check('stock', 'lire');
        $p = ProductLinksTools::product($product_id);
        if (!$p->isStockManaged() || $p->load_stock('nobatch') < 0) {
            throw new ToolCallException('Stock indisponible.');
        }
        return ['product_id' => $product_id, 'real' => (float) $p->stock_reel, 'theoretical' => (float) $p->stock_theorique];
    }
}
