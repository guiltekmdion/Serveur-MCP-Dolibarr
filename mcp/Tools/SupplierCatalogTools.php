<?php

namespace Dolibarr\McpServer\Tools;

use Dolibarr\McpServer\Access;
use Dolibarr\McpServer\CatalogDomains;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Exception\ToolCallException;

/** Les tarifs portent sur une quantité minimale. Un prix de lot n’est pas un prix unitaire. */
final class SupplierCatalogTools
{
    public static function allowsPrice(bool $write = false, ?int $type = null): bool
    {
        global $user;
        if (!CatalogDomains::allows('supplier_price_list') || !Access::can('societe', 'lire')
            || !$user->hasRight('fournisseur', 'lire') || (!isModEnabled('supplier_order') && !isModEnabled('supplier_invoice'))) {
            return false;
        }
        foreach (['product', 'service'] as $i => $module) {
            if (($type === null || $i === $type) && Access::can($module, 'lire')
                && (!getDolGlobalInt('MAIN_USE_ADVANCED_PERMS') || Access::can($module, $module.'_advance', 'read_prices'))
                && (!$write || (getDolGlobalInt('MAIN_USE_ADVANCED_PERMS')
                    ? Access::can('product', 'product_advance', 'write_supplier_prices') : Access::can($module, 'creer')))) {
                return true;
            }
        }
        return false;
    }

    private static function product(int $id, bool $write = false): int
    {
        $item = Access::rows('SELECT fk_product_type FROM '.MAIN_DB_PREFIX.'product WHERE rowid = '.Access::id($id)
            .' AND entity IN ('.getEntity('product').') AND tobuy = 1', 1, 0, $write)['rows'][0] ?? [];
        if (!is_numeric($item['fk_product_type'] ?? null) || !self::allowsPrice($write, (int) $item['fk_product_type'])) {
            throw new ToolCallException('Article achetable et droit sur les prix fournisseurs requis.');
        }
        return (int) $item['fk_product_type'];
    }

    private static function scope(int $product): string
    {
        global $conf;
        return ' FROM '.MAIN_DB_PREFIX.'product_fournisseur_price f JOIN '.MAIN_DB_PREFIX.'societe s ON s.rowid = f.fk_soc'
            .' AND s.entity IN ('.getEntity('societe').') WHERE f.entity = '.(int) $conf->entity
            .' AND f.fk_product = '.Access::id($product).' AND s.fournisseur = 1'.Access::scope('s.rowid');
    }

    /** @return array{count:int,rows:list<array<string,mixed>>} */
    #[McpTool(name: 'supplier_price_list', description: 'Comparer les tarifs d’achat par produit et fournisseur. Prix HT bruts en devise société avant remises, quantité minimale et délai en jours. Vérifier les paliers, charges et remises avant de commander.')]
    public function prices(int $product_id, ?int $supplier_id = null, int $limit = 25, int $offset = 0): array
    {
        self::product($product_id);
        $sql = 'SELECT f.rowid AS price_id, f.fk_soc AS supplier_id, s.nom AS supplier, f.ref_fourn AS supplier_ref,'
            .' f.quantity AS min_quantity, f.packaging, f.unitprice AS unit_price_ht, f.price AS total_ht, f.charges,'
            .' f.remise_percent AS discount_percent, f.remise AS discount_amount, f.delivery_time_days, f.tva_tx AS vat_rate,'
            .' f.multicurrency_code AS source_currency, f.fk_supplier_price_expression AS expression_id'
            .self::scope($product_id).' AND f.status = 1 AND s.status = 1';
        if ($supplier_id !== null) {
            $sql .= ' AND f.fk_soc = '.Access::id($supplier_id);
        }
        return Access::rows($sql.' ORDER BY f.unitprice, f.rowid', $limit, $offset);
    }

    /** @return array{count:int,rows:list<array<string,mixed>>} */
    #[McpTool(name: 'supplier_price_history', description: 'Historique des tarifs HT d’achat enregistrés, du plus récent au plus ancien. Le total HT vaut pour la quantité du palier.')]
    public function history(int $product_id, ?int $price_id = null, int $limit = 25, int $offset = 0): array
    {
        self::product($product_id);
        $sql = 'SELECT h.datec AS changed_at, h.fk_product_fournisseur AS price_id, h.price AS total_ht, h.quantity'
            .' FROM '.MAIN_DB_PREFIX.'product_fournisseur_price_log h WHERE h.fk_product_fournisseur IN (SELECT f.rowid'
            .self::scope($product_id).')';
        if ($price_id !== null) {
            $sql .= ' AND h.fk_product_fournisseur = '.Access::id($price_id);
        }
        return Access::rows($sql.' ORDER BY h.datec DESC, h.rowid DESC', $limit, $offset);
    }

    /** @return array{type:int,ref:string,discount:float} */
    public static function linePrice(int $supplier, int $product, int $price, float $qty, float $unit, float $vat, float $discount): array
    {
        global $db;
        $type = self::product($product);
        $sql = 'SELECT f.ref_fourn, f.packaging'.self::scope($product).' AND f.rowid = '.Access::id($price)
            .' AND f.fk_soc = '.Access::id($supplier).' AND s.status = 1 AND f.status = 1 AND f.quantity <= '.$qty
            .' AND f.unitprice = '.$unit.' AND f.tva_tx = '.$vat.' AND f.remise_percent = '.$discount
            ." AND (COALESCE(f.multicurrency_code,'') IN ('','".$db->escape(getDolCurrency())."'))"
            .' AND COALESCE(f.fk_supplier_price_expression,0) = 0 AND f.remise = 0 AND f.charges = 0 AND f.info_bits = 0'
            ." AND COALESCE(f.default_vat_code,'') = '' AND f.localtax1_tx = 0 AND f.localtax2_tx = 0";
        $row = Access::rows($sql, 1, 0, true)['rows'][0] ?? [];
        $pack = is_numeric($row['packaging'] ?? null) ? (float) $row['packaging'] : 0;
        if (!is_string($row['ref_fourn'] ?? null) || (getDolGlobalInt('PRODUCT_USE_SUPPLIER_PACKAGING') && $pack > 0
            && abs(round($qty / $pack) - $qty / $pack) > 0.00000001)) {
            throw new ToolCallException('Vérifier le tarif simple, le fournisseur, le palier, le conditionnement, la TVA et la remise.');
        }
        return ['type' => $type, 'ref' => $row['ref_fourn'], 'discount' => $discount];
    }

    /** @return array{price_id:int,total_ht:float} */
    #[McpTool(name: 'supplier_price_save', description: 'Créer ou modifier un palier HT simple après accord. total_ht vaut pour min_quantity unités. Préciser expected_total_ht pour modifier le tarif existant de même référence, quantité et TVA.')]
    public function save(int $product_id, int $supplier_id, string $supplier_ref, float $min_quantity, float $total_ht, float $vat_rate, bool $confirm = false, ?float $expected_total_ht = null): array
    {
        $ref = Access::text($supplier_ref, 128);
        if (!$confirm || !is_finite($min_quantity) || $min_quantity <= 0 || !is_finite($total_ht) || $total_ht <= 0
            || !is_finite($vat_rate) || $vat_rate < 0 || $vat_rate > 100 || (float) price2num($min_quantity, 'MS') !== $min_quantity
            || (float) price2num($total_ht, 'MU') !== $total_ht || (float) price2num($total_ht / $min_quantity, 'MU') <= 0) {
            throw new ToolCallException('Confirmer quantité, TVA et montant HT du palier.');
        }
        $id = Access::transaction(function () use ($product_id, $supplier_id, $ref, $min_quantity, $total_ht, $vat_rate, $expected_total_ht): int {
            global $db, $user, $conf;
            require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.class.php';
            require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.product.class.php';
            require_once DOL_DOCUMENT_ROOT.'/core/lib/price.lib.php';
            self::product($product_id, true);
            Access::party($supplier_id);
            $item = new \ProductFournisseur($db);
            $vendor = new \Fournisseur($db);
            if ($vendor->fetch($supplier_id) <= 0 || !$vendor->fournisseur || !$vendor->status || $item->fetch($product_id) <= 0) {
                throw new ToolCallException('Fournisseur ou produit indisponible.');
            }
            $res = $item->add_fournisseur($user, $supplier_id, $ref, $min_quantity);
            if ($res < 0 || ($expected_total_ht === null ? $res !== 1 : $res !== 0)) {
                throw new ToolCallException('Tarif déjà créé ou référence incompatible. Relire les prix.');
            }
            $price = Access::id((int) $item->product_fourn_price_id);
            $sql = 'SELECT rowid FROM '.MAIN_DB_PREFIX.'product_fournisseur_price WHERE rowid = '.$price.' AND entity = '.(int) $conf->entity;
            // Une mise à jour native réécrit tous les champs. Ne jamais écraser un tarif enrichi.
            if ($expected_total_ht !== null) {
                if (!is_finite($expected_total_ht)) {
                    throw new ToolCallException('Total attendu invalide.');
                }
                $sql .= ' AND status = 1 AND price = '.$expected_total_ht.' AND tva_tx = '.$vat_rate
                    ." AND ref_fourn = '".$db->escape($ref)."' AND COALESCE(multicurrency_code,'') IN ('','".$db->escape(getDolCurrency())."')"
                    ." AND COALESCE(default_vat_code,'') = '' AND COALESCE(desc_fourn,'') = '' AND COALESCE(barcode,'') = ''"
                    ." AND COALESCE(supplier_reputation,'') = '' AND COALESCE(fk_barcode_type,0) = 0 AND COALESCE(fk_availability,0) = 0"
                    .' AND COALESCE(fk_supplier_price_expression,0) = 0 AND COALESCE(delivery_time_days,0) = 0 AND info_bits = 0'
                    .' AND localtax1_tx = 0 AND localtax2_tx = 0 AND remise = 0 AND remise_percent = 0 AND charges = 0'
                    .' AND (packaging IS NULL OR packaging = quantity)';
            }
            if (!Access::rows($sql, 1, 0, true)['count']) {
                throw new ToolCallException('Ancien tarif différent ou enrichi. Vérifier la fiche dans Dolibarr.');
            }
            $saved = $item->update_buyprice($min_quantity, $total_ht, $user, 'HT', $vendor, 0, $ref, $vat_rate,
                multicurrency_buyprice: $total_ht, multicurrency_code: getDolCurrency());
            if ((int) $saved !== $price) {
                throw new ToolCallException('Tarif non enregistré.');
            }
            Access::one('SELECT f.rowid'.self::scope($product_id).' AND f.rowid = '.$price.' AND f.price = '.$total_ht.' AND f.tva_tx = '.$vat_rate);
            return $price;
        });
        return ['price_id' => $id, 'total_ht' => $total_ht];
    }

    /** @return array{count:int,rows:list<array<string,mixed>>} */
    #[McpTool(name: 'supplier_request_list', description: 'Consulter les demandes de prix adressées aux fournisseurs, brouillons inclus.')]
    public function requests(?int $supplier_id = null, ?int $id = null, int $limit = 25, int $offset = 0): array
    {
        global $conf;
        Access::check('supplier_proposal', 'lire');
        Access::check('societe', 'lire');
        $sql = 'SELECT d.rowid AS id, d.ref, d.fk_soc AS supplier_id, d.fk_statut AS status, d.datec AS created_at, d.total_ttc'
            .' FROM '.MAIN_DB_PREFIX.'supplier_proposal d JOIN '.MAIN_DB_PREFIX.'societe s ON s.rowid = d.fk_soc'
            .' WHERE d.entity = '.(int) $conf->entity.' AND s.entity IN ('.getEntity('societe').')'.Access::scope('d.fk_soc');
        if ($supplier_id !== null) {
            $sql .= ' AND d.fk_soc = '.Access::id($supplier_id);
        }
        if ($id !== null) {
            $sql .= ' AND d.rowid = '.Access::id($id);
        }
        return Access::rows($sql.' ORDER BY d.rowid DESC', $limit, $offset);
    }

    /** @return array<string,mixed> */
    #[McpTool(name: 'supplier_request_get', description: 'Consulter une demande de prix et ses lignes paginées.')]
    public function request(int $id, int $limit = 25, int $offset = 0): array
    {
        $header = $this->requests(id: $id)['rows'][0] ?? throw new ToolCallException('Demande de prix inaccessible.');
        $sql = 'SELECT rowid AS id, fk_product AS product_id, description, qty AS quantity, subprice AS unit_price_ht, tva_tx AS vat_rate'
            .' FROM '.MAIN_DB_PREFIX.'supplier_proposaldet WHERE fk_supplier_proposal = '.$id.' ORDER BY rang, rowid';
        return $header + ['lines' => Access::rows($sql, $limit, $offset)['rows']];
    }

    /** @return array{id:int,draft:bool} */
    #[McpTool(name: 'supplier_request_create', description: 'Préparer un brouillon de demande de prix fournisseur avec désignation et quantité, sans prix ni envoi.')]
    public function createRequest(int $supplier_id, string $description, float $quantity): array
    {
        Access::check('supplier_proposal', 'lire');
        Access::check('supplier_proposal', 'creer');
        Access::party($supplier_id);
        if (!is_finite($quantity) || $quantity <= 0) {
            throw new ToolCallException('Quantité positive requise.');
        }
        $id = Access::transaction(function () use ($supplier_id, $description, $quantity): int {
            global $user, $db;
            require_once DOL_DOCUMENT_ROOT.'/supplier_proposal/class/supplier_proposal.class.php';
            require_once DOL_DOCUMENT_ROOT.'/core/lib/price.lib.php';
            Access::one('SELECT rowid FROM '.MAIN_DB_PREFIX.'societe WHERE rowid = '.$supplier_id.' AND fournisseur = 1 AND status = 1');
            $doc = new \SupplierProposal($db);
            $doc->socid = $supplier_id;
            if ($doc->create($user) <= 0 || $doc->addline(Access::text($description, 4000), 0, $quantity, 0) <= 0) {
                throw new ToolCallException('Demande de prix non enregistrée.');
            }
            return $doc->id;
        });
        return ['id' => $id, 'draft' => true];
    }
}
